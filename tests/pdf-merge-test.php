<?php
/**
 * Gate for the bulk-label PDF merger.
 *
 * Bulk Print merges labels into one multi-page PDF so one print job replaces N jobs. That code
 * rewrites PDF object references and builds a new xref, which is exactly the kind of thing that
 * fails silently. So this runs the real merger against documents it builds itself:
 *
 *   1. pages from several documents are combined in order, each keeping its MediaBox, with a
 *      fresh page tree and every reference pointing at a copied object
 *   2. a compressed stream and a referenced font survive untouched; inherited MediaBox and
 *      Resources are materialised onto the page that inherited them
 *   3. object numbers from source documents are renumbered, including the page's /Parent
 *   4. anything the merger does not support - encryption, object streams, xref streams, a
 *      dangling reference, a broken file - is refused with a WP_Error, never a corrupt PDF
 *
 * No WordPress needed.
 *
 * Run:  php tests/pdf-merge-test.php
 * Exit: 0 when every check passes, 1 otherwise.
 */

error_reporting( E_ALL );

$GLOBALS['pm_checks']   = 0;
$GLOBALS['pm_failures'] = 0;

function pm_check( $condition, $label, $detail = '' ) {
	$GLOBALS['pm_checks']++;
	if ( $condition ) {
		echo "  ok    {$label}\n";
		return;
	}
	$GLOBALS['pm_failures']++;
	echo "  FAIL  {$label}" . ( '' !== $detail ? ' - ' . $detail : '' ) . "\n";
}

function __( $text, $domain = '' ) { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}

require_once dirname( __DIR__ ) . '/includes/class-pdf-merger.php';

/* -- A minimal PDF builder for fixtures ------------------------------------- */

function pm_serialize( array $objects, $catalog, $trailer_extra = '' ) {
	ksort( $objects );
	$out     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
	$offsets = array();
	foreach ( $objects as $num => $body ) {
		$offsets[ $num ] = strlen( $out );
		$out            .= $num . " 0 obj\n" . $body . "\nendobj\n";
	}
	$xref_at = strlen( $out );
	$max     = max( array_keys( $objects ) );
	$out    .= "xref\n0 " . ( $max + 1 ) . "\n";
	$out    .= "0000000000 65535 f \n";
	for ( $n = 1; $n <= $max; $n++ ) {
		if ( isset( $offsets[ $n ] ) ) {
			$out .= sprintf( "%010d 00000 n \n", $offsets[ $n ] );
		} else {
			$out .= "0000000000 00000 f \n";
		}
	}
	$out .= "trailer\n<< /Size " . ( $max + 1 ) . " /Root " . $catalog . " 0 R" . $trailer_extra . " >>\n";
	$out .= "startxref\n" . $xref_at . "\n%%EOF\n";
	return $out;
}

function pm_build_pdf( array $pages, array $opts = array() ) {
	$off         = isset( $opts['number_offset'] ) ? (int) $opts['number_offset'] : 0;
	$inherit_box = ! empty( $opts['inherit_mediabox'] );
	$font        = ! empty( $opts['font'] );
	$inherit_res = ! empty( $opts['inherit_resources'] );

	$catalog   = 1 + $off;
	$pages_obj = 2 + $off;
	$count     = count( $pages );
	$page_nums = array();
	for ( $i = 0; $i < $count; $i++ ) {
		$page_nums[] = 3 + $off + $i;
	}
	$next = 3 + $off + $count;

	$content_nums = array();
	foreach ( $pages as $i => $p ) {
		$content_nums[ $i ] = $next++;
	}
	$font_num = null;
	if ( $font ) {
		$font_num = $next++;
	}

	$objects             = array();
	$objects[ $catalog ] = '<< /Type /Catalog /Pages ' . $pages_obj . ' 0 R >>';

	$kids_text = array();
	foreach ( $page_nums as $pn ) {
		$kids_text[] = $pn . ' 0 R';
	}
	$pages_body = '<< /Type /Pages /Count ' . $count . ' /Kids [ ' . implode( ' ', $kids_text ) . ' ]';
	if ( $inherit_box && isset( $pages[0]['mediabox'] ) ) {
		$pages_body .= ' /MediaBox ' . $pages[0]['mediabox'];
	}
	if ( $font && $inherit_res ) {
		$pages_body .= ' /Resources << /Font << /F1 ' . $font_num . ' 0 R >> >>';
	}
	$pages_body           .= ' >>';
	$objects[ $pages_obj ] = $pages_body;

	foreach ( $pages as $i => $p ) {
		$b = '<< /Type /Page /Parent ' . $pages_obj . ' 0 R /Contents ';
		$b .= ! empty( $opts['dangling_contents'] ) ? '99 0 R' : $content_nums[ $i ] . ' 0 R';
		if ( ! $inherit_box ) {
			$b .= ' /MediaBox ' . $p['mediabox'];
		}
		if ( $font && ! $inherit_res ) {
			$b .= ' /Resources << /Font << /F1 ' . $font_num . ' 0 R >> >>';
		}
		$b .= ' >>';
		$objects[ $page_nums[ $i ] ] = $b;

		$data = $p['content'];
		if ( ! empty( $p['compress'] ) ) {
			$data = gzcompress( $data );
			$dict = '<< /Length ' . strlen( $data ) . ' /Filter /FlateDecode >>';
		} else {
			$dict = '<< /Length ' . strlen( $data ) . ' >>';
		}
		$objects[ $content_nums[ $i ] ] = $dict . "\nstream\n" . $data . "\nendstream";
	}

	if ( $font ) {
		$objects[ $font_num ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
	}

	if ( ! empty( $opts['extra_objects'] ) && is_array( $opts['extra_objects'] ) ) {
		foreach ( $opts['extra_objects'] as $body ) {
			$objects[ $next++ ] = $body;
		}
	}

	$trailer = isset( $opts['trailer_extra'] ) ? (string) $opts['trailer_extra'] : '';

	return pm_serialize( $objects, $catalog, $trailer );
}

/* -- Reading a merged PDF back ---------------------------------------------- */

function pm_parse_output( $pdf ) {
	$xref_at = false;
	if ( preg_match_all( '#startxref\s+(\d+)#', $pdf, $m ) ) {
		$xref_at = (int) end( $m[1] );
	}
	$head = false === $xref_at ? $pdf : substr( $pdf, 0, $xref_at );

	preg_match_all( '/(\d+)\s+0\s+obj\b/', $head, $mm, PREG_OFFSET_CAPTURE );
	$objects = array();
	$offsets = array();
	$total   = count( $mm[0] );
	for ( $i = 0; $i < $total; $i++ ) {
		$num     = (int) $mm[1][ $i ][0];
		$start   = $mm[0][ $i ][1];
		$body_at = $start + strlen( $mm[0][ $i ][0] );
		$end     = ( $i + 1 < $total ) ? $mm[0][ $i + 1 ][1] : ( false === $xref_at ? strlen( $pdf ) : $xref_at );
		$chunk   = substr( $pdf, $body_at, $end - $body_at );
		$endobj  = strrpos( $chunk, 'endobj' );

		$objects[ $num ] = false === $endobj ? $chunk : substr( $chunk, 0, $endobj );
		$offsets[ $num ] = $start;
	}

	return array( 'objects' => $objects, 'offsets' => $offsets, 'xref_at' => $xref_at, 'pdf' => $pdf );
}

function pm_refs_resolve( $body, array $objects ) {
	preg_match_all( '/(?<![A-Za-z0-9])(\d+)\s+\d+\s+R(?![A-Za-z0-9])/', $body, $m );
	foreach ( $m[1] as $n ) {
		if ( 0 === (int) $n ) {
			continue;
		}
		if ( ! isset( $objects[ (int) $n ] ) ) {
			return false;
		}
	}
	return true;
}

function pm_pages_order( array $objects ) {
	foreach ( $objects as $num => $body ) {
		if ( preg_match( '#/Type\s*/Pages\b#', $body ) ) {
			if ( preg_match( '#/Kids\s*\[(.*?)\]#s', $body, $k ) ) {
				preg_match_all( '/(\d+)\s+0\s+R/', $k[1], $r );
				return array_map( 'intval', $r[1] );
			}
		}
	}
	return array();
}

function pm_stream_data( $cbody ) {
	$length = null;
	if ( preg_match( '#/Length\s+(\d+)#', $cbody, $lm ) ) {
		$length = (int) $lm[1];
	}

	$stream_at = strpos( $cbody, 'stream' );
	if ( false === $stream_at ) {
		return null;
	}
	$data_at = $stream_at + 6;
	if ( "\r" === substr( $cbody, $data_at, 1 ) && "\n" === substr( $cbody, $data_at + 1, 1 ) ) {
		$data_at += 2;
	} elseif ( "\n" === substr( $cbody, $data_at, 1 ) || "\r" === substr( $cbody, $data_at, 1 ) ) {
		$data_at += 1;
	}

	return null === $length ? substr( $cbody, $data_at ) : substr( $cbody, $data_at, $length );
}

function pm_page_raw_stream( array $objects, $page_num ) {
	if ( ! isset( $objects[ $page_num ] ) ) {
		return null;
	}
	if ( ! preg_match( '#/Contents\s+(\d+)\s+0\s+R#', $objects[ $page_num ], $c ) ) {
		return null;
	}
	if ( ! isset( $objects[ (int) $c[1] ] ) ) {
		return null;
	}
	return pm_stream_data( $objects[ (int) $c[1] ] );
}

function pm_page_text( array $objects, $page_num ) {
	if ( ! isset( $objects[ $page_num ] ) ) {
		return null;
	}
	$raw = pm_page_raw_stream( $objects, $page_num );
	if ( null === $raw ) {
		return null;
	}
	if ( ! preg_match( '#/Contents\s+(\d+)\s+0\s+R#', $objects[ $page_num ], $c ) ) {
		return null;
	}
	if ( preg_match( '#/FlateDecode#', $objects[ (int) $c[1] ] ) ) {
		$inflated = @gzuncompress( $raw );
		return false === $inflated ? null : $inflated;
	}
	return $raw;
}

echo "Shipping Desk PDF merger checks\n";
echo "================================\n";

echo "\n[pages from several documents merge in order]\n";
$doc_a = pm_build_pdf(
	array(
		array( 'mediabox' => '[0 0 288 432]', 'content' => 'ALPHA' ),
	)
);
$doc_b = pm_build_pdf(
	array(
		array( 'mediabox' => '[0 0 288 432]', 'content' => 'BRAVO1' ),
		array( 'mediabox' => '[0 0 288 432]', 'content' => 'BRAVO2' ),
	),
	array( 'inherit_mediabox' => true )
);

$merged = Shipping_Desk_PDF_Merger::merge( array( $doc_a, $doc_b ) );
pm_check( is_string( $merged ) && 0 === strpos( $merged, '%PDF' ), 'two documents merge into PDF bytes' );

$parsed = pm_parse_output( $merged );
$kids   = pm_pages_order( $parsed['objects'] );
pm_check( 3 === count( $kids ), 'the merged document has one page per source page', 'got ' . count( $kids ) );

$markers = array();
foreach ( $kids as $kid ) {
	$markers[] = pm_page_text( $parsed['objects'], $kid );
}
pm_check( array( 'ALPHA', 'BRAVO1', 'BRAVO2' ) === $markers, 'the pages keep the order they were merged in' );

$parents_ok = true;
$boxes_ok   = true;
$refs_ok    = true;
foreach ( $kids as $kid ) {
	$body = isset( $parsed['objects'][ $kid ] ) ? $parsed['objects'][ $kid ] : '';
	if ( false === strpos( $body, '/Parent 2 0 R' ) ) {
		$parents_ok = false;
	}
	if ( false === strpos( $body, '/MediaBox [0 0 288 432]' ) ) {
		$boxes_ok = false;
	}
	if ( ! pm_refs_resolve( $body, $parsed['objects'] ) ) {
		$refs_ok = false;
	}
}
pm_check( $parents_ok, 'every page points at the new page tree' );
pm_check( $boxes_ok, 'an inherited MediaBox is written onto each page that relied on it' );
pm_check( $refs_ok, 'every reference in a copied page resolves to a copied object' );

pm_check( isset( $parsed['objects'][2] ) && false !== strpos( $parsed['objects'][2], '/Count 3' ), 'the new page tree counts the merged pages' );
pm_check( array_keys( $parsed['objects'] ) === range( 1, count( $parsed['objects'] ) ), 'the merged document has fresh contiguous object numbers starting at 1' );

$xref_at = $parsed['xref_at'];
pm_check( false !== $xref_at && 'xref' === substr( $merged, $xref_at, 4 ), 'startxref points at the new xref table' );

$offsets_ok = true;
foreach ( $parsed['offsets'] as $num => $offset ) {
	if ( substr( $merged, $offset, strlen( $num . ' 0 obj' ) ) !== $num . ' 0 obj' ) {
		$offsets_ok = false;
	}
	if ( false === strpos( substr( $merged, $xref_at ), sprintf( "%010d 00000 n ", $offset ) ) ) {
		$offsets_ok = false;
	}
}
pm_check( $offsets_ok, 'every xref entry points at its object header, and every object header is listed' );

echo "\n[a compressed stream and a referenced font survive untouched]\n";
$doc_c = pm_build_pdf(
	array(
		array( 'mediabox' => '[0 0 288 432]', 'content' => 'CHARLIE-INFLATED', 'compress' => true ),
	),
	array( 'font' => true )
);

$orig_parsed = pm_parse_output( $doc_c );
$orig_kids   = pm_pages_order( $orig_parsed['objects'] );
$orig_raw    = pm_page_raw_stream( $orig_parsed['objects'], $orig_kids[0] );

$merged_c = Shipping_Desk_PDF_Merger::merge( array( $doc_c ) );
pm_check( is_string( $merged_c ), 'a document with a compressed stream and a font merges' );

$parsed_c = pm_parse_output( $merged_c );
$kids_c   = pm_pages_order( $parsed_c['objects'] );
pm_check( 'CHARLIE-INFLATED' === pm_page_text( $parsed_c['objects'], isset( $kids_c[0] ) ? $kids_c[0] : 0 ), 'the compressed content stream decompresses to the same text' );
pm_check( is_string( $orig_raw ) && '' !== $orig_raw && false !== strpos( $merged_c, $orig_raw ), 'and its bytes are copied verbatim, not re-encoded' );

$page_c = isset( $kids_c[0], $parsed_c['objects'][ $kids_c[0] ] ) ? $parsed_c['objects'][ $kids_c[0] ] : '';
$font_ref_ok = (bool) preg_match( '#/Resources\s*<<\s*/Font\s*<<\s*/F1\s+(\d+)\s+0\s+R#', $page_c, $fm );
$font_id     = $font_ref_ok ? (int) $fm[1] : 0;
pm_check( $font_ref_ok, 'the page keeps its font resource reference' );
pm_check(
	$font_id > 0 && isset( $parsed_c['objects'][ $font_id ] ) && false !== strpos( $parsed_c['objects'][ $font_id ], '/BaseFont /Helvetica' ),
	'and the font object is copied and renumbered to match'
);

echo "\n[object numbers are renumbered, including the page parent]\n";
$doc_d = pm_build_pdf(
	array( array( 'mediabox' => '[0 0 288 432]', 'content' => 'DELTA' ) ),
	array( 'number_offset' => 10 )
);

$merged_d = Shipping_Desk_PDF_Merger::merge( array( $doc_d ) );
pm_check( is_string( $merged_d ), 'a document whose object numbers start above 1 merges' );

$parsed_d = pm_parse_output( $merged_d );
$kids_d   = pm_pages_order( $parsed_d['objects'] );
$page_d   = isset( $kids_d[0], $parsed_d['objects'][ $kids_d[0] ] ) ? $parsed_d['objects'][ $kids_d[0] ] : '';
pm_check( false !== strpos( $page_d, '/Parent 2 0 R' ), 'the merged page points at the new page tree' );
pm_check( false === strpos( $page_d, '/Parent 12 0 R' ), 'and not at the old one' );
pm_check( 'DELTA' === pm_page_text( $parsed_d['objects'], isset( $kids_d[0] ) ? $kids_d[0] : 0 ), 'while the content reference is rewritten to the copied stream' );
pm_check( pm_refs_resolve( $page_d, $parsed_d['objects'] ), 'and every reference in the page resolves' );

echo "\n[inherited resources are written onto the page]\n";
$doc_e = pm_build_pdf(
	array( array( 'mediabox' => '[0 0 288 432]', 'content' => 'ECHO' ) ),
	array( 'font' => true, 'inherit_resources' => true )
);
$merged_e = Shipping_Desk_PDF_Merger::merge( array( $doc_e ) );
$parsed_e = pm_parse_output( is_string( $merged_e ) ? $merged_e : '' );
$kids_e   = pm_pages_order( $parsed_e['objects'] );
$page_e   = isset( $kids_e[0], $parsed_e['objects'][ $kids_e[0] ] ) ? $parsed_e['objects'][ $kids_e[0] ] : '';
$res_ok   = (bool) preg_match( '#/Resources\s*<<\s*/Font\s*<<\s*/F1\s+(\d+)\s+0\s+R#', $page_e, $em );
$font_e   = $res_ok ? (int) $em[1] : 0;
pm_check( $res_ok, 'a Resources entry inherited from the page tree is written onto the page' );
pm_check( $font_e > 0 && isset( $parsed_e['objects'][ $font_e ] ) && false !== strpos( $parsed_e['objects'][ $font_e ], '/Type /Font' ), 'and the font it names is copied with it' );

echo "\n[anything unsupported is refused, never a corrupt merge]\n";

$e = Shipping_Desk_PDF_Merger::merge( array() );
pm_check( is_wp_error( $e ) && 'pdf_merge_empty' === $e->get_error_code(), 'an empty document list is refused' );

$e = Shipping_Desk_PDF_Merger::merge( array( 'not a pdf at all, just text' ) );
pm_check( is_wp_error( $e ) && 'pdf_merge_invalid' === $e->get_error_code(), 'a non-PDF is refused' );

$good_page = array( array( 'mediabox' => '[0 0 288 432]', 'content' => 'X' ) );
$good_doc  = pm_build_pdf( $good_page );

$encrypted = pm_build_pdf( $good_page, array( 'trailer_extra' => ' /Encrypt 99 0 R' ) );
$e         = Shipping_Desk_PDF_Merger::merge( array( $encrypted ) );
pm_check( is_wp_error( $e ) && 'pdf_merge_unsupported' === $e->get_error_code(), 'an encrypted document is refused' );

$objstm = pm_build_pdf( $good_page, array( 'extra_objects' => array( '<< /Type /ObjStm /N 0 /First 0 >>' ) ) );
$e      = Shipping_Desk_PDF_Merger::merge( array( $objstm ) );
pm_check( is_wp_error( $e ) && 'pdf_merge_unsupported' === $e->get_error_code(), 'a document with object streams is refused' );

$xrefstream = pm_build_pdf( $good_page, array( 'extra_objects' => array( '<< /Type /XRef /Size 1 >>' ) ) );
$e          = Shipping_Desk_PDF_Merger::merge( array( $xrefstream ) );
pm_check( is_wp_error( $e ) && 'pdf_merge_unsupported' === $e->get_error_code(), 'a document with cross-reference streams is refused' );

$dangling = pm_build_pdf( $good_page, array( 'dangling_contents' => true ) );
$e        = Shipping_Desk_PDF_Merger::merge( array( $dangling ) );
pm_check( is_wp_error( $e ) && 'pdf_merge_invalid' === $e->get_error_code(), 'a reference to a missing object is refused' );

$e = Shipping_Desk_PDF_Merger::merge( array( substr( $good_doc, 0, (int) ( strlen( $good_doc ) / 2 ) ) ) );
pm_check( is_wp_error( $e ), 'a truncated PDF is refused' );

$e = Shipping_Desk_PDF_Merger::merge( array( $good_doc, 'garbage' ) );
pm_check( is_wp_error( $e ), 'one bad document refuses the whole merge, so the caller can fall back to per-label jobs' );

echo "\n[it ships]\n";

$manifest = dirname( __DIR__ ) . '/tools/build-public.php';
if ( is_file( $manifest ) ) {
	$manifest_src = (string) file_get_contents( $manifest );
	pm_check( false !== strpos( $manifest_src, "'includes/class-pdf-merger.php'" ), 'the merger is on the publish list' );
	pm_check( false !== strpos( $manifest_src, "'tests/pdf-merge-test.php'" ), 'and so is this gate' );
} else {
	echo "  ..    the publish list is checked in the working repository (skipped: the published tree has no build manifest)\n";
}

echo "\n";
printf( "Checks: %d, failures: %d\n", $GLOBALS['pm_checks'], $GLOBALS['pm_failures'] );
exit( $GLOBALS['pm_failures'] > 0 ? 1 : 0 );



