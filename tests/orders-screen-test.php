<?php
/**
 * Gate for the orders screen's wiring.
 *
 * The markup of the orders screen is checked by the style gates (buttons, inputs, selects, the
 * header, the rate column), which read its source. What none of them can see is how the screen is
 * reached: the menu entry that opens it, the AJAX action it answers, and the two plugin methods
 * it calls back into. When the class moved out of the plugin those were the things that changed,
 * so this pins them:
 *
 *   1. the menu opens the screen's own page method, on the class, not on the plugin
 *   2. the one AJAX action it answers is hooked by the class and only by the class
 *   3. the screen is started once, and the plugin no longer defines any of its methods
 *   4. what the screen asks of the plugin is public, and is still defined once
 *   5. it ships
 *
 * No WordPress needed: the hooks are recorded by a stub and the class is loaded for real.
 *
 * Run:  php tests/orders-screen-test.php
 * Exit: 0 when every check passes, 1 otherwise.
 */

error_reporting( E_ALL );

$GLOBALS['os_checks']   = 0;
$GLOBALS['os_failures'] = 0;
$GLOBALS['os_hooks']    = array();

function os_check( $condition, $label, $detail = '' ) {
	$GLOBALS['os_checks']++;
	if ( $condition ) {
		echo "  ok    {$label}\n";
		return;
	}
	$GLOBALS['os_failures']++;
	echo "  FAIL  {$label}" . ( '' !== $detail ? ' - ' . $detail : '' ) . "\n";
}

function add_action( $hook, $callback ) { $GLOBALS['os_hooks'][] = $hook; }

class Shipping_Desk_Plugin {}

require_once dirname( __DIR__ ) . '/includes/class-orders-screen.php';

$read   = function ( $file ) { return str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__ ) . '/includes/' . $file ) ); };
$plugin = $read( 'class-plugin.php' );
$screen = $read( 'class-orders-screen.php' );

echo "Shipping Desk orders screen checks\n";
echo "==================================\n";

echo "\n[the menu opens the screen]\n";
os_check( 1 === substr_count( $plugin, "[ \$this->orders_screen(), 'render_orders_page' ]" ), 'the top-level menu entry calls the screen\'s page method, through the accessor' );
os_check( 0 === substr_count( $plugin, "[ \$this, 'render_orders_page' ]" ), 'and nothing points the menu at a plugin method that no longer exists' );
os_check( ( new ReflectionMethod( 'Shipping_Desk_Orders_Screen', 'render_orders_page' ) )->isPublic(), 'the page method is public, because WordPress calls it from outside the class' );

echo "\n[the AJAX action is hooked once, by the class]\n";
$GLOBALS['os_hooks'] = array();
( new Shipping_Desk_Orders_Screen( new Shipping_Desk_Plugin() ) )->init();
os_check( array( 'wp_ajax_shipping_desk_render_purchase_row' ) === $GLOBALS['os_hooks'], 'init() hooks exactly the purchase-row action' );
os_check( 0 === substr_count( $plugin, "'shipping_desk_render_purchase_row'" ), 'and the plugin\'s own hook list no longer names it, so it is not hooked twice' );
os_check( 1 === substr_count( $screen, 'function shipping_desk_render_purchase_row(' ) && 0 === substr_count( $plugin, 'function shipping_desk_render_purchase_row(' ), 'its handler is defined once, in the class' );
os_check( 1 === substr_count( $plugin, '$this->orders_screen()->init();' ), 'the plugin starts the screen exactly once' );

echo "\n[the plugin no longer defines the screen]\n";
foreach ( array( 'render_orders_page', 'render_bulk_actions', 'render_pagination', 'render_processing_table', 'render_order_row', 'render_completed_table' ) as $method ) {
	os_check( 0 === substr_count( $plugin, "function {$method}(" ) && 1 === substr_count( $screen, "function {$method}(" ), "{$method} is defined once, in the screen" );
}
os_check( 0 === preg_match( '/\$this->render_(order_row|processing_table|completed_table|bulk_actions|pagination)\(/', $plugin ), 'and nothing in the plugin still calls them directly' );

echo "\n[what the screen asks of the plugin]\n";
foreach ( array( 'render_provider_switch', 'render_daily_spend', 'from_address_problems', 'quote_store', 'provider', 'provider_mode', 'box_history' ) as $method ) {
	$reflection = preg_match( '/(public|protected|private)\s+function\s+' . $method . '\(/', $plugin, $m ) ? $m[1] : 'missing';
	os_check( 'public' === $reflection && 1 === substr_count( $plugin, "function {$method}(" ), "{$method} is public on the plugin, and defined once" );
	os_check( false !== strpos( $screen, "\$this->plugin->{$method}(" ), "the screen reaches {$method} through the plugin, not as its own method" );
}
// The per-order guard is now one shared answer: the screen asks the plugin for
// authorized_order(), which runs require_cap() itself. Both stay public and defined once,
// and the screen still reaches the guard through the plugin, not as its own method.
foreach ( array( 'require_cap', 'authorized_order' ) as $guard ) {
	$reflection = preg_match( '/(public|protected|private)\s+function\s+' . $guard . '\(/', $plugin, $m ) ? $m[1] : 'missing';
	os_check( 'public' === $reflection && 1 === substr_count( $plugin, "function {$guard}(" ), "{$guard} is public on the plugin, and defined once" );
}
os_check( false !== strpos( $screen, "\$this->plugin->authorized_order(" ), 'the screen reaches authorized_order through the plugin, not as its own method' );
os_check( 0 === preg_match( '/\$this->(render_provider_switch|render_daily_spend|from_address_problems|require_cap|authorized_order)\(/', $screen ), 'it calls none of them as if they were its own' );

echo "\n[a labelled order still offers its label actions]\n";
// RW-7: a label whose order is not Completed (the transition skipped, or completion turned off)
// would otherwise be a dead end — the buy guard refuses on the label meta, and Refund/Reset render
// only on the Completed tab. The purchase row offers them too, so the state is never unrecoverable.
$row_start = strpos( $screen, 'function render_order_row(' );
$row_end   = strpos( $screen, 'function render_completed_table(' );
$row       = ( false !== $row_start && false !== $row_end && $row_end > $row_start ) ? substr( $screen, $row_start, $row_end - $row_start ) : '';
os_check( '' !== $row, 'the purchase row was found' );
os_check( false !== strpos( $row, '$has_label' ), 'the row knows whether the order already has a label' );
os_check( false !== strpos( $row, 'class="shipping-desk-reset-shipping"' ), 'and offers Reset Shipping for it' );
os_check( false !== strpos( $row, 'class="shipping-desk-refund-label"' ) && false !== strpos( $row, 'class="shipping-desk-print-label"' ), 'with Refund and Print' );
os_check( false !== strpos( $row, 'class="shipping-desk-get-rates"' ) && false !== strpos( $row, 'class="shipping-desk-buy-label"' ), 'while an order with no label keeps Get Rates and Buy Label' );

echo "\n[UPS air is flagged, and EasyPost never becomes the quiet default]\n";
// The saving is small ($5 per 100 orders) and the failure is forgetting, not choosing. So the
// screen flags the row, offers to switch and quote it in one click, and says which provider is
// buying. The rule lives in one helper so a future audit can ask the same question.
os_check( false !== strpos( $row, 'shipping-desk-air-hint' ), 'a UPS air row is flagged in the method column' );
os_check( false !== strpos( $row, "Shipping_Desk_Helpers::is_ups_air_service( \$method )" ), 'and it asks the shared helper rather than carrying its own list of services' );
os_check( false !== strpos( $row, "'easypost' !== \$provider" ), 'the flag stays hidden while EasyPost is the active provider' );
os_check( false !== strpos( $row, '! $has_label' ), 'and on a row that already has a label' );
os_check( false !== strpos( $row, 'usually cheaper on EasyPost' ), 'the flag says "usually cheaper", with no figure that could go stale' );
os_check( 2 === substr_count( $row, 'if ( $air_hint' ), 'one condition drives both the flag and the button, so they cannot disagree' );

echo "\n[the row can switch and quote in one click]\n";
os_check( false !== strpos( $row, 'shipping-desk-use-easypost' ), 'the actions column offers a one-click switch' );
os_check( false !== strpos( $row, "provider_selectable( 'easypost' )" ), 'and only when EasyPost actually holds a key' );
os_check( false !== strpos( $row, 'class="button shipping-desk-use-easypost"' ), 'the button carries .button, so the button gate and core geometry both apply' );
os_check( false !== strpos( $row, 'Switch back in the header' ), 'and its tooltip says the switch is store-wide, not per order' );

echo "\n[the notice appears only for a switch made for one shipment]\n";
// The banner used to fire whenever EasyPost was active, which told a deliberate EasyPost user
// that EasyPost was wrong and would have made it wallpaper. Now it asks the plugin whether the
// row button put the store there, and carries both exits.
os_check( false !== strpos( $screen, 'has_easypost_reminder()' ), 'the notice asks the plugin how the switch was made' );
os_check( false !== strpos( $screen, 'EasyPost is on because you switched it' ), 'and says why it is on, not just that it is' );
os_check( false !== strpos( $screen, 'shipping-desk-ep-reminder-back' ), 'it offers the fix: switch back' );
os_check( false !== strpos( $screen, 'shipping-desk-ep-reminder-dismiss' ), 'and a dismiss, so a store that means to use EasyPost is not nagged' );
os_check( 1 === substr_count( $screen, 'class="notice notice-info inline shipping-desk-ep-reminder"' ), 'rendered once for the page, not once per row' );
os_check( false !== strpos( $screen, "wp_create_nonce( 'shipping_desk_ep_reminder' )" ), 'and carries the nonce the dismiss needs' );

echo "\n[a page past the end still has its paging controls]\n";
// WooCommerce reports total 0 and max_num_pages 0 for a page that has no rows - WP_Query bails
// in set_found_posts() on an empty page and HPOS's OrdersTableQuery::run_query() does the same -
// so clamping on those numbers drops to page 1 with total_pages still 1, and render_pagination()
// returns early. That is the "completed the last order on page 4, refreshed, landed on page 1
// with no paging controls at all" report. The clamp has to ask page 1, read the real totals
// from it, and then show the last page that exists.
$page_start = strpos( $screen, 'function render_orders_page(' );
$page_end   = strpos( $screen, 'protected function render_bulk_actions(' );
$page_src   = ( false !== $page_start && false !== $page_end && $page_end > $page_start ) ? substr( $screen, $page_start, $page_end - $page_start ) : '';
os_check( '' !== $page_src, 'the orders page method was found' );
$clamp      = array();
preg_match( '/if \( \$page > \$total_pages \) \{(.*?)\n        \}/s', $page_src, $clamp );
$clamp_body = isset( $clamp[1] ) ? $clamp[1] : '';
os_check( '' !== $clamp_body, 'the out-of-range clamp was found' );
os_check( false !== strpos( $clamp_body, "\$query_args['paged'] = 1;" ), 'it asks page 1 again, because an empty page reports no totals' );
os_check( 1 === preg_match( '/\$total_orders\s+=\s+\(int\) \$results->total;/', $clamp_body ) && 1 === preg_match( '/\$total_pages\s+=\s+max\( 1, \(int\) \$results->max_num_pages \);/', $clamp_body ), 'and reads the real total and page count from the page it asked for' );
os_check( 1 === preg_match( '/\$page\s+=\s+\$total_pages;/', $clamp_body ) && false !== strpos( $clamp_body, 'if ( $page > 1 ) {' ), 'then shows the last page that exists, not page 1' );
os_check( 2 === substr_count( $clamp_body, 'wc_get_orders(' ), 'so a stale page costs at most two extra queries, and only on the way back to a real page' );
// The clamp fixes what is shown; the address bar still asked for the page that is gone, so a
// refresh, a bookmark or the reload after an action kept asking for it. The wrap carries the
// page really rendered and the script rewrites the query string to match, with no reload.
$script = (string) file_get_contents( dirname( __DIR__ ) . '/admin/js/admin.js' );
os_check( false !== strpos( $screen, 'class="wrap shipping-desk-wrap" data-page="<?php echo esc_attr( $page ); ?>"' ), 'the wrap carries the page that was really rendered' );
os_check( false !== strpos( $script, "'.shipping-desk-wrap[data-page]'" ) && false !== strpos( $script, 'window.history.replaceState' ), 'and the script rewrites a stale paged in the address bar, without a reload' );
os_check( false !== strpos( $script, "url.searchParams.delete('paged')" ), 'dropping paged altogether when the page on screen is the first' );

echo "\n[it ships]\n";
$manifest_path = dirname( __DIR__ ) . '/tools/build-public.php';
if ( is_file( $manifest_path ) ) {
	$manifest = str_replace( "\r\n", "\n", (string) file_get_contents( $manifest_path ) );
	os_check( false !== strpos( $manifest, "'includes/class-orders-screen.php'" ) && false !== strpos( $manifest, "'tests/orders-screen-test.php'" ), 'the class and this gate are on the publish list' );
} else {
	echo "  ..    the publish list is checked in the working repository (skipped: the published tree has no build manifest)\n";
}
os_check( is_file( dirname( __DIR__ ) . '/includes/class-orders-screen.php' ), 'the class file is present in this tree' );

echo "\n";
printf( "Checks: %d, failures: %d\n", $GLOBALS['os_checks'], $GLOBALS['os_failures'] );
exit( $GLOBALS['os_failures'] > 0 ? 1 : 0 );
