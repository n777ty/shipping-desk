<?php
/**
 * Gate for Shipping_Desk_CloudPrint_Client.
 *
 * Standalone: no Composer, no PHPUnit, no WordPress. Stubs the WordPress HTTP, option and
 * transient functions, then checks the contract the CloudPrint API documents and the promises
 * this plugin makes on top of it:
 *
 *   - a token is fetched once, cached for its lifetime minus a minute, and keyed by the
 *     credentials so a changed secret can never be served a stale one
 *   - a wrong secret and a missing scope are named as the two different problems they are
 *   - printers are paged through and returned flat, and the Bearer token is used
 *   - a label is sent inline (base64) with the 4x6 defaults, and by URL when there are no bytes
 *   - a plain-http URL, an empty document and a missing printer are refused before any request
 *   - a 401 refreshes the token once, retries once, and reuses the Idempotency-Key
 *   - a 409's details.reason and a 5xx's request id reach the operator's message
 *   - no error message ever repeats the client secret or the access token
 *
 * Run:  php tests/cloudprint-client-test.php
 * Exit: 0 when every check passes, 1 otherwise.
 */

error_reporting( E_ALL );

/* -- WordPress stubs ------------------------------------------------------- */

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {

        protected $errors = [];

        protected $data = null;

        public function __construct( $code = '', $message = '', $data = '' ) {
            if ( '' === $code ) {
                return;
            }
            $this->errors[ $code ][] = $message;
            $this->data              = $data;
        }

        public function get_error_code() {
            $codes = array_keys( $this->errors );
            return empty( $codes ) ? '' : $codes[0];
        }

        public function get_error_message() {
            $messages = $this->get_error_messages();
            return empty( $messages ) ? '' : $messages[0];
        }

        public function get_error_messages() {
            $messages = [];
            foreach ( $this->errors as $list ) {
                foreach ( $list as $message ) {
                    $messages[] = $message;
                }
            }
            return $messages;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) {
        return $text;
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ) {
        return $thing instanceof WP_Error;
    }
}

if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $hook, $value ) {
        return $value;
    }
}

if ( ! function_exists( 'get_option' ) ) {
    function get_option( $name, $default = false ) {
        return array_key_exists( $name, $GLOBALS['cp_options'] ) ? $GLOBALS['cp_options'][ $name ] : $default;
    }
}

if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $key ) {
        return isset( $GLOBALS['cp_transients'][ $key ] ) ? $GLOBALS['cp_transients'][ $key ]['value'] : false;
    }
}

if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $key, $value, $ttl = 0 ) {
        $GLOBALS['cp_transients'][ $key ] = [ 'value' => $value, 'ttl' => $ttl ];
        return true;
    }
}

if ( ! function_exists( 'delete_transient' ) ) {
    function delete_transient( $key ) {
        $GLOBALS['cp_deleted'][] = $key;
        unset( $GLOBALS['cp_transients'][ $key ] );
        return true;
    }
}

if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $data ) {
        return json_encode( $data );
    }
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
    function sanitize_file_name( $filename ) {
        $filename = str_replace( [ ' ', "\t", "\n" ], '-', (string) $filename );
        $filename = preg_replace( '/[^A-Za-z0-9_.\-]/', '', $filename );
        $filename = preg_replace( '/-+/', '-', $filename );
        return trim( (string) $filename, '-.' );
    }
}

if ( ! function_exists( 'wp_parse_url' ) ) {
    function wp_parse_url( $url, $component = -1 ) {
        return -1 === $component ? parse_url( $url ) : parse_url( $url, $component );
    }
}

/**
 * Record a request and hand back the next canned response.
 */
function cp_http( $method, $url, $args ) {
    $GLOBALS['cp_requests'][] = [ 'method' => $method, 'url' => $url, 'args' => $args ];

    if ( empty( $GLOBALS['cp_responses'] ) ) {
        return new WP_Error( 'http_request_failed', 'No canned response queued for ' . $url );
    }

    return array_shift( $GLOBALS['cp_responses'] );
}

if ( ! function_exists( 'wp_remote_post' ) ) {
    function wp_remote_post( $url, $args = [] ) {
        return cp_http( 'POST', $url, $args );
    }
}

if ( ! function_exists( 'wp_remote_get' ) ) {
    function wp_remote_get( $url, $args = [] ) {
        return cp_http( 'GET', $url, $args );
    }
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
    function wp_remote_retrieve_response_code( $response ) {
        return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
    }
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
    function wp_remote_retrieve_body( $response ) {
        return isset( $response['body'] ) ? (string) $response['body'] : '';
    }
}

if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
    function wp_remote_retrieve_header( $response, $header ) {
        if ( empty( $response['headers'] ) || ! is_array( $response['headers'] ) ) {
            return '';
        }
        foreach ( $response['headers'] as $name => $value ) {
            if ( strtolower( (string) $name ) === strtolower( (string) $header ) ) {
                return is_array( $value ) ? (string) $value[0] : (string) $value;
            }
        }
        return '';
    }
}

require_once dirname( __DIR__ ) . '/includes/class-cloudprint-client.php';

/* -- Harness --------------------------------------------------------------- */

$GLOBALS['cp_checks']    = 0;
$GLOBALS['cp_failures']  = 0;
$GLOBALS['cp_requests']  = [];
$GLOBALS['cp_responses'] = [];
$GLOBALS['cp_transients'] = [];
$GLOBALS['cp_deleted']   = [];
$GLOBALS['cp_options']   = [];

function cp_check( $condition, $label ) {
    $GLOBALS['cp_checks']++;
    if ( $condition ) {
        echo '  ok    ' . $label . PHP_EOL;
        return true;
    }
    $GLOBALS['cp_failures']++;
    echo '  FAIL  ' . $label . PHP_EOL;
    return false;
}

function cp_same( $expected, $actual, $label ) {
    if ( $expected === $actual ) {
        return cp_check( true, $label );
    }
    return cp_check(
        false,
        $label . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')'
    );
}

function cp_section( $title ) {
    echo PHP_EOL . '[' . $title . ']' . PHP_EOL;
}

function cp_canned( $code, $body, $headers = [] ) {
    return [
        'response' => [ 'code' => $code ],
        'body'     => is_string( $body ) ? $body : json_encode( $body ),
        'headers'  => $headers,
    ];
}

/** Forget the queued and recorded traffic, and anything cached. */
function cp_reset_all() {
    $GLOBALS['cp_requests']   = [];
    $GLOBALS['cp_responses']  = [];
    $GLOBALS['cp_transients'] = [];
    $GLOBALS['cp_deleted']    = [];
    $GLOBALS['cp_options']    = [];
}

/** Forget the traffic but keep what is cached, so a cache can be proven. */
function cp_reset() {
    $GLOBALS['cp_requests']  = [];
    $GLOBALS['cp_responses'] = [];
}

function cp_count() {
    return count( $GLOBALS['cp_requests'] );
}

function cp_last() {
    $requests = $GLOBALS['cp_requests'];
    return empty( $requests ) ? null : $requests[ count( $requests ) - 1 ];
}

function cp_at( $index ) {
    return isset( $GLOBALS['cp_requests'][ $index ] ) ? $GLOBALS['cp_requests'][ $index ] : null;
}

function cp_payload( $request ) {
    return isset( $request['args']['body'] ) ? json_decode( (string) $request['args']['body'], true ) : [];
}

function cp_header( $request, $name ) {
    $headers = isset( $request['args']['headers'] ) && is_array( $request['args']['headers'] ) ? $request['args']['headers'] : [];
    foreach ( $headers as $key => $value ) {
        if ( strtolower( (string) $key ) === strtolower( (string) $name ) ) {
            return (string) $value;
        }
    }
    return '';
}

function cp_client( $id = '33333333-3333-4333-8333-333333333333', $secret = 'cpsec_test' ) {
    return new Shipping_Desk_CloudPrint_Client( $id, $secret );
}

function cp_token_body( $token = 'tok-1', $expires_in = 900 ) {
    return [
        'token_type'   => 'Bearer',
        'expires_in'   => $expires_in,
        'access_token' => $token,
        'scope'        => 'printers:read documents:write print_jobs:write',
    ];
}

/**
 * A client whose token is already cached, with the request log cleared.
 *
 * Seeding through the client (rather than writing the transient by hand) keeps the test from
 * hard-coding the cache key, which is derived from the credentials.
 */
function cp_client_with_token( $token = 'tok-1' ) {
    cp_reset_all();
    $client = cp_client();
    $GLOBALS['cp_responses'][] = cp_canned( 200, cp_token_body( $token ) );
    $client->get_access_token();
    cp_reset();
    return $client;
}

/**
 * A label PDF shaped like the ones EasyPost returns, with whatever catalog extras a case needs.
 *
 * The offsets are real, so the result can be checked the way a reader would check it - which is
 * what makes an in-place edit provable rather than merely plausible.
 *
 * @param string $catalog_extra Extra entries for the catalog, e.g. a /Names dictionary.
 * @param array  $bodies        Extra object bodies, numbered after the three standard ones.
 * @return string
 */
function cp_label_pdf( $catalog_extra = '', array $bodies = [] ) {
    $objects = array_merge(
        [
            '<< /Type /Catalog /Pages 2 0 R ' . $catalog_extra . '>>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 288 432] >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 288 432] >>',
        ],
        $bodies
    );

    $pdf     = "%PDF-1.4\n";
    $offsets = [];

    foreach ( $objects as $index => $body ) {
        $offsets[] = strlen( $pdf );
        $pdf      .= ( $index + 1 ) . " 0 obj\n" . $body . "\nendobj\n";
    }

    $xref  = strlen( $pdf );
    $pdf  .= 'xref' . "\n0 " . ( count( $objects ) + 1 ) . "\n0000000000 65535 f \n";

    foreach ( $offsets as $offset ) {
        $pdf .= sprintf( "%010d 00000 n \n", $offset );
    }

    return $pdf . "trailer\n<< /Size " . ( count( $objects ) + 1 ) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
}

/**
 * Exposes document preparation, which nothing outside the client calls.
 */
class Shipping_Desk_CloudPrint_Document_Probe extends Shipping_Desk_CloudPrint_Client {

    public function prepare_for_test( $bytes ) {
        return $this->prepare_document( $bytes );
    }
}

$PRINTER = '11111111-1111-4111-8111-111111111111';

echo 'Shipping Desk CloudPrint client checks' . PHP_EOL;
echo '=======================================' . PHP_EOL;

/* -- Credentials ----------------------------------------------------------- */

cp_section( 'credentials are required before anything is sent' );

cp_reset_all();

$empty = new Shipping_Desk_CloudPrint_Client( '', '' );
cp_check( ! $empty->has_credentials(), 'an empty pair is not configured' );

$error = $empty->get_credentials();
cp_check( is_wp_error( $error ) && 'no_cloudprint_credentials' === $error->get_error_code(), 'and it says what is missing' );

$error = $empty->get_access_token();
cp_check( is_wp_error( $error ), 'a token is refused without credentials' );
cp_same( 0, cp_count(), 'and no token request is made' );

$error = $empty->send_pdf_base64( '11111111-1111-4111-8111-111111111111', 'Label', '%PDF-1.4 x' );
cp_check( is_wp_error( $error ), 'printing without credentials fails' );
cp_same( 0, cp_count(), 'before a request is made' );

$GLOBALS['cp_options']['shipping_desk_cloudprint_client_id']     = ' 11111111-1111-4111-8111-111111111111 ';
$GLOBALS['cp_options']['shipping_desk_cloudprint_client_secret'] = ' cpsec_from_option ';
$from_options = new Shipping_Desk_CloudPrint_Client();
$credentials  = $from_options->get_credentials();
cp_same( '11111111-1111-4111-8111-111111111111', $credentials['client_id'], 'the id is read from its option and trimmed' );
cp_same( 'cpsec_from_option', $credentials['client_secret'], 'and so is the secret' );

/* -- Printer ids ----------------------------------------------------------- */

cp_section( 'a printer id is a UUID' );

cp_check( Shipping_Desk_CloudPrint_Client::printer_id_is_valid( '11111111-1111-4111-8111-111111111111' ), 'a UUID is a valid printer id' );
cp_check( Shipping_Desk_CloudPrint_Client::printer_id_is_valid( ' 11111111-1111-4111-8111-111111111111 ' ), 'surrounding space is tolerated' );
cp_check( ! Shipping_Desk_CloudPrint_Client::printer_id_is_valid( '1234' ), 'a PrintNode-style integer is not' );
cp_check( ! Shipping_Desk_CloudPrint_Client::printer_id_is_valid( '11111111-1111-4111-8111' ), 'nor a truncated paste' );
cp_check( ! Shipping_Desk_CloudPrint_Client::printer_id_is_valid( '' ), 'nor an empty value' );

/* -- The token ------------------------------------------------------------- */

cp_section( 'one token, cached for its lifetime' );

cp_reset_all();

$client = cp_client();
$GLOBALS['cp_responses'][] = cp_canned( 200, cp_token_body( 'tok-1' ) );

cp_same( 'tok-1', $client->get_access_token(), 'the issued token is returned' );
cp_same( 1, cp_count(), 'with one token request' );

$request = cp_last();
cp_same( 'https://public-api.cloudprint.me/oauth/token', $request['url'], 'posted to the token endpoint' );
cp_same( 'POST', $request['method'], 'as a POST' );
cp_check( false !== strpos( (string) $request['args']['body'], 'grant_type=client_credentials' ), 'the body asks for a client-credentials grant' );
cp_check( false !== strpos( (string) $request['args']['body'], 'client_id=33333333-3333-4333-8333-333333333333' ), 'and carries the client id' );
cp_check( false !== strpos( (string) $request['args']['body'], 'client_secret=cpsec_test' ), 'and the secret' );
cp_check(
    false !== strpos(
        (string) $request['args']['body'],
        http_build_query( [ 'scope' => Shipping_Desk_CloudPrint_Client::SCOPE ] )
    ),
    'and exactly the scopes this plugin uses'
);
cp_check( false === strpos( Shipping_Desk_CloudPrint_Client::SCOPE, 'print_jobs:read' ), 'without asking for a scope nothing reads back' );
cp_same( 'application/x-www-form-urlencoded', $request['args']['headers']['Content-Type'], 'the token request is form-encoded' );
cp_same( 15, $request['args']['timeout'], 'with a short timeout' );

$cache_keys = array_keys( $GLOBALS['cp_transients'] );
cp_same( 1, count( $cache_keys ), 'the token is cached in one transient' );
cp_check( 0 === strpos( $cache_keys[0], 'shipping_desk_cloudprint_token_' ), 'under the plugin prefix' );
cp_same( 840, $GLOBALS['cp_transients'][ $cache_keys[0] ]['ttl'], 'for the lifetime minus a minute' );
cp_check(
    $GLOBALS['cp_transients'][ $cache_keys[0] ]['value']['expires_at'] > time() + 700,
    'with an expiry the client can compare against'
);

cp_reset();
cp_same( 'tok-1', cp_client()->get_access_token(), 'a second client reuses the cached token' );
cp_same( 0, cp_count(), 'without asking CloudPrint again' );

foreach ( $GLOBALS['cp_transients'] as $key => $entry ) {
    $GLOBALS['cp_transients'][ $key ]['value']['expires_at'] = time() - 1;
}
$GLOBALS['cp_responses'][] = cp_canned( 200, cp_token_body( 'tok-2' ) );
cp_same( 'tok-2', cp_client()->get_access_token(), 'an expired token is replaced' );
cp_same( 1, cp_count(), 'with one new request' );

$different = cp_client( '33333333-3333-4333-8333-333333333333', 'cpsec_replaced' );
$GLOBALS['cp_responses'][] = cp_canned( 200, cp_token_body( 'tok-3' ) );
cp_same( 'tok-3', $different->get_access_token(), 'a replaced secret fetches its own token, not the old one' );
cp_same( 2, count( $GLOBALS['cp_transients'] ), 'because the two pairs cache under different keys' );

/* -- Token failures -------------------------------------------------------- */

cp_section( 'a bad secret and a missing scope are different problems' );

cp_reset_all();
$GLOBALS['cp_responses'][] = cp_canned( 401, [ 'error' => 'invalid_client' ] );
$error = cp_client()->get_access_token();
cp_check( is_wp_error( $error ) && 'cloudprint_auth_failed' === $error->get_error_code(), 'a 401 is a credential failure' );
cp_check( false !== strpos( $error->get_error_message(), 'Client ID' ), 'and says which values to check' );
cp_same( [], $GLOBALS['cp_transients'], 'with nothing cached' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 400, [ 'error' => 'invalid_scope' ] );
$error = cp_client()->get_access_token();
cp_check( is_wp_error( $error ) && 'cloudprint_scope_missing' === $error->get_error_code(), 'a 400 invalid_scope is a permission failure' );
cp_check( false !== strpos( $error->get_error_message(), 'printers:read' ), 'naming the scopes to grant' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 500, [ 'error' => 'server_error' ] );
$error = cp_client()->get_access_token();
cp_check( is_wp_error( $error ) && 'cloudprint_token_error' === $error->get_error_code(), 'a 5xx at the token endpoint is reported as such' );
cp_check( false !== strpos( $error->get_error_message(), 'HTTP 500' ), 'with the status' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 200, [ 'token_type' => 'Bearer', 'expires_in' => 900 ] );
$error = cp_client()->get_access_token();
cp_check( is_wp_error( $error ) && 'cloudprint_token_error' === $error->get_error_code(), 'a 200 without a token is still a failure' );

/* -- Printers ------------------------------------------------------------- */

cp_section( 'printers are paged through' );

$client = cp_client_with_token( 'tok-1' );

$GLOBALS['cp_responses'][] = cp_canned(
    200,
    [
        'printers'    => [
            [ 'printer_id' => 'p-1', 'name' => 'Warehouse Label Printer', 'status' => 'online', 'agent_name' => 'Warehouse PC' ],
            [ 'printer_id' => 'p-2', 'name' => 'Office Printer', 'status' => 'offline', 'agent_name' => 'Office PC' ],
        ],
        'next_cursor' => 'cur-2',
    ]
);
$GLOBALS['cp_responses'][] = cp_canned(
    200,
    [
        'printers'    => [ [ 'printer_id' => 'p-3', 'name' => 'Returns' ] ],
        'next_cursor' => null,
    ]
);

$printers = $client->get_printers();
cp_check( ! is_wp_error( $printers ), 'the list is returned' );
cp_same( 3, count( $printers ), 'printers from every page are included' );
cp_same( 2, cp_count(), 'one request per page' );
cp_check( false !== strpos( cp_at( 0 )['url'], '/api/v1/printers?limit=100' ), 'the first page asks for 100' );
cp_check( false !== strpos( cp_at( 1 )['url'], 'cursor=cur-2' ), 'the next page sends the cursor back unchanged' );
cp_same( 'Bearer tok-1', cp_header( cp_at( 0 ), 'Authorization' ), 'with the cached token as a Bearer' );
cp_same( 'GET', cp_at( 0 )['method'], 'as a GET' );
cp_same( 20, cp_at( 0 )['args']['timeout'], 'on a read timeout' );

cp_reset();
$GLOBALS['cp_responses'] = [];
for ( $page = 0; $page < 8; $page++ ) {
    $GLOBALS['cp_responses'][] = cp_canned( 200, [ 'printers' => [], 'next_cursor' => 'again' ] );
}
$client->get_printers();
cp_same( 5, cp_count(), 'endless paging stops at the page cap' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 403, [ 'error' => 'forbidden', 'message' => 'missing printers:read' ] );
$error = $client->get_printers();
cp_check( is_wp_error( $error ) && false !== strpos( $error->get_error_message(), 'printers:read' ), 'a refused listing says which scope is missing' );

/* -- Client context ------------------------------------------------------- */

cp_section( 'the token can be proven against an account' );

$client = cp_client_with_token( 'tok-1' );
$GLOBALS['cp_responses'][] = cp_canned( 200, [ 'account_name' => 'Acme Print Ops', 'client_app_name' => 'Shipping Desk' ] );
$context = $client->get_client_context();
cp_same( 'Acme Print Ops', $context['account_name'], 'the account behind the token is readable' );
cp_same( '/api/v1/me', parse_url( cp_last()['url'], PHP_URL_PATH ), 'from /api/v1/me' );

/* -- Sending a label ------------------------------------------------------ */

cp_section( 'a label is sent inline with 4x6 defaults' );

$client = cp_client_with_token( 'tok-1' );
$bytes  = "%PDF-1.4\nlabel\n";
$GLOBALS['cp_responses'][] = cp_canned( 201, [ 'print_job_id' => 'job-1', 'status' => 'pending' ] );

$result = $client->send_pdf_base64(
    $PRINTER,
    'Label Order 123',
    $bytes,
    [
        'idempotency_key' => 'sd-123-abc-20261214',
        'request_id'      => 'order-123-print-1',
    ]
);

cp_check( is_array( $result ) && 'job-1' === $result['print_job_id'], 'the created job is returned' );
cp_same( 1, cp_count(), 'in one request' );

$request = cp_last();
cp_same( 'https://public-api.cloudprint.me/api/v1/print-jobs/from-base64', $request['url'], 'posted to the base64 endpoint' );
cp_same( 'POST', $request['method'], 'as a POST' );

$payload = cp_payload( $request );
cp_same( base64_encode( $bytes ), $payload['document_base64'], 'the bytes are sent base64-encoded' );
cp_same( 'Label-Order-123.pdf', $payload['document_filename'], 'the title names the document in the dashboard' );
cp_same( 'pdf', $payload['document_format'], 'the format is declared rather than sniffed' );
cp_same( $PRINTER, $payload['printer_id'], 'the printer is named' );
cp_same( 'shipping_label', $payload['intent'], 'the intent is a shipping label' );
cp_same( 1, $payload['copies'], 'one copy' );
cp_same( 'none', $payload['scale_mode'], 'and no scaling, because the page box is already 4x6' );
cp_check( ! isset( $payload['media_width_mm'] ) && ! isset( $payload['dpi'] ), 'media size and dpi are left to the printer profile' );
cp_same( 'sd-123-abc-20261214', cp_header( $request, 'Idempotency-Key' ), 'the idempotency key is forwarded' );
cp_same( 'order-123-print-1', cp_header( $request, 'X-Request-Id' ), 'and the caller request id' );
cp_same( 'application/json', cp_header( $request, 'Content-Type' ), 'the body is JSON' );
cp_same( 'Bearer tok-1', cp_header( $request, 'Authorization' ), 'with the Bearer token' );
cp_same( 30, $request['args']['timeout'], 'on the print timeout' );

/* -- Documents CloudPrint will not accept --------------------------------- */

cp_section( 'an empty attachment tree is removed before upload' );

$probe = new Shipping_Desk_CloudPrint_Document_Probe( 'probe-id', 'probe-secret' );

/*
 * The shape EasyPost's FPDF renderer writes for USPS: a catalog carrying an /EmbeddedFiles name
 * tree with no entries. CloudPrint inspects every document and reads any embedded-files tree as
 * an attachment, answering 422 "Document failed security checks" - which is the refusal the store
 * reported, USPS only, while the ReportLab-drawn UPS labels printed.
 */
$usps = cp_label_pdf( "/Names << /EmbeddedFiles << /Names [\n  \n] >> >>" );

cp_check( false !== strpos( $usps, '/EmbeddedFiles' ), 'the fixture carries the tree that was refused' );

list( $prepared, $changed ) = $probe->prepare_for_test( $usps );

cp_check( $changed, 'it is changed' );
cp_check( false === strpos( $prepared, '/EmbeddedFiles' ), 'the attachment tree is gone' );
cp_check( false === strpos( $prepared, '/Names' ), 'and the empty dictionary that held it' );
cp_same( strlen( $usps ), strlen( $prepared ), 'at exactly the same length, so no cross-reference offset moves' );
cp_same( 0, strpos( $prepared, '%PDF-1.4' ), 'the header is untouched' );
cp_same(
    preg_match_all( '#\d+\s+\d+\s+obj#', $usps ),
    preg_match_all( '#\d+\s+\d+\s+obj#', $prepared ),
    'every object is still there'
);
cp_check( false !== strpos( $prepared, '/MediaBox [0 0 288 432]' ), 'and so is the page box' );
cp_check( false !== strpos( $prepared, 'startxref' ), 'the cross-reference pointer is kept' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 201, [ 'print_job_id' => 'job-usps' ] );
$client->send_pdf_base64( $PRINTER, 'USPS Label', $usps );

$payload = cp_payload( cp_last() );
$sent    = base64_decode( (string) $payload['document_base64'] );

cp_check( false === strpos( $sent, '/EmbeddedFiles' ), 'the uploaded body carries the cleaned document' );
cp_same( strlen( $usps ), strlen( $sent ), 'of the same size' );

cp_section( 'a document with a real attachment is not silently rewritten' );

$attached = cp_label_pdf(
    '/Names << /EmbeddedFiles << /Names [(label.xml) 4 0 R] >> >>',
    [
        '<< /Type /Filespec /F (label.xml) /EF << /F 5 0 R >> >>',
        "<< /Type /EmbeddedFile /Length 8 >>\nstream\n<xml/>\n\nendstream",
    ]
);

list( $kept, $changed ) = $probe->prepare_for_test( $attached );

cp_check( ! $changed, 'it is sent untouched' );
cp_same( $attached, $kept, 'byte for byte, because dropping a carrier attachment is not this plugin decision' );

cp_section( 'a document that needs nothing is sent byte for byte' );

$plain = cp_label_pdf();

list( $same, $changed ) = $probe->prepare_for_test( $plain );
cp_check( ! $changed, 'a label with no name tree is unchanged' );
cp_same( $plain, $same, 'byte for byte' );

list( $same, $changed ) = $probe->prepare_for_test( '%PDF-1.4 not really a label' );
cp_check( ! $changed, 'a file with no PDF structure is not parsed' );
cp_same( '%PDF-1.4 not really a label', $same, 'and comes back untouched' );

cp_section( 'the empty tree is found in either shape' );

$kids = cp_label_pdf( '/Names << /EmbeddedFiles << /Kids [ ] >> >>' );

list( $prepared, $changed ) = $probe->prepare_for_test( $kids );
cp_check( $changed && false === strpos( $prepared, '/EmbeddedFiles' ), 'a /Kids node with no entries is removed too' );

$shared = cp_label_pdf(
    '/Names << /Dests 4 0 R /EmbeddedFiles << /Names [ ] >> >>',
    [ '<< /Names [] >>' ]
);

list( $prepared, $changed ) = $probe->prepare_for_test( $shared );
cp_check( $changed, 'a tree standing beside another one is still removed' );
cp_check( false === strpos( $prepared, '/EmbeddedFiles' ), 'the attachment tree is gone' );
cp_check( false !== strpos( $prepared, '/Dests 4 0 R' ), 'and the name tree that matters is kept' );

cp_section( 'print options are whitelisted and clamped' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 201, [ 'print_job_id' => 'job-2' ] );
$client->send_pdf_base64(
    $PRINTER,
    'Label',
    '%PDF',
    [
        'copies'          => 3,
        'media_width_mm'  => 101.6,
        'media_height_mm' => 152.4,
        'scale_mode'      => 'fit',
        'color_mode'      => 'monochrome',
        'intent'          => 'nonsense',
        'dpi'             => 5000,
    ]
);

$payload = cp_payload( cp_last() );
cp_same( 3, $payload['copies'], 'copies can be overridden' );
cp_same( '101.6', (string) $payload['media_width_mm'], 'a media size can be set' );
cp_same( '152.4', (string) $payload['media_height_mm'], 'both dimensions' );
cp_same( 'fit', $payload['scale_mode'], 'and scaling' );
cp_same( 'monochrome', $payload['color_mode'], 'and colour handling' );
cp_same( 'shipping_label', $payload['intent'], 'an unknown intent falls back to a shipping label' );
cp_same( 2400, $payload['dpi'], 'dpi is clamped to what the API accepts' );

cp_section( 'what is refused before a request is made' );

cp_reset();
$error = $client->send_pdf_base64( '', 'Label', '%PDF' );
cp_check( is_wp_error( $error ) && 'cloudprint_printer_missing' === $error->get_error_code(), 'a missing printer is refused' );
cp_same( 0, cp_count(), 'before a request is made' );

$error = $client->send_pdf_base64( $PRINTER, 'Label', '' );
cp_check( is_wp_error( $error ) && 'cloudprint_empty_document' === $error->get_error_code(), 'an empty document is refused' );
cp_same( 0, cp_count(), 'before a request is made' );

/* -- Sending a URL -------------------------------------------------------- */

cp_section( 'a label that exists only as a URL is fetched by CloudPrint' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 201, [ 'print_job_id' => 'job-3' ] );
$client->send_pdf_url( $PRINTER, 'Label Order 9', 'https://files.example.com/labels/order-9.pdf' );

$request = cp_last();
cp_same( '/api/v1/print-jobs/from-url', parse_url( $request['url'], PHP_URL_PATH ), 'the from-url endpoint is used' );
$payload = cp_payload( $request );
cp_same( 'https://files.example.com/labels/order-9.pdf', $payload['document_url'], 'the URL is sent' );
cp_check( ! isset( $payload['document_base64'] ), 'and no bytes' );
cp_same( 'Label-Order-9.pdf', $payload['document_filename'], 'with a filename for the dashboard' );

cp_reset();
$error = $client->send_pdf_url( $PRINTER, 'Label', 'http://files.example.com/label.pdf' );
cp_check( is_wp_error( $error ) && 'cloudprint_insecure_document_url' === $error->get_error_code(), 'a plain http URL is refused' );
cp_same( 0, cp_count(), 'without a request' );

/* -- Failures ------------------------------------------------------------- */

cp_section( 'a failure says what the operator needs' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned(
    409,
    [
        'error'   => 'remote_printing.print_job.unsupported',
        'message' => 'The selected printer cannot route this document.',
        'details' => [ 'reason' => 'missing_pdf_renderer' ],
    ]
);
$error = $client->send_pdf_base64( $PRINTER, 'Label', '%PDF' );
cp_check( is_wp_error( $error ) && 'cloudprint_error' === $error->get_error_code(), 'a 409 is an error' );
cp_check( false !== strpos( $error->get_error_message(), 'cannot route' ), 'with the message' );
cp_check( false !== strpos( $error->get_error_message(), 'missing_pdf_renderer' ), 'and the reason that says why' );
cp_check( false === strpos( $error->get_error_message(), 'cpsec_test' ), 'without repeating the client secret' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 500, [ 'error' => 'internal' ], [ 'X-Request-Id' => 'req-123' ] );
$error = $client->send_pdf_base64( $PRINTER, 'Label', '%PDF' );
cp_check( false !== strpos( $error->get_error_message(), 'HTTP 500' ), 'a 5xx reports its status' );
cp_check( false !== strpos( $error->get_error_message(), 'req-123' ), 'and the request id support needs' );
cp_check( false === strpos( $error->get_error_message(), 'tok-1' ), 'without repeating the access token' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 502, '<html>bad gateway</html>' );
$error = $client->send_pdf_base64( $PRINTER, 'Label', '%PDF' );
cp_check( is_wp_error( $error ) && false !== strpos( $error->get_error_message(), 'HTTP 502' ), 'an HTML error page is an error, not a fatal' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 201, 'not json at all' );
$result = $client->send_pdf_base64( $PRINTER, 'Label', '%PDF' );
cp_check( is_array( $result ) && isset( $result['raw'] ), 'a 2xx with an unreadable body is still an accepted request' );

cp_reset();
$GLOBALS['cp_responses'][] = new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
$error = $client->send_pdf_base64( $PRINTER, 'Label', '%PDF' );
cp_check( is_wp_error( $error ) && false !== strpos( $error->get_error_message(), 'timed out' ), 'a transport failure is passed through untouched' );

/* -- A 401 ---------------------------------------------------------------- */

cp_section( 'a 401 refreshes the token once and retries once' );

$client = cp_client_with_token( 'tok-1' );
$GLOBALS['cp_responses'][] = cp_canned( 401, [ 'error' => 'unauthorized' ] );
$GLOBALS['cp_responses'][] = cp_canned( 200, cp_token_body( 'tok-2' ) );
$GLOBALS['cp_responses'][] = cp_canned( 200, [ 'printers' => [ [ 'printer_id' => 'p-1' ] ], 'next_cursor' => null ] );

$printers = $client->get_printers();
cp_same( 1, count( $printers ), 'the call succeeds after the refresh' );
cp_same( 3, cp_count(), 'in three requests: the call, the token, the call again' );
cp_same( 'Bearer tok-2', cp_header( cp_at( 2 ), 'Authorization' ), 'the retry uses the new token' );

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 401, [ 'error' => 'unauthorized' ] );
$GLOBALS['cp_responses'][] = cp_canned( 200, cp_token_body( 'tok-3' ) );
$GLOBALS['cp_responses'][] = cp_canned( 201, [ 'print_job_id' => 'job-4' ] );
$client->send_pdf_base64( $PRINTER, 'Label', '%PDF', [ 'idempotency_key' => 'sd-key-1' ] );
cp_same( 'sd-key-1', cp_header( cp_at( 0 ), 'Idempotency-Key' ), 'the create carries the key' );
cp_same(
    cp_header( cp_at( 0 ), 'Idempotency-Key' ),
    cp_header( cp_at( 2 ), 'Idempotency-Key' ),
    'and the retry reuses it, so a retry cannot print twice'
);

cp_reset();
$GLOBALS['cp_responses'][] = cp_canned( 401, [ 'error' => 'unauthorized' ] );
$GLOBALS['cp_responses'][] = cp_canned( 401, [ 'error' => 'invalid_client' ] );
$result = $client->send_pdf_base64( $PRINTER, 'Label', '%PDF' );
cp_check( is_wp_error( $result ), 'a second 401 is not retried a third time' );
cp_same( 2, cp_count(), 'so the request stops where CloudPrint stopped accepting it' );

/* -- Summary -------------------------------------------------------------- */

echo PHP_EOL;
printf( "Checks: %d, failures: %d\n", $GLOBALS['cp_checks'], $GLOBALS['cp_failures'] );
exit( $GLOBALS['cp_failures'] > 0 ? 1 : 0 );
