<?php
/**
 * Gate for label actions: print, refund and reset, and the lookups they share.
 *
 * Nothing exercised this code before it moved out of the plugin class, and it decides which
 * provider is asked to void a label and whether the request is allowed at all. So this runs the
 * real methods against stubs:
 *
 *   1. which shipment a request is about, and what stops it: the nonce, the order, the label id
 *   2. which provider owns it: an order with no marker is Veeqo's, an incomplete mode marker
 *      falls back to the active mode rather than guessing production
 *   3. which client and reference to use, and the errors when a key is missing
 *   4. the URL to print: the provider's fresh one, then the one saved at purchase, but never a
 *      saved one that would hide a broken key
 *   5. refund and reset: what is written to the order, and what is removed from it
 *   6. the wiring: five actions hooked once, in the class and not in the plugin
 *
 * No WordPress needed. wp_send_json_*() throws here instead of ending the request, which is
 * what lets a check see what the handler said.
 *
 * Run:  php tests/label-actions-test.php
 * Exit: 0 when every check passes, 1 otherwise.
 */

error_reporting( E_ALL );

$GLOBALS['la_checks']   = 0;
$GLOBALS['la_failures'] = 0;
$GLOBALS['la_nonces']   = array();
$GLOBALS['la_orders']   = array();
$GLOBALS['la_actions']  = array();
$GLOBALS['la_filters']  = array();

function la_check( $condition, $label, $detail = '' ) {
	$GLOBALS['la_checks']++;
	if ( $condition ) {
		echo "  ok    {$label}\n";
		return;
	}
	$GLOBALS['la_failures']++;
	echo "  FAIL  {$label}" . ( '' !== $detail ? ' - ' . $detail : '' ) . "\n";
}

class La_Json_Exit extends Exception {
	public $ok;
	public $data;
	public $status;
}

function la_json( $ok, $data, $status ) {
	$e         = new La_Json_Exit( $ok ? 'success' : 'error' );
	$e->ok     = $ok;
	$e->data   = $data;
	$e->status = $status;
	throw $e;
}

function wp_send_json_error( $data = null, $status = 200 ) { la_json( false, $data, $status ); }
function wp_send_json_success( $data = null ) { la_json( true, $data, 200 ); }
function wp_unslash( $v ) { return $v; }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function __( $text, $domain = '' ) { return $text; }
function add_action( $hook, $callback ) { $GLOBALS['la_actions'][] = $hook; }
function wp_verify_nonce( $nonce, $action ) { return isset( $GLOBALS['la_nonces'][ $action ] ) && $GLOBALS['la_nonces'][ $action ] === $nonce; }
function wc_get_order( $id ) { return isset( $GLOBALS['la_orders'][ $id ] ) ? $GLOBALS['la_orders'][ $id ] : false; }
function apply_filters( $tag, $value ) { return isset( $GLOBALS['la_filters'][ $tag ] ) ? $GLOBALS['la_filters'][ $tag ] : $value; }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_rand( $min = 0, $max = 999 ) { return $max; }
function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( $url ) : parse_url( $url, $component ); }
function wp_remote_get( $url, $args = array() ) { return new WP_Error( 'http_request_failed', 'offline in tests' ); }
function number_format_i18n( $number, $decimals = 0 ) { return number_format( (float) $number, (int) $decimals ); }
function get_option( $name, $default = false ) { return isset( $GLOBALS['la_options'][ $name ] ) ? $GLOBALS['la_options'][ $name ] : $default; }

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return null; }
}

class WC_Order {}

class La_Order extends WC_Order {
	public $id;
	public $meta  = array();
	public $notes = array();
	public $saves = 0;
	public function __construct( $id, array $meta = array() ) { $this->id = $id; $this->meta = $meta; }
	public function get_id() { return $this->id; }
	public function get_meta( $key ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
	public function add_order_note( $note ) { $this->notes[] = $note; }
	public function save() { $this->saves++; }
}

require_once dirname( __DIR__ ) . '/includes/helpers.php';
$GLOBALS['la_m'] = Shipping_Desk_Helpers::meta_keys();

class La_Client {
	public $url     = 'https://labels.example/fresh.pdf';
	public $refund  = true;
	public $asked   = array();
	public $pdf     = null;
	public $pdf_url = null;
	public function get_label_url( $ref ) { $this->asked[] = $ref; return $this->url; }
	public function refund_shipment( $ref ) { $this->asked[] = 'refund:' . $ref; return $this->refund; }
	public function get_printable_label_pdf( $ref ) { return array( 'bytes' => $this->pdf ); }
	public function get_label_pdf_url( $ref ) { return null === $this->pdf_url ? '' : $this->pdf_url; }
}

/** Just enough of the CloudPrint client to see which jobs a run submitted. */
class La_CloudPrint {
	public $jobs    = array();
	public $respond = null;
	public function send_pdf_base64( $printer_id, $title, $bytes, $options = array() ) {
		$this->jobs[] = array( 'kind' => 'base64', 'title' => $title, 'bytes' => $bytes, 'options' => $options );
		return null === $this->respond ? array( 'print_job_id' => 'cp-' . count( $this->jobs ) ) : $this->respond;
	}
	public function send_pdf_url( $printer_id, $title, $url, $options = array() ) {
		$this->jobs[] = array( 'kind' => 'url', 'title' => $title, 'url' => $url, 'options' => $options );
		return null === $this->respond ? array( 'print_job_id' => 'cp-url-' . count( $this->jobs ) ) : $this->respond;
	}
}

class La_PrintNode {
	public $jobs    = array();
	public $respond = null;
	public function send_print_job( $printer_id, $title, $content_type, $content, $source = '' ) {
		$this->jobs[] = array( 'title' => $title, 'type' => $content_type, 'content' => $content );
		return null === $this->respond ? array( 'id' => 100 + count( $this->jobs ) ) : $this->respond;
	}
}

class La_Labels {
	public $dead_tracking = array();
	public $cost_cleared  = 0;
	public function remove_dead_tracking( $order, $number ) { $this->dead_tracking[] = $number; }
	public function clear_shipping_cost( $order ) { $this->cost_cleared++; }
}

class La_Quotes {
	public $address_cleared = array();
	public $quotes_deleted  = array();
	public function clear_address_validation_cache( $id ) { $this->address_cleared[] = $id; }
	public function delete_quote_record( $id ) { $this->quotes_deleted[] = $id; }
}

/** Just enough of the plugin: the answers the actions ask it for. */
class Shipping_Desk_Plugin {
	public $mode   = 'test';
	public $keys   = array( 'shippo' => array( 'test' => 'st', 'live' => 'sl' ), 'easypost' => array( 'test' => 'et', 'live' => 'el' ) );
	public $client;
	public $labels;
	public $quotes;
	public $cloudprint_client;
	public $printnode_client;
	public $service        = 'cloudprint';
	public $service_ready  = true;
	public $merge_enabled  = true;
	public $merge_max      = 10;
	public $print_mode     = '';
	public $api_calls      = array();
	public function __construct() {
		$this->client           = new La_Client();
		$this->labels           = new La_Labels();
		$this->quotes           = new La_Quotes();
		$this->cloudprint_client = new La_CloudPrint();
		$this->printnode_client  = new La_PrintNode();
	}
	public function print_service_for_forced_print() { return $this->service; }
	public function print_service() { return $this->print_mode; }
	public function print_service_is_ready( $service ) { return $this->service_ready; }
	public function print_service_message( $service ) { return 'not configured'; }
	public function print_service_none_message() { return 'none configured'; }
	public function bulk_print_merge_enabled() { return $this->merge_enabled; }
	public function bulk_print_merge_max() { return $this->merge_max; }
	public function cloudprint() { return $this->cloudprint_client; }
	public function printnode() { return $this->printnode_client; }
	public function cloudprint_printer_id() { return '11111111-1111-1111-1111-111111111111'; }
	public function normalize_provider( $p, $fallback = 'veeqo' ) { return in_array( $p, array( 'veeqo', 'shippo', 'easypost' ), true ) ? $p : $fallback; }
	public function provider_mode( $p ) { return $this->mode; }
	public function shippo_api_key( $mode ) { return isset( $this->keys['shippo'][ $mode ] ) ? $this->keys['shippo'][ $mode ] : ''; }
	public function easypost_api_key( $mode ) { return isset( $this->keys['easypost'][ $mode ] ) ? $this->keys['easypost'][ $mode ] : ''; }
	public function api( $p = null, $mode = null ) { $this->api_calls[] = array( $p, $mode ); return $this->client; }
	public function require_cap() {}
	public function authorized_order( $order_id, $nonce_action ) {
		$this->require_cap();
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid nonce.', 'shipping-desk' ) ), 403 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'shipping-desk' ) ), 404 );
		}
		return $order;
	}
	public function labels() { return $this->labels; }
	public function quote_store() { return $this->quotes; }
}

require_once dirname( __DIR__ ) . '/includes/class-label-actions.php';

function la_run( callable $fn ) {
	try {
		$fn();
	} catch ( La_Json_Exit $e ) {
		return $e;
	}
	return null;
}

function la_call( $object, $method, array $args = array() ) {
	return ( new ReflectionMethod( $object, $method ) )->invokeArgs( $object, $args );
}

function la_reset( array $request = array() ) {
	$GLOBALS['la_nonces'] = array();
	$GLOBALS['la_orders'] = array();
	$GLOBALS['la_filters'] = array();
	$GLOBALS['la_options'] = array();
	$_REQUEST             = $request;
	$_POST                = array();
	$plugin               = new Shipping_Desk_Plugin();
	return array( $plugin, new Shipping_Desk_Label_Actions( $plugin ) );
}

$m = $GLOBALS['la_m'];

echo "Shipping Desk label action checks\n";
echo "=================================\n";

/* -- Which shipment is this about? ------------------------------------------- */

echo "\n[which shipment, and what stops the request]\n";
list( $plugin, $actions ) = la_reset( array( 'order_id' => '41', '_wpnonce' => 'good' ) );
$GLOBALS['la_nonces']['shipping_desk_order_41'] = 'good';
$GLOBALS['la_orders'][41] = new La_Order( 41, array( $m['remote_id'] => 'rem-1', $m['label_id'] => 'lbl-1', $m['provider'] => 'shippo', $m['provider_mode'] => 'live' ) );

$ctx = la_call( $actions, 'get_shipment_action_context' );
la_check( 'shippo' === $ctx['provider'] && 'live' === $ctx['provider_mode'], 'an order carries its own provider and the mode it was bought in' );
la_check( 'lbl-1' === $ctx['label_reference'], 'Shippo and EasyPost are addressed by the label id' );
la_check( 41 === $ctx['order']->get_id(), 'and the order comes back with it' );

$GLOBALS['la_orders'][41]->meta[ $m['provider'] ] = 'veeqo';
$ctx = la_call( $actions, 'get_shipment_action_context' );
la_check( 'veeqo' === $ctx['provider'] && '' === $ctx['provider_mode'] && 'rem-1' === $ctx['label_reference'], 'Veeqo is addressed by the remote shipment id and has no mode' );

$GLOBALS['la_orders'][41]->meta[ $m['provider'] ] = '';
$ctx = la_call( $actions, 'get_shipment_action_context' );
la_check( 'veeqo' === $ctx['provider'], 'an order shipped before markers existed is Veeqo\'s by definition' );

$GLOBALS['la_orders'][41]->meta[ $m['provider'] ]      = 'easypost';
$GLOBALS['la_orders'][41]->meta[ $m['provider_mode'] ] = 'half-written';
$plugin->mode = 'test';
$ctx = la_call( $actions, 'get_shipment_action_context' );
la_check( 'test' === $ctx['provider_mode'], 'an incomplete mode marker falls back to the active mode, never to guessing production' );

echo "\n[and what refuses it]\n";
$_REQUEST['_wpnonce'] = 'forged';
$e = la_run( function () use ( $actions ) { la_call( $actions, 'get_shipment_action_context' ); } );
la_check( $e && ! $e->ok && 400 === $e->status, 'a wrong nonce is refused with 400' );

$_REQUEST = array( 'order_id' => '99', '_wpnonce' => 'good' );
$GLOBALS['la_nonces']['shipping_desk_order_99'] = 'good';
$e = la_run( function () use ( $actions ) { la_call( $actions, 'get_shipment_action_context' ); } );
la_check( $e && 404 === $e->status, 'an order that does not exist is a 404' );

$_REQUEST = array( 'order_id' => '41', '_wpnonce' => 'good' );
$GLOBALS['la_orders'][41]->meta[ $m['remote_id'] ] = '';
$e = la_run( function () use ( $actions ) { la_call( $actions, 'get_shipment_action_context' ); } );
la_check( $e && 400 === $e->status, 'an order with no shipment id is refused: there is nothing to act on' );

$_REQUEST = array( 'order_id' => '41', '_wpnonce' => 'good' );
$GLOBALS['la_nonces']['shipping_desk_order_41'] = 'for-another-order';
$e = la_run( function () use ( $actions ) { la_call( $actions, 'get_shipment_action_context' ); } );
la_check( $e && 400 === $e->status, 'a nonce is only good for the order it was made for' );


// The lookup nonce names its shipment: a nonce minted for one id cannot act on another,
// and a lookup that names a shipment with no order here is refused.
list( $plugin, $actions ) = la_reset( array( 'remote_id' => 'rem-9', 'order_id' => '41', '_wpnonce' => 'good' ) );
$GLOBALS['la_nonces']['shipping_desk_lookup_rem-9'] = 'good';
$GLOBALS['la_orders'][41] = new La_Order( 41, array( $m['remote_id'] => 'rem-9', $m['provider'] => 'shippo' ) );
$ctx = la_call( $actions, 'get_shipment_action_context' );
la_check( 41 === $ctx['order']->get_id() && 'rem-9' === $ctx['remote_id'], 'a lookup for an id this store owns still comes back with its order' );

$GLOBALS['la_nonces']['shipping_desk_lookup_rem-9'] = 'for-another-shipment';
$e = la_run( function () use ( $actions ) { la_call( $actions, 'get_shipment_action_context' ); } );
la_check( $e && ! $e->ok && 400 === $e->status && 'Invalid nonce.' === $e->data['message'], 'a lookup nonce is only good for the shipment id it names' );

list( $plugin, $actions ) = la_reset( array( 'remote_id' => 'rem-foreign', '_wpnonce' => 'good' ) );
$GLOBALS['la_nonces']['shipping_desk_lookup_rem-foreign'] = 'good';
$e = la_run( function () use ( $actions ) { la_call( $actions, 'get_shipment_action_context' ); } );
la_check( $e && ! $e->ok && 403 === $e->status && false !== strpos( (string) $e->data['message'], 'not an order in this store' ), 'a shipment with no order in this store is refused with 403' );

$GLOBALS['la_filters']['shipping_desk_lookup_allow_foreign_shipment'] = true;
$ctx = la_call( $actions, 'get_shipment_action_context' );
la_check( null === $ctx['order'] && 'rem-foreign' === $ctx['remote_id'], 'unless the store opts out with the filter, and then there is no order to act on' );
$GLOBALS['la_filters'] = array();

/* -- Which client, and what if the key is missing ------------------------------ */

echo "\n[which client answers for a label]\n";
list( $plugin, $actions ) = la_reset();
$ctx = array( 'order' => null, 'remote_id' => 'r', 'provider' => 'shippo', 'provider_mode' => 'live', 'label_reference' => 'lbl-9' );
$target = la_call( $actions, 'label_client', array( $ctx ) );
la_check( is_array( $target ) && 'lbl-9' === $target['reference'] && $plugin->client === $target['client'], 'a label is handled by the client that bought it, with its own reference' );
la_check( array( array( 'shippo', 'live' ) ) === $plugin->api_calls, 'asked for in the mode it was bought in, not the active one' );

$plugin->keys['shippo']['live'] = '';
$err = la_call( $actions, 'label_client', array( $ctx ) );
la_check( is_wp_error( $err ) && 'shippo_key_missing' === $err->get_error_code(), 'a Shippo label with no key for its mode says so' );
la_check( false !== strpos( $err->get_error_message(), 'Production' ), 'and names the mode that is missing' );

$ctx['provider']      = 'easypost';
$ctx['provider_mode'] = 'test';
$plugin->keys['easypost']['test'] = '';
$err = la_call( $actions, 'label_client', array( $ctx ) );
la_check( is_wp_error( $err ) && 'easypost_key_missing' === $err->get_error_code() && false !== strpos( $err->get_error_message(), 'Test' ), 'and so does an EasyPost one' );

$ctx['provider']      = 'veeqo';
$ctx['provider_mode'] = '';
$ok = la_call( $actions, 'label_client', array( $ctx ) );
la_check( is_array( $ok ), 'Veeqo has no per-mode key to be missing' );
$ctx['label_reference'] = '';
$err = la_call( $actions, 'label_client', array( $ctx ) );
la_check( is_wp_error( $err ) && 'label_reference_missing' === $err->get_error_code(), 'an order with no stored label id is an error, not a call with an empty id' );

/* -- The URL to print ---------------------------------------------------------- */

echo "\n[the URL to print]\n";
list( $plugin, $actions ) = la_reset();
$order  = new La_Order( 5, array( $m['label_url'] => 'https://labels.example/saved.pdf' ) );
$target = array( 'client' => $plugin->client, 'reference' => 'x', 'order' => $order );
la_check( 'https://labels.example/fresh.pdf' === la_call( $actions, 'printable_label_url', array( $target ) ), 'the provider\'s fresh URL is used when it has one' );

$plugin->client->url = new WP_Error( 'easypost_label_missing', 'not built yet' );
la_check( 'https://labels.example/saved.pdf' === la_call( $actions, 'printable_label_url', array( $target ) ), 'while the file is still being built, the URL saved at purchase is used' );
$plugin->client->url = new WP_Error( 'shippo_no_label', 'none' );
la_check( 'https://labels.example/saved.pdf' === la_call( $actions, 'printable_label_url', array( $target ) ), 'and so for Shippo\'s equivalent' );

$plugin->client->url = new WP_Error( 'easypost_auth', 'bad key' );
$got = la_call( $actions, 'printable_label_url', array( $target ) );
la_check( is_wp_error( $got ) && 'easypost_auth' === $got->get_error_code(), 'any other error passes through: a saved URL must not hide a broken key' );

$plugin->client->url = '';
la_check( 'https://labels.example/saved.pdf' === la_call( $actions, 'printable_label_url', array( $target ) ), 'an empty answer falls back too' );
$target['order'] = new La_Order( 6 );
la_check( '' === la_call( $actions, 'printable_label_url', array( $target ) ), 'and with nothing saved, the empty answer is returned as it is' );


/* -- Refund ----------------------------------------------------------------------- */

echo "\n[refund]\n";
function la_refund_setup( $provider, $refund ) {
	global $m;
	list( $plugin, $actions ) = la_reset( array( 'order_id' => '70', '_wpnonce' => 'n' ) );
	$GLOBALS['la_nonces']['shipping_desk_order_70'] = 'n';
	$order = new La_Order( 70, array( $m['remote_id'] => 'rem', $m['label_id'] => 'lbl', $m['provider'] => $provider, $m['provider_mode'] => 'test', $m['tracking'] => 'TRK123' ) );
	$GLOBALS['la_orders'][70] = $order;
	$plugin->client->refund   = $refund;
	return array( $plugin, $actions, $order );
}

list( $plugin, $actions, $order ) = la_refund_setup( 'shippo', true );
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_refund_label(); } );
la_check( $e && $e->ok && array( 'refunded' => true ) === $e->data, 'a refund that the provider accepts answers success' );
la_check( 1 === $order->meta[ $m['refunded'] ], 'and marks the order refunded, so the button stops offering it' );
la_check( 1 === $plugin->labels->cost_cleared, 'the recorded shipping cost is cleared: the carrier gave the money back' );
la_check( array( 'TRK123' ) === $plugin->labels->dead_tracking, 'and the dead tracking number comes off the order' );
la_check( 1 === count( $order->notes ) && false !== strpos( $order->notes[0], 'Shippo' ), 'with a note that names the provider' );
la_check( in_array( 'refund:lbl', $plugin->client->asked, true ), 'the provider is asked about the label id, not the order id' );

foreach ( array( 'easypost' => 'EasyPost', 'veeqo' => 'Veeqo' ) as $slug => $name ) {
	list( $plugin, $actions, $order ) = la_refund_setup( $slug, true );
	la_run( function () use ( $actions ) { $actions->shipping_desk_refund_label(); } );
	la_check( false !== strpos( $order->notes[0], $name ), "the note names {$name} when it is {$name}'s label" );
}

echo "\n[a refund the provider refuses]\n";
list( $plugin, $actions, $order ) = la_refund_setup( 'shippo', new WP_Error( 'shippo_already_refunded', 'Already refunded.' ) );
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_refund_label(); } );
la_check( $e && ! $e->ok && 500 === $e->status, 'an error from the provider is reported as one' );
la_check( 1 === $order->meta[ $m['refunded'] ], 'but "already refunded" is recorded: the provider knows something the order does not' );
la_check( array( 'TRK123' ) === $plugin->labels->dead_tracking, 'and the number of a label that is already void comes off too' );
la_check( 0 === $plugin->labels->cost_cleared && array() === $order->notes, 'while the cost and the timeline are left alone, because nothing was refunded now' );

list( $plugin, $actions, $order ) = la_refund_setup( 'easypost', new WP_Error( 'easypost_refund_pending', 'Pending.' ) );
la_run( function () use ( $actions ) { $actions->shipping_desk_refund_label(); } );
la_check( 1 === $order->meta[ $m['refunded'] ], 'a refund that is already pending is recorded too' );

list( $plugin, $actions, $order ) = la_refund_setup( 'shippo', new WP_Error( 'shippo_network', 'Timed out.' ) );
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_refund_label(); } );
la_check( $e && 500 === $e->status && ! isset( $order->meta[ $m['refunded'] ] ), 'any other failure leaves the order unrefunded, so it can be tried again' );
la_check( array() === $plugin->labels->dead_tracking, 'and removes no tracking' );


/* -- Reset ------------------------------------------------------------------------- */

echo "\n[reset]\n";
function la_reset_setup( $refunded ) {
	global $m;
	list( $plugin, $actions ) = la_reset( array() );
	$_POST = array( 'order_id' => '80', '_wpnonce' => 'n' );
	$GLOBALS['la_nonces']['shipping_desk_order_80'] = 'n';
	$meta = array( $m['remote_id'] => 'rem', $m['tracking'] => 'TRK80' );
	if ( $refunded ) {
		$meta[ $m['refunded'] ] = 1;
	}
	$order = new La_Order( 80, $meta );
	$GLOBALS['la_orders'][80] = $order;
	return array( $plugin, $actions, $order );
}

list( $plugin, $actions, $order ) = la_reset_setup( false );
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_reset_shipping(); } );
la_check( $e && $e->ok && array( 'reset' => true ) === $e->data, 'a reset answers success' );
la_check( array() === $order->meta, 'and clears the shipping meta, so a new label can be bought' );
la_check( array( 80 ) === $plugin->quotes->address_cleared && array( 80 ) === $plugin->quotes->quotes_deleted, 'and the order\'s remembered address check and stored quotes go with it' );
la_check( array() === $plugin->labels->dead_tracking, 'a live label\'s tracking is left alone: that parcel may still be moving' );

list( $plugin, $actions, $order ) = la_reset_setup( true );
la_run( function () use ( $actions ) { $actions->shipping_desk_reset_shipping(); } );
la_check( array( 'TRK80' ) === $plugin->labels->dead_tracking, 'but a refunded label\'s number is removed, read before the meta was cleared' );

list( $plugin, $actions, $order ) = la_reset_setup( false );
$_POST['_wpnonce'] = 'forged';
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_reset_shipping(); } );
la_check( $e && 403 === $e->status && array() !== $order->meta, 'a reset with a wrong nonce changes nothing' );
$_POST = array( 'order_id' => '81', '_wpnonce' => 'n' );
$GLOBALS['la_nonces']['shipping_desk_order_81'] = 'n';
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_reset_shipping(); } );
la_check( $e && 404 === $e->status, 'and one for an order that does not exist is a 404' );

/* -- Bulk printing: merged into one job, with a safe fallback ----------------------- */

/** A one-page PDF with a 4x6 page box, enough for the merger to copy. */
function la_pdf( $marker, $extra = '' ) {
	$objects = array(
		1 => '<< /Type /Catalog /Pages 2 0 R >>',
		2 => '<< /Type /Pages /Count 1 /Kids [ 3 0 R ] >>',
		3 => '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /MediaBox [0 0 288 432] >>',
		4 => '<< /Length ' . strlen( $marker ) . " >>\nstream\n" . $marker . "\nendstream",
	);
	if ( '' !== $extra ) {
		$objects[5] = $extra;
	}
	ksort( $objects );
	$out     = "%PDF-1.4\n";
	$offsets = array();
	foreach ( $objects as $n => $body ) {
		$offsets[ $n ] = strlen( $out );
		$out          .= $n . " 0 obj\n" . $body . "\nendobj\n";
	}
	$xref = strlen( $out );
	$out .= "xref\n0 " . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n";
	foreach ( $offsets as $n => $off ) {
		$out .= sprintf( "%010d 00000 n \n", $off );
	}
	$out .= "trailer\n<< /Size " . ( count( $objects ) + 1 ) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
	return $out;
}

function la_bulk_order( $id ) {
	global $m;
	$GLOBALS['la_orders'][ $id ] = new La_Order(
		$id,
		array(
			$m['remote_id']     => 'rem-' . $id,
			$m['label_id']      => 'lbl-' . $id,
			$m['provider']      => 'shippo',
			$m['provider_mode'] => 'test',
		)
	);
}

function la_bulk_post( array $rows ) {
	$_POST = array(
		'rows_json' => json_encode( $rows ),
		'_wpnonce'  => 'bulk-n',
	);
}

echo "\n[bulk print merges labels into one job]\n";

list( $plugin, $actions ) = la_reset();
$GLOBALS['la_nonces']['shipping_desk_bulk_buy'] = 'bulk-n';
la_bulk_order( 11 );
la_bulk_order( 12 );
$plugin->client->pdf = la_pdf( 'STREAM-ONE' );
la_bulk_post(
	array(
		array( 'order_id' => 11, 'remote_id' => 'rem-11' ),
		array( 'order_id' => 12, 'remote_id' => 'rem-12' ),
	)
);
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_labels(); } );
la_check( $e && $e->ok, 'a bulk print of two labels answers success' );
la_check( $e && 2 === $e->data['printed'] && 0 === $e->data['failed'], 'the summary counts both labels as printed' );
la_check( 1 === count( $plugin->cloudprint_client->jobs ), 'two labels go to CloudPrint as ONE job' );
$job = $plugin->cloudprint_client->jobs[0];
la_check( 'base64' === $job['kind'] && 2 === preg_match_all( '#/Type\s*/Page(?![s])#', $job['bytes'] ), 'the job is one PDF with two pages' );
la_check( false !== strpos( $job['title'], 'Shipping Labels (2)' ), 'the job title says how many labels it carries' );
la_check( false !== strpos( $job['options']['idempotency_key'], 'shipping-desk-cloudprint-' ), 'the merged job carries a CloudPrint idempotency key' );

echo "\n[a chunk that cannot be merged prints as one job per label]\n";

list( $plugin, $actions ) = la_reset();
$GLOBALS['la_nonces']['shipping_desk_bulk_buy'] = 'bulk-n';
la_bulk_order( 21 );
la_bulk_order( 22 );
// One document the merger refuses (an /Encrypt marker), so the chunk falls back.
$plugin->client->pdf = la_pdf( 'X', '<< /Type /Foo /Encrypt 9 0 R >>' );
la_bulk_post(
	array(
		array( 'order_id' => 21, 'remote_id' => 'rem-21' ),
		array( 'order_id' => 22, 'remote_id' => 'rem-22' ),
	)
);
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_labels(); } );
la_check( $e && $e->ok && 2 === $e->data['printed'] && 0 === $e->data['failed'], 'the labels still print, and nothing is reported as failed' );
la_check( 2 === count( $plugin->cloudprint_client->jobs ), 'the fallback submits one job per label, exactly as before merging existed' );
la_check( 'Shipping Label' === $plugin->cloudprint_client->jobs[0]['title'] && 'Shipping Label' === $plugin->cloudprint_client->jobs[1]['title'], 'and each fallback job is a single-label job' );

echo "\n[a failed merged job is never retried per label]\n";

list( $plugin, $actions ) = la_reset();
$GLOBALS['la_nonces']['shipping_desk_bulk_buy'] = 'bulk-n';
la_bulk_order( 31 );
la_bulk_order( 32 );
$plugin->client->pdf = la_pdf( 'OKSTREAM' );
$plugin->cloudprint_client->respond = new WP_Error( 'cloudprint_error', 'CloudPrint returned HTTP 500.' );
la_bulk_post(
	array(
		array( 'order_id' => 31, 'remote_id' => 'rem-31' ),
		array( 'order_id' => 32, 'remote_id' => 'rem-32' ),
	)
);
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_labels(); } );
la_check( $e && $e->ok && 0 === $e->data['printed'] && 2 === $e->data['failed'], 'a failed merged job is reported against every label it carried' );
la_check( 1 === count( $plugin->cloudprint_client->jobs ), 'and the labels are NOT retried one by one, which could print twice' );

echo "\n[merging can be switched off]\n";
list( $plugin, $actions ) = la_reset();
$GLOBALS['la_nonces']['shipping_desk_bulk_buy'] = 'bulk-n';
$plugin->merge_enabled = false;
la_bulk_order( 41 );
la_bulk_order( 42 );
$plugin->client->pdf = la_pdf( 'OFF-STREAM' );
la_bulk_post(
	array(
		array( 'order_id' => 41, 'remote_id' => 'rem-41' ),
		array( 'order_id' => 42, 'remote_id' => 'rem-42' ),
	)
);
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_labels(); } );
la_check( $e && $e->ok && 2 === $e->data['printed'], 'with merging off both labels print' );
la_check( 2 === count( $plugin->cloudprint_client->jobs ), 'as two single-label jobs' );

echo "\n[labels are merged in chunks]\n";
list( $plugin, $actions ) = la_reset();
$GLOBALS['la_nonces']['shipping_desk_bulk_buy'] = 'bulk-n';
$plugin->merge_max = 2;
la_bulk_order( 51 );
la_bulk_order( 52 );
la_bulk_order( 53 );
$plugin->client->pdf = la_pdf( 'CHUNK' );
la_bulk_post(
	array(
		array( 'order_id' => 51, 'remote_id' => 'rem-51' ),
		array( 'order_id' => 52, 'remote_id' => 'rem-52' ),
		array( 'order_id' => 53, 'remote_id' => 'rem-53' ),
	)
);
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_labels(); } );
la_check( $e && $e->ok && 3 === $e->data['printed'], 'three labels print' );
$jobs = $plugin->cloudprint_client->jobs;
la_check( 2 === count( $jobs ), 'with a chunk of two they go as two jobs, not three' );
la_check(
	isset( $jobs[0], $jobs[1] ) && 2 === preg_match_all( '#/Type\s*/Page(?![s])#', $jobs[0]['bytes'] ) && 1 === preg_match_all( '#/Type\s*/Page(?![s])#', $jobs[1]['bytes'] ),
	'the first job carries two pages and the second one'
);

echo "\n[a label that cannot be downloaded still prints by URL]\n";
list( $plugin, $actions ) = la_reset();
$GLOBALS['la_nonces']['shipping_desk_bulk_buy'] = 'bulk-n';
la_bulk_order( 61 );
$plugin->client->pdf = null;
$plugin->client->url = 'https://labels.example/label-61.pdf';
la_bulk_post( array( array( 'order_id' => 61, 'remote_id' => 'rem-61' ) ) );
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_labels(); } );
la_check( $e && $e->ok && 1 === $e->data['printed'], 'the label prints' );
$job = $plugin->cloudprint_client->jobs[0];
la_check(
	1 === count( $plugin->cloudprint_client->jobs ) && 'url' === $job['kind'] && 'https://labels.example/label-61.pdf' === $job['url'],
	'as a URL job, exactly as before'
);
$notes = implode( ' ', $GLOBALS['la_orders'][61]->notes );
la_check( false !== strpos( $notes, 'CloudPrint was given the link' ), 'with the URL-route note recorded on the order' );

echo "\n[one bad row does not stop the batch]\n";
list( $plugin, $actions ) = la_reset();
$GLOBALS['la_nonces']['shipping_desk_bulk_buy'] = 'bulk-n';
la_bulk_order( 71 );
$plugin->client->pdf = la_pdf( 'GOOD' );
la_bulk_post(
	array(
		array( 'order_id' => 71, 'remote_id' => 'rem-71' ),
		array( 'order_id' => 999, 'remote_id' => 'rem-999' ),
	)
);
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_labels(); } );
la_check( $e && $e->ok && 1 === $e->data['printed'] && 1 === $e->data['failed'], 'the good label prints and the missing order is reported failed' );
la_check( false !== strpos( implode( ' ', $e->data['errors'] ), 'Order #999' ), 'the error names the order' );

echo "\n[guards stay in front of the batch]\n";
list( $plugin, $actions ) = la_reset();
$_POST = array(
	'rows_json' => json_encode( array( array( 'order_id' => 11 ) ) ),
	'_wpnonce'  => 'bad',
);
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_labels(); } );
la_check( $e && ! $e->ok && 400 === $e->status, 'a bad nonce is refused' );

list( $plugin, $actions ) = la_reset();
$GLOBALS['la_nonces']['shipping_desk_bulk_buy'] = 'bulk-n';
$plugin->service = '';
la_bulk_post( array( array( 'order_id' => 11 ) ) );
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_labels(); } );
la_check( $e && ! $e->ok && 400 === $e->status && 'none configured' === $e->data['message'], 'a store with no server printer is told before any label is fetched' );

echo "\n[the single-label server print still shares the same submit path]\n";
list( $plugin, $actions ) = la_reset( array( 'order_id' => '81', '_wpnonce' => 'n' ) );
$GLOBALS['la_nonces']['shipping_desk_order_81'] = 'n';
la_bulk_order( 81 );
$plugin->client->pdf = la_pdf( 'SINGLE' );
$plugin->print_mode = 'cloudprint';
$_POST = array( 'server_print' => 1, 'title' => 'Order #81' );
$e = la_run( function () use ( $actions ) { $actions->shipping_desk_print_label(); } );
la_check( $e && $e->ok && 'cloudprint' === $e->data['service'], 'a single-label server print answers with the service' );
la_check( 1 === count( $plugin->cloudprint_client->jobs ) && 'Order #81' === $plugin->cloudprint_client->jobs[0]['title'], 'and submits the label with the title it was given' );

/* -- Wiring ------------------------------------------------------------------------- */

echo "\n[the actions are hooked once, here]\n";
$GLOBALS['la_actions'] = array();
list( $plugin, $actions ) = la_reset();
$actions->init();
$hooked = $GLOBALS['la_actions'];
sort( $hooked );
$expected = array(
	'wp_ajax_shipping_desk_print_label', 'wp_ajax_shipping_desk_print_labels', 'wp_ajax_shipping_desk_print_pdf',
	'wp_ajax_shipping_desk_printnode_print_label', 'wp_ajax_shipping_desk_refund_label', 'wp_ajax_shipping_desk_reset_shipping',
);
sort( $expected );
la_check( $expected === $hooked, 'init() hooks exactly print, batch print, print PDF, PrintNode print, refund and reset' );

// The plugin for the hook list; the orders screen for the Completed row, which is where the
// refunded-label wording and the Reship button live.
$plugin_only = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-plugin.php' ) );
$plugin_src  = $plugin_only . "\n" . str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-orders-screen.php' ) );
$actions_src = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-label-actions.php' ) );
foreach ( array( 'shipping_desk_print_label', 'shipping_desk_print_labels', 'shipping_desk_print_pdf', 'shipping_desk_refund_label', 'shipping_desk_reset_shipping', 'shipping_desk_printnode_print_label' ) as $action ) {
	la_check( 0 === substr_count( $plugin_only, "function {$action}(" ) && 1 === substr_count( $actions_src, "function {$action}(" ), "{$action} is defined once, in the actions class" );
	la_check( 0 === substr_count( $plugin_only, "'{$action}'" ), "and the plugin's own hook list no longer names it, so it is not hooked twice" );
}
la_check( 1 === substr_count( $plugin_only, '$this->label_actions()->init();' ), 'the plugin starts the class exactly once' );
la_check( 0 === preg_match( '/function (get_shipment_action_context|label_client|printable_label_url)\(/', $plugin_only ), 'and the three shared lookups live only in the class' );

echo "\n[the guards stay in front of the work]\n";
$print_pdf = substr( $actions_src, strpos( $actions_src, 'function shipping_desk_print_pdf(' ) );
$print_pdf = substr( $print_pdf, 0, strpos( $print_pdf, "\n    }\n" ) );
$cap_at = strpos( $print_pdf, "if ( ! current_user_can( 'manage_woocommerce' ) ) {" );
$ctx_at = strpos( $print_pdf, 'get_shipment_action_context()' );
la_check( false !== $cap_at && false !== $ctx_at && $cap_at < $ctx_at, 'the PDF endpoint checks the capability before it reads the request' );
la_check( false !== strpos( $print_pdf, "'response' => 403" ), 'and refuses with a 403' );
foreach ( array( 'shipping_desk_print_label', 'shipping_desk_print_labels', 'shipping_desk_refund_label', 'shipping_desk_printnode_print_label' ) as $action ) {
	$body = substr( $actions_src, strpos( $actions_src, "function {$action}(" ) );
	$body = substr( $body, 0, strpos( $body, "\n    }\n" ) );
	$inside = ltrim( substr( $body, (int) strpos( $body, '{' ) + 1 ) );
	la_check( false !== strpos( $body, '{' ) && 0 === strpos( $inside, '$this->plugin->require_cap();' ), "{$action} checks the capability first" );
}

echo "\n[after a refund the screen says what to do next]\n";
// A refunded label cannot be replaced until the order is reset, and nothing else on the row says
// so: Print and Refund disappear and Reset Shipping is the only button left. The sentence is on
// the server-rendered row (what a reload shows) and in the script (what the click shows).
$next_step = 'To buy a replacement, click Reset Shipping, then Reship.';
$js_src    = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__ ) . '/admin/js/admin.js' ) );
la_check( 1 === substr_count( $plugin_src, "'Label refunded. {$next_step}'" ), 'the Completed row says what to do next, from the server, so it survives a reload' );
la_check( 1 === substr_count( $js_src, "text: 'Label refunded. {$next_step}'" ), 'the script puts the same sentence on the row at the moment of refund' );
la_check( 1 === substr_count( $js_src, "alert('Label refunded. {$next_step}')" ), 'and in the confirmation' );
$row_at    = strpos( $plugin_src, "'Label refunded. {$next_step}'" );
$print_at  = strpos( $plugin_src, "<?php if ( \$has_label && ! \$refunded ) : ?>" );
la_check( false !== $row_at && false !== $print_at && $row_at < $print_at, 'it is shown when the order is refunded, above the buttons, not inside the branch that hides them' );
la_check( false !== strpos( substr( $plugin_src, max( 0, $row_at - 400 ), 400 ), '<?php if ( $refunded ) : ?>' ), 'and only for a refunded order' );
la_check( 0 === substr_count( $plugin_src, 'class="shipping-desk-reship"' ) - 1, 'Reship is still one button, still hidden while shipping data exists: this is wording, not a new way to buy' );

echo "\n[one server-print path, and it names the service]\n";

/*
 * Two services now print silently, so the way a label reaches one of them must exist once. Two
 * copies would drift, and the one that drifted would ignore the service the settings name - which
 * is a label on the wrong printer, not a visible error.
 */
la_check( 1 === substr_count( $actions_src, 'function print_label_server_side(' ), 'there is one server-print path' );
la_check( 2 === substr_count( $actions_src, '$this->print_label_server_side(' ), 'and both print actions send through it' );
la_check( 2 === substr_count( $actions_src, '->send_print_job(' ), 'with the two PrintNode transports inside it, not in the handlers' );

// The service branch lives in submit_print_document(): the single-label path, a merged job and
// the per-label fallback all go through it, so media pinning and idempotency cannot drift.
la_check( 1 === substr_count( $actions_src, 'function submit_print_document(' ), 'the service branch exists once, in submit_print_document()' );
la_check( false !== strpos( $actions_src, 'function label_bytes(' ), 'bytes are acquired by one shared helper' );
la_check( false !== strpos( $actions_src, 'function record_print_notes(' ), 'and the per-order print notes are written by one shared helper' );

// Bulk Print: merged into one multi-page job when possible, with the per-label path as fallback.
echo "\n[bulk print merges into one job, and falls back without failing]\n";
la_check( false !== strpos( $actions_src, 'function shipping_desk_print_labels(' ), 'there is one batch print endpoint' );
la_check( false !== strpos( $actions_src, 'Shipping_Desk_PDF_Merger::merge( $documents )' ), 'a chunk of byte-backed labels is merged into one PDF' );
la_check( false !== strpos( $actions_src, 'bulk_print_merge_enabled()' ) && false !== strpos( $actions_src, 'bulk_print_merge_max()' ), 'merging and its chunk size come from the plugin settings' );
la_check( false !== strpos( $actions_src, 'Merging was refused before anything was sent' ), 'a refused merge falls back to one job per label' );
la_check( false !== strpos( $actions_src, 'The job was submitted and the service failed: never retry per label' ), 'a submitted merged job is never retried per label' );
la_check( false !== strpos( $actions_src, "'Shipping Labels (' . count( \$chunk ) . ')'" ), 'the merged job title says how many labels it carries' );
la_check( false !== strpos( $plugin_only, 'public function bulk_print_merge_enabled()' ) && false !== strpos( $plugin_only, 'public function bulk_print_merge_max()' ), 'the plugin owns the merge switch and chunk size' );
la_check(
	false !== strpos( $actions_src, "\$_POST['server_print']" ) && false !== strpos( $actions_src, "\$_POST['print_node']" ),
	'server_print is the flag, and print_node is still accepted for a cached script'
);
la_check( false !== strpos( $actions_src, 'print_service_none_message()' ), 'a forced print with no service says so instead of opening a browser popup' );
la_check( 0 === substr_count( $actions_src, "get_option( 'shipping_desk_print_mode'" ), 'the mode is asked of the plugin, not compared inline' );

// The preference order is the whole point of the fallback: CloudPrint first, PrintNode second,
// and chosen from configuration before any request.
la_check( 1 === substr_count( $plugin_only, "foreach ( [ 'cloudprint', 'printnode' ] as \$service )" ), 'a forced print prefers CloudPrint, then PrintNode' );
la_check( false !== strpos( $plugin_only, 'public function print_service_for_forced_print()' ), 'through one resolver' );
la_check( false !== strpos( $plugin_only, 'public function print_service_is_ready( $service )' ), 'and one readiness rule' );

$settings_src = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-settings.php' ) );
la_check( false !== strpos( $settings_src, "[ 'browser', 'printnode', 'cloudprint' ]" ), 'the print mode can name CloudPrint' );
la_check( false !== strpos( $settings_src, "'shipping_desk_bulk_print_merge'" ), 'the merge switch is registered in settings' );

la_check(
	false !== strpos( $js_src, "action: 'shipping_desk_print_labels'" ) && 0 === substr_count( $js_src, 'print_node: 1' ),
	'the bulk run posts the batch endpoint, not the old per-row PrintNode flag'
);
la_check( false !== strpos( $js_src, 'rows_json: JSON.stringify(payload)' ), 'it sends the selected rows as one JSON payload' );
la_check( 2 === substr_count( $js_src, "action: 'shipping_desk_print_status'" ), 'and asks the generic status endpoint before a run' );
la_check( 0 === substr_count( $js_src, "action: 'shipping_desk_printnode_status'" ), 'rather than the PrintNode-only one' );
la_check( false !== strpos( $js_src, 'function serverPrintLabel(' ), 'the status line says which service the run is using' );

// A page we produced is cropped to 4x6 by us; a carrier's own URL is not, so it is fitted to the
// media instead. Without this, a 4x7 or letter page prints with its bottom cut off.
la_check( false !== strpos( $actions_src, "'scale_mode' => 'fit'" ), 'a carrier URL is fitted to the media rather than clipped' );

// The printer's own default media can be wrong (a 4x6 printer whose queue says 4x4), so the
// stock is stated per job rather than inherited from the profile.
la_check(
	false !== strpos( $actions_src, "'media_width_mm'" ) && false !== strpos( $actions_src, 'shipping_desk_cloudprint_media_mm' ),
	'every job states its 4x6 media, so a wrong printer profile cannot clip the label'
);

// Observed on a real store: the same 4x6 label was clipped when CloudPrint fetched it by URL and
// printed correctly when it was uploaded. So a provider with only a URL is downloaded and sent as
// bytes, exactly like the provider whose bytes we already have.
la_check(
	false !== strpos( $actions_src, 'download_label_pdf( $pdf_url )' ) && false !== strpos( $actions_src, "'%PDF'" ),
	'a label that exists only as a URL is downloaded and uploaded, not linked'
);

// A clipped label never explains itself, so a page that is not 4x6 is written on the order.
la_check(
	false !== strpos( $actions_src, 'label_page_inches( $bytes )' ) && false !== strpos( $actions_src, 'which is not 4 x 6' ),
	'a page that is not 4x6 is recorded on the order, so a clipped label explains itself'
);

// The route a label took is the one thing that varies between two prints of the same label: a
// failed download falls back to the link, and a link is what prints clipped on some printers.
la_check(
	false !== strpos( $actions_src, '$transport = null === $bytes' ) && false !== strpos( $actions_src, 'CloudPrint was given the link instead' ),
	'the route a label took is recorded, so an intermittent clipped print explains itself'
);

$manifest_path = dirname( __DIR__ ) . '/tools/build-public.php';
if ( is_file( $manifest_path ) ) {
	$manifest = str_replace( "\r\n", "\n", (string) file_get_contents( $manifest_path ) );
	la_check( false !== strpos( $manifest, "'includes/class-label-actions.php'" ) && false !== strpos( $manifest, "'tests/label-actions-test.php'" ), 'the class and this gate are on the publish list' );
} else {
	echo "  ..    the publish list is checked in the working repository (skipped: the published tree has no build manifest)\n";
}

echo "\n";
printf( "Checks: %d, failures: %d\n", $GLOBALS['la_checks'], $GLOBALS['la_failures'] );
exit( $GLOBALS['la_failures'] > 0 ? 1 : 0 );

