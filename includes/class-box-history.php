<?php
/**
 * Box history: which box was used for which combination of order items.
 *
 * One row per (exact item combination, box), counted. The orders screen reads the table to
 * pre-select the box that has been used most often for the combination in front of the
 * operator, and a purchase writes to it. Nothing here decides anything: a suggestion that is
 * wrong costs one click, and the box the operator actually chose is what gets counted.
 *
 * Three rules this file holds itself to, because it runs next to the money path:
 *
 *   1. It never fails a request. Every query is wrapped, every error becomes an empty
 *      answer, and no method ever ends the request.
 *   2. A missing table is not a broken store. The table is created on demand and retried at
 *      most once an hour; until it exists the feature is simply absent.
 *   3. A box is identified by its dimensions, never by its position. Boxes are stored as a
 *      list and the dropdown index shifts whenever a box is added or removed - and the
 *      orders screen sorts a copy of that list for display, which renumbers every key
 *      again. An index is therefore not safe to remember; a signature is.
 *
 * Combinations are matched exactly: the same products, the same quantities. What counts as
 * "the same product" for a variation is decided in line_identity(), because a colour
 * variation is the same parcel and a size variation is not.
 */
class Shipping_Desk_Box_History {

    /**
     * Schema version, stored in its own option.
     *
     * install() compares this against the option and does nothing while they agree, so a
     * normal request costs one autoloaded option read. Raise it when the CREATE TABLE below
     * changes; dbDelta then adds what is missing.
     */
    const DB_VERSION = '2';

    /** Option holding the schema version that is actually installed. */
    const DB_VERSION_OPTION = 'shipping_desk_box_history_db_version';

    /** Table name without the site prefix. */
    const TABLE = 'shipping_desk_box_history';

    /** Suggestions on or off. Off also stops recording, so a store can stop feeding it. */
    const SETTING_ENABLED = 'shipping_desk_box_suggestions';

    /** Attributes that never change the parcel. Comma-separated slugs. */
    const SETTING_COSMETIC = 'shipping_desk_box_cosmetic_attributes';

    /** The default cosmetic list: a colour variation is the same thing in a colour. */
    const COSMETIC_DEFAULT = 'color, colour';

    /** Prefix for a combination signature, so a format change starts a new hash space. */
    const SIGNATURE_PREFIX = 'shipping-desk/combo/1|';

    /** Prefix for a box signature. */
    const BOX_PREFIX = 'shipping-desk/box/1|';

    /** Combinations looked up in one statement. The list screen shows twenty. */
    const MAX_COMBOS_PER_QUERY = 100;

    /** How long a combination is kept before a prune may forget it. */
    const RETENTION_DAYS = 730;

    /** Seconds in a day, for the prune and the retry backoff. */
    const DAY_SECONDS = 86400;

    /** How long to wait before trying to create a table that failed again. */
    const RETRY_SECONDS = 3600;

    /** Transient flag: the table could not be created, so a notice can say so. */
    const MISSING_TRANSIENT = 'shipping_desk_box_history_missing';

    /** Transient flag: a creation attempt failed and the next one must wait. */
    const RETRY_TRANSIENT = 'shipping_desk_box_history_retry';

    /** Transient flag: the retention sweep already ran today. */
    const PRUNED_TRANSIENT = 'shipping_desk_box_history_pruned';

    /** @var Shipping_Desk_Plugin */
    protected $plugin;

    /** @var string Last database error seen, verbatim, for the settings page. */
    protected $last_error = '';

    public function __construct( Shipping_Desk_Plugin $plugin ) {
        $this->plugin = $plugin;
    }

    /* -- Naming ------------------------------------------------------------- */

    /**
     * The table this class owns, prefixed for this site.
     *
     * Per site, not per network: a multisite install keeps one history per shop, which is
     * what its boxes are too.
     *
     * @return string
     */
    public static function table_name() {
        global $wpdb;

        return ( is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' ) . self::TABLE;
    }

    /**
     * Attributes that do not change the parcel, as normalised slugs.
     *
     * A colour variation is the same thing in a different colour, so it must share the
     * history of the product; a size variation must not. Which is which cannot be read off
     * a product, so the store lists the cosmetic attributes and everything else counts as
     * shipping-relevant. An attribute that is not listed is therefore the safe failure: its
     * variations get their own history rather than a merged one.
     *
     * An option that is set but empty means "nothing is cosmetic" - deliberately not the
     * default list, because choosing none is a decision, not an unfinished form.
     *
     * @return string[]
     */
    public static function cosmetic_attributes() {
        $raw = (string) get_option( self::SETTING_COSMETIC, self::COSMETIC_DEFAULT );
        $out = [];

        foreach ( preg_split( '/[\s,]+/', $raw ) as $piece ) {
            $slug = self::normalize_attribute_slug( $piece );
            if ( '' !== $slug ) {
                $out[ $slug ] = true;
            }
        }

        return array_keys( $out );
    }

    /**
     * One attribute name, comparable between `pa_color`, `colour` and `Color`.
     *
     * @param string $slug Raw attribute slug.
     * @return string
     */
    public static function normalize_attribute_slug( $slug ) {
        $slug = strtolower( trim( (string) $slug ) );

        if ( 0 === strpos( $slug, 'pa_' ) ) {
            $slug = substr( $slug, 3 );
        }

        return trim( preg_replace( '/[^a-z0-9_\-]+/', '', $slug ) );
    }

    /**
     * One attribute value, lower-cased and trimmed so spacing cannot split a combination.
     *
     * Term slugs are already lower-case; a custom attribute value is free text, where "Red"
     * and "red " would otherwise be two different products.
     *
     * @param mixed $value Raw attribute value.
     * @return string
     */
    /**
     * One attribute value, lower-cased and trimmed so spacing cannot split a combination.
     *
     * Term slugs are already lower-case; a custom attribute value is free text, where "Red"
     * and "red " would otherwise be two different products.
     *
     * @param mixed $value Raw attribute value.
     * @return string
     */
    protected static function normalize_attribute_value( $value ) {
        $value = is_scalar( $value ) ? (string) $value : '';
        $value = preg_replace( '/\s+/', ' ', $value );

        return strtolower( trim( (string) $value ) );
    }

    /* -- Box identity -------------------------------------------------------- */

    /**
     * A stable signature for a saved box: its four dimensions, and nothing else.
     *
     * The name is deliberately not part of it, so renaming a box ("Box A" to "Medium box")
     * keeps its history. The dimensions are, so editing them is a different parcel - which
     * is the honest answer: the quote would change with it.
     *
     * @param array $box Box as stored in the `shipping_desk_boxes` option.
     * @return string 64 hex characters, or '' when the box has no size at all.
     */
    public static function box_signature( $box ) {
        if ( ! is_array( $box ) ) {
            return '';
        }

        $parts = [];
        foreach ( [ 'length', 'width', 'height', 'weight' ] as $key ) {
            $parts[] = self::number( isset( $box[ $key ] ) ? $box[ $key ] : 0 );
        }

        // A box with no size cannot be rated, so it has no identity to remember.
        if ( '0.0000' === $parts[0] && '0.0000' === $parts[1] && '0.0000' === $parts[2] ) {
            return '';
        }

        return hash( 'sha256', self::BOX_PREFIX . implode( '|', $parts ) );
    }

    /**
     * The box as a person reads it, for the order's meta and for support questions.
     *
     * @param array $box   Box as stored.
     * @param int   $index Position, only used to name an unnamed box.
     * @return string
     */
    public static function box_label( $box, $index = 0 ) {
        $clean = self::normalize_box( $box );

        return sprintf(
            '%1$s (%2$s x %3$s x %4$s in, %5$s oz)',
            self::box_name( $box, $index ),
            self::short_number( $clean['length'] ),
            self::short_number( $clean['width'] ),
            self::short_number( $clean['height'] ),
            self::short_number( $clean['weight'] )
        );
    }

    /**
     * The name a box is shown under, falling back to its position.
     *
     * @param array $box   Box as stored.
     * @param int   $index Position.
     * @return string
     */
    public static function box_name( $box, $index = 0 ) {
        $name = is_array( $box ) && isset( $box['name'] ) ? trim( (string) $box['name'] ) : '';

        return '' !== $name ? $name : sprintf( 'Box %d', (int) $index + 1 );
    }

    /**
     * The four numbers of a box, as floats, with anything else dropped.
     *
     * @param mixed $box Raw box.
     * @return array<string,float>
     */
    public static function normalize_box( $box ) {
        $box   = is_array( $box ) ? $box : [];
        $clean = [];

        foreach ( [ 'length', 'width', 'height', 'weight' ] as $key ) {
            $clean[ $key ] = isset( $box[ $key ] ) ? (float) $box[ $key ] : 0.0;
        }

        return $clean;
    }

    /**
     * Four decimal places, ASCII, locale-free: the form a comparison can trust.
     *
     * @param mixed $value Raw number.
     * @return string
     */
    protected static function number( $value ) {
        return number_format( (float) $value, 4, '.', '' );
    }

    /**
     * A number as a person writes it: 12, 4.5, no trailing zeros.
     *
     * @param mixed $value Raw number.
     * @return string
     */
    protected static function short_number( $value ) {
        $text = rtrim( rtrim( number_format( (float) $value, 2, '.', '' ), '0' ), '.' );

        return '' === $text ? '0' : $text;
    }

    /* -- What counts as the same item ---------------------------------------- */

    /**
     * The shipping identity of one order line: the part of a product that fills a box.
     *
     * A variation is reduced to the attributes that change the parcel. Attributes the store
     * has listed as cosmetic (colour, by default) are dropped, so every colour of one
     * product shares a history; every other attribute is kept, so a size is its own item.
     * The values are attribute *slugs*, not labels, so renaming the label of a term does not
     * orphan what has been learned about it.
     *
     * Three shapes come out of here:
     *
     *   [ 'id' => 123 ]                                   a simple product, or a variation
     *                                                      whose only differences are cosmetic
     *   [ 'id' => 123, 'vars' => [ 'size' => 'm' ] ]       a variation that ships differently
     *   [ 'id' => 123, 'variation' => 1245 ]               a variation with no attributes whose
     *                                                      weight or dimensions differ from
     *                                                      the parent's, so the parent id would
     *                                                      be a lie
     *
     * @param int   $product_id          Parent product id.
     * @param int   $variation_id        Variation id, 0 for a simple product.
     * @param array $attributes          Variation attributes: slug => value ('' means "any").
     * @param bool  $differs_from_parent Whether weight or dimensions differ from the parent.
     * @return array Empty when the line carries no product at all.
     */
    public static function line_identity( $product_id, $variation_id, array $attributes = [], $differs_from_parent = false ) {
        $product_id   = (int) $product_id;
        $variation_id = (int) $variation_id;

        if ( $product_id <= 0 && $variation_id <= 0 ) {
            return [];
        }

        if ( $product_id <= 0 ) {
            $product_id = $variation_id;
        }

        if ( $variation_id <= 0 ) {
            return [ 'id' => $product_id ];
        }

        $cosmetic = array_flip( self::cosmetic_attributes() );
        $vars     = [];

        foreach ( $attributes as $slug => $value ) {
            $value = self::normalize_attribute_value( $value );

            // An attribute set to '' is "any" in WooCommerce: it describes no difference.
            if ( '' === $value ) {
                continue;
            }

            $slug = self::normalize_attribute_slug( $slug );

            if ( '' === $slug || isset( $cosmetic[ $slug ] ) ) {
                continue;
            }

            $vars[ $slug ] = $value;
        }

        if ( empty( $vars ) ) {
            // Every difference is cosmetic, so this is the same parcel as the parent - unless
            // it is physically different, in which case the parent's identity would be wrong.
            if ( $differs_from_parent ) {
                return [
                    'id'        => $product_id,
                    'variation' => $variation_id,
                ];
            }

            return [ 'id' => $product_id ];
        }

        ksort( $vars, SORT_STRING );

        return [
            'id'   => $product_id,
            'vars' => $vars,
        ];
    }

    /**
     * Does a variation weigh or measure differently from its parent?
     *
     * Only asked when every attribute is cosmetic, where it is the last chance to notice
     * that two "colours" are not the same size in the hand. A missing product, a deleted
     * parent or a store that sets no weight at all answers "no" - the parent identity is
     * then the best available answer, and it is only ever a hint.
     *
     * @param mixed $variation Variation product.
     * @param mixed $parent    Parent product, or null.
     * @return bool
     */
    protected function variation_differs_from_parent( $variation, $parent ) {
        if ( ! is_object( $variation ) || ! is_object( $parent ) ) {
            return false;
        }

        foreach ( [ 'get_weight', 'get_length', 'get_width', 'get_height' ] as $getter ) {
            if ( ! method_exists( $variation, $getter ) || ! method_exists( $parent, $getter ) ) {
                continue;
            }

            if ( self::number( $variation->$getter() ) !== self::number( $parent->$getter() ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The identity of one order line, read off the item itself.
     *
     * @param mixed $item Order item.
     * @return array As line_identity() returns it.
     */
    protected function line_identity_for_item( $item ) {
        if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
            return [];
        }

        $product_id   = (int) $item->get_product_id();
        $variation_id = method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0;

        if ( $variation_id <= 0 ) {
            return self::line_identity( $product_id, 0 );
        }

        $attributes = [];
        $differs    = false;
        $variation  = method_exists( $item, 'get_product' ) ? $item->get_product() : null;

        if ( is_object( $variation ) && method_exists( $variation, 'get_attributes' ) ) {
            $attributes = (array) $variation->get_attributes();

            $parent_id = method_exists( $variation, 'get_parent_id' ) ? (int) $variation->get_parent_id() : 0;
            $parent    = ( $parent_id > 0 && function_exists( 'wc_get_product' ) ) ? wc_get_product( $parent_id ) : null;

            $differs = $this->variation_differs_from_parent( $variation, $parent );
        }

        return self::line_identity( $product_id, $variation_id, $attributes, $differs );
    }

    /* -- One order's combination --------------------------------------------- */

    /**
     * The exact combination of items in an order, and its hash.
     *
     * The combination is a *set*: the same products with the same quantities, in any order,
     * in any number of lines. That is what makes the lookup cheap and the stored value
     * comparable - and it is why the entries are aggregated and sorted before hashing
     * rather than hashed as they arrive.
     *
     * The signature is readable JSON, kept beside the hash so a support question ("what did
     * we learn this from?") can be answered from the table itself:
     *
     *   [{"id":12,"qty":2},{"id":45,"vars":{"size":"m"},"qty":1}]
     *
     * @param mixed $order Order to describe.
     * @return array{hash:string,signature:string}|array Empty when there is nothing to ship.
     */
    public function combo_for_order( $order ) {
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
            return [];
        }

        $items = $order->get_items();

        if ( ! is_array( $items ) && ! ( $items instanceof \Traversable ) ) {
            return [];
        }

        $entries = [];

        foreach ( $items as $item ) {
            if ( ! is_object( $item ) || ! method_exists( $item, 'get_quantity' ) ) {
                continue;
            }

            $quantity = (int) $item->get_quantity();

            if ( $quantity <= 0 ) {
                continue;
            }

            $identity = $this->line_identity_for_item( $item );

            if ( empty( $identity ) ) {
                continue;
            }

            // Two lines of one product are one entry: a store that adds the same product
            // twice still ships one combination.
            $key = (string) json_encode( $identity );

            if ( ! isset( $entries[ $key ] ) ) {
                $entries[ $key ] = [ 'identity' => $identity, 'qty' => 0 ];
            }

            $entries[ $key ]['qty'] += $quantity;
        }

        if ( empty( $entries ) ) {
            return [];
        }

        $entries = $this->filter_items( array_values( $entries ), $order );

        if ( empty( $entries ) ) {
            return [];
        }

        // Sorted before hashing, so a different order of the same items is one combination.
        // A closure rather than a method callback: usort() calls back outside this class,
        // where a protected method is not reachable on PHP 8.
        usort(
            $entries,
            function ( $a, $b ) {
                $id_a = isset( $a['identity']['id'] ) ? (int) $a['identity']['id'] : 0;
                $id_b = isset( $b['identity']['id'] ) ? (int) $b['identity']['id'] : 0;

                if ( $id_a !== $id_b ) {
                    return $id_a <=> $id_b;
                }

                return strcmp( (string) json_encode( $a['identity'] ), (string) json_encode( $b['identity'] ) );
            }
        );

        $signature = [];
        foreach ( $entries as $entry ) {
            $row         = $entry['identity'];
            $row['qty']  = (int) $entry['qty'];
            $signature[] = $row;
        }

        $json = json_encode( $signature, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

        if ( ! is_string( $json ) || '' === $json ) {
            return [];
        }

        return [
            'hash'      => hash( 'sha256', self::SIGNATURE_PREFIX . $json ),
            'signature' => $json,
        ];
    }

    /**
     * The store's last word on what the combination is.
     *
     * A catalogue that sells a colour as its own product has no attribute to compare, so it
     * cannot be recognised as "the same thing" from the inside. This filter receives the
     * aggregated entries ( [ 'identity' => [...], 'qty' => n ] ) and may rewrite an id, drop
     * a free gift, or merge rows; whatever comes back is sorted and hashed as usual.
     *
     * @param array $entries Aggregated entries: identity and quantity.
     * @param mixed $order   Order the combination came from.
     * @return array
     */
    protected function filter_items( array $entries, $order ) {
        if ( ! function_exists( 'apply_filters' ) ) {
            return $entries;
        }

        $filtered = apply_filters( 'shipping_desk_box_combo_items', $entries, $order );

        if ( ! is_array( $filtered ) ) {
            return $entries;
        }

        $clean = [];
        foreach ( $filtered as $entry ) {
            if ( ! is_array( $entry ) || empty( $entry['identity'] ) || ! is_array( $entry['identity'] ) ) {
                continue;
            }

            $quantity = isset( $entry['qty'] ) ? (int) $entry['qty'] : 0;

            if ( $quantity <= 0 ) {
                continue;
            }

            $clean[] = [
                'identity' => $entry['identity'],
                'qty'      => $quantity,
            ];
        }

        return $clean;
    }

    /* -- The table ------------------------------------------------------------ */

    /**
     * The CREATE TABLE statement, in the layout dbDelta() insists on.
     *
     * dbDelta compares this against the live schema and adds what is missing, so the
     * formatting (two spaces after PRIMARY KEY, one field per line, no trailing comma) is not
     * cosmetic - it is how a column gets added to an install that already has the table. The
     * unique key is what makes the counting atomic: one row per combination and box, so an
     * INSERT ... ON DUPLICATE KEY UPDATE can never double-count or lose a purchase.
     *
     * @return string
     */
    protected function schema() {
        global $wpdb;

        $table   = self::table_name();
        $charset = is_object( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' )
            ? (string) $wpdb->get_charset_collate()
            : '';

        return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  combo_hash char(64) NOT NULL,
  combo_signature text NOT NULL,
  box_hash char(64) NOT NULL,
  box_label varchar(190) NOT NULL DEFAULT '',
  box_index smallint(5) unsigned NOT NULL DEFAULT 0,
  usage_count int(10) unsigned NOT NULL DEFAULT 1,
  weight_extra_oz decimal(8,3) NOT NULL DEFAULT 0,
  first_used datetime NOT NULL,
  last_used datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY combo_box (combo_hash,box_hash),
  KEY combo_usage (combo_hash,usage_count),
  KEY last_used (last_used)
) {$charset};";
    }

    /**
     * Create or upgrade the table, and say what happened.
     *
     * An array rather than a WP_Error: the answer is shown to a person on the settings page
     * verbatim, and the gate that checks the failure path needs no WordPress.
     *
     * @return array{ok:bool,error:string}
     */
    public function install() {
        if ( ! function_exists( 'dbDelta' ) ) {
            $upgrade = defined( 'ABSPATH' ) ? ABSPATH . 'wp-admin/includes/upgrade.php' : '';

            // require_once on a missing path is a fatal, which is the one thing this class
            // must never cause: prove the library is there before loading it.
            if ( '' === $upgrade || ! is_file( $upgrade ) ) {
                return $this->install_failed( __( 'The WordPress upgrade library (wp-admin/includes/upgrade.php) is not available, so the box history table cannot be created.', 'shipping-desk' ) );
            }

            require_once $upgrade;

            if ( ! function_exists( 'dbDelta' ) ) {
                return $this->install_failed( __( 'The WordPress upgrade library did not provide dbDelta(), so the box history table cannot be created.', 'shipping-desk' ) );
            }
        }

        global $wpdb;

        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) ) {
            return $this->install_failed( __( 'The database object is not available.', 'shipping-desk' ) );
        }

        $previous = $this->begin_quiet();
        dbDelta( $this->schema() );
        $this->end_quiet( $previous );

        if ( ! $this->table_exists() ) {
            $error = '' !== $this->last_error
                ? $this->last_error
                : __( 'The table could not be created. The database user may not have the CREATE permission.', 'shipping-desk' );

            return $this->install_failed( $error );
        }

        update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
        delete_transient( self::RETRY_TRANSIENT );
        delete_transient( self::MISSING_TRANSIENT );

        return [ 'ok' => true, 'error' => '' ];
    }

    /**
     * Remember that the table is missing, and refuse to try again for an hour.
     *
     * @param string $message What to tell the person who asked.
     * @return array{ok:bool,error:string}
     */
    protected function install_failed( $message ) {
        $this->last_error = (string) $message;

        // No version option: maybe_install() reads its absence as "never installed".
        delete_option( self::DB_VERSION_OPTION );
        set_transient( self::RETRY_TRANSIENT, 1, self::RETRY_SECONDS );
        set_transient( self::MISSING_TRANSIENT, 1, self::RETRY_SECONDS );

        return [
            'ok'    => false,
            'error' => (string) $message,
        ];
    }

    /**
     * Create the table if this site has never had it.
     *
     * Costs one autoloaded option read while everything is in order. After a failure the
     * hour-long backoff is what stops a site whose database user cannot create tables from
     * running dbDelta on every single request.
     *
     * @return bool Whether the table exists as far as this site knows.
     */
    public function maybe_install() {
        if ( self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
            return true;
        }

        if ( get_transient( self::RETRY_TRANSIENT ) ) {
            return false;
        }

        $result = $this->install();

        return ! empty( $result['ok'] );
    }

    /* -- Which saved box is this? --------------------------------------------- */

    /**
     * Match a posted box back to a box that is really saved.
     *
     * The browser sends the signature of the option it had selected, and that is only trusted
     * after it has been recomputed from the saved list: a stale page, a hand-made request or
     * a box edited in another tab can neither invent a box nor record the wrong one. When no
     * signature arrives (an older admin.js still in a browser cache) the four dimensions are
     * compared instead, and that only counts when exactly one saved box matches.
     *
     * Whether a one-off "Manual..." box should be recorded at all is the caller's decision:
     * this only ever answers with a box that exists in Box Settings.
     *
     * @param array  $box              Dimensions the browser sent.
     * @param string $posted_signature The option's data-box-key, when it sent one.
     * @return array{hash:string,label:string,weight:float,index:int}|array Empty when no saved box matches.
     */
    public function resolve_saved_box( array $box, $posted_signature = '' ) {
        $boxes = get_option( 'shipping_desk_boxes', [] );

        if ( ! is_array( $boxes ) || empty( $boxes ) ) {
            return [];
        }

        $posted_signature = strtolower( trim( (string) $posted_signature ) );
        $wanted           = self::normalize_box( $box );
        $matches          = [];

        foreach ( $boxes as $index => $saved ) {
            if ( ! is_array( $saved ) ) {
                continue;
            }

            $signature = self::box_signature( $saved );

            if ( '' === $signature ) {
                continue;
            }

            if ( '' !== $posted_signature && $signature === $posted_signature ) {
                return [
                    'hash'   => $signature,
                    'label'  => self::box_label( $saved, $index ),
                    'weight' => (float) ( isset( $saved['weight'] ) ? $saved['weight'] : 0 ),
                    'index'  => $index,
                ];
            }

            if ( self::same_dimensions( $saved, $wanted ) ) {
                $matches[] = $index;
            }
        }

        // Two saved boxes with the same dimensions are the same parcel, so either answer is
        // right - but "which index" is not, so this only answers when there is one.
        if ( 1 !== count( $matches ) ) {
            return [];
        }

        $index = $matches[0];

        return [
            'hash'   => self::box_signature( $boxes[ $index ] ),
            'label'  => self::box_label( $boxes[ $index ], $index ),
            'weight' => (float) ( isset( $boxes[ $index ]['weight'] ) ? $boxes[ $index ]['weight'] : 0 ),
            'index'  => $index,
        ];
    }

    /**
     * Do two boxes have the same four numbers?
     *
     * @param array $saved  Saved box.
     * @param array $wanted Normalised box from the request.
     * @return bool
     */
    protected static function same_dimensions( $saved, array $wanted ) {
        $saved = self::normalize_box( $saved );

        foreach ( [ 'length', 'width', 'height', 'weight' ] as $key ) {
            if ( self::number( $saved[ $key ] ) !== self::number( $wanted[ $key ] ) ) {
                return false;
            }
        }

        return true;
    }

    /* -- Recording ------------------------------------------------------------ */

    /**
     * Is the feature on? Off stops both the suggestion and the recording.
     *
     * @return bool
     */
    public function enabled() {
        return (bool) get_option( self::SETTING_ENABLED, 1 );
    }

    /**
     * Count one purchase against the box that was actually bought.
     *
     * Called after the label is durable, so nothing here can turn a bought label into an
     * error. The write is one atomic statement: two operators buying the same combination at
     * the same moment both count, and neither can overwrite the other.
     *
     * The order's own meta is written whether or not the table accepted the row, because
     * "which box did we use for this order" is a fact about the order, not about the
     * aggregate - and it is the only record of it once the table is pruned.
     *
     * @param mixed $order    Order that was just shipped.
     * @param array $resolved Box as resolve_saved_box() returns it: hash, label, index.
     * @return bool Whether the count reached the database.
     */
    public function record_use( $order, array $resolved ) {
        if ( ! $this->enabled() ) {
            return false;
        }

        $box_hash = isset( $resolved['hash'] ) ? (string) $resolved['hash'] : '';

        if ( '' === $box_hash ) {
            return false;
        }

        $combo = $this->combo_for_order( $order );

        if ( empty( $combo ) || empty( $combo['hash'] ) || ! isset( $combo['signature'] ) ) {
            return false;
        }

        $box_label = isset( $resolved['label'] ) ? (string) $resolved['label'] : '';
        $box_index = isset( $resolved['index'] ) ? (int) $resolved['index'] : 0;
        $stored    = false;

        global $wpdb;

        if ( is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
            $now = gmdate( 'Y-m-d H:i:s' );

            // The timestamp is passed in twice rather than copied from the row being inserted:
            // MySQL 8.0.20 deprecates that form and logs a warning for every statement that
            // uses it, which on a busy store is a very large log file.
            $sql = 'INSERT INTO ' . self::table_name() . '
                        (combo_hash, combo_signature, box_hash, box_label, box_index, usage_count, first_used, last_used)
                    VALUES (%s, %s, %s, %s, %d, 1, %s, %s)
                    ON DUPLICATE KEY UPDATE
                        usage_count = usage_count + 1,
                        last_used   = %s,
                        box_label   = %s,
                        box_index   = %d';

            $statement = $wpdb->prepare(
                $sql,
                $combo['hash'],
                $combo['signature'],
                $box_hash,
                $box_label,
                $box_index,
                $now,
                $now,
                $now,
                $box_label,
                $box_index
            );

            if ( is_string( $statement ) && '' !== $statement ) {
                $stored = false !== $this->quiet_query( $statement );
            }
        }

        // The weight the operator typed over the calculation, kept on the row just counted:
        // packaging rather than a property of the items, so it belongs to the combination.
        if ( $stored ) {
            $this->record_weight_extra( $order, $resolved );
        }

        $this->write_order_meta( $order, $combo['hash'], $box_label );

        return $stored;
    }

    /**
     * Remember the weight the operator typed over the calculated total, if any.
     *
     * The gap between what the parcel weighs and what the items plus the box tare add up to is
     * packaging: paper, bubble wrap, filler. That is a property of the *combination* rather than
     * of one order, so it is stored on the (combination, box) row and offered back next time those
     * items are shipped.
     *
     * Only a non-zero gap is written, so a shipment with no override never erases what an earlier
     * one taught. The statement is a SET rather than an increment, which makes it idempotent: the
     * backfill can seed the same rows again without inflating anything.
     *
     * @param mixed $order    Order that was just shipped.
     * @param array $resolved Box as resolve_saved_box() returns it.
     * @return bool Whether an override was recorded.
     */
    public function record_weight_extra( $order, array $resolved ) {
        if ( ! $this->enabled() ) {
            return false;
        }

        $box_hash = isset( $resolved['hash'] ) ? (string) $resolved['hash'] : '';
        $extra    = $this->weight_extra_for( $order, $resolved );

        if ( '' === $box_hash || 0.0 === $extra ) {
            return false;
        }

        $combo = $this->combo_for_order( $order );

        if ( empty( $combo['hash'] ) ) {
            return false;
        }

        global $wpdb;

        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) ) {
            return false;
        }

        $statement = $wpdb->prepare(
            'UPDATE ' . self::table_name() . ' SET weight_extra_oz = %f WHERE combo_hash = %s AND box_hash = %s',
            $extra,
            $combo['hash'],
            $box_hash
        );

        return is_string( $statement ) && '' !== $statement && false !== $this->quiet_query( $statement );
    }

    /**
     * The typed-over weight for one order, in ounces: recorded total minus (items + tare).
     *
     * Both sides are rounded to two decimals first. The weight field is edited to two decimals,
     * and the browser's "no override" value is items-rounded-to-two plus the tare, so comparing
     * the raw floats would record a ±0.005 residue as an override on every single purchase.
     *
     * @param mixed $order    Order that was shipped.
     * @param array $resolved Box as resolve_saved_box() returns it.
     * @return float 0.0 when there was nothing to compare.
     */
    protected function weight_extra_for( $order, array $resolved ) {
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
            return 0.0;
        }

        if ( ! class_exists( 'Shipping_Desk_Helpers' ) || ! isset( $resolved['weight'] ) ) {
            return 0.0;
        }

        $keys  = Shipping_Desk_Helpers::meta_keys();
        $total = isset( $keys['final_weight'] ) ? (float) $order->get_meta( $keys['final_weight'] ) : 0.0;

        if ( $total <= 0 ) {
            return 0.0;
        }

        $items = (float) Shipping_Desk_Helpers::get_order_items_weight_oz( $order );

        if ( $items <= 0 ) {
            // Nothing to attribute a difference to: a weightless parcel is not a parcel.
            return 0.0;
        }

        return round( $total - round( $items + (float) $resolved['weight'], 2 ), 2 );
    }

    /**
     * Record, on the order, which box was used and for which combination.
     *
     * Independent of the table: Reset Shipping clears these with the rest of the shipping
     * meta, and support can answer "what did we ship this in?" without a working history
     * table.
     *
     * @param mixed  $order      Order.
     * @param string $combo_hash Combination hash.
     * @param string $box_label  Box as a person reads it.
     * @return void
     */
    protected function write_order_meta( $order, $combo_hash, $box_label ) {
        if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
            return;
        }

        if ( ! class_exists( 'Shipping_Desk_Helpers' ) ) {
            return;
        }

        $keys = Shipping_Desk_Helpers::meta_keys();

        if ( empty( $keys['box_key'] ) || empty( $keys['box_combo'] ) ) {
            return;
        }

        $order->update_meta_data( $keys['box_key'], (string) $box_label );
        $order->update_meta_data( $keys['box_combo'], (string) $combo_hash );

        if ( method_exists( $order, 'save' ) ) {
            $order->save();
        }
    }

    /**
     * Notice a missing or outdated table, and arrange for one retry.
     *
     * 1146 is "table doesn't exist" and 1054 is "unknown column": both mean the schema is not
     * what this code expects, and both are worth one more attempt later. Dropping the version
     * option is what lets maybe_install() try again; the transient keeps a broken install
     * from paying for a failed dbDelta on every request.
     *
     * @param string $error Message from the database.
     * @return void
     */
    protected function note_database_problem( $error ) {
        $this->last_error = (string) $error;

        if ( preg_match( '/doesn\'?t exist|no such table|unknown column|1146|1054/i', $this->last_error ) ) {
            delete_option( self::DB_VERSION_OPTION );
            set_transient( self::MISSING_TRANSIENT, 1, self::RETRY_SECONDS );
        }
    }

    /**
     * Stop WordPress printing database errors for the calls between begin and end.
     *
     * A missing table must not paint "WordPress database error" across an admin screen. The
     * error is still read back from the database object, where it is useful.
     *
     * @return bool|null The previous state, or null when unsupported.
     */
    protected function begin_quiet() {
        global $wpdb;

        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'suppress_errors' ) ) {
            return null;
        }

        return (bool) $wpdb->suppress_errors( true );
    }

    /**
     * Put error printing back exactly as it was.
     *
     * @param bool|null $previous What begin_quiet() answered.
     * @return void
     */
    protected function end_quiet( $previous ) {
        global $wpdb;

        if ( null === $previous || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'suppress_errors' ) ) {
            return;
        }

        $wpdb->suppress_errors( (bool) $previous );
    }

    /* -- Suggestions ---------------------------------------------------------- */

    /**
     * The box to pre-select for each of these orders, or nothing for those with no history.
     *
     * One query for the whole page, not one per row: the list shows twenty orders, and orders
     * that share a combination share one lookup. Rows come back ordered by usage, so the
     * first box that is *still saved* wins - a box deleted from Box Settings is skipped for
     * the next one, with no second query and no error.
     *
     * The answer is keyed by order id and carries the index in the `$boxes` array it was
     * given, so a caller can use it in the markup without translating anything.
     *
     * @param array $orders Orders on the page.
     * @param array $boxes  Boxes exactly as they will be rendered (the display copy).
     * @return array<int,array> Order id => index, hash, name, box, count, last_used.
     */
    public function suggest_for_orders( array $orders, array $boxes ) {
        if ( ! $this->enabled() || empty( $orders ) || empty( $boxes ) ) {
            return [];
        }

        $available = [];
        foreach ( $boxes as $key => $box ) {
            if ( ! is_array( $box ) ) {
                continue;
            }

            $signature = self::box_signature( $box );

            if ( '' === $signature || isset( $available[ $signature ] ) ) {
                continue;
            }

            $available[ $signature ] = [
                'index' => $key,
                'name'  => self::box_name( $box, $key ),
                'box'   => self::normalize_box( $box ),
            ];
        }

        if ( empty( $available ) ) {
            return [];
        }

        $by_combo = [];
        foreach ( $orders as $order ) {
            if ( ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
                continue;
            }

            $combo = $this->combo_for_order( $order );

            if ( empty( $combo ) || empty( $combo['hash'] ) ) {
                continue;
            }

            $by_combo[ (string) $combo['hash'] ][] = (int) $order->get_id();
        }

        if ( empty( $by_combo ) ) {
            return [];
        }

        $hashes = array_keys( $by_combo );

        if ( count( $hashes ) > self::MAX_COMBOS_PER_QUERY ) {
            $hashes = array_slice( $hashes, 0, self::MAX_COMBOS_PER_QUERY );
        }

        $rows = $this->read_rows( $hashes );

        if ( empty( $rows ) ) {
            return [];
        }

        $grouped = [];
        foreach ( $rows as $row ) {
            if ( is_array( $row ) && ! empty( $row['combo_hash'] ) ) {
                $grouped[ (string) $row['combo_hash'] ][] = $row;
            }
        }

        $suggestions = [];

        foreach ( $hashes as $hash ) {
            if ( empty( $grouped[ $hash ] ) || empty( $by_combo[ $hash ] ) ) {
                continue;
            }

            foreach ( $grouped[ $hash ] as $row ) {
                $signature = isset( $row['box_hash'] ) ? (string) $row['box_hash'] : '';

                if ( '' === $signature || ! isset( $available[ $signature ] ) ) {
                    continue;
                }

                $match = $available[ $signature ];
                $entry = [
                    'index'     => $match['index'],
                    'hash'      => $signature,
                    'name'      => $match['name'],
                    'box'       => $match['box'],
                    'count'     => isset( $row['usage_count'] ) ? (int) $row['usage_count'] : 0,
                    'extra'     => isset( $row['weight_extra_oz'] ) ? (float) $row['weight_extra_oz'] : 0.0,
                    'last_used' => isset( $row['last_used'] ) ? (string) $row['last_used'] : '',
                ];

                foreach ( $by_combo[ $hash ] as $order_id ) {
                    $suggestions[ $order_id ] = $entry;
                }

                break;
            }
        }

        return $suggestions;
    }

    /**
     * The stored rows for these combinations, ordered so the winner comes first.
     *
     * The ORDER BY is the whole ranking: most used, then most recent, then the hash so an
     * exact tie is still answered the same way every time. The (combo_hash, usage_count)
     * index means the database can answer it without sorting the table.
     *
     * @param string[] $hashes Combination hashes.
     * @return array
     */
    protected function read_rows( array $hashes ) {
        if ( empty( $hashes ) ) {
            return [];
        }

        global $wpdb;

        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) ) {
            return [];
        }

        $placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );

        $sql = 'SELECT combo_hash, box_hash, box_label, usage_count, weight_extra_oz, last_used'
            . ' FROM ' . self::table_name()
            . ' WHERE combo_hash IN (' . $placeholders . ')'
            . ' ORDER BY combo_hash ASC, usage_count DESC, last_used DESC, box_hash ASC';

        $statement = $wpdb->prepare( $sql, $hashes );

        if ( ! is_string( $statement ) || '' === $statement ) {
            return [];
        }

        $previous = $this->begin_quiet();
        $rows     = $wpdb->get_results( $statement, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
        $this->end_quiet( $previous );

        if ( '' !== (string) $wpdb->last_error ) {
            $this->note_database_problem( (string) $wpdb->last_error );

            return [];
        }

        return is_array( $rows ) ? $rows : [];
    }

    /**
     * Whether the table is really there, asked of the database rather than assumed.
     *
     * Only the settings page and the install path pay for this query; nothing on the orders
     * screen does.
     *
     * @return bool
     */
    public function table_exists() {
        global $wpdb;

        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
            return false;
        }

        $table = self::table_name();
        $like  = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table;
        $found = $this->quiet_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );

        return is_string( $found ) && $found === $table;
    }

    /**
     * How much has been learned, for the settings page.
     *
     * `purchases` is the sum of the counters rather than a row count: one row is one box for
     * one combination, and the counters are what say how many labels that represents.
     *
     * @return array{table:bool,rows:int,combos:int,purchases:int,error:string}
     */
    public function stats() {
        $empty = [
            'table'     => false,
            'rows'      => 0,
            'combos'    => 0,
            'purchases' => 0,
            'error'     => $this->last_error,
        ];

        if ( ! $this->table_exists() ) {
            $empty['error'] = $this->last_error;

            return $empty;
        }

        $table = self::table_name();

        return [
            'table'     => true,
            'rows'      => (int) $this->quiet_var( 'SELECT COUNT(*) FROM ' . $table ),
            'combos'    => (int) $this->quiet_var( 'SELECT COUNT(DISTINCT combo_hash) FROM ' . $table ),
            'purchases' => (int) $this->quiet_var( 'SELECT COALESCE(SUM(usage_count),0) FROM ' . $table ),
            'error'     => $this->last_error,
        ];
    }

    /**
     * Forget everything learned so far.
     *
     * DELETE rather than TRUNCATE: TRUNCATE needs the DROP privilege, which a store that had
     * to ask its host to create the table in the first place may not have.
     *
     * @return bool
     */
    public function clear() {
        if ( ! $this->table_exists() ) {
            return false;
        }

        return false !== $this->quiet_query( 'DELETE FROM ' . self::table_name() );
    }

    /**
     * Forget the coldest combinations, once a day.
     *
     * Rows are one per combination and box, so this is housekeeping rather than a limit: a
     * product that has not shipped for two years should not still be suggested from. A
     * retention filter of 0, or less, turns the sweep off entirely.
     *
     * @return int Rows deleted.
     */
    public function maybe_prune() {
        if ( get_transient( self::PRUNED_TRANSIENT ) ) {
            return 0;
        }

        // Set first: a sweep that dies half way must not run again on every page load.
        set_transient( self::PRUNED_TRANSIENT, 1, self::DAY_SECONDS );

        $days = self::RETENTION_DAYS;

        if ( function_exists( 'apply_filters' ) ) {
            $days = (int) apply_filters( 'shipping_desk_box_history_retention_days', $days );
        }

        if ( $days <= 0 || ! $this->table_exists() ) {
            return 0;
        }

        global $wpdb;

        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) ) {
            return 0;
        }

        $cutoff    = gmdate( 'Y-m-d H:i:s', time() - $days * self::DAY_SECONDS );
        $statement = $wpdb->prepare( 'DELETE FROM ' . self::table_name() . ' WHERE last_used < %s', $cutoff );

        if ( ! is_string( $statement ) || '' === $statement ) {
            return 0;
        }

        return (int) $this->quiet_query( $statement );
    }

    /* -- Database, quietly ---------------------------------------------------- */

    /**
     * Run a statement with error printing off, and notice a schema problem once.
     *
     * @param string $sql Prepared statement.
     * @return int|false
     */
    protected function quiet_query( $sql ) {
        global $wpdb;

        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! is_string( $sql ) || '' === $sql ) {
            return false;
        }

        $previous = $this->begin_quiet();
        $result   = $wpdb->query( $sql );
        $this->end_quiet( $previous );

        $this->notice_last_error();

        return $result;
    }

    /**
     * Read one value with error printing off.
     *
     * @param string $sql Prepared statement.
     * @return mixed
     */
    protected function quiet_var( $sql ) {
        global $wpdb;

        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! is_string( $sql ) || '' === $sql ) {
            return null;
        }

        $previous = $this->begin_quiet();
        $value    = $wpdb->get_var( $sql );
        $this->end_quiet( $previous );

        $this->notice_last_error();

        return $value;
    }

    /**
     * Pick up whatever the database said about the last call, if anything.
     *
     * @return void
     */
    protected function notice_last_error() {
        global $wpdb;

        if ( is_object( $wpdb ) && isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) {
            $this->note_database_problem( (string) $wpdb->last_error );
        }
    }
}
