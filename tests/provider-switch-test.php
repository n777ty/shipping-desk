<?php
/**
 * Gate for the header's provider selector: which providers can be picked, and which
 * mode the test/live chip offers.
 *
 * The selector used to be three always-clickable buttons and a free-cycling chip, whatever
 * keys were configured. That let an operator switch to a provider with no key - every rate
 * then failed - and pick a mode whose slot was empty (the same failure one click later). It
 * now reads each provider's keys:
 *
 *   - a provider with no key at all cannot be picked: its button is rendered disabled
 *   - a provider with one key runs in that key's mode, and the chip is disabled, because
 *     the mode is then not a choice
 *   - a provider with both keys keeps a free choice, chip and all
 *
 * Behaviour is exercised against the real plugin class with get_option() stubbed, and the
 * markup, the script and the stylesheet are pinned by source checks, as the other gates do.
 *
 * Run:  php tests/provider-switch-test.php
 * Exit: 0 when every check passes, 1 otherwise.
 *
 * @package ShippingDesk
 */

error_reporting( E_ALL );

$GLOBALS['ps_checks']   = 0;
$GLOBALS['ps_failures'] = 0;

function ps_check( $condition, $label ) {
	$GLOBALS['ps_checks']++;
	if ( $condition ) {
		echo "  ok    {$label}\n";
		return;
	}
	$GLOBALS['ps_failures']++;
	echo "  FAIL  {$label}\n";
}

function ps_same( $want, $got, $label ) {
	$GLOBALS['ps_checks']++;
	if ( $want === $got ) {
		echo "  ok    {$label}\n";
		return;
	}
	$GLOBALS['ps_failures']++;
	echo "  FAIL  {$label} (expected " . var_export( $want, true ) . ', got ' . var_export( $got, true ) . ")\n";
}

/* -- WordPress stand-ins ---------------------------------------------------- */

$GLOBALS['ps_options'] = [];

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['ps_options'] ) ? $GLOBALS['ps_options'][ $name ] : $default;
}

function __( $text, $domain = null ) {
	return $text;
}

function ps_set( array $options ) {
	$GLOBALS['ps_options'] = $options;
}

require_once dirname( __DIR__ ) . '/includes/class-plugin.php';

$class      = new ReflectionClass( 'Shipping_Desk_Plugin' );
$plugin     = $class->newInstanceWithoutConstructor();
$modes      = $class->getMethod( 'provider_modes' );
$forced     = $class->getMethod( 'provider_forced_mode' );
$selectable = $class->getMethod( 'provider_selectable' );
$problem    = $class->getMethod( 'provider_key_problem' );
$pinned     = $class->getMethod( 'pinned_mode_title' );
$api_key    = $class->getMethod( 'shippo_api_key' );

echo "Shipping Desk provider selector checks\n";
echo "======================================\n\n";

echo "[a provider with no key is not selectable]\n";
ps_set( [] );
ps_same( [], $modes->invoke( $plugin, 'shippo' ), 'Shippo with no keys offers no mode' );
ps_same( false, $selectable->invoke( $plugin, 'shippo' ), 'and cannot be selected' );
ps_same( false, $selectable->invoke( $plugin, 'easypost' ), 'EasyPost with no key cannot be selected either' );
ps_same( false, $selectable->invoke( $plugin, 'veeqo' ), 'nor can Veeqo without its API key' );
ps_check( false !== strpos( $problem->invoke( $plugin, 'shippo' ), 'no API key' ), 'and the reason names the missing key' );
ps_check( false !== strpos( $pinned->invoke( $plugin, 'shippo', 'test' ), 'no API key' ), 'the chip says there is nothing to choose' );

echo "\n[only a Test key: that mode, and it is not a choice]\n";
ps_set( [ 'shipping_desk_shippo_test_api_key' => 'shippo_test_abc' ] );
ps_same( [ 'test' ], $modes->invoke( $plugin, 'shippo' ), 'Shippo sees one usable mode' );
ps_same( 'test', $forced->invoke( $plugin, 'shippo' ), 'which is the mode it is pinned to' );
ps_same( true, $selectable->invoke( $plugin, 'shippo' ), 'and it can be selected' );
ps_same( '', $problem->invoke( $plugin, 'shippo' ), 'with no reason to refuse' );
ps_check( false !== strpos( $pinned->invoke( $plugin, 'shippo', 'test' ), 'Test' ), 'the chip says only a Test key is set' );

echo "\n[only a Live key]\n";
ps_set( [ 'shipping_desk_shippo_live_api_key' => 'shippo_live_abc' ] );
ps_same( [ 'live' ], $modes->invoke( $plugin, 'shippo' ), 'Shippo sees one usable mode' );
ps_same( 'live', $forced->invoke( $plugin, 'shippo' ), 'pinned to Live' );
ps_check( false !== strpos( $pinned->invoke( $plugin, 'shippo', 'live' ), 'Production' ), 'and the chip says only a Production key is set' );

echo "\n[both keys: a free choice]\n";
ps_set( [ 'shipping_desk_shippo_test_api_key' => 'shippo_test_abc', 'shipping_desk_shippo_live_api_key' => 'shippo_live_abc' ] );
ps_same( [ 'test', 'live' ], $modes->invoke( $plugin, 'shippo' ), 'both modes are offered' );
ps_same( '', $forced->invoke( $plugin, 'shippo' ), 'so neither is forced' );

echo "\n[the key slots stay separate]\n";
// The mode does not make a missing key appear: asking for the Test key while only a Live
// key is set returns nothing, exactly as before. The switch pins the mode instead.
ps_set( [ 'shipping_desk_shippo_mode' => 'test', 'shipping_desk_shippo_live_api_key' => 'shippo_live_abc' ] );
ps_same( '', $api_key->invoke( $plugin, null ), 'the active mode has no key, so the key reads empty' );
ps_same( 'shippo_live_abc', $api_key->invoke( $plugin, 'live' ), 'and the Live slot still reads' );

// EasyPost mirrors it, and Veeqo answers with no modes but is selectable by its own key.
ps_set( [ 'shipping_desk_easypost_live_api_key' => 'EZAK_abc' ] );
ps_same( [ 'live' ], $modes->invoke( $plugin, 'easypost' ), 'EasyPost is pinned the same way' );
ps_set( [] );
ps_same( [], $modes->invoke( $plugin, 'veeqo' ), 'Veeqo has no modes to offer' );
ps_set( [ 'shipping_desk_veeqo_api_key' => 'vq_abc' ] );
ps_same( true, $selectable->invoke( $plugin, 'veeqo' ), 'but its own key makes it selectable' );

/* -- the markup, the script and the stylesheet ---------------------------- */

$root       = dirname( __DIR__ );
$plugin_src = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/includes/class-plugin.php' ) );
$set_src    = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/includes/class-settings.php' ) );
$js         = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/admin/js/admin.js' ) );
$css        = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/admin/css/admin.css' ) );

echo "\n[the header switch reflects the keys]\n";
ps_check( false !== strpos( $plugin_src, 'disabled( ! $selectable )' ), 'a provider with no key is a disabled button' );
ps_check( false !== strpos( $plugin_src, '$reason     = $selectable' ), 'and carries the reason as its tooltip' );
ps_check( false !== strpos( $plugin_src, 'count( $this->provider_modes( $provider ) ) < 2' ), 'the mode chip is pinned when fewer than two keys are set' );
ps_check( false !== strpos( $plugin_src, 'disabled( $pinned )' ), 'and is rendered disabled when pinned' );

echo "\n[switching pins the mode to the key]\n";
ps_check( false !== strpos( $plugin_src, '$forced = $this->provider_forced_mode( $target )' ), 'a switch reads the target provider forced mode' );
ps_check( false !== strpos( $plugin_src, 'update_option( \'shipping_desk_\' . $target . \'_mode\', $forced )' ), 'and writes it before the switch sticks' );

echo "\n[a stale mode is corrected once]\n";
ps_check( false !== strpos( $set_src, 'function maybe_normalize_provider_mode(' ), 'the normalizer is defined' );
ps_check( false !== strpos( $set_src, 'add_action( \'admin_init\', [ $this, \'maybe_normalize_provider_mode\' ]' ), 'and runs on admin_init' );
ps_check( false !== strpos( $set_src, '$modes = $this->plugin->provider_modes( $provider )' ), 'reads the usable modes' );
ps_check( false !== strpos( $set_src, 'update_option( \'shipping_desk_\' . $provider . \'_mode\', $modes[0] )' ), 'writing the stored mode onto the slot that has a key' );

echo "\n[the script will not act on a disabled control]\n";
ps_check( false !== strpos( $js, "if (\$btn.prop('disabled') || \$btn.hasClass('is-active')" ), 'the provider handler stops at a disabled button' );
ps_check( false !== strpos( $js, "if (\$chip.prop('disabled') || \$wrap.hasClass('is-busy'))" ), 'and the mode handler stops at a disabled chip' );

echo "\n[the disabled provider reads as pinned, not broken]\n";
ps_check( false !== strpos( $css, '.shipping-desk-wrap .shipping-desk-provider-btn:disabled' ), 'a disabled provider segment has its own rule' );
ps_check( (bool) preg_match( '/\.shipping-desk-provider-btn:disabled\s*\{[^}]*opacity/', $css ), 'and is dimmed rather than hidden' );

echo "\n[the row's one-click switch is the same switch]\n";
// docs/cross-shop.md: a UPS air row offers "Use EasyPost". It must not be a second, private way
// to change the provider - it posts the header's action with the header's nonce, and it reloads
// for the same reasons, so the banner, the chip, data-provider and the cleared quotes all come
// from the server rather than being patched in the browser.
ps_check( false !== strpos( $js, "'.shipping-desk-use-easypost'" ), 'the row button has a handler' );
ps_check( false !== strpos( $js, "provider: 'easypost'" ), 'it posts the same switch action, naming EasyPost' );
ps_check( false !== strpos( $js, "nonce: nonce" ) && false !== strpos( $js, "data-nonce" ), 'with the nonce the header switch uses, not one of its own' );
ps_check( substr_count( $js, 'window.location.reload();' ) >= 3, 'and it reloads like the other two switches, rather than patching the table' );
ps_check( false !== strpos( $js, 'shippingDeskPendingQuote' ), 'the row state is carried across the reload' );
ps_check( false !== strpos( $js, 'removeItem(PENDING_QUOTE_KEY)' ), 'and read exactly once, so an abandoned reload cannot reuse it' );

echo "\n[only a row switch leaves a reminder behind]\n";
// A switch made for one shipment is meant to be undone, so it leaves a notice. A switch made
// from the header is a decision, so it leaves nothing. Both exits clear the flag server-side -
// hiding the notice in the browser would bring it back on the next page load.
ps_check( false !== strpos( $plugin_src, "isset( \$_POST['intent'] )" ), 'the switch reads the intent field' );
ps_check( false !== strpos( $plugin_src, "'easypost' === \$target && 'row' === \$intent" ), 'and records the reminder only for a row switch to EasyPost' );
ps_check( false !== strpos( $plugin_src, 'set_transient( self::EP_REMINDER_TRANSIENT, 1, 0 )' ), 'with no expiry: the two exits clear it, not the clock' );
ps_check( false !== strpos( $plugin_src, 'delete_transient( self::EP_REMINDER_TRANSIENT )' ), 'and any other switch drops it' );
ps_check( false !== strpos( $plugin_src, "'shipping_desk_dismiss_easypost_reminder'" ), 'the dismiss action is registered' );
ps_check( false !== strpos( $plugin_src, 'check_ajax_referer( \'shipping_desk_ep_reminder\'' ), 'and checks a nonce of its own' );
ps_check( false !== strpos( $js, "intent: 'row'" ), 'the row button declares why it is switching' );
ps_check( false !== strpos( $js, 'shipping_desk_dismiss_easypost_reminder' ), 'and dismiss posts to the server rather than hiding the notice' );

echo "\n[it ships]\n";
$manifest = $root . '/tools/build-public.php';
if ( is_file( $manifest ) ) {
	ps_check( false !== strpos( (string) file_get_contents( $manifest ), "'tests/provider-switch-test.php'" ), 'this gate is on the publish list' );
} else {
	echo "  ..    the publish list is checked in the working repository (skipped: the published tree has no build manifest)\n";
}

echo "\n";
printf( "Checks: %d, failures: %d\n", $GLOBALS['ps_checks'], $GLOBALS['ps_failures'] );
exit( $GLOBALS['ps_failures'] > 0 ? 1 : 0 );
