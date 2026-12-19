<?php
/**
 * Merge label PDFs into one multi-page PDF.
 *
 * Bulk Print used to submit one print job per label, and every job pays the service's own
 * startup wait before paper moves. Neither CloudPrint nor PrintNode accepts several documents in
 * one job, so the only way to collapse N waits into one is to send a single document with N
 * pages - which is what this produces.
 *
 * This is deliberately a small classic-PDF page copier, not a general PDF library:
 *
 * - Pages keep their own MediaBox (and an inherited one is materialised onto the page).
 * - Streams are copied byte for byte with their existing filters - nothing is decompressed,
 *   re-encoded or re-drawn, so the ink cannot change.
 * - A document that uses anything this does not handle - encryption, object streams (PDF 1.5
 *   `/ObjStm`), cross-reference streams (`/Type /XRef`), a broken xref, a missing referenced
 *   object - is refused with a WP_Error. The caller then prints the labels individually, which
 *   is exactly what it did before merging existed. Refusing is always safe; a corrupt merge is
 *   not.
 *
 * The new document is built from scratch (fresh catalog, fresh page tree, fresh classic xref), so
 * it cannot inherit oddities from the source catalogs. Every reference in a copied object is
 * rewritten to the new object number, and the output is sanity-checked before it is returned.
 */
class Shipping_Desk_PDF_Merger {

    const MAX_OBJECTS = 50000;
    const MAX_PAGES   = 200;
    const MAX_DEPTH   = 64;

    /**
     * Merge documents in the order given.
     *
     * @param string[] $documents PDF bytes; each may hold one or more pages.
     * @return string|WP_Error Merged PDF bytes, or an error when a document cannot be merged safely.
     */
    public static function merge( array $documents ) {
        $documents = array_values( $documents );

        if ( empty( $documents ) ) {
            return new WP_Error( 'pdf_merge_empty', __( 'There was nothing to merge.', 'shipping-desk' ) );
        }

        /*
         * Object 1 is the new catalog and object 2 the new page tree. Reserving them up front
         * lets every page carry /Parent 2 0 R while the copies are still being made.
         */
        $state = array(
            'objects' => array( 1 => '<< /Type /Catalog /Pages 2 0 R >>' ),
            'next'    => 3,
            'pages'   => 0,
        );

        $kids = array();

        foreach ( $documents as $bytes ) {
            $doc = self::parse_document( $bytes );
            if ( is_wp_error( $doc ) ) {
                return $doc;
            }

            $pages = self::collect_pages( $doc );
            if ( is_wp_error( $pages ) ) {
                return $pages;
            }

            foreach ( $pages as $page ) {
                $new = self::copy_page( $doc, $page, $state );
                if ( is_wp_error( $new ) ) {
                    return $new;
                }

                $kids[] = $new;
                $state['pages']++;

                if ( $state['pages'] > self::MAX_PAGES ) {
                    return new WP_Error( 'pdf_merge_too_large', __( 'The combined document has too many pages to merge.', 'shipping-desk' ) );
                }
            }
        }

        if ( empty( $kids ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'No pages were found to merge.', 'shipping-desk' ) );
        }

        $kids_text = array();
        foreach ( $kids as $kid ) {
            $kids_text[] = $kid . ' 0 R';
        }
        $state['objects'][2] = '<< /Type /Pages /Kids [ ' . implode( ' ', $kids_text ) . ' ] /Count ' . count( $kids ) . ' >>';

        $output = self::serialize( $state['objects'] );
        if ( null === $output ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The merged PDF could not be assembled.', 'shipping-desk' ) );
        }

        if ( ! self::output_is_valid( $output, count( $kids ) ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The merged PDF failed its own check.', 'shipping-desk' ) );
        }

        return $output;
    }

    /* -- Reading a source document --------------------------------------------- */

    /**
     * Parse one source PDF into the pieces the copier needs.
     *
     * @param string $bytes PDF bytes.
     * @return array|WP_Error Document description, or a refusal.
     */
    protected static function parse_document( $bytes ) {
        if ( ! is_string( $bytes ) || strlen( $bytes ) < 16 || 0 !== strpos( $bytes, '%PDF' ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The document is not a PDF.', 'shipping-desk' ) );
        }

        /*
         * Refuse the structures this deliberately does not implement, before trying to read them.
         * A false positive in a string only sends that batch down the per-label path; a blind
         * attempt at an object stream would produce a corrupt file.
         */
        if ( preg_match( '#/Encrypt\b#', $bytes ) ) {
            return new WP_Error( 'pdf_merge_unsupported', __( 'The PDF is encrypted, so it was not merged.', 'shipping-desk' ) );
        }
        if ( preg_match( '#/ObjStm\b#', $bytes ) || preg_match( '#/Type\s*/XRef\b#', $bytes ) ) {
            return new WP_Error( 'pdf_merge_unsupported', __( 'The PDF uses compressed object or cross-reference streams, so it was not merged.', 'shipping-desk' ) );
        }

        if ( ! preg_match_all( '#startxref\s+(\d+)#', $bytes, $matches ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF has no startxref, so it was not merged.', 'shipping-desk' ) );
        }

        $startxref = (int) end( $matches[1] );
        $length    = strlen( $bytes );
        if ( $startxref < 0 || $startxref >= $length ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF startxref points outside the file.', 'shipping-desk' ) );
        }

        if ( 0 !== strpos( substr( $bytes, $startxref, 4 ), 'xref' ) ) {
            // Tolerate a few bytes of whitespace before the keyword, adjusting the offset.
            $head = substr( $bytes, $startxref, 32 );
            if ( ! preg_match( '/^(\s*)xref/', $head, $lead ) ) {
                return new WP_Error( 'pdf_merge_invalid', __( 'The PDF startxref does not point at an xref table.', 'shipping-desk' ) );
            }
            $startxref += strlen( $lead[1] );
        }

        $entries = array();
        $root    = null;
        $offset  = $startxref;
        $seen    = array();

        // Newest xref section first; /Prev fills in anything it does not name.
        for ( $guard = 0; $guard < 64 && null !== $offset; $guard++ ) {
            if ( isset( $seen[ $offset ] ) ) {
                break;
            }
            $seen[ $offset ] = true;

            $prev = self::parse_xref_section( $bytes, $offset, $entries, $root );
            if ( is_wp_error( $prev ) ) {
                return $prev;
            }
            $offset = $prev;
        }

        if ( null === $root ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF has no root catalog, so it was not merged.', 'shipping-desk' ) );
        }

        $offsets = array();
        foreach ( $entries as $entry ) {
            $offsets[] = (int) $entry['offset'];
        }
        $offsets = array_values( array_unique( $offsets ) );
        sort( $offsets );

        $doc = array(
            'bytes'     => $bytes,
            'entries'   => $entries,
            'offsets'   => $offsets,
            'boundary'  => $startxref,
            'root'      => (int) $root,
            'map'       => array(),
            'protected' => array(),
            'pages_obj' => 0,
        );

        $catalog = self::object_body( $doc, (int) $root );
        if ( is_wp_error( $catalog ) ) {
            return $catalog;
        }
        if ( ! preg_match( '#/Pages\s+(\d+)\s+\d+\s+R#', $catalog, $pm ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF catalog has no page tree, so it was not merged.', 'shipping-desk' ) );
        }

        $doc['pages_obj']                    = (int) $pm[1];
        $doc['protected'][ (int) $root ]     = true;
        $doc['protected'][ (int) $pm[1] ]    = true;

        return $doc;
    }

    /**
     * Read one classic xref section (and its trailer).
     *
     * @param string $bytes   Whole PDF file.
     * @param int    $offset  Offset of `xref`.
     * @param array  $entries Collected entries, by object number; newer entries win.
     * @param mixed  $root    Out: catalog object number, when found.
     * @return int|null|WP_Error Previous xref offset, null at the end, or a refusal.
     */
    protected static function parse_xref_section( $bytes, $offset, array &$entries, &$root ) {
        $length = strlen( $bytes );

        if ( 0 !== strpos( substr( $bytes, $offset, 4 ), 'xref' ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF xref section is not a classic table.', 'shipping-desk' ) );
        }

        $cursor  = $offset + 4;
        $trailer = null;

        for ( $guard = 0; $guard < 100000; $guard++ ) {
            while ( $cursor < $length && false !== strpos( "\r\n \t", $bytes[ $cursor ] ) ) {
                $cursor++;
            }
            if ( $cursor >= $length ) {
                return new WP_Error( 'pdf_merge_invalid', __( 'The PDF xref section ends unexpectedly.', 'shipping-desk' ) );
            }

            if ( 0 === strpos( substr( $bytes, $cursor, 7 ), 'trailer' ) ) {
                $dict_at = strpos( $bytes, '<<', $cursor );
                if ( false === $dict_at ) {
                    return new WP_Error( 'pdf_merge_invalid', __( 'The PDF trailer is not a dictionary.', 'shipping-desk' ) );
                }
                $dict_end = self::dict_end( $bytes, $dict_at );
                if ( null === $dict_end ) {
                    return new WP_Error( 'pdf_merge_invalid', __( 'The PDF trailer dictionary is not closed.', 'shipping-desk' ) );
                }
                $trailer = substr( $bytes, $dict_at, $dict_end - $dict_at );
                break;
            }

            if ( ! preg_match( '/\G(\d+)\s+(\d+)\s*/', $bytes, $head, 0, $cursor ) ) {
                return new WP_Error( 'pdf_merge_invalid', __( 'The PDF xref subsection header could not be read.', 'shipping-desk' ) );
            }

            $first = (int) $head[1];
            $count = (int) $head[2];
            $cursor += strlen( $head[0] );

            if ( $count > self::MAX_OBJECTS ) {
                return new WP_Error( 'pdf_merge_too_large', __( 'The PDF has too many objects to merge.', 'shipping-desk' ) );
            }

            for ( $i = 0; $i < $count; $i++ ) {
                if ( ! preg_match( '/\G\s*(\d{1,10})\s+(\d{1,5})\s+([nf])\s*/', $bytes, $entry, 0, $cursor ) ) {
                    return new WP_Error( 'pdf_merge_invalid', __( 'The PDF xref table could not be read.', 'shipping-desk' ) );
                }
                $cursor += strlen( $entry[0] );

                if ( 'n' === $entry[3] ) {
                    $number = $first + $i;
                    if ( ! isset( $entries[ $number ] ) ) {
                        $entries[ $number ] = array(
                            'offset' => (int) $entry[1],
                            'gen'    => (int) $entry[2],
                        );
                    }
                }
            }
        }

        if ( null === $trailer ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF has no trailer, so it was not merged.', 'shipping-desk' ) );
        }

        if ( preg_match( '#/Encrypt\b#', $trailer ) ) {
            return new WP_Error( 'pdf_merge_unsupported', __( 'The PDF is encrypted, so it was not merged.', 'shipping-desk' ) );
        }

        if ( null === $root && preg_match( '#/Root\s+(\d+)\s+\d+\s+R#', $trailer, $rm ) ) {
            $root = (int) $rm[1];
        }

        if ( preg_match( '#/Prev\s+(\d+)#', $trailer, $pm ) ) {
            return (int) $pm[1];
        }

        return null;
    }

    /**
     * The body of one indirect object, without its `N G obj` header and trailing `endobj`.
     *
     * The chunk is bounded by the next object's offset, so a binary stream cannot be cut short
     * by an `endobj` that happens to appear inside its bytes: the last one is the real one.
     *
     * @param array $doc  Parsed document.
     * @param int   $num  Object number.
     * @return string|WP_Error
     */
    protected static function object_body( array $doc, $num ) {
        if ( ! isset( $doc['entries'][ $num ] ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF references an object that is missing, so it was not merged.', 'shipping-desk' ) );
        }

        $offset = (int) $doc['entries'][ $num ]['offset'];
        $length = strlen( $doc['bytes'] );
        if ( $offset < 0 || $offset >= $length ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF has an object offset outside the file.', 'shipping-desk' ) );
        }

        $end = $doc['boundary'];
        foreach ( $doc['offsets'] as $candidate ) {
            if ( $candidate > $offset ) {
                $end = $candidate;
                break;
            }
        }
        if ( $end <= $offset ) {
            $end = $length;
        }

        $chunk = substr( $doc['bytes'], $offset, $end - $offset );

        if ( ! preg_match( '/^\s*(\d+)\s+(\d+)\s+obj\b/', $chunk, $m ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF has an object that does not start with an object header.', 'shipping-desk' ) );
        }
        if ( (int) $m[1] !== (int) $num ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF xref offset does not point at the object it names.', 'shipping-desk' ) );
        }

        $body_start = strlen( $m[0] );
        $endobj     = strrpos( $chunk, 'endobj' );
        if ( false === $endobj || $endobj < $body_start ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF has an object with no endobj.', 'shipping-desk' ) );
        }

        return substr( $chunk, $body_start, $endobj - $body_start );
    }

    /* -- Walking the page tree -------------------------------------------------- */

    /**
     * Every page in the document, in tree order, with the attributes it inherits.
     *
     * @param array $doc Parsed document, updated to protect its page-tree nodes.
     * @return array|WP_Error List of [ 'obj' => int, 'inherited' => array ].
     */
    protected static function collect_pages( array &$doc ) {
        $pages     = array();
        $visited   = array();
        $inherited = array(
            'MediaBox'  => null,
            'Resources' => null,
            'Rotate'    => null,
        );

        $result = self::walk_pages( $doc, $doc['pages_obj'], $inherited, 0, $visited, $pages );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        if ( empty( $pages ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF has no pages, so it was not merged.', 'shipping-desk' ) );
        }

        return $pages;
    }

    /**
     * Recurse through a page tree node.
     *
     * @param array $doc       Parsed document.
     * @param int   $num       Node object number.
     * @param array $inherited Child attributes accumulated from ancestors.
     * @param int   $depth     Recursion depth.
     * @param array $visited   Objects already entered, to stop a cycle.
     * @param array $pages     Out: collected pages.
     * @return true|WP_Error
     */
    protected static function walk_pages( array &$doc, $num, array $inherited, $depth, array &$visited, array &$pages ) {
        if ( $depth > self::MAX_DEPTH ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF page tree is too deep, so it was not merged.', 'shipping-desk' ) );
        }
        if ( isset( $visited[ $num ] ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'The PDF page tree contains a cycle, so it was not merged.', 'shipping-desk' ) );
        }
        $visited[ $num ] = true;

        $body = self::object_body( $doc, $num );
        if ( is_wp_error( $body ) ) {
            return $body;
        }

        foreach ( array( 'MediaBox', 'Resources', 'Rotate' ) as $attr ) {
            $raw = self::attr_raw( $body, $attr );
            if ( null !== $raw ) {
                $inherited[ $attr ] = $raw;
            }
        }

        if ( preg_match( '#/Type\s*/Pages\b#', $body ) ) {
            $doc['protected'][ $num ] = true;

            if ( ! preg_match( '#/Kids\s*\[(.*?)\]#s', $body, $kids ) ) {
                return new WP_Error( 'pdf_merge_invalid', __( 'A PDF page tree node has no Kids array, so it was not merged.', 'shipping-desk' ) );
            }
            if ( ! preg_match_all( '#(\d+)\s+\d+\s+R#', $kids[1], $refs ) ) {
                return new WP_Error( 'pdf_merge_invalid', __( 'A PDF page tree node has no child pages, so it was not merged.', 'shipping-desk' ) );
            }

            foreach ( $refs[1] as $kid ) {
                $result = self::walk_pages( $doc, (int) $kid, $inherited, $depth + 1, $visited, $pages );
                if ( is_wp_error( $result ) ) {
                    return $result;
                }
            }
            return true;
        }

        if ( preg_match( '#/Type\s*/Page(?![s])#', $body ) ) {
            $pages[] = array(
                'obj'       => (int) $num,
                'inherited' => $inherited,
            );
            return true;
        }

        return new WP_Error( 'pdf_merge_invalid', __( 'A PDF page tree node is neither a page nor a page tree, so it was not merged.', 'shipping-desk' ) );
    }

    /* -- Copying pages and their dependencies ----------------------------------- */

    /**
     * Copy a page into the new document, with everything it references.
     *
     * @param array $doc   Parsed source document; its object map grows as objects are copied.
     * @param array $page  Page description from collect_pages().
     * @param array $state Shared output state.
     * @return int|WP_Error New page object number, or a refusal.
     */
    protected static function copy_page( array &$doc, array $page, array &$state ) {
        $old = (int) $page['obj'];
        if ( isset( $doc['map'][ $old ] ) ) {
            return $doc['map'][ $old ];
        }

        $new = $state['next']++;
        if ( $state['next'] > self::MAX_OBJECTS ) {
            return new WP_Error( 'pdf_merge_too_large', __( 'The PDF has too many objects to merge.', 'shipping-desk' ) );
        }
        $doc['map'][ $old ] = $new;

        $body = self::object_body( $doc, $old );
        if ( is_wp_error( $body ) ) {
            return $body;
        }

        // The old parent belongs to the old tree; the new one is object 2 and added below.
        $body = preg_replace( '#/Parent\s+\d+\s+\d+\s+R#', '', $body, 1 );

        // An attribute inherited from a Pages ancestor has to be written onto the page itself,
        // because the new page tree has no ancestors to inherit from.
        foreach ( array( 'MediaBox', 'Resources', 'Rotate' ) as $attr ) {
            if ( ! preg_match( '#/' . $attr . '\b#', $body ) && null !== $page['inherited'][ $attr ] ) {
                $injected = self::inject_into_dict( $body, '/' . $attr . ' ' . $page['inherited'][ $attr ] );
                if ( null === $injected ) {
                    return new WP_Error( 'pdf_merge_invalid', __( 'A PDF page has no dictionary to extend, so it was not merged.', 'shipping-desk' ) );
                }
                $body = $injected;
            }
        }

        $rewritten = self::rewrite_refs_with_doc( $body, $doc, $state );
        if ( is_wp_error( $rewritten ) ) {
            return $rewritten;
        }
        $body = $rewritten;

        if ( ! preg_match( '#/MediaBox\b#', $body ) ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'A PDF page has no MediaBox, so it was not merged.', 'shipping-desk' ) );
        }

        $parent = self::inject_into_dict( $body, '/Parent 2 0 R' );
        if ( null === $parent ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'A PDF page has no dictionary to extend, so it was not merged.', 'shipping-desk' ) );
        }

        $state['objects'][ $new ] = $parent;

        return $new;
    }

    /**
     * Copy one indirect object, recursing into every object it references.
     *
     * @param array $doc   Parsed source document.
     * @param int   $num   Old object number.
     * @param array $state Shared output state.
     * @return int|WP_Error New object number, or a refusal.
     */
    protected static function copy_object( array &$doc, $num, array &$state ) {
        if ( $num <= 0 ) {
            return 0;
        }
        if ( isset( $doc['map'][ $num ] ) ) {
            return $doc['map'][ $num ];
        }
        if ( isset( $doc['protected'][ $num ] ) ) {
            return new WP_Error( 'pdf_merge_unsupported', __( 'A PDF page references its own page tree, so it was not merged.', 'shipping-desk' ) );
        }

        $new = $state['next']++;
        if ( $state['next'] > self::MAX_OBJECTS ) {
            return new WP_Error( 'pdf_merge_too_large', __( 'The PDF has too many objects to merge.', 'shipping-desk' ) );
        }
        $doc['map'][ $num ] = $new;

        $body = self::object_body( $doc, $num );
        if ( is_wp_error( $body ) ) {
            return $body;
        }

        $rewritten = self::rewrite_object_body( $body, $doc, $state );
        if ( is_wp_error( $rewritten ) ) {
            return $rewritten;
        }

        $state['objects'][ $new ] = $rewritten;

        return $new;
    }

    /**
     * Rewrite an object body, leaving stream data untouched.
     *
     * @param string $body  Object body.
     * @param array  $doc   Parsed source document.
     * @param array  $state Shared output state.
     * @return string|WP_Error
     */
    protected static function rewrite_object_body( $body, array &$doc, array &$state ) {
        $dict_at = strpos( $body, '<<' );
        if ( false === $dict_at ) {
            return self::rewrite_refs_with_doc( $body, $doc, $state );
        }

        $dict_end = self::dict_end( $body, $dict_at );
        if ( null === $dict_end ) {
            return new WP_Error( 'pdf_merge_invalid', __( 'A PDF object dictionary is not closed, so it was not merged.', 'shipping-desk' ) );
        }

        // A stream's bytes must not be scanned for references: they are data, not syntax.
        if ( preg_match( '/^\s*stream(?:\r\n|\n|\r)/', substr( $body, $dict_end ), $sm ) ) {
            $data_start = $dict_end + strlen( $sm[0] );
            $endstream  = strrpos( $body, 'endstream' );
            if ( false === $endstream || $endstream < $data_start ) {
                return new WP_Error( 'pdf_merge_invalid', __( 'A PDF stream is not closed, so it was not merged.', 'shipping-desk' ) );
            }

            $head = substr( $body, 0, $data_start );
            $tail = substr( $body, $data_start );

            $head = self::rewrite_refs_with_doc( $head, $doc, $state );
            if ( is_wp_error( $head ) ) {
                return $head;
            }

            return $head . $tail;
        }

        return self::rewrite_refs_with_doc( $body, $doc, $state );
    }

    /**
     * Rewrite references in text using one source document's map.
     *
     * @param string $text  Dictionary/object text, with no stream data in it.
     * @param array  $doc   Parsed source document.
     * @param array  $state Shared output state.
     * @return string|WP_Error
     */
    protected static function rewrite_refs_with_doc( $text, array &$doc, array &$state ) {
        return self::rewrite_refs(
            $text,
            function ( $old ) use ( &$doc, &$state ) {
                return self::copy_object( $doc, $old, $state );
            }
        );
    }

    /**
     * Rewrite every `N G R` reference outside strings and comments.
     *
     * @param string   $text    Object or dictionary text.
     * @param callable $map_ref Receives the old object number; returns the new number or WP_Error.
     * @return string|WP_Error
     */
    protected static function rewrite_refs( $text, $map_ref ) {
        $out = '';
        $len = strlen( $text );
        $i   = 0;

        while ( $i < $len ) {
            $c = $text[ $i ];

            if ( '%' === $c ) {
                $nl = strpos( $text, "\n", $i );
                if ( false === $nl ) {
                    $out .= substr( $text, $i );
                    break;
                }
                $out .= substr( $text, $i, $nl + 1 - $i );
                $i    = $nl + 1;
                continue;
            }

            if ( '(' === $c ) {
                $end = self::skip_literal_string( $text, $i );
                if ( null === $end ) {
                    return new WP_Error( 'pdf_merge_invalid', __( 'A PDF string literal is not closed, so it was not merged.', 'shipping-desk' ) );
                }
                $out .= substr( $text, $i, $end - $i );
                $i    = $end;
                continue;
            }

            if ( '<' === $c && $i + 1 < $len && '<' === $text[ $i + 1 ] ) {
                // A dictionary opener is structure, not a hex string.
                $out .= '<<';
                $i   += 2;
                continue;
            }

            if ( '<' === $c ) {
                $end = strpos( $text, '>', $i + 1 );
                if ( false === $end ) {
                    return new WP_Error( 'pdf_merge_invalid', __( 'A PDF hex string is not closed, so it was not merged.', 'shipping-desk' ) );
                }
                $out .= substr( $text, $i, $end + 1 - $i );
                $i    = $end + 1;
                continue;
            }

            if ( ctype_digit( $c ) ) {
                $boundary = ( 0 === $i ) || ! ctype_alnum( $text[ $i - 1 ] );
                if ( $boundary && preg_match( '/\G(\d+)\s+(\d+)\s+R(?![A-Za-z0-9])/', $text, $m, 0, $i ) ) {
                    $mapped = call_user_func( $map_ref, (int) $m[1] );
                    if ( is_wp_error( $mapped ) ) {
                        return $mapped;
                    }
                    $out .= $mapped . ' 0 R';
                    $i   += strlen( $m[0] );
                    continue;
                }
            }

            $out .= $c;
            $i++;
        }

        return $out;
    }

    /* -- Small PDF syntax readers ----------------------------------------------- */

    /**
     * Index just past the `>>` matching the `<<` at $start, or null.
     *
     * Strings, hex strings and comments are skipped so a bracket inside them cannot confuse
     * the depth count.
     *
     * @param string $text  Text to scan.
     * @param int    $start Offset of the opening `<<`.
     * @return int|null
     */
    protected static function dict_end( $text, $start ) {
        $len = strlen( $text );
        if ( $start < 0 || $start + 1 >= $len || '<' !== $text[ $start ] || '<' !== $text[ $start + 1 ] ) {
            return null;
        }

        $depth = 0;
        $i     = $start;

        while ( $i < $len ) {
            $c = $text[ $i ];

            if ( '%' === $c ) {
                $nl = strpos( $text, "\n", $i );
                if ( false === $nl ) {
                    return null;
                }
                $i = $nl + 1;
                continue;
            }

            if ( '(' === $c ) {
                $i = self::skip_literal_string( $text, $i );
                if ( null === $i ) {
                    return null;
                }
                continue;
            }

            if ( '<' === $c ) {
                if ( $i + 1 < $len && '<' === $text[ $i + 1 ] ) {
                    $depth++;
                    $i += 2;
                    continue;
                }
                $end = strpos( $text, '>', $i + 1 );
                if ( false === $end ) {
                    return null;
                }
                $i = $end + 1;
                continue;
            }

            if ( '>' === $c && $i + 1 < $len && '>' === $text[ $i + 1 ] ) {
                $depth--;
                $i += 2;
                if ( 0 === $depth ) {
                    return $i;
                }
                if ( $depth < 0 ) {
                    return null;
                }
                continue;
            }

            $i++;
        }

        return null;
    }

    /**
     * Index just past the `)` closing the literal string at $start, or null.
     *
     * @param string $text  Text.
     * @param int    $start Offset of `(`.
     * @return int|null
     */
    protected static function skip_literal_string( $text, $start ) {
        $len   = strlen( $text );
        $depth = 1;
        $i     = $start + 1;

        while ( $i < $len ) {
            $c = $text[ $i ];
            if ( '\\' === $c ) {
                $i += 2;
                continue;
            }
            if ( '(' === $c ) {
                $depth++;
            } elseif ( ')' === $c ) {
                $depth--;
                if ( 0 === $depth ) {
                    return $i + 1;
                }
            }
            $i++;
        }

        return null;
    }

    /**
     * The raw syntax of one dictionary entry's value, or null when it is not present.
     *
     * Only what the merger reads: an array (`MediaBox`), a dictionary or reference
     * (`Resources`) and a number (`Rotate`).
     *
     * @param string $dict Dictionary text.
     * @param string $name Entry name without the slash.
     * @return string|null
     */
    protected static function attr_raw( $dict, $name ) {
        if ( ! preg_match( '#/' . $name . '\b#', $dict, $m, PREG_OFFSET_CAPTURE ) ) {
            return null;
        }

        $i   = $m[0][1] + strlen( $m[0][0] );
        $len = strlen( $dict );
        while ( $i < $len && ctype_space( $dict[ $i ] ) ) {
            $i++;
        }
        if ( $i >= $len ) {
            return null;
        }

        if ( '[' === $dict[ $i ] ) {
            if ( preg_match( '/\G\[[^\]]*\]/', $dict, $mm, 0, $i ) ) {
                return $mm[0];
            }
            return null;
        }

        if ( '<' === $dict[ $i ] && $i + 1 < $len && '<' === $dict[ $i + 1 ] ) {
            $end = self::dict_end( $dict, $i );
            return null === $end ? null : substr( $dict, $i, $end - $i );
        }

        if ( ctype_digit( $dict[ $i ] ) || '-' === $dict[ $i ] ) {
            if ( preg_match( '/\G(\d+)\s+(\d+)\s+R/', $dict, $mm, 0, $i ) ) {
                return $mm[0];
            }
            if ( preg_match( '/\G-?\d+(?:\.\d+)?/', $dict, $mm, 0, $i ) ) {
                return $mm[0];
            }
        }

        return null;
    }

    /**
     * Insert an entry just before the closing `>>` of the first dictionary in $body.
     *
     * @param string $body  Object body.
     * @param string $entry Entry text, e.g. `/Parent 2 0 R`.
     * @return string|null Null when there is no dictionary to extend.
     */
    protected static function inject_into_dict( $body, $entry ) {
        $at = strpos( $body, '<<' );
        if ( false === $at ) {
            return null;
        }
        $end = self::dict_end( $body, $at );
        if ( null === $end ) {
            return null;
        }

        return substr( $body, 0, $end - 2 ) . ' ' . $entry . ' ' . substr( $body, $end - 2 );
    }

    /* -- Writing and checking the output ---------------------------------------- */

    /**
     * Serialise an object map as a classic-xref PDF.
     *
     * @param array $objects Bodies by object number, 1-based and contiguous.
     * @return string|null Null when an object number is missing.
     */
    protected static function serialize( array $objects ) {
        ksort( $objects );
        $max = max( array_keys( $objects ) );

        $out     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = array();

        for ( $n = 1; $n <= $max; $n++ ) {
            if ( ! isset( $objects[ $n ] ) ) {
                return null;
            }
            $offsets[ $n ] = strlen( $out );
            $out          .= $n . " 0 obj\n" . $objects[ $n ] . "\nendobj\n";
        }

        $xref_at = strlen( $out );
        $out    .= "xref\n0 " . ( $max + 1 ) . "\n";
        $out    .= "0000000000 65535 f \n";
        for ( $n = 1; $n <= $max; $n++ ) {
            $out .= sprintf( "%010d 00000 n \n", $offsets[ $n ] );
        }

        $out .= "trailer\n<< /Size " . ( $max + 1 ) . " /Root 1 0 R >>\n";
        $out .= "startxref\n" . $xref_at . "\n%%EOF\n";

        return $out;
    }

    /**
     * Sanity check on the assembled output.
     *
     * @param string $output         Merged bytes.
     * @param int    $expected_pages Page count the copier produced.
     * @return bool
     */
    protected static function output_is_valid( $output, $expected_pages ) {
        if ( 0 !== strpos( $output, '%PDF' ) ) {
            return false;
        }

        if ( ! preg_match_all( '#startxref\s+(\d+)#', $output, $m ) ) {
            return false;
        }
        $at = (int) end( $m[1] );
        if ( $at <= 0 || $at >= strlen( $output ) || 0 !== strpos( substr( $output, $at, 4 ), 'xref' ) ) {
            return false;
        }

        if ( ! preg_match( '#trailer\s*<<\s*/Size\s+(\d+)\s*/Root\s+1\s+0\s+R\s*>>#', $output, $t ) ) {
            return false;
        }
        $size = (int) $t[1];
        if ( $size < 4 ) {
            return false;
        }

        if ( preg_match_all( '#/Type\s*/Page(?![s])#', $output, $pages ) !== $expected_pages ) {
            return false;
        }

        return true;
    }
}

