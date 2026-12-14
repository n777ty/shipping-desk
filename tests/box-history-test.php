<?php
/**
 * Gate for the box history: what counts as the same combination, and what the table does.
 *
 * The feature is a hint built from past purchases, so the two things that must not go wrong
 * are the ones checked hardest here:
 *
 *   1. a combination is a *set* - item order, duplicate lines and zero quantities cannot
 *      change the hash, or the same order would learn twice and neither row would win
 *   2. a colour variation is the same parcel and a size variation is not, because that is
 *      the difference between a useful suggestion and a confidently wrong one
 *
 * Everything else is the table: one atomic upsert, one query for a page of orders, a box that
 * has been deleted from Box Settings skipped rather than fatal, and a broken database that
 * answers nothing instead of taking the screen down with it.
 *
 * No WordPress needed: $wpdb, dbDelta, the option and transient functions are small stubs.
 *
 * Run:  php tests/box-history-test.php
 * Exit: 0 when every check passes, 1 otherwise.
 */

error_reporting( E_ALL );

$GLOBALS['bh_checks']   = 0;
$GLOBALS['bh_failures'] = 0;

function bh_check( $condition, $label, $detail = '' ) {
	$GLOBALS['bh_checks']++;

	if ( $condition ) {
		echo "  ok    {$label}\n";
		return;
	}

	$GLOBALS['bh_failures']++;
	echo "  FAIL  {$label}" . ( '' !== $detail ? ' - ' . $detail : '' ) . "\n";
}

function bh_same( $expected, $actual, $label ) {
	bh_check(
		$expected === $actual,
		$label,
		'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true )
	);
}

function bh_section( $title ) {
	echo "\n[{$title}]\n";
}

/* -- WordPress, reduced to the handful of calls the class makes ------------ */

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

$GLOBALS['bh_options']    = array();
$GLOBALS['bh_transients'] = array();

function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['bh_options'] ) ? $GLOBALS['bh_options'][ $key ] : $default;
}

function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['bh_options'][ $key ] = $value;
	return true;
}

function delete_option( $key ) {
	unset( $GLOBALS['bh_options'][ $key ] );
	return true;
}

function get_transient( $key ) {
	return isset( $GLOBALS['bh_transients'][ $key ] ) ? $GLOBALS['bh_transients'][ $key ] : false;
}

function set_transient( $key, $value, $ttl = 0 ) {
	$GLOBALS['bh_transients'][ $key ] = $value;
	return true;
}

function delete_transient( $key ) {
	unset( $GLOBALS['bh_transients'][ $key ] );
	return true;
}

function apply_filters( $tag, $value ) {
	if ( isset( $GLOBALS['bh_filter'][ $tag ] ) ) {
		return call_user_func( $GLOBALS['bh_filter'][ $tag ], $value );
	}
	return $value;
}

function __( $text, $domain = null ) {
	return $text;
}

/** The database: records statements, answers from the globals each test sets. */
class Bh_Wpdb {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $suppressed = false;
	public $queries    = array();

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		$index = 0;

		return preg_replace_callback(
			'/%[sdf]/',
			function ( $match ) use ( &$index, $args ) {
				$value = array_key_exists( $index, $args ) ? $args[ $index ] : '';
				$index++;

				if ( '%d' === $match[0] ) {
					return (string) (int) $value;
				}
				if ( '%f' === $match[0] ) {
					return (string) (float) $value;
				}

				return "'" . str_replace( "'", "\\'", (string) $value ) . "'";
			},
			$sql
		);
	}

	public function suppress_errors( $suppress = true ) {
		$previous         = $this->suppressed;
		$this->suppressed = (bool) $suppress;

		return $previous;
	}

	private function record( $sql ) {
		$this->queries[]  = $sql;
		$this->last_error = (string) $GLOBALS['bh_last_error'];
	}

	public function query( $sql ) {
		$this->record( $sql );

		// wpdb answers false, not a row count, when the statement fails.
		return '' === $this->last_error ? $GLOBALS['bh_query_result'] : false;
	}

	public function get_var( $sql ) {
		$this->record( $sql );

		if ( false !== strpos( $sql, 'SHOW TABLES LIKE' ) ) {
			return $GLOBALS['bh_table_exists'] ? 'wp_shipping_desk_box_history' : null;
		}
		if ( false !== strpos( $sql, 'COUNT(DISTINCT' ) ) {
			return $GLOBALS['bh_count_combos'];
		}
		if ( false !== strpos( $sql, 'SUM(usage_count)' ) ) {
			return $GLOBALS['bh_count_purchases'];
		}
		if ( false !== strpos( $sql, 'COUNT(*)' ) ) {
			return $GLOBALS['bh_count_rows'];
		}

		return null;
	}

	public function get_results( $sql, $mode = 'OBJECT' ) {
		$this->record( $sql );

		return $GLOBALS['bh_rows'];
	}
}

$GLOBALS['wpdb'] = new Bh_Wpdb();

function dbDelta( $sql ) {
	$GLOBALS['bh_delta'][] = $sql;

	if ( $GLOBALS['bh_install_ok'] ) {
		$GLOBALS['bh_table_exists'] = true;
	}

	return array();
}

/* -- WooCommerce, reduced to what the class reads -------------------------- */

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {}
}

class Shipping_Desk_Plugin {}

class Bh_Product {
	public $id;
	public $parent;
	public $attributes;
	public $weight;
	public $length;
	public $width;
	public $height;

	public function __construct( $id, $attributes = array(), $weight = '', $length = '', $width = '', $height = '', $parent = 0 ) {
		$this->id         = (int) $id;
		$this->parent     = (int) $parent;
		$this->attributes = $attributes;
		$this->weight     = $weight;
		$this->length     = $length;
		$this->width      = $width;
		$this->height     = $height;
	}

	public function get_attributes() { return $this->attributes; }
	public function get_parent_id() { return $this->parent; }
	public function get_weight() { return $this->weight; }
	public function get_length() { return $this->length; }
	public function get_width() { return $this->width; }
	public function get_height() { return $this->height; }
}

class Bh_Item {
	public $product_id;
	public $variation_id;
	public $qty;
	public $product;

	public function __construct( $product_id, $variation_id = 0, $qty = 1, $product = null ) {
		$this->product_id   = (int) $product_id;
		$this->variation_id = (int) $variation_id;
		$this->qty          = $qty;
		$this->product      = $product;
	}

	public function get_product_id() { return $this->product_id; }
	public function get_variation_id() { return $this->variation_id; }
	public function get_quantity() { return $this->qty; }
	public function get_product() { return $this->product; }
}

class Bh_Order extends WC_Order {
	public $id;
	public $items;
	public $meta  = array();
	public $saves = 0;

	public function __construct( $id, array $items ) {
		$this->id    = (int) $id;
		$this->items = $items;
	}

	public function get_id() { return $this->id; }
	public function get_items() { return $this->items; }
	public function get_meta( $key ) { return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function save() { $this->saves++; }
}

$GLOBALS['bh_products'] = array();

function wc_get_product( $id ) {
	return isset( $GLOBALS['bh_products'][ (int) $id ] ) ? $GLOBALS['bh_products'][ (int) $id ] : false;
}

require_once dirname( __DIR__ ) . '/includes/helpers.php';
require_once dirname( __DIR__ ) . '/includes/class-box-history.php';

echo "Shipping Desk box history checks\n";
echo "================================\n";

/**
 * A clean slate: no options, no transients, no statements, a table that exists.
 *
 * @return Shipping_Desk_Box_History
 */
function bh_fresh() {
	$GLOBALS['bh_options']      = array();
	$GLOBALS['bh_transients']   = array();
	$GLOBALS['bh_filter']       = array();
	$GLOBALS['bh_last_error']   = '';
	$GLOBALS['bh_query_result'] = 1;
	$GLOBALS['bh_rows']         = array();
	$GLOBALS['bh_delta']        = array();
	$GLOBALS['bh_install_ok']   = true;
	$GLOBALS['bh_table_exists'] = true;
	$GLOBALS['bh_count_rows']   = 0;
	$GLOBALS['bh_count_combos'] = 0;
	$GLOBALS['bh_count_purchases'] = 0;
	$GLOBALS['wpdb']->queries   = array();

	return new Shipping_Desk_Box_History( new Shipping_Desk_Plugin() );
}

$GLOBALS['bh_boxes'] = array(
	0 => array( 'name' => 'Small', 'length' => 8, 'width' => 6, 'height' => 4, 'weight' => 2 ),
	1 => array( 'name' => 'Medium', 'length' => 12, 'width' => 10, 'height' => 6, 'weight' => 4 ),
	2 => array( 'name' => 'Large', 'length' => 16, 'width' => 12, 'height' => 8, 'weight' => 6 ),
);

/* -- A combination is a set, not a list ------------------------------------ */

bh_section( 'a combination is a set, not a list' );

$history = bh_fresh();

$order_ab = new Bh_Order( 101, array( new Bh_Item( 12, 0, 2 ), new Bh_Item( 45, 0, 1 ) ) );
$order_ba = new Bh_Order( 102, array( new Bh_Item( 45, 0, 1 ), new Bh_Item( 12, 0, 2 ) ) );

$combo_ab = $history->combo_for_order( $order_ab );
$combo_ba = $history->combo_for_order( $order_ba );

bh_same( 64, strlen( $combo_ab['hash'] ), 'the combination is a sha256 hash' );
bh_check( $combo_ab['hash'] === $combo_ba['hash'], 'item order does not change the combination' );
bh_same( '[{"id":12,"qty":2},{"id":45,"qty":1}]', $combo_ab['signature'], 'the signature is readable JSON, sorted by product id' );
bh_same(
	hash( 'sha256', 'shipping-desk/combo/1|' . $combo_ab['signature'] ),
	$combo_ab['hash'],
	'and it hashes the versioned signature, so a format change starts a new space'
);

$more = new Bh_Order( 103, array( new Bh_Item( 12, 0, 3 ), new Bh_Item( 45, 0, 1 ) ) );
bh_check( $history->combo_for_order( $more )['hash'] !== $combo_ab['hash'], 'a different quantity is a different combination' );

$split = new Bh_Order( 104, array( new Bh_Item( 12, 0, 1 ), new Bh_Item( 12, 0, 1 ), new Bh_Item( 45, 0, 1 ) ) );
bh_same( $combo_ab['hash'], $history->combo_for_order( $split )['hash'], 'the same product on two lines is one entry' );

$zero = new Bh_Order( 105, array( new Bh_Item( 12, 0, 2 ), new Bh_Item( 45, 0, 1 ), new Bh_Item( 77, 0, 0 ) ) );
bh_same( $combo_ab['hash'], $history->combo_for_order( $zero )['hash'], 'a zero-quantity line is not part of the combination' );

bh_same( array(), $history->combo_for_order( new Bh_Order( 106, array() ) ), 'an order with no items has no combination' );
bh_same( array(), $history->combo_for_order( 'not an order' ), 'and something that is not an order answers nothing instead of failing' );

/* -- A colour is the same thing; a size is not ----------------------------- */

bh_section( 'a colour is the same thing; a size is not' );

$history = bh_fresh();

$GLOBALS['bh_products'][123] = new Bh_Product( 123, array(), '10', '12', '10', '6' );

$colour_red  = new Bh_Product( 1111, array( 'pa_color' => 'red' ), '10', '12', '10', '6', 123 );
$colour_blue = new Bh_Product( 1112, array( 'pa_color' => 'blue' ), '10', '12', '10', '6', 123 );
$size_m      = new Bh_Product( 1121, array( 'pa_size' => 'm' ), '10', '12', '10', '6', 123 );
$size_l      = new Bh_Product( 1122, array( 'pa_size' => 'l' ), '10', '12', '10', '6', 123 );
$red_m       = new Bh_Product( 1131, array( 'pa_color' => 'red', 'pa_size' => 'm' ), '10', '12', '10', '6', 123 );
$blue_m      = new Bh_Product( 1132, array( 'pa_color' => 'blue', 'pa_size' => 'm' ), '10', '12', '10', '6', 123 );
$red_l       = new Bh_Product( 1133, array( 'pa_color' => 'red', 'pa_size' => 'l' ), '10', '12', '10', '6', 123 );

$colour_hash  = $history->combo_for_order( new Bh_Order( 1, array( new Bh_Item( 123, 1111, 1, $colour_red ) ) ) );
$colour_hash2 = $history->combo_for_order( new Bh_Order( 2, array( new Bh_Item( 123, 1112, 1, $colour_blue ) ) ) );
$size_hash_m  = $history->combo_for_order( new Bh_Order( 3, array( new Bh_Item( 123, 1121, 1, $size_m ) ) ) );
$size_hash_l  = $history->combo_for_order( new Bh_Order( 4, array( new Bh_Item( 123, 1122, 1, $size_l ) ) ) );

bh_same( '[{"id":123,"qty":1}]', $colour_hash['signature'], 'a colour variation reduces to the parent product' );
bh_check( $colour_hash['hash'] === $colour_hash2['hash'], 'so every colour shares one history' );
bh_same( '[{"id":123,"vars":{"size":"m"},"qty":1}]', $size_hash_m['signature'], 'a size variation keeps its size' );
bh_check( $size_hash_m['hash'] !== $size_hash_l['hash'], 'so two sizes are two histories' );

$red_m_hash  = $history->combo_for_order( new Bh_Order( 5, array( new Bh_Item( 123, 1131, 1, $red_m ) ) ) );
$blue_m_hash = $history->combo_for_order( new Bh_Order( 6, array( new Bh_Item( 123, 1132, 1, $blue_m ) ) ) );
$red_l_hash  = $history->combo_for_order( new Bh_Order( 7, array( new Bh_Item( 123, 1133, 1, $red_l ) ) ) );

bh_same( '[{"id":123,"vars":{"size":"m"},"qty":1}]', $red_m_hash['signature'], 'with both attributes, only the size survives' );
bh_check( $red_m_hash['hash'] === $blue_m_hash['hash'], 'so colours collapse within a size' );
bh_check( $red_m_hash['hash'] !== $red_l_hash['hash'], 'and two sizes stay apart' );

bh_same( array( 'color', 'colour' ), Shipping_Desk_Box_History::cosmetic_attributes(), 'the default cosmetic list is colour, both spellings' );

$GLOBALS['bh_options'][ Shipping_Desk_Box_History::SETTING_COSMETIC ] = 'PA_Color , Colour, pattern';
bh_same(
	array( 'color', 'colour', 'pattern' ),
	Shipping_Desk_Box_History::cosmetic_attributes(),
	'the setting is normalised: case, taxonomy prefix, spacing'
);

$GLOBALS['bh_options'][ Shipping_Desk_Box_History::SETTING_COSMETIC ] = '';
bh_same( array(), Shipping_Desk_Box_History::cosmetic_attributes(), 'an empty setting means nothing is cosmetic, not "use the default"' );

$colour_only = $history->combo_for_order( new Bh_Order( 8, array( new Bh_Item( 123, 1111, 1, $colour_red ) ) ) );
bh_same( '[{"id":123,"vars":{"color":"red"},"qty":1}]', $colour_only['signature'], 'and then the colour is part of the identity' );

$GLOBALS['bh_options'][ Shipping_Desk_Box_History::SETTING_COSMETIC ] = 'color';
$flavour = new Bh_Product( 1141, array( 'pa_flavor' => 'mint' ), '10', '', '', '', 123 );
$flavour_hash = $history->combo_for_order( new Bh_Order( 9, array( new Bh_Item( 123, 1141, 1, $flavour ) ) ) );
bh_same(
	'[{"id":123,"vars":{"flavor":"mint"},"qty":1}]',
	$flavour_hash['signature'],
	'an attribute the store has not listed is treated as shipping-relevant'
);

$heavy = new Bh_Product( 1151, array(), '40', '12', '10', '6', 123 );
$GLOBALS['bh_products'][1151] = $heavy;
$heavy_hash = $history->combo_for_order( new Bh_Order( 10, array( new Bh_Item( 123, 1151, 1, $heavy ) ) ) );
bh_same(
	'[{"id":123,"variation":1151,"qty":1}]',
	$heavy_hash['signature'],
	'a variation with no attributes but a different weight is not the parent'
);

$same_weight = new Bh_Product( 1152, array(), '10', '12', '10', '6', 123 );
$GLOBALS['bh_products'][1152] = $same_weight;
$same_hash = $history->combo_for_order( new Bh_Order( 11, array( new Bh_Item( 123, 1152, 1, $same_weight ) ) ) );
bh_same( '[{"id":123,"qty":1}]', $same_hash['signature'], 'one that weighs and measures like the parent is the parent' );

$GLOBALS['bh_filter']['shipping_desk_box_combo_items'] = function ( $entries ) {
	$out = array();
	foreach ( $entries as $entry ) {
		$out[] = array( 'identity' => array( 'id' => 999 ), 'qty' => $entry['qty'] );
	}
	return $out;
};
$rewritten = $history->combo_for_order( new Bh_Order( 12, array( new Bh_Item( 12, 0, 2 ) ) ) );
bh_same(
	'[{"id":999,"qty":2}]',
	$rewritten['signature'],
	'the filter can map a colour sold as its own product onto one identity'
);

$GLOBALS['bh_filter'] = array();

/* -- A box is remembered by its size, not its position --------------------- */

bh_section( 'a box is remembered by its size, not its position' );

bh_same(
	Shipping_Desk_Box_History::box_signature( $GLOBALS['bh_boxes'][1] ),
	Shipping_Desk_Box_History::box_signature( array( 'name' => 'Renamed', 'length' => '12.00', 'width' => 10, 'height' => 6, 'weight' => '4' ) ),
	'the signature survives a rename and a formatted number'
);
bh_check(
	Shipping_Desk_Box_History::box_signature( $GLOBALS['bh_boxes'][1] ) !== Shipping_Desk_Box_History::box_signature( $GLOBALS['bh_boxes'][2] ),
	'and changes when the dimensions do'
);
bh_same(
	'',
	Shipping_Desk_Box_History::box_signature( array( 'name' => 'Empty', 'length' => 0, 'width' => 0, 'height' => 0, 'weight' => 0 ) ),
	'a box with no size has no identity to remember'
);
bh_same( 'Medium (12 x 10 x 6 in, 4 oz)', Shipping_Desk_Box_History::box_label( $GLOBALS['bh_boxes'][1], 1 ), 'the label reads as a person would write it' );
bh_same(
	'Box 3 (8 x 6 x 4 in, 2 oz)',
	Shipping_Desk_Box_History::box_label( array( 'length' => 8, 'width' => 6, 'height' => 4, 'weight' => 2 ), 2 ),
	'an unnamed box falls back to its position'
);

$GLOBALS['bh_options']['shipping_desk_boxes'] = $GLOBALS['bh_boxes'];
$medium = Shipping_Desk_Box_History::box_signature( $GLOBALS['bh_boxes'][1] );

$resolved = $history->resolve_saved_box( $GLOBALS['bh_boxes'][1], $medium );
bh_same( 1, $resolved['index'], 'a posted signature resolves to the box it names' );
bh_same( 'Medium (12 x 10 x 6 in, 4 oz)', $resolved['label'], 'with the label that is stored on the order' );

$by_size = $history->resolve_saved_box( array( 'length' => 12, 'width' => 10, 'height' => 6, 'weight' => 4 ), 'not-a-signature' );
bh_same( 1, $by_size['index'], 'a stale signature still resolves by its dimensions' );

$trusted = $history->resolve_saved_box(
	array( 'length' => 12, 'width' => 10, 'height' => 6, 'weight' => 4 ),
	Shipping_Desk_Box_History::box_signature( $GLOBALS['bh_boxes'][2] )
);
bh_same( 2, $trusted['index'], 'a good signature is trusted over dimensions that could be stale' );

bh_same(
	array(),
	$history->resolve_saved_box( array( 'length' => 99, 'width' => 99, 'height' => 99, 'weight' => 1 ), '' ),
	'a box that is not saved resolves to nothing'
);

$GLOBALS['bh_options']['shipping_desk_boxes'] = array(
	0 => array( 'name' => 'A', 'length' => 10, 'width' => 8, 'height' => 4, 'weight' => 1 ),
	1 => array( 'name' => 'B', 'length' => 10, 'width' => 8, 'height' => 4, 'weight' => 1 ),
);
bh_same(
	array(),
	$history->resolve_saved_box( array( 'length' => 10, 'width' => 8, 'height' => 4, 'weight' => 1 ), '' ),
	'two identical boxes cannot be told apart, so nothing is recorded'
);

$GLOBALS['bh_options']['shipping_desk_boxes'] = $GLOBALS['bh_boxes'];

/* -- The table ------------------------------------------------------------- */

bh_section( 'the table' );

$history = bh_fresh();
$result  = $history->install();

bh_check( true === $result['ok'], 'a first install creates the table' );
bh_same( '', $result['error'], 'and reports no error' );
bh_same( Shipping_Desk_Box_History::DB_VERSION, get_option( Shipping_Desk_Box_History::DB_VERSION_OPTION ), 'the schema version is recorded' );

$sql = isset( $GLOBALS['bh_delta'][0] ) ? $GLOBALS['bh_delta'][0] : '';
bh_check( false !== strpos( $sql, 'CREATE TABLE wp_shipping_desk_box_history' ), 'dbDelta is given the prefixed table' );
bh_check( false !== strpos( $sql, 'UNIQUE KEY combo_box (combo_hash,box_hash)' ), 'with the unique key that makes the counting atomic' );
bh_check( false !== strpos( $sql, 'KEY combo_usage (combo_hash,usage_count)' ), 'and the index the suggestion query orders by' );
bh_check( false !== strpos( $sql, 'PRIMARY KEY  (id)' ), 'in the two-space layout dbDelta needs to notice changes' );
bh_check( false !== strpos( $sql, 'combo_signature text NOT NULL' ), 'the readable signature is stored beside the hash' );
bh_check( false !== strpos( $sql, 'box_label varchar(190)' ), 'and the box as it was named, for support' );
bh_check( false !== strpos( $sql, 'weight_extra_oz decimal(8,3)' ), 'and the packaging weight the operator typed over the calculation' );
bh_same( '2', Shipping_Desk_Box_History::DB_VERSION, 'the schema version moved, so dbDelta adds the column to existing installs' );

$GLOBALS['bh_delta'] = array();
bh_check( true === $history->maybe_install(), 'a later request answers "installed" from the option' );
bh_same( array(), $GLOBALS['bh_delta'], 'without touching the database' );

$history                    = bh_fresh();
$GLOBALS['bh_install_ok']   = false;
$GLOBALS['bh_table_exists'] = false;
$GLOBALS['bh_last_error']   = 'CREATE command denied to user shop@localhost for table wp_shipping_desk_box_history';
$failed                     = $history->install();

bh_check( false === $failed['ok'], 'an install the database refuses is reported as failed' );
bh_check( false !== strpos( $failed['error'], 'CREATE command denied' ), 'with the database error verbatim, so a host can act on it' );
bh_check(
	! array_key_exists( Shipping_Desk_Box_History::DB_VERSION_OPTION, $GLOBALS['bh_options'] ),
	'and no version is recorded, so a later attempt still runs'
);
bh_check( false !== get_transient( Shipping_Desk_Box_History::RETRY_TRANSIENT ), 'a retry is scheduled' );

$GLOBALS['bh_delta']      = array();
$GLOBALS['bh_last_error'] = '';
bh_check( false === $history->maybe_install(), 'the next request inside the backoff does not try again' );
bh_same( array(), $GLOBALS['bh_delta'], 'which is what stops a broken install running dbDelta on every page' );

delete_transient( Shipping_Desk_Box_History::RETRY_TRANSIENT );
$GLOBALS['bh_install_ok']   = true;
$GLOBALS['bh_table_exists'] = true;

bh_check( true === $history->maybe_install(), 'once the backoff has passed it tries again by itself' );
bh_same( 1, count( $GLOBALS['bh_delta'] ), 'exactly once' );

/* -- A purchase is counted ------------------------------------------------- */

bh_section( 'a purchase is counted' );

$history = bh_fresh();
$GLOBALS['bh_options']['shipping_desk_boxes'] = $GLOBALS['bh_boxes'];
$meta    = Shipping_Desk_Helpers::meta_keys();

$order = new Bh_Order( 201, array( new Bh_Item( 12, 0, 2 ), new Bh_Item( 45, 0, 1 ) ) );
$combo = $history->combo_for_order( $order );
$box   = $history->resolve_saved_box( $GLOBALS['bh_boxes'][1], $medium );

bh_check( true === $history->record_use( $order, $box ), 'a purchase is recorded' );

$queries = $GLOBALS['wpdb']->queries;
$insert  = end( $queries );

bh_same( 1, substr_count( implode( "\n", $queries ), 'INSERT INTO wp_shipping_desk_box_history' ), 'with exactly one statement' );
bh_check( false !== strpos( $insert, 'ON DUPLICATE KEY UPDATE' ), 'that counts onto the row that is already there' );
bh_check( false !== strpos( $insert, 'usage_count = usage_count + 1' ), 'atomically, so two operators cannot lose a count' );
bh_check( false === strpos( $insert, 'VALUES(' ), 'without the VALUES() form MySQL 8.0.20 deprecates' );
bh_same( 2, substr_count( $insert, 'last_used' ), 'and with the timestamp passed in rather than read back' );
bh_check( false !== strpos( $insert, "'" . $combo['hash'] . "'" ), 'the combination hash is stored' );
bh_check( false !== strpos( $insert, "'" . $combo['signature'] . "'" ), 'and the readable signature with it' );
bh_check( false !== strpos( $insert, "'" . $medium . "'" ), 'and the box signature' );

bh_same( 'Medium (12 x 10 x 6 in, 4 oz)', $order->meta[ $meta['box_key'] ], 'the order records which box it used' );
bh_same( $combo['hash'], $order->meta[ $meta['box_combo'] ], 'and which combination it was used for' );
bh_same( 1, $order->saves, 'once, in one save' );

/* -- The weight typed over the calculation --------------------------------- */

bh_same( 4.0, $box['weight'], 'the resolved box carries its tare, so a weight difference can be attributed' );

$weighted = new Bh_Order( 205, array( new Bh_Item( 12, 0, 2, new Bh_Product( 12, array(), '3' ) ) ) ); // 6 oz of items.
$weighted->meta[ $meta['final_weight'] ] = 10.5;

$GLOBALS['wpdb']->queries = array();
$history->record_use( $weighted, $box );
bh_check(
	false !== strpos( implode( "\n", $GLOBALS['wpdb']->queries ), 'weight_extra_oz = 0.5 WHERE' ),
	'the difference from items plus tare is stored, not the total'
);

$exact = new Bh_Order( 206, array( new Bh_Item( 12, 0, 2, new Bh_Product( 12, array(), '3' ) ) ) );
$exact->meta[ $meta['final_weight'] ] = 10.0;
$GLOBALS['wpdb']->queries = array();
$history->record_use( $exact, $box );
bh_check(
	false === strpos( implode( "\n", $GLOBALS['wpdb']->queries ), 'weight_extra_oz =' ),
	'a purchase with no override leaves the stored packaging weight alone'
);

$residue = new Bh_Order( 207, array( new Bh_Item( 12, 0, 1, new Bh_Product( 12, array(), '2.3456' ) ) ) );
$residue->meta[ $meta['final_weight'] ] = 6.35; // round( 2.3456 + 4, 2 ): exactly what the browser sends when nothing is typed.
$GLOBALS['wpdb']->queries = array();
$history->record_use( $residue, $box );
bh_check(
	false === strpos( implode( "\n", $GLOBALS['wpdb']->queries ), 'weight_extra_oz =' ),
	'and a second-decimal rounding residue is not mistaken for an override'
);

$before = count( $GLOBALS['wpdb']->queries );
bh_check( false === $history->record_use( $order, array() ), 'an unresolvable box is never recorded' );
bh_same( $before, count( $GLOBALS['wpdb']->queries ), 'and costs no query' );

bh_check( false === $history->record_use( new Bh_Order( 202, array() ), $box ), 'an order with nothing to ship is not recorded either' );

$GLOBALS['bh_options'][ Shipping_Desk_Box_History::SETTING_ENABLED ] = 0;
$before = count( $GLOBALS['wpdb']->queries );
bh_check( false === $history->record_use( $order, $box ), 'with the feature off nothing is recorded' );
bh_same( $before, count( $GLOBALS['wpdb']->queries ), 'which is the point of a switch' );

$history = bh_fresh();
$GLOBALS['bh_last_error'] = "Table 'wp_shipping_desk_box_history' doesn't exist";
$broken = new Bh_Order( 203, array( new Bh_Item( 12, 0, 2 ) ) );

bh_check( false === $history->record_use( $broken, $box ), 'a database that refuses the write reports false' );
bh_same( 'Medium (12 x 10 x 6 in, 4 oz)', $broken->meta[ $meta['box_key'] ], 'but the order still says which box was used' );
bh_check(
	false !== get_transient( Shipping_Desk_Box_History::MISSING_TRANSIENT ),
	'and the missing table is flagged so it is rebuilt on the next request'
);

/* -- The suggestion -------------------------------------------------------- */

bh_section( 'the suggestion' );

$history = bh_fresh();

$first  = new Bh_Order( 301, array( new Bh_Item( 12, 0, 2 ), new Bh_Item( 45, 0, 1 ) ) );
$second = new Bh_Order( 302, array( new Bh_Item( 45, 0, 1 ), new Bh_Item( 12, 0, 2 ) ) );
$other  = new Bh_Order( 303, array( new Bh_Item( 77, 0, 1 ) ) );

$hash    = $history->combo_for_order( $first )['hash'];
$small   = Shipping_Desk_Box_History::box_signature( $GLOBALS['bh_boxes'][0] );
$large   = Shipping_Desk_Box_History::box_signature( $GLOBALS['bh_boxes'][2] );
$deleted = hash( 'sha256', 'a box that is no longer saved' );

$GLOBALS['bh_rows'] = array(
	array( 'combo_hash' => $hash, 'box_hash' => $deleted, 'box_label' => 'Gone', 'usage_count' => 40, 'last_used' => '2026-12-10 09:00:00' ),
	array( 'combo_hash' => $hash, 'box_hash' => $medium, 'box_label' => 'Medium', 'usage_count' => 9, 'weight_extra_oz' => 0.5, 'last_used' => '2026-12-09 09:00:00' ),
	array( 'combo_hash' => $hash, 'box_hash' => $small, 'box_label' => 'Small', 'usage_count' => 2, 'last_used' => '2026-12-11 09:00:00' ),
);

$GLOBALS['wpdb']->queries = array();
$suggestions = $history->suggest_for_orders( array( $first, $second, $other ), $GLOBALS['bh_boxes'] );

bh_same( 1, count( $GLOBALS['wpdb']->queries ), 'a page of orders costs one query, not one per row' );
bh_check(
	false !== strpos( $GLOBALS['wpdb']->queries[0], 'ORDER BY combo_hash ASC, usage_count DESC, last_used DESC, box_hash ASC' ),
	'ordered by use, then by recency, then by hash so a tie is still deterministic'
);
bh_same( 1, substr_count( $GLOBALS['wpdb']->queries[0], $hash ), 'and each combination is asked for once, however many orders share it' );

bh_check( isset( $suggestions[301] ), 'the order with history gets a suggestion' );
bh_same( 1, $suggestions[301]['index'], 'the most used box that is still saved, not the deleted one' );
bh_same( 'Medium', $suggestions[301]['name'], 'named as the store names it' );
bh_same( 9, $suggestions[301]['count'], 'with the count, so the operator can weigh it' );
bh_same( 0.5, $suggestions[301]['extra'], 'and the packaging weight those purchases needed' );
bh_same( 4.0, $suggestions[301]['box']['weight'], 'and the dimensions, so the tare can be added without another lookup' );
bh_same( $suggestions[301], $suggestions[302], 'two orders with the same combination share one answer' );
bh_check( ! isset( $suggestions[303] ), 'an order with no history gets nothing, not a guess' );

$GLOBALS['wpdb']->queries = array();
$sparse = $history->suggest_for_orders( array( $first ), array( 5 => $GLOBALS['bh_boxes'][0], 9 => $GLOBALS['bh_boxes'][1] ) );
bh_same( 9, $sparse[301]['index'], 'the index is the key of the array it was given, not a position it invented' );

$GLOBALS['bh_rows'] = array(
	array( 'combo_hash' => $hash, 'box_hash' => $deleted, 'box_label' => 'Gone', 'usage_count' => 40, 'last_used' => '2026-12-10 09:00:00' ),
);
bh_same(
	array(),
	$history->suggest_for_orders( array( $first ), $GLOBALS['bh_boxes'] ),
	'a combination whose only box was deleted gets no suggestion at all'
);

$GLOBALS['bh_rows'] = array();
bh_same( array(), $history->suggest_for_orders( array( $first ), $GLOBALS['bh_boxes'] ), 'no rows means no suggestion' );

$GLOBALS['bh_rows'] = array(
	array( 'combo_hash' => $hash, 'box_hash' => $large, 'box_label' => 'Large', 'usage_count' => 3, 'last_used' => '2026-12-10 09:00:00' ),
);
$GLOBALS['bh_options'][ Shipping_Desk_Box_History::SETTING_ENABLED ] = 0;
$GLOBALS['wpdb']->queries = array();
bh_same( array(), $history->suggest_for_orders( array( $first ), $GLOBALS['bh_boxes'] ), 'with the feature off there is no suggestion' );
bh_same( array(), $GLOBALS['wpdb']->queries, 'and no query is paid for' );

$history = bh_fresh();
$GLOBALS['bh_last_error'] = "Table 'wp_shipping_desk_box_history' doesn't exist";
bh_same(
	array(),
	$history->suggest_for_orders( array( $first ), $GLOBALS['bh_boxes'] ),
	'a database that is missing the table answers nothing rather than failing the screen'
);

bh_same( array(), $history->suggest_for_orders( array(), $GLOBALS['bh_boxes'] ), 'no orders means no lookup' );
bh_same( array(), $history->suggest_for_orders( array( $first ), array() ), 'and no boxes means no lookup either' );

/* -- Housekeeping ---------------------------------------------------------- */

bh_section( 'housekeeping' );

bh_same( 'wp_shipping_desk_box_history', Shipping_Desk_Box_History::table_name(), 'the table sits under the site prefix' );

$history                    = bh_fresh();
$GLOBALS['bh_count_rows']   = 12;
$GLOBALS['bh_count_combos'] = 5;
$GLOBALS['bh_count_purchases'] = 31;
$stats                      = $history->stats();

bh_check( true === $stats['table'], 'the settings page can see the table' );
bh_same( 12, $stats['rows'], 'how many rows' );
bh_same( 5, $stats['combos'], 'and how many combinations' );
bh_same( 31, $stats['purchases'], 'and how many purchases those counters add up to' );

$GLOBALS['bh_table_exists'] = false;
$missing                    = $history->stats();
bh_check( false === $missing['table'], 'a missing table is reported as missing, not as zero' );

$history                  = bh_fresh();
$GLOBALS['wpdb']->queries = array();
bh_check( true === $history->clear(), 'clearing the history works' );
bh_check(
	false !== strpos( implode( ', ', $GLOBALS['wpdb']->queries ), 'DELETE FROM wp_shipping_desk_box_history' ),
	'with DELETE, not TRUNCATE, which needs a privilege the store may not have'
);

$GLOBALS['bh_table_exists'] = false;
bh_check( false === $history->clear(), 'and a missing table is a quiet no' );

$history                  = bh_fresh();
$GLOBALS['wpdb']->queries = array();
bh_same( 1, $history->maybe_prune(), 'a prune deletes what the database says it deleted' );

$prune = implode( "\n", $GLOBALS['wpdb']->queries );

bh_check( false !== strpos( $prune, 'DELETE FROM wp_shipping_desk_box_history WHERE last_used <' ), 'by age' );
bh_check(
	false !== strpos( $prune, gmdate( 'Y-m-d', time() - 730 * 86400 ) ),
	'two years of retention by default'
);

$GLOBALS['wpdb']->queries = array();
bh_same( 0, $history->maybe_prune(), 'and it runs once a day, not once a page' );
bh_same( array(), $GLOBALS['wpdb']->queries, 'so the second call costs nothing' );

/* -- It is wired to the purchase, and only there --------------------------- */

bh_section( 'it is wired to the purchase' );

$bh_root = dirname( __DIR__ );

$bh_read = function ( $rel ) use ( $bh_root ) {
	return str_replace( "\r\n", "\n", (string) file_get_contents( $bh_root . '/' . $rel ) );
};

$labels = $bh_read( 'includes/class-labels.php' );
$screen = $bh_read( 'includes/class-orders-screen.php' );
$plugin = $bh_read( 'includes/class-plugin.php' );
$boot   = $bh_read( 'shipping-desk.php' );
$js     = $bh_read( 'admin/js/admin.js' );

bh_same( 1, substr_count( $labels, 'function record_box_usage(' ), 'one place decides whether a purchase is counted' );
bh_same( 2, substr_count( $labels, '$this->record_box_usage(' ), 'and both purchase paths call it: single and bulk' );
bh_check( false !== strpos( $labels, "if ( 'manual' === (string) \$box_key ) {" ), 'a manual box is not counted, because there is no option to suggest' );
bh_check( false !== strpos( $labels, "if ( 'test' === (string) \$mode ) {" ), 'a test-mode label is not counted: its box was a rehearsal, not a decision' );
bh_check( false !== strpos( $labels, '$history->resolve_saved_box(' ), 'the posted signature is verified against the saved boxes rather than trusted' );

$durable = strpos( $labels, '$this->committed_purchase = [' );
$counted = strpos( $labels, '$this->record_box_usage( $order, $box, $box_key, $box_signature, $mode );' );

bh_check( false !== $durable && false !== $counted && $counted > $durable, 'the single purchase is counted only after the label is committed' );
bh_check(
	false !== strpos( $labels, "\$this->record_box_usage( \$order, \$order_data['box'], \$order_data['box_key'], \$order_data['box_signature'], \$mode );" ),
	'and the bulk purchase passes the label mode too, so a test run counts nothing'
);

bh_same( 1, substr_count( $plugin, 'function box_history(' ), 'the plugin owns exactly one box history' );
bh_same( 1, substr_count( $plugin, '$this->box_history()->maybe_install();' ), 'and asks it to create the table once, on boot' );
bh_check( false !== strpos( $boot, "require_once \$base . 'includes/class-box-history.php';" ), 'the class is loaded with the rest of the plugin' );

bh_check( false !== strpos( $screen, 'data-box-key="%6$s"' ), 'each saved box in the dropdown carries its signature' );
bh_check( false !== strpos( $screen, 'Shipping_Desk_Box_History::box_signature( $box )' ), 'derived from the box itself, not from its position in the list' );
bh_same( 2, substr_count( $js, 'box_signature:' ), 'and both purchase payloads send it back' );

/* -- The suggestion reaches the screen ------------------------------------- */

bh_section( 'the suggestion reaches the screen' );

$css = $bh_read( 'admin/css/admin.css' );

bh_same( 2, substr_count( $screen, '$this->plugin->box_history()->suggest_for_orders(' ), 'the list and the reship panel both ask for a suggestion' );
bh_check(
	false !== strpos( $screen, '$this->render_processing_table( $orders, $boxes, $suggestions )' ),
	'and the answer is handed to the table it was looked up for, not dropped on the floor'
);
bh_check(
	false !== strpos( $screen, '$this->render_order_row( $order, $boxes, isset( $suggestions[ $order->get_id() ] )' ),
	'the reship panel hands its own answer to its own row'
);
bh_same( 1, substr_count( $screen, 'maybe_prune()' ), 'and the daily prune is asked for once, from the list' );
bh_check( false !== strpos( $screen, 'function render_order_row( $order, $boxes, $suggestion = null )' ), 'the row takes the suggestion as an argument' );
bh_check( false !== strpos( $screen, "' selected=\"selected\"'" ), 'the suggested option is the one selected' );
bh_check( false !== strpos( $screen, 'aria-describedby="shipping-desk-box-hint-' ), 'and the hint is attached to the dropdown, not floating beside it' );
bh_same( 1, substr_count( $screen, 'class="shipping-desk-box-suggestion"' ), 'one hint per row, not one per option' );
bh_check( false !== strpos( $screen, 'Suggested by %s past order' ), 'the line says where the suggestion came from' );
bh_check(
	false !== strpos( $screen, 'number_format( $initial_weight' ),
	'the weight field starts at items plus the box tare, exactly as a hand-picked box would'
);
bh_check(
	false !== strpos( $screen, '$initial_weight = $items_weight + $box_tare + $weight_extra;' ),
	'plus the packaging weight the same items needed last time'
);
bh_check(
	false !== strpos( $screen, 'plus the packaging these items needed last time' ),
	'and its tooltip says where that number came from'
);
bh_check( false !== strpos( $screen, 'if ( $has_label ) {' ) && false !== strpos( $screen, '$suggestion = null;' ), 'a labelled order is not offered a box' );
bh_check( false !== strpos( $css, '.shipping-desk-table .shipping-desk-box-suggestion {' ), 'the hint is styled where the air hint is' );
bh_same( 2, substr_count( $js, ".find('.shipping-desk-box-suggestion').remove()" ), 'and it is removed when another box is chosen, or a row is restored' );

/* -- The settings that control it ------------------------------------------ */

bh_section( 'the settings that control it' );

require_once dirname( __DIR__ ) . '/includes/class-settings.php';

$settings = new Shipping_Desk_Settings( new Shipping_Desk_Plugin() );

bh_same(
	'color, colour, pattern',
	$settings->sanitize_attribute_list( ' PA_Color ,, Colour! , pattern ' ),
	'the attribute list is normalised: case, taxonomy prefix, punctuation, spacing'
);
bh_same( 'color, colour', $settings->sanitize_attribute_list( array( 'color', 'colour' ) ), 'an array is accepted too' );
bh_same( '', $settings->sanitize_attribute_list( '  ,,  ' ), 'an emptied field stays empty, so nothing is cosmetic' );

$settings_src = $bh_read( 'includes/class-settings.php' );

bh_check( false !== strpos( $settings_src, "register_setting( 'shipping_desk_box_settings', 'shipping_desk_box_suggestions'" ), 'the switch is saved with the boxes' );
bh_check( false !== strpos( $settings_src, "register_setting( 'shipping_desk_box_settings', 'shipping_desk_box_cosmetic_attributes'" ), 'and so is the attribute list' );
bh_check( false !== strpos( $settings_src, "'sanitize_callback' => [ \$this, 'sanitize_attribute_list' ]" ), 'through the normaliser above' );

bh_check( false !== strpos( $plugin, 'name="shipping_desk_box_suggestions"' ), 'the page has a field for the switch' );
bh_same(
	1,
	substr_count( $plugin, 'type="hidden" name="shipping_desk_box_suggestions" value="0"' ),
	'with the hidden zero that makes unticking save 0 rather than nothing'
);
bh_check( false !== strpos( $plugin, 'name="shipping_desk_box_cosmetic_attributes"' ), 'and one for the attribute list' );

bh_check( false !== strpos( $plugin, "add_action( 'admin_post_shipping_desk_box_history_tool'" ), 'the maintenance form posts to its own handler' );
bh_same( 1, substr_count( $plugin, 'function handle_box_history_tool(' ), 'which exists once' );
bh_check( false !== strpos( $plugin, "check_admin_referer( 'shipping_desk_box_history_tool' )" ), 'and checks the nonce' );

foreach ( array( 'repair', 'retry', 'clear' ) as $bh_tool ) {
	bh_check( false !== strpos( $plugin, 'name="tool" value="' . $bh_tool . '"' ), "the page offers the {$bh_tool} action" );
}

bh_check(
	false !== strpos( $plugin, 'delete_transient( Shipping_Desk_Box_History::RETRY_TRANSIENT )' ),
	'retrying forgets the backoff a failed attempt leaves behind'
);
bh_check( false !== strpos( $plugin, 'delete_transient( $this->box_history_notice_key() )' ), 'the result is shown once, not on every reload' );
bh_check(
	false !== strpos( $plugin, "'message' => (string) \$install['error']" ),
	'a failed install reports the database error rather than a summary of it'
);

/* -- It cannot take the screen down ---------------------------------------- */

bh_section( 'it cannot take the screen down' );

$source = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-box-history.php' ) );

foreach ( array( 'wp_die(', 'exit(', 'exit;', 'trigger_error(' ) as $never ) {
	bh_check( false === strpos( $source, $never ), "the class never calls {$never}" );
}
bh_check( false !== strpos( $source, 'suppress_errors' ), 'database errors are suppressed rather than printed onto a page' );
bh_check( false !== strpos( $source, 'RETRY_TRANSIENT' ), 'a failed table is retried on a timer, not on every request' );
bh_check( false !== strpos( $source, 'ON DUPLICATE KEY UPDATE' ), 'the count is one atomic statement' );
bh_check( false === strpos( $source, 'VALUES(' ), 'with no VALUES() in the update clause' );

/* -- It ships -------------------------------------------------------------- */

bh_section( 'it ships' );

$manifest = dirname( __DIR__ ) . '/tools/build-public.php';

if ( is_file( $manifest ) ) {
	$build = str_replace( "\r\n", "\n", (string) file_get_contents( $manifest ) );
	bh_check( false !== strpos( $build, "'includes/class-box-history.php'" ), 'the class is on the publish list' );
	bh_check( false !== strpos( $build, "'tests/box-history-test.php'" ), 'and so is this gate' );

	$pot = str_replace( "\r\n", "\n", (string) file_get_contents( dirname( __DIR__ ) . '/tools/patch-pot.php' ) );
	bh_check( false !== strpos( $pot, "'includes/class-box-history.php'" ), 'and the class is scanned for translated strings' );
} else {
	echo "  ..    the publish list is checked in the working repository (skipped: the published tree has no build manifest)\n";
}

echo "\n";
printf( "Checks: %d, failures: %d\n", $GLOBALS['bh_checks'], $GLOBALS['bh_failures'] );
exit( $GLOBALS['bh_failures'] > 0 ? 1 : 0 );
