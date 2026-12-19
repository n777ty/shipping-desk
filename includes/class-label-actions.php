<?php
/**
 * What is done with a label once it exists: print it in the browser or through PrintNode,
 * refund it, or reset the order so it can be shipped again. Also the three lookups those
 * share: which shipment an action is about, which provider owns it, and the label URL to
 * print.
 *
 * Moved out of Shipping_Desk_Plugin without changing what it does. The provider, its mode, the
 * clients and the capability check are still asked of the plugin, so there is one answer to each.
 */
class Shipping_Desk_Label_Actions {

    /** @var Shipping_Desk_Plugin */
    protected $plugin;

    public function __construct( Shipping_Desk_Plugin $plugin ) {
        $this->plugin = $plugin;
    }

    /**
     * Register the AJAX actions this class answers.
     *
     * @return void
     */
    public function init() {
        foreach ( [ 'shipping_desk_print_label', 'shipping_desk_print_labels', 'shipping_desk_print_pdf', 'shipping_desk_refund_label', 'shipping_desk_reset_shipping', 'shipping_desk_printnode_print_label' ] as $action ) {
            add_action( 'wp_ajax_' . $action, [ $this, $action ] );
        }
    }

    /**
     * The printable URL for an order's label.
     *
     * A fresh URL is asked for first: it is authoritative, and Veeqo and Shippo sign theirs
     * with an expiry, so a stored one can go stale. EasyPost is the exception in the wrong
     * direction - it can take a few seconds to finish building the PDF after a successful
     * buy - so when the provider says it has no label, the URL recorded at purchase is used
     * instead. A label that was bought can be printed without waiting for the second try.
     *
     * Any other error (auth, network) is passed through untouched: falling back would hide
     * a broken key behind a label that only looks fine.
     *
     * @param array $target Client, reference and order from get_shipment_action_context().
     * @return string|WP_Error
     */
    protected function printable_label_url( array $target ) {
        $url = $target['client']->get_label_url( $target['reference'] );

        if ( ! is_wp_error( $url ) && '' !== trim( (string) $url ) ) {
            return $url;
        }

        if ( is_wp_error( $url ) && ! in_array( $url->get_error_code(), [ 'easypost_label_missing', 'easypost_not_found', 'shippo_no_label' ], true ) ) {
            return $url;
        }

        if ( ! empty( $target['order'] ) ) {
            $m     = Shipping_Desk_Helpers::meta_keys();
            $saved = trim( (string) $target['order']->get_meta( $m['label_url'] ) );
            if ( '' !== $saved ) {
                return $saved;
            }
        }

        return $url;
    }

    protected function get_shipment_action_context() {
        // $_REQUEST, not $_POST: the browser print endpoint is opened as a URL in a new
        // tab, so its parameters arrive as GET. Both paths still verify a nonce.
        $order_id  = isset( $_REQUEST['order_id'] ) ? intval( $_REQUEST['order_id'] ) : 0;
        $remote_id = isset( $_REQUEST['remote_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['remote_id'] ) ) : '';
        $nonce     = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
        $order     = null;
        $m         = Shipping_Desk_Helpers::meta_keys();

        if ( $remote_id !== '' ) {
            if ( ! wp_verify_nonce( $nonce, Shipping_Desk_Helpers::lookup_nonce_action( $remote_id ) ) ) {
                wp_send_json_error( [ 'message' => __( 'Invalid nonce.', 'shipping-desk' ) ], 400 );
            }
            $order = $order_id ? wc_get_order( $order_id ) : null;
            if ( ! $order && ! apply_filters( 'shipping_desk_lookup_allow_foreign_shipment', false, $remote_id, $order_id ) ) {
                wp_send_json_error(
                    [ 'message' => __( 'That shipment is not an order in this store, so label actions are not available here.', 'shipping-desk' ) ],
                    403
                );
            }
        } else {
            if ( ! wp_verify_nonce( $nonce, 'shipping_desk_order_' . $order_id ) ) {
                wp_send_json_error( [ 'message' => __( 'Invalid nonce.', 'shipping-desk' ) ], 400 );
            }
            $order = wc_get_order( $order_id );
            if ( ! $order ) {
                wp_send_json_error( [ 'message' => __( 'Order not found.', 'shipping-desk' ) ], 404 );
            }
            $remote_id = $order->get_meta( $m['remote_id'] );
            if ( empty( $remote_id ) ) {
                wp_send_json_error( [ 'message' => __( 'Remote shipment ID missing.', 'shipping-desk' ) ], 400 );
            }
        }

        // Which provider owns this label. Orders shipped before the provider
        // setting existed carry no marker and are Veeqo's by definition.
        $provider = $this->plugin->normalize_provider( $order ? $order->get_meta( $m['provider'] ) : '', 'veeqo' );
        $mode     = '';

        if ( in_array( $provider, [ 'shippo', 'easypost' ], true ) ) {
            $mode = $order ? (string) $order->get_meta( $m['provider_mode'] ) : '';
            if ( ! in_array( $mode, [ 'test', 'live' ], true ) ) {
                // Marker incomplete (partial write): fall back to the active mode
                // rather than guessing production.
                $mode = $this->plugin->provider_mode( $provider );
            }
        }

        // Veeqo addresses a label by its remote shipment id; Shippo by the
        // transaction id and EasyPost by the shipment, both stored as the label id.
        $reference = in_array( $provider, [ 'shippo', 'easypost' ], true ) && $order
            ? (string) $order->get_meta( $m['label_id'] )
            : (string) $remote_id;

        return [
            'order'           => $order,
            'remote_id'       => $remote_id,
            'provider'        => $provider,
            'provider_mode'   => $mode,
            'label_reference' => $reference,
        ];
    }

    /**
     * Client that owns a stored label, plus the identifier that client needs.
     *
     * Routing by the stored marker is what keeps old labels actionable: a Veeqo
     * label bought last month must still be refunded through Veeqo after the
     * setting has been switched to Shippo.
     *
     * @param array $context Result of get_shipment_action_context().
     * @return array|WP_Error ['client' => provider client, 'reference' => label id].
     */
    protected function label_client( array $context ) {
        $provider = $context['provider'];
        $mode     = $context['provider_mode'];

        if ( 'shippo' === $provider && '' === $this->plugin->shippo_api_key( $mode ) ) {
            return new WP_Error(
                'shippo_key_missing',
                'live' === $mode
                    ? __( 'This label was bought with Shippo in Production mode, but no Production API key is set.', 'shipping-desk' )
                    : __( 'This label was bought with Shippo in Test mode, but no Test API key is set.', 'shipping-desk' )
            );
        }

        if ( 'easypost' === $provider && '' === $this->plugin->easypost_api_key( $mode ) ) {
            return new WP_Error(
                'easypost_key_missing',
                'live' === $mode
                    ? __( 'This label was bought with EasyPost in Production mode, but no Production API key is set.', 'shipping-desk' )
                    : __( 'This label was bought with EasyPost in Test mode, but no Test API key is set.', 'shipping-desk' )
            );
        }

        if ( '' === (string) $context['label_reference'] ) {
            return new WP_Error( 'label_reference_missing', __( 'This order has no stored label id.', 'shipping-desk' ) );
        }

        return [
            'client'    => $this->plugin->api( $provider, $mode ),
            'reference' => (string) $context['label_reference'],
        ];
    }

    public function shipping_desk_print_label() {
        $this->plugin->require_cap();
        $context = $this->get_shipment_action_context();
        $target  = $this->label_client( $context );
        if ( is_wp_error( $target ) ) {
            wp_send_json_error( [ 'message' => $target->get_error_message() ], 400 );
        }

        // Always request a fresh URL: Veeqo label URLs carry expiring tokens and
        // Shippo label URLs are signed with their own expiry.
        $label_url = $this->printable_label_url( $target );
        if ( is_wp_error( $label_url ) ) {
            // Say when waiting is the right answer, so the browser can retry itself rather
            // than asking the operator to click Print again.
            wp_send_json_error(
                [
                    'message'   => $label_url->get_error_message(),
                    'retryable' => in_array( $label_url->get_error_code(), [ 'easypost_label_missing', 'easypost_not_found', 'shippo_no_label' ], true ),
                ],
                500
            );
        }
        $label_url = Shipping_Desk_Helpers::absolute_url( $label_url );
        if ( empty( $label_url ) ) {
            wp_send_json_error( [ 'message' => __( 'The shipping provider did not return a label URL.', 'shipping-desk' ) ], 500 );
        }

        /*
         * A silent print: the row's Print button while a server mode is selected, or a bulk run,
         * which posts server_print because a browser popup cannot be opened once per row.
         *
         * print_node is the old name for the same flag and is still accepted, so a cached
         * admin.js cannot turn a bulk run into a row of blocked popups.
         */
        $forced  = ! empty( $_POST['server_print'] ) || ! empty( $_POST['print_node'] );
        $service = $forced ? $this->plugin->print_service_for_forced_print() : $this->plugin->print_service();

        if ( $forced && '' === $service ) {
            wp_send_json_error( [ 'message' => $this->plugin->print_service_none_message() ], 400 );
        }

        if ( '' !== $service ) {
            if ( ! $this->plugin->print_service_is_ready( $service ) ) {
                wp_send_json_error( [ 'message' => $this->plugin->print_service_message( $service ) ], 400 );
            }

            $title  = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : 'Shipping Label';
            $result = $this->print_label_server_side( $target, $title, $service, $label_url );

            if ( is_wp_error( $result ) ) {
                wp_send_json_error( [ 'message' => $result->get_error_message() ], 500 );
            }

            $this->record_print_notes( $context['order'], $result['service'], $result['transport'], $result['page_in'] );

            wp_send_json_success( [
                'print_job_id' => $result['print_job_id'],
                'service'      => $result['service'],
                'message'      => $this->print_sent_message( $result['service'] ),
            ] );
        }

        // Browser mode: return the *printable* file rather than the carrier's own. UPS
        // labels are 4x7 and FedEx labels are a US letter page, so a 4x6 printer fits
        // either and prints the label small; the endpoint serves the same 4x6 bytes
        // PrintNode gets. A provider that cannot produce bytes keeps its own URL.
        $print_url = '';
        if ( method_exists( $target['client'], 'get_printable_label_pdf' ) ) {
            $incoming     = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
            $is_lookup    = '' !== (string) $context['remote_id'] && wp_verify_nonce( $incoming, Shipping_Desk_Helpers::lookup_nonce_action( $context['remote_id'] ) );
            $context_id   = (int) ( $context['order'] ? $context['order']->get_id() : 0 );
            $print_args   = [ 'action' => 'shipping_desk_print_pdf' ];

            if ( $is_lookup ) {
                $print_args['remote_id'] = $context['remote_id'];
                $print_args['order_id']  = $context_id;
                $print_args['_wpnonce']  = wp_create_nonce( Shipping_Desk_Helpers::lookup_nonce_action( $context['remote_id'] ) );
            } elseif ( $context_id ) {
                $print_args['order_id'] = $context_id;
                $print_args['_wpnonce'] = wp_create_nonce( 'shipping_desk_order_' . $context_id );
            }

            if ( isset( $print_args['_wpnonce'] ) ) {
                $print_url = add_query_arg( $print_args, admin_url( 'admin-ajax.php' ) );
            }
        }

        wp_send_json_success( [
            'label_url' => $label_url,
            'print_url' => $print_url,
        ] );
    }

    /**
     * Whether a provider-supplied label URL is safe to redirect the browser to.
     *
     * HTTPS is required. A store can additionally restrict the hosts with the
     * `shipping_desk_label_redirect_hosts` filter; an empty list (the default) allows any
     * https host, which is what the carriers' own file stores use.
     *
     * @param string $url Provider-supplied label URL.
     * @return true|WP_Error True when the redirect may proceed.
     */
    protected function label_redirect_is_allowed( $url ) {
        $scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
        if ( 'https' !== $scheme ) {
            return new WP_Error(
                'shipping_desk_insecure_label_url',
                __( 'The provider returned a label link that is not https, so it was not opened.', 'shipping-desk' )
            );
        }

        $allowed = (array) apply_filters( 'shipping_desk_label_redirect_hosts', [] );
        if ( empty( $allowed ) ) {
            return true;
        }

        $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        foreach ( $allowed as $candidate ) {
            $candidate = strtolower( ltrim( trim( (string) $candidate ), '.' ) );
            if ( '' === $candidate ) {
                continue;
            }
            if ( $host === $candidate || '.' . $candidate === substr( $host, -1 * ( strlen( $candidate ) + 1 ) ) ) {
                return true;
            }
        }

        return new WP_Error(
            'shipping_desk_disallowed_label_host',
            __( 'The provider returned a label on a host this store does not allow, so it was not opened.', 'shipping-desk' )
        );
    }

    /**
     * Stream the label as a 4x6 PDF for browser printing.
     *
     * Opened in a new tab, so this is a GET with a nonce rather than an AJAX POST. It
     * returns the same bytes PrintNode receives — the carrier's label on a 4x6 page
     * box — because the carriers' own files are the wrong page size for a 4x6 printer:
     * UPS returns 4x7 and FedEx returns a US letter page with the label drawn inside.
     * With the page box at 4x6, "actual size" fills the stock and even the default
     * "fit to page" lands at 100%, since the page and the paper are the same size.
     *
     * A provider that cannot produce bytes (Shippo's file is already 4x6) is simply
     * redirected to, so printing never breaks over this.
     *
     * @return void
     */
    public function shipping_desk_print_pdf() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'shipping-desk' ), '', [ 'response' => 403 ] );
        }

        $context = $this->get_shipment_action_context();
        $target  = $this->label_client( $context );
        if ( is_wp_error( $target ) ) {
            wp_die( esc_html( $target->get_error_message() ), '', [ 'response' => 400 ] );
        }

        $bytes = '';
        if ( method_exists( $target['client'], 'get_printable_label_pdf' ) ) {
            $printable = $target['client']->get_printable_label_pdf( $target['reference'] );
            if ( is_array( $printable ) && ! empty( $printable['bytes'] ) ) {
                $bytes = (string) $printable['bytes'];
            }
        }

        if ( '' === $bytes ) {
            // No bytes: either the provider's file is already the right size, or the
            // download failed. Either way, hand the browser the carrier's own URL
            // instead of showing an error where a label was expected.
            $label_url = $this->printable_label_url( $target );
            if ( is_wp_error( $label_url ) || '' === trim( (string) $label_url ) ) {
                wp_die(
                    esc_html__( 'The shipping provider did not return a label.', 'shipping-desk' ),
                    '',
                    [ 'response' => 502 ]
                );
            }

            // This redirect target comes from the provider, so it is vetted before use:
            // https only, and a host the store allows (any https host by default).
            $redirect_ok = $this->label_redirect_is_allowed( (string) $label_url );
            if ( is_wp_error( $redirect_ok ) ) {
                wp_die( esc_html( $redirect_ok->get_error_message() ), '', [ 'response' => 502 ] );
            }

            wp_redirect( esc_url_raw( $label_url ) );
            exit;
        }

        $context_id = (int) ( $context['order'] ? $context['order']->get_id() : 0 );
        $filename   = $context_id ? 'label-' . $context_id . '.pdf' : 'label.pdf';

        nocache_headers();
        header( 'Content-Type: application/pdf' );
        header( 'Content-Disposition: inline; filename="' . $filename . '"' );
        header( 'Content-Length: ' . strlen( $bytes ) );
        echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF
        exit;
    }

    /**
     * Print several labels in one request (Bulk Print and the print leg of Buy + Print).
     *
     * Bytes for each label are acquired exactly as the single-label path acquires them. When the
     * store allows merging and at least two labels produced bytes, the PDFs are merged into one
     * multi-page document and submitted as ONE print job - which is the whole point: CloudPrint
     * pays a sizeable per-job start-up wait, and one job with N pages pays it once. Labels are
     * merged in chunks (`bulk_print_merge_max`, default 10) so an upload stays modest.
     *
     * Merging never decides whether a label prints. A document the merger refuses falls back to
     * one job per label, exactly as before; a label that could not be downloaded at all goes by
     * URL as before. And if a merged job was already submitted and the service returned an error,
     * the labels are NOT retried one by one - that could print twice.
     *
     * @return void
     */
    public function shipping_desk_print_labels() {
        $this->plugin->require_cap();
        $this->extend_time_limit();

        $nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
        $rows  = array();
        if ( isset( $_POST['rows_json'] ) ) {
            $decoded = json_decode( wp_unslash( $_POST['rows_json'] ), true );
            if ( is_array( $decoded ) ) {
                $rows = $decoded;
            }
        }

        // The bulk nonce, or any per-order nonce carried in the payload - the same rule bulk buy
        // accepts, so a cached script that sends only its row nonce keeps working.
        $nonce_valid = '' !== $nonce && wp_verify_nonce( $nonce, 'shipping_desk_bulk_buy' );
        if ( ! $nonce_valid && '' !== $nonce ) {
            foreach ( $rows as $row ) {
                if ( is_array( $row ) && ! empty( $row['order_id'] ) && wp_verify_nonce( $nonce, 'shipping_desk_order_' . (int) $row['order_id'] ) ) {
                    $nonce_valid = true;
                    break;
                }
            }
        }
        if ( ! $nonce_valid ) {
            wp_send_json_error( array( 'message' => __( 'Invalid nonce.', 'shipping-desk' ) ), 400 );
        }
        if ( empty( $rows ) ) {
            wp_send_json_error( array( 'message' => __( 'No labels to print.', 'shipping-desk' ) ), 400 );
        }

        $service = $this->plugin->print_service_for_forced_print();
        if ( '' === $service ) {
            wp_send_json_error( array( 'message' => $this->plugin->print_service_none_message() ), 400 );
        }
        if ( ! $this->plugin->print_service_is_ready( $service ) ) {
            wp_send_json_error( array( 'message' => $this->plugin->print_service_message( $service ) ), 400 );
        }

        $printed = 0;
        $failed  = 0;
        $errors  = array();
        $items   = array();

        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $order_id  = isset( $row['order_id'] ) ? (int) $row['order_id'] : 0;
            $remote_id = isset( $row['remote_id'] ) ? sanitize_text_field( (string) $row['remote_id'] ) : '';

            $context = $this->context_for_row( $order_id, $remote_id );
            if ( is_wp_error( $context ) ) {
                $failed++;
                $errors[] = 'Order #' . $order_id . ': ' . $context->get_error_message();
                continue;
            }

            $target = $this->label_client( $context );
            if ( is_wp_error( $target ) ) {
                $failed++;
                $errors[] = 'Order #' . $order_id . ': ' . $target->get_error_message();
                continue;
            }

            $label_url = $this->printable_label_url( $target );
            if ( is_wp_error( $label_url ) ) {
                $failed++;
                $errors[] = 'Order #' . $order_id . ': ' . $label_url->get_error_message();
                continue;
            }
            $label_url = Shipping_Desk_Helpers::absolute_url( $label_url );
            if ( '' === $label_url ) {
                $failed++;
                $errors[] = 'Order #' . $order_id . ': ' . __( 'The shipping provider did not return a label URL.', 'shipping-desk' );
                continue;
            }

            $resolved = $this->label_bytes( $target, $label_url );
            if ( is_wp_error( $resolved ) ) {
                $failed++;
                $errors[] = 'Order #' . $order_id . ': ' . $resolved->get_error_message();
                continue;
            }

            $items[] = array(
                'order_id'  => $order_id,
                'order'     => $context['order'],
                'target'    => $target,
                'label_url' => $label_url,
                'bytes'     => $resolved['bytes'],
                'pdf_url'   => $resolved['pdf_url'],
            );
        }

        /*
         * Byte-backed labels can be merged; URL-only labels (a failed download) cannot, and are
         * printed individually below, exactly as before merging existed. The source page is
         * checked before merging because the merged document's first page says nothing about the
         * other ones.
         */
        $merge_items = array();
        $url_items   = array();
        foreach ( $items as $item ) {
            if ( null !== $item['bytes'] ) {
                $this->record_print_notes( $item['order'], $service, 'bytes', $this->label_page_inches( $item['bytes'] ) );
                $merge_items[] = $item;
            } else {
                $url_items[] = $item;
            }
        }

        $chunks = array();
        if ( $this->plugin->bulk_print_merge_enabled() ) {
            $chunks = array_chunk( $merge_items, $this->plugin->bulk_print_merge_max() );
        } else {
            foreach ( $merge_items as $item ) {
                $chunks[] = array( $item );
            }
        }

        foreach ( $chunks as $chunk ) {
            if ( count( $chunk ) > 1 ) {
                $documents = array();
                $order_ids = array();
                foreach ( $chunk as $item ) {
                    $documents[] = $item['bytes'];
                    $order_ids[] = $item['order_id'];
                }

                if ( ! class_exists( 'Shipping_Desk_PDF_Merger' ) ) {
                    require_once __DIR__ . '/class-pdf-merger.php';
                }

                $merged = Shipping_Desk_PDF_Merger::merge( $documents );
                if ( is_string( $merged ) ) {
                    $reference = 'batch-' . implode( '-', $order_ids );
                    $result    = $this->submit_print_document( $service, 'Shipping Labels (' . count( $chunk ) . ')', $merged, '', $reference );

                    if ( is_wp_error( $result ) ) {
                        // The job was submitted and the service failed: never retry per label. A
                        // timeout may mean the merged document already printed.
                        foreach ( $chunk as $item ) {
                            $failed++;
                            $errors[] = 'Order #' . $item['order_id'] . ': ' . $result->get_error_message();
                        }
                    } else {
                        $printed += count( $chunk );
                    }
                    continue;
                }
                // Merging was refused before anything was sent: fall through to one job per label.
            }

            foreach ( $chunk as $item ) {
                $result = $this->submit_print_document( $service, 'Shipping Label', $item['bytes'], $item['pdf_url'], $item['target']['reference'] );
                if ( is_wp_error( $result ) ) {
                    $failed++;
                    $errors[] = 'Order #' . $item['order_id'] . ': ' . $result->get_error_message();
                } else {
                    $printed++;
                }
            }
        }

        foreach ( $url_items as $item ) {
            $result = $this->submit_print_document( $service, 'Shipping Label', null, $item['pdf_url'], $item['target']['reference'] );
            if ( is_wp_error( $result ) ) {
                $failed++;
                $errors[] = 'Order #' . $item['order_id'] . ': ' . $result->get_error_message();
            } else {
                $printed++;
                $this->record_print_notes( $item['order'], $service, $result['transport'], $result['page_in'] );
            }
        }

        wp_send_json_success( array(
            'printed' => $printed,
            'failed'  => $failed,
            'errors'  => $errors,
            'service' => $service,
        ) );
    }

    public function shipping_desk_refund_label() {
        $this->plugin->require_cap();
        $context = $this->get_shipment_action_context();
        $order   = $context['order'];
        $target  = $this->label_client( $context );
        if ( is_wp_error( $target ) ) {
            wp_send_json_error( [ 'message' => $target->get_error_message() ], 400 );
        }

        $result = $target['client']->refund_shipment( $target['reference'] );
        if ( is_wp_error( $result ) ) {
            // Shippo knows something the order does not — typically a refund started
            // in their dashboard. Record it so the button stops offering a refund
            // that cannot happen.
            if ( $order ) {
                $m     = Shipping_Desk_Helpers::meta_keys();
                $codes = [ 'shippo_already_refunded', 'shippo_refund_pending', 'easypost_already_refunded', 'easypost_refund_pending' ];
                if ( in_array( $result->get_error_code(), $codes, true ) ) {
                    $order->update_meta_data( $m['refunded'], 1 );
                    $order->save();
                    // The provider says the label is already void, so the number is dead
                    // here too — otherwise it would sit beside the replacement's.
                    $this->plugin->labels()->remove_dead_tracking( $order, (string) $order->get_meta( $m['tracking'] ) );
                }
            }
            wp_send_json_error( [ 'message' => $result->get_error_message() ], 500 );
        }

        if ( $order ) {
            $m = Shipping_Desk_Helpers::meta_keys();
            $order->update_meta_data( $m['refunded'], 1 );
            $order->save();
            // The carrier has given the money back, so the recorded cost goes too:
            // an empty value tells BrikPanel to fall back to what was charged.
            $this->plugin->labels()->clear_shipping_cost( $order );
            $order->add_order_note(
                'shippo' === $context['provider']
                    ? __( 'Shippo label refund requested.', 'shipping-desk' )
                    : ( 'easypost' === $context['provider']
                        ? __( 'EasyPost label refund requested.', 'shipping-desk' )
                        : __( 'Veeqo shipping label refunded/cancelled.', 'shipping-desk' ) )
            );
            // The label is void, so its number comes off the order as well: left there it
            // would sit beside the replacement's number in the next shipment email. After
            // the refund note, so the timeline reads refund, then removal.
            $this->plugin->labels()->remove_dead_tracking( $order, (string) $order->get_meta( $m['tracking'] ) );
        }

        wp_send_json_success( [ 'refunded' => true ] );
    }

    public function shipping_desk_reset_shipping() {
        $order_id = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;
        $order    = $this->plugin->authorized_order( $order_id, 'shipping_desk_order_' . $order_id );
        // Read the dead label's number before the meta goes: after the reset there is
        // nothing left to match a tracking item against.
        $m        = Shipping_Desk_Helpers::meta_keys();
        $tracking = (string) $order->get_meta( $m['tracking'] );
        $refunded = (bool) $order->get_meta( $m['refunded'] );
        Shipping_Desk_Helpers::clear_shipping_meta( $order );
        // Reset means start over, so the cached address check goes too. Without
        // this a re-test of the same address is answered from a twelve-hour-old
        // transient and never reaches Shippo.
        $this->plugin->quote_store()->clear_address_validation_cache( $order_id );
        $this->plugin->quote_store()->delete_quote_record( $order_id );
        $order->add_order_note( __( 'Shipping Desk: shipping state reset  -  a new label can now be purchased.', 'shipping-desk' ) );
        // A reset on a live label leaves its tracking alone: that parcel may still be
        // moving. Only a refunded label's number is dead enough to remove, and by then
        // the refund has normally taken it already — forget() then finds nothing.
        if ( $refunded && '' !== $tracking ) {
            $this->plugin->labels()->remove_dead_tracking( $order, $tracking );
        }
        wp_send_json_success( [ 'reset' => true ] );
    }

    public function shipping_desk_printnode_print_label() {
        $this->plugin->require_cap();
        $context = $this->get_shipment_action_context();
        $target  = $this->label_client( $context );
        if ( is_wp_error( $target ) ) {
            wp_send_json_error( [ 'message' => $target->get_error_message() ], 400 );
        }

        $label_url = $this->printable_label_url( $target );
        if ( is_wp_error( $label_url ) ) {
            // Say when waiting is the right answer, so the browser can retry itself rather
            // than asking the operator to click Print again.
            wp_send_json_error(
                [
                    'message'   => $label_url->get_error_message(),
                    'retryable' => in_array( $label_url->get_error_code(), [ 'easypost_label_missing', 'easypost_not_found', 'shippo_no_label' ], true ),
                ],
                500
            );
        }
        $label_url = Shipping_Desk_Helpers::absolute_url( $label_url );
        if ( empty( $label_url ) ) {
            wp_send_json_error( [ 'message' => __( 'The shipping provider did not return a label URL.', 'shipping-desk' ) ], 500 );
        }

        // The action names PrintNode, so it stays PrintNode whatever the mode says: it is the
        // explicit "send this one to PrintNode" call.
        if ( ! $this->plugin->print_service_is_ready( 'printnode' ) ) {
            wp_send_json_error( [ 'message' => $this->plugin->print_service_message( 'printnode' ) ], 400 );
        }

        $title  = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : 'Shipping Label';
        $result = $this->print_label_server_side( $target, $title, 'printnode', $label_url );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ], 500 );
        }

        wp_send_json_success( [
            'print_job_id' => $result['print_job_id'],
            'service'      => $result['service'],
            'message'      => $this->print_sent_message( 'printnode' ),
        ] );
    }

    /* -- Sending a job to a printer -------------------------------------------- */

    /**
     * Acquire the printable PDF bytes for a label, or null when only a URL is available.
     *
     * Bytes are preferred for both services. A client that can hand back the label PDF has
     * already produced the 4x6 files that print correctly - EasyPost's UPS label arrives on a
     * 4x7 page that is a 4x6 label plus a blank inch, and the client crops the page box - and a
     * job CloudPrint does not have to fetch cannot fail to fetch. A provider whose label exists
     * only as a URL is downloaded here; a failed download is not an error, because the URL is
     * still there to fall back on.
     *
     * @param array  $target    Client and reference from label_client().
     * @param string $label_url Already-resolved fallback URL.
     * @return array|WP_Error   ['bytes' => ?string, 'pdf_url' => string]
     */
    protected function label_bytes( array $target, $label_url ) {
        $bytes = null;

        if ( method_exists( $target['client'], 'get_printable_label_pdf' ) ) {
            $printable = $target['client']->get_printable_label_pdf( $target['reference'] );
            if ( is_array( $printable ) && ! empty( $printable['bytes'] ) ) {
                $bytes = (string) $printable['bytes'];
            }
        }

        $pdf_url = (string) $label_url;
        if ( method_exists( $target['client'], 'get_label_pdf_url' ) ) {
            $candidate = $target['client']->get_label_pdf_url( $target['reference'] );
            if ( is_wp_error( $candidate ) ) {
                return $candidate;
            }
            $candidate = Shipping_Desk_Helpers::absolute_url( $candidate );
            if ( '' !== $candidate ) {
                $pdf_url = $candidate;
            }
        }

        /*
         * A provider that hands back no bytes (Shippo, Veeqo) is downloaded rather than handed to
         * CloudPrint as a URL. This is the difference observed on a real store: a 4x6 label sent
         * by URL was rendered against the printer's profile - a 4x4 default, so two inches were
         * cut off - while the very same format uploaded as bytes printed correctly. PrintNode
         * prints the URL fine, so the document is not the problem; the transport is.
         *
         * A failed download is not an error: the URL is still there to fall back on.
         */
        if ( null === $bytes && '' !== $pdf_url ) {
            $downloaded = $this->download_label_pdf( $pdf_url );
            if ( null !== $downloaded ) {
                $bytes = $downloaded;
            }
        }

        return [
            'bytes'   => $bytes,
            'pdf_url' => $pdf_url,
        ];
    }

    /**
     * Submit one print job to the resolved service.
     *
     * The single service branch lives here: the single-label path, a batch run's merged job and
     * its per-label fallback all reach CloudPrint or PrintNode through this one method, so the
     * media pin, document preparation, the 413 fallback and the idempotency key cannot drift
     * between paths.
     *
     * @param string      $service   'printnode' or 'cloudprint'; already known to be ready.
     * @param string      $title     Job title.
     * @param string|null $bytes     PDF bytes, or null when the label is only a URL.
     * @param string      $pdf_url   URL of the label PDF ('' when there is none, e.g. merged bytes).
     * @param string      $reference Label or batch reference used in the idempotency key.
     * @return array|WP_Error ['service' => string, 'print_job_id' => string, 'page_in' => ..., 'transport' => string]
     */
    protected function submit_print_document( $service, $title, $bytes, $pdf_url, $reference ) {
        /*
         * Which route the label actually took. This is the one thing about a print that varies from
         * job to job - a download that failed sends the same label down the URL route, which is the
         * route that clips on a printer whose paper does not match - and it is invisible unless it
         * is recorded.
         */
        $transport = null === $bytes ? 'url' : 'bytes';

        if ( 'cloudprint' === $service ) {
            $printer_id = $this->plugin->cloudprint_printer_id();
            $key        = $this->print_job_key( $service, $reference );
            $options    = [
                'idempotency_key' => $key,
                'request_id'      => $key,
            ];

            /*
             * A thermal printer's own default media is whatever its Windows queue was last set
             * to, and the agent reports that as the printer's profile: one store's showed
             * 101.6 x 101.6 mm - a 4x4 square - on a 4x6 label printer. Left to that default a
             * 4x6 document is clipped to the square, so every job states the stock it needs.
             * A store running a different label size changes this with the filter.
             */
            $media = (array) apply_filters( 'shipping_desk_cloudprint_media_mm', [ 'width' => 101.6, 'height' => 152.4 ] );

            if ( isset( $media['width'], $media['height'] ) && is_numeric( $media['width'] ) && is_numeric( $media['height'] ) ) {
                $options['media_width_mm']  = (float) $media['width'];
                $options['media_height_mm'] = (float) $media['height'];
            }

            /*
             * The document is sent at its own size. That is the combination proven on the store
             * that reported this: a 4x6 label uploaded at its own size prints, a label CloudPrint
             * fetched by URL does not, and asking for "fit" made a Mac agent shrink a 4x6 label
             * onto its 4x4 default media instead of filling it. Only the URL fallback is fitted,
             * because nothing about a page we have not seen is ours to trust.
             */
            $url_options = array_merge( $options, [ 'scale_mode' => 'fit' ] );

            if ( null !== $bytes ) {
                $result = $this->plugin->cloudprint()->send_pdf_base64( $printer_id, $title, $bytes, $options );

                /*
                 * 413 is the one failure another transport can fix, and it is unambiguous: nothing
                 * was queued, so asking again by URL cannot print twice. The key must change with
                 * the payload, or CloudPrint answers 409 to a different body under the same key.
                 */
                if ( is_wp_error( $result ) && 413 === $this->error_status( $result ) && '' !== $pdf_url ) {
                    $url_options['idempotency_key'] = substr( $key . '-url', 0, 128 );
                    $result                         = $this->plugin->cloudprint()->send_pdf_url( $printer_id, $title, $pdf_url, $url_options );
                }
            } else {
                $result = $this->plugin->cloudprint()->send_pdf_url( $printer_id, $title, $pdf_url, $url_options );
            }
        } else {
            $printer_id = (int) get_option( 'shipping_desk_printnode_printer_id', 0 );

            $result = null !== $bytes
                ? $this->plugin->printnode()->send_print_job( $printer_id, $title, 'pdf_base64', base64_encode( $bytes ), 'Shipping Desk' )
                : $this->plugin->printnode()->send_print_job( $printer_id, $title, 'pdf_uri', $pdf_url, 'Shipping Desk' );
        }

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return [
            'service'      => $service,
            'print_job_id' => 'cloudprint' === $service
                ? ( isset( $result['print_job_id'] ) ? (string) $result['print_job_id'] : '' )
                : ( isset( $result['id'] ) ? (string) $result['id'] : '' ),
            'page_in'      => $this->label_page_inches( $bytes ),
            'transport'    => $transport,
        ];
    }

    /**
     * Send one label to a server print service (the single-label paths).
     *
     * @param array  $target    Client and reference from label_client().
     * @param string $title     Job title.
     * @param string $service   'printnode' or 'cloudprint'; already known to be ready.
     * @param string $label_url Already-resolved fallback URL.
     * @return array|WP_Error   ['service' => string, 'print_job_id' => string]
     */
    protected function print_label_server_side( array $target, $title, $service, $label_url ) {
        $resolved = $this->label_bytes( $target, $label_url );
        if ( is_wp_error( $resolved ) ) {
            return $resolved;
        }

        return $this->submit_print_document( $service, $title, $resolved['bytes'], $resolved['pdf_url'], $target['reference'] );
    }

    /**
     * Write the per-order notes a print produces.
     *
     * A page that is not the 4 x 6 the printer is loaded with is the one thing a clipped label
     * never mentions, so a non-4x6 page is recorded on the order. A CloudPrint job that had to go
     * by link is the one route that prints clipped on a printer whose paper does not match, so it
     * is recorded too. Shared by the single-label path and the batch endpoint, so both say the
     * same thing about the same print.
     *
     * @param WC_Order|null $order     Order the label belongs to.
     * @param string        $service   Print service.
     * @param string        $transport 'bytes' or 'url'.
     * @param array|null    $page_in   First page size in inches, or null.
     * @return void
     */
    protected function record_print_notes( $order, $service, $transport, $page_in ) {
        if ( ! $order ) {
            return;
        }

        if ( is_array( $page_in ) ) {
            if ( abs( 4.0 - $page_in[0] ) > 0.05 || abs( 6.0 - $page_in[1] ) > 0.05 ) {
                $order->add_order_note(
                    sprintf(
                        /* translators: 1: page width in inches, 2: page height in inches, 3: service name */
                        __( 'Shipping Desk: %3$s received a %1$s x %2$s in page, which is not 4 x 6. A printer loaded with 4 x 6 labels may clip it.', 'shipping-desk' ),
                        number_format_i18n( $page_in[0], 2 ),
                        number_format_i18n( $page_in[1], 2 ),
                        'cloudprint' === $service ? 'CloudPrint' : 'PrintNode'
                    )
                );
            }
        }

        if ( 'cloudprint' === $service && 'url' === $transport ) {
            $order->add_order_note(
                __( 'Shipping Desk: the label file could not be downloaded, so CloudPrint was given the link instead. On a printer whose paper does not match the label size, that can print clipped.', 'shipping-desk' )
            );
        }
    }

    /**
     * Resolve which provider and reference a row's label belongs to.
     *
     * The same provider/mode/reference rules as get_shipment_action_context(), but reading the
     * order given rather than $_REQUEST, and returning an error for the batch summary instead of
     * ending the request: one bad row must not stop the rest of the batch.
     *
     * @param int    $order_id  Order id from the row.
     * @param string $remote_id Remote shipment id supplied by the row, when present.
     * @return array|WP_Error Same shape as get_shipment_action_context().
     */
    protected function context_for_row( $order_id, $remote_id ) {
        $m     = Shipping_Desk_Helpers::meta_keys();
        $order = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            return new WP_Error( 'order_not_found', __( 'Order not found.', 'shipping-desk' ) );
        }
        if ( '' === (string) $remote_id ) {
            $remote_id = (string) $order->get_meta( $m['remote_id'] );
        }
        if ( '' === (string) $remote_id ) {
            return new WP_Error( 'remote_id_missing', __( 'Remote shipment ID missing.', 'shipping-desk' ) );
        }

        // Which provider owns this label. Orders shipped before the provider setting existed
        // carry no marker and are Veeqo's by definition.
        $provider = $this->plugin->normalize_provider( (string) $order->get_meta( $m['provider'] ), 'veeqo' );
        $mode     = '';
        if ( in_array( $provider, [ 'shippo', 'easypost' ], true ) ) {
            $mode = (string) $order->get_meta( $m['provider_mode'] );
            if ( ! in_array( $mode, [ 'test', 'live' ], true ) ) {
                $mode = $this->plugin->provider_mode( $provider );
            }
        }
        $reference = in_array( $provider, [ 'shippo', 'easypost' ], true )
            ? (string) $order->get_meta( $m['label_id'] )
            : (string) $remote_id;

        return [
            'order'           => $order,
            'remote_id'       => (string) $remote_id,
            'provider'        => $provider,
            'provider_mode'   => $mode,
            'label_reference' => $reference,
        ];
    }

    /**
     * Give a multi-label print request more time than PHP's default.
     *
     * A batch acquires each label's PDF one after another (provider fetch, then a download for
     * Shippo/Veeqo), so it can outlast the default execution window on a slow provider.
     *
     * @return void
     */
    protected function extend_time_limit() {
        @set_time_limit( 180 );
    }

    /**
     * Download a label PDF so it can be uploaded instead of linked.
     *
     * Null, not a WP_Error, on any failure: the caller falls back to handing CloudPrint the URL,
     * and printing must not break because our own download did.
     *
     * @param string $url Absolute label URL.
     * @return string|null PDF bytes, or null.
     */
    protected function download_label_pdf( $url ) {
        $url    = trim( (string) $url );
        $scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

        if ( '' === $url || 'https' !== $scheme ) {
            return null;
        }

        /*
         * Two attempts. A signed carrier URL that timed out once normally answers the second time,
         * and this retry is what stops one network blip pushing the label onto the URL route - the
         * route that prints clipped on a printer whose paper does not match. A 4xx is not retried:
         * the URL is the problem and asking again will not help.
         */
        for ( $attempt = 0; $attempt < 2; $attempt++ ) {
            $response = wp_remote_get(
                $url,
                [
                    'headers' => [ 'Accept' => 'application/pdf' ],
                    'timeout' => 20,
                ]
            );

            if ( is_wp_error( $response ) ) {
                continue;
            }

            $code = (int) wp_remote_retrieve_response_code( $response );
            $body = (string) wp_remote_retrieve_body( $response );

            // A PDF reader tolerates leading whitespace before %PDF; so does this.
            if ( $code >= 200 && $code < 300 && 0 === strpos( ltrim( $body ), '%PDF' ) ) {
                return $body;
            }

            if ( $code >= 400 && $code < 500 ) {
                return null;
            }
        }

        return null;
    }

    /**
     * The first page's size in inches, or null when it cannot be read.
     *
     * A clipped label never says why. This is what lets the order say "the page CloudPrint got
     * was 4.17 x 7.00 in, not 4 x 6" - which is either the explanation or the proof that the
     * document was right and the printer is doing something else.
     *
     * @param string|null $bytes PDF bytes.
     * @return array|null [ width, height ] in inches.
     */
    protected function label_page_inches( $bytes ) {
        if ( ! is_string( $bytes ) || 0 !== strpos( $bytes, '%PDF' ) ) {
            return null;
        }

        // A CropBox takes precedence over the MediaBox, and a page with one is not a shape this
        // reads correctly - so say nothing rather than something wrong.
        if ( false !== strpos( $bytes, '/CropBox' ) ) {
            return null;
        }

        if ( ! preg_match( '#/MediaBox\s*\[\s*(-?[\d.]+)\s+(-?[\d.]+)\s+(-?[\d.]+)\s+(-?[\d.]+)\s*\]#', $bytes, $m ) ) {
            return null;
        }

        $width  = (float) $m[3] - (float) $m[1];
        $height = (float) $m[4] - (float) $m[2];

        if ( $width <= 0 || $height <= 0 ) {
            return null;
        }

        return [ round( $width / 72, 2 ), round( $height / 72, 2 ) ];
    }

    /**
     * A fresh key for one print request.
     *
     * Unique per request, so clicking Print again is a reprint; computed once and reused, so a
     * retry inside this request returns the original job instead of printing twice. CloudPrint
     * caps the header at 128 characters.
     *
     * @param string $service   Print service.
     * @param string $reference Label id, so support can tell which label a job was for.
     * @return string
     */
    protected function print_job_key( $service, $reference ) {
        return substr(
            sprintf(
                'shipping-desk-%s-%s-%s-%s',
                $service,
                substr( sha1( (string) $reference ), 0, 12 ),
                gmdate( 'YmdHis' ),
                wp_rand( 100, 999 )
            ),
            0,
            128
        );
    }

    /**
     * The HTTP status a client attached to its WP_Error, or 0.
     *
     * @param WP_Error $error Client failure.
     * @return int
     */
    protected function error_status( WP_Error $error ) {
        $data = $error->get_error_data();

        return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
    }

    /**
     * What the operator is told once a job is accepted.
     *
     * @param string $service Print service.
     * @return string
     */
    protected function print_sent_message( $service ) {
        return 'cloudprint' === $service
            ? __( 'Label sent to CloudPrint.', 'shipping-desk' )
            : __( 'Label sent to PrintNode.', 'shipping-desk' );
    }
}
