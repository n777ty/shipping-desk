<?php
/**
 * Gate for uninstall: what a purge promises, and where it has silently stopped delivering.
 *
 * Two failures this pins, both found by deleting the plugin on a real HPOS store rather than by
 * any existing gate:
 *
 *   1. `meta_keys()` grew and `uninstall.php`'s literal list did not, so four meta keys survived
 *      every purge.
 *   2. `uninstall.php` deleted order meta from `wp_postmeta` only. A store on High-Performance
 *      Order Storage keeps it in `{prefix}wc_orders_meta`, so 3,768 rows survived a purge that
 *      said it had removed everything.
 *
 * The lists cannot be shared at runtime - uninstall.php runs with the plugin's own files already
 * gone - so this reads both files as text and compares them.
 *
 * Run:  php tests/uninstall-test.php
 * Exit: 0 when every check passes, 1 otherwise.
 */

error_reporting( E_ALL );

$GLOBALS['un_checks']   = 0;
$GLOBALS['un_failures'] = 0;

function un_check( $condition, $label, $detail = '' ) {
	$GLOBALS['un_checks']++;
	if ( $condition ) {
		echo "  ok    {$label}\n";
		return;
	}
	$GLOBALS['un_failures']++;
	echo "  FAIL  {$label}" . ( '' !== $detail ? ' - ' . $detail : '' ) . "\n";
}

function un_same( $expected, $actual, $label ) {
	un_check(
		$expected === $actual,
		$label,
		'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true )
	);
}

$root     = dirname( __DIR__ );
$read     = function ( $rel ) use ( $root ) {
	return str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/' . $rel ) );
};
$uninstall = $read( 'uninstall.php' );
$helpers   = $read( 'includes/helpers.php' );

echo "Shipping Desk uninstall checks\n";
echo "==============================\n";

/* -- The guard ------------------------------------------------------------- */

echo "\n[it only runs on a real uninstall]\n";

un_check(
	0 === strpos( ltrim( $uninstall ), '<?php' ) && false !== strpos( $uninstall, "defined( 'WP_UNINSTALL_PLUGIN' ) || exit;" ),
	'the file refuses to run unless WordPress is uninstalling it'
);

$purge_at = strpos( $uninstall, 'if ( $shipping_desk_purge ) {' );
un_check( false !== $purge_at, 'everything destructive is behind the opt-in setting' );

foreach ( array( 'DROP TABLE', '$meta_like', 'DELETE FROM {$wpdb->options}', 'delete_metadata( \'user\'' ) as $destructive ) {
	$at = strpos( $uninstall, $destructive );
	un_check( false !== $at && false !== $purge_at && $at > $purge_at, "{$destructive} is inside that opt-in" );
}

/* -- Every meta key -------------------------------------------------------- */

echo "\n[every order meta key is purged]\n";

preg_match( '/function meta_keys\(\).*?return \[(.*?)\];/s', $helpers, $block );
un_check( ! empty( $block[1] ), 'meta_keys() was found in helpers.php' );

preg_match_all( "/'(_shipping_desk_[a-z_]+)'/", isset( $block[1] ) ? $block[1] : '', $found );
$keys = array_values( array_unique( $found[1] ) );

un_check( count( $keys ) >= 20, 'meta_keys() returns the full set', count( $keys ) . ' keys' );

un_check(
	false !== strpos( $uninstall, "esc_like( '_shipping_desk_' ) . '%'" ),
	'and a prefix delete covers every one of them, including keys an older version wrote'
);

/* -- Keys written outside meta_keys() -------------------------------------- */

echo "\n[no key is written that the list does not know]\n";

$source_keys = array();
foreach ( glob( $root . '/includes/*.php' ) as $bh_file ) {
	preg_match_all( "/'_shipping_desk_[a-z_]+'/", (string) file_get_contents( $bh_file ), $bh_found );
	foreach ( $bh_found[0] as $bh_literal ) {
		$source_keys[ trim( $bh_literal, "'" ) ] = true;
	}
}
$source_keys = array_keys( $source_keys );

un_check( count( $source_keys ) >= 20, 'the code writes a comparable set of keys', count( $source_keys ) . ' keys' );
un_same( array(), array_values( array_diff( $source_keys, $keys ) ), 'every key the code writes is in meta_keys()' );

// The one key that lives as a constant elsewhere: the block checkout's own verdict, which no
// list knew about until a purge left it on 8 orders.
preg_match( "/const DONE_META = '(_shipping_desk_[a-z_]+)'/", $read( 'includes/class-block-checkout.php' ), $done_meta );
un_check( ! empty( $done_meta[1] ), 'the block checkout names its verdict key' );
un_check( in_array( isset( $done_meta[1] ) ? $done_meta[1] : '', $keys, true ), 'and meta_keys() knows it' );

/* -- Both storages --------------------------------------------------------- */

echo "\n[both order-meta storages]\n";

un_check( false !== strpos( $uninstall, "DELETE FROM {\$wpdb->postmeta} WHERE meta_key LIKE %s" ), 'the legacy wp_postmeta delete is still there' );
un_check( false !== strpos( $uninstall, "wc_orders_meta" ), 'and the HPOS table is named too' );
un_check( false !== strpos( $uninstall, '$has_hpos' ), 'with a check for whether it exists' );
un_check(
	false !== strpos( $uninstall, "DELETE FROM {\$orders_meta} WHERE meta_key LIKE %s" ),
	'and a delete against it, or HPOS stores keep every row'
);
un_check(
	false !== strpos( $uninstall, "SHOW TABLES LIKE %s" ) && false !== strpos( $uninstall, '$wpdb->esc_like( $orders_meta )' ),
	'the table check escapes the underscores, which LIKE would otherwise treat as wildcards'
);

/* -- The feature this release added ---------------------------------------- */

echo "\n[the box history]\n";

un_check(
	false !== strpos( $uninstall, "'DROP TABLE IF EXISTS ' . \$wpdb->prefix . 'shipping_desk_box_history'" ),
	'the learned box history table is dropped'
);

foreach ( array( 'shipping_desk_box_suggestions', 'shipping_desk_box_cosmetic_attributes', 'shipping_desk_box_history_db_version' ) as $option ) {
	un_check( false !== strpos( $uninstall, "delete_option( '" . $option . "' )" ), "{$option} is deleted" );
}

/*
 * The print settings, including both silent-print services. CloudPrint is the newer of the two,
 * so its three options are the ones most likely to be added to the settings class and forgotten
 * here - a purge that leaves an API secret behind is the failure this pins.
 */
echo "\n[the print settings, both services]\n";

$print_options = array(
	'shipping_desk_printnode_api_key',
	'shipping_desk_printnode_printer_id',
	'shipping_desk_cloudprint_client_id',
	'shipping_desk_cloudprint_client_secret',
	'shipping_desk_cloudprint_printer_id',
	'shipping_desk_print_mode',
	'shipping_desk_print_reference',
	'shipping_desk_print_reference_text',
	'shipping_desk_bulk_print_merge',
);

foreach ( $print_options as $option ) {
	un_check( false !== strpos( $uninstall, "delete_option( '" . $option . "' )" ), "{$option} is deleted" );
}

foreach ( array( 'shipping_desk_cloudprint_client_id', 'shipping_desk_cloudprint_client_secret', 'shipping_desk_cloudprint_printer_id' ) as $option ) {
	un_check( false !== strpos( $read( 'includes/class-settings.php' ), "'" . $option . "'" ), "{$option} is registered by the settings class" );
}

un_check(
	false !== strpos( $uninstall, '_transient_shipping_desk_' ),
	'this plugin\'s transients are swept by prefix, which covers the maintenance notice'
);

/* -- It ships -------------------------------------------------------------- */

echo "\n[it ships]\n";

$manifest = $root . '/tools/build-public.php';

if ( is_file( $manifest ) ) {
	$build = $read( 'tools/build-public.php' );
	un_check( false !== strpos( $build, "'uninstall.php'" ), 'uninstall.php is on the publish list' );
	un_check( false !== strpos( $build, "'tests/uninstall-test.php'" ), 'and so is this gate' );
} else {
	echo "  ..    the publish list is checked in the working repository (skipped: the published tree has no build manifest)\n";
}

echo "\n";
printf( "Checks: %d, failures: %d\n", $GLOBALS['un_checks'], $GLOBALS['un_failures'] );
exit( $GLOBALS['un_failures'] > 0 ? 1 : 0 );
