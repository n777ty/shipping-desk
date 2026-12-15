<?php
/**
 * CloudPrint API client.
 *
 * CloudPrint is the second silent-print service, alongside PrintNode. It is server-to-server
 * OAuth2 (client credentials): a short-lived Bearer token is fetched once and cached, printers
 * are read through the account's connected agents, and a label is sent as a PDF either inline
 * (base64) or by URL for CloudPrint to fetch itself.
 *
 * Three properties of the CloudPrint API shape this class:
 *
 * - **The token lives 900 seconds.** Asking for one per print would double the calls, so it is
 *   cached in a transient keyed by the credentials themselves: changing either credential makes
 *   a stale token unreachable rather than merely unreferenced.
 * - **A printer id is a UUID, not a number.** Every id the worker hands back is passed through
 *   unchanged, and printer_id_is_valid() is the one definition of "usable" for callers.
 * - **A 201 means the job exists, not that paper came out.** Nothing here retries a create; the
 *   caller decides, and an Idempotency-Key keeps a retried request from printing twice.
 *
 * @link https://cloudprint.me/docs/api/v1/
 */
class Shipping_Desk_CloudPrint_Client {

	const BASE_URL      = 'https://public-api.cloudprint.me';
	const TOKEN_PATH    = '/oauth/token';
	const CONTEXT_PATH  = '/api/v1/me';
	const PRINTERS_PATH = '/api/v1/printers';
	const BASE64_PATH   = '/api/v1/print-jobs/from-base64';
	const URL_PATH      = '/api/v1/print-jobs/from-url';

	/**
	 * The permissions this client actually uses: read the printers, upload a document, create a
	 * job. `print_jobs:read` is deliberately absent until something reads a job back, because
	 * requesting a scope the client app was never granted fails the whole token request with
	 * `400 invalid_scope` - which would break printing, not just the unused capability.
	 */
	const SCOPE = 'printers:read documents:write print_jobs:write';

	const TIMEOUT_TOKEN = 15;
	const TIMEOUT_READ  = 20;
	const TIMEOUT_PRINT = 30;

	/** Renew this many seconds before CloudPrint's 900-second token lifetime runs out. */
	const TOKEN_MARGIN = 60;

	/** A token is only ever read on the plugin's own screens, so it lives in a transient. */
	const TOKEN_TRANSIENT = 'shipping_desk_cloudprint_token_';

	/** More printers than this on one account is not a label-printer workflow. */
	const MAX_PRINTER_PAGES = 5;

	/** @var string */
	protected $client_id;

	/** @var string */
	protected $client_secret;

	/** @var string|null Token remembered for this PHP request only. */
	protected $token = null;

	public function __construct( $client_id = null, $client_secret = null ) {
		$this->client_id     = trim( (string) ( null !== $client_id ? $client_id : get_option( 'shipping_desk_cloudprint_client_id', '' ) ) );
		$this->client_secret = trim( (string) ( null !== $client_secret ? $client_secret : get_option( 'shipping_desk_cloudprint_client_secret', '' ) ) );
	}

	/**
	 * Whether both halves of the API credential pair are present.
	 *
	 * The settings page and the readiness check ask this, so "configured" has one answer.
	 *
	 * @return bool
	 */
	public function has_credentials() {
		return '' !== $this->client_id && '' !== $this->client_secret;
	}

	/**
	 * The stored credential pair, or a WP_Error naming what is missing.
	 *
	 * @return array|WP_Error ['client_id' => string, 'client_secret' => string]
	 */
	public function get_credentials() {
		if ( ! $this->has_credentials() ) {
			return new WP_Error( 'no_cloudprint_credentials', __( 'CloudPrint Client ID and Client Secret are not set.', 'shipping-desk' ) );
		}

		return [
			'client_id'     => $this->client_id,
			'client_secret' => $this->client_secret,
		];
	}

	/**
	 * Whether a value looks like a CloudPrint printer UUID.
	 *
	 * A printer id is the one setting a wrong value cannot recover from: it is never an integer,
	 * and a truncated paste would fail at print time with "not found" rather than at save time.
	 *
	 * @param mixed $printer_id Candidate id.
	 * @return bool
	 */
	public static function printer_id_is_valid( $printer_id ) {
		return 1 === preg_match(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
			strtolower( trim( (string) $printer_id ) )
		);
	}

	/**
	 * A Bearer token, from the transient cache when it is still good.
	 *
	 * @return string|WP_Error
	 */
	public function get_access_token() {
		if ( null !== $this->token ) {
			return $this->token;
		}

		$credentials = $this->get_credentials();
		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		$cache_key = $this->token_cache_key( $credentials );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) && ! empty( $cached['access_token'] ) && time() < (int) ( isset( $cached['expires_at'] ) ? $cached['expires_at'] : 0 ) ) {
			$this->token = (string) $cached['access_token'];
			return $this->token;
		}

		return $this->fetch_access_token( $credentials, $cache_key );
	}

	/**
	 * Drop the cached token for the configured credentials.
	 *
	 * Called after a 401 (CloudPrint's own advice: refresh once, retry once) and whenever the
	 * credentials are saved.
	 *
	 * @return void
	 */
	public function forget_token() {
		$this->token = null;

		$credentials = $this->get_credentials();
		if ( is_wp_error( $credentials ) ) {
			return;
		}

		delete_transient( $this->token_cache_key( $credentials ) );
	}

	/**
	 * Cache key for a credential pair.
	 *
	 * The pair is hashed into the name, so a changed id or secret can never be served an old
	 * token: the key it was stored under no longer exists.
	 *
	 * @param array $credentials Result of get_credentials().
	 * @return string
	 */
	protected function token_cache_key( array $credentials ) {
		return self::TOKEN_TRANSIENT . substr( md5( $credentials['client_id'] . '|' . $credentials['client_secret'] ), 0, 12 );
	}

	/**
	 * Exchange the credentials for a Bearer token and cache it.
	 *
	 * @param array  $credentials Result of get_credentials().
	 * @param string $cache_key   Transient key for this credential pair.
	 * @return string|WP_Error
	 */
	protected function fetch_access_token( array $credentials, $cache_key ) {
		$response = wp_remote_post(
			self::BASE_URL . self::TOKEN_PATH,
			[
				'headers' => [
					'Content-Type' => 'application/x-www-form-urlencoded',
					'Accept'       => 'application/json',
				],
				'body'    => http_build_query(
					[
						'grant_type'    => 'client_credentials',
						'client_id'     => $credentials['client_id'],
						'client_secret' => $credentials['client_secret'],
						'scope'         => (string) apply_filters( 'shipping_desk_cloudprint_scope', self::SCOPE ),
					]
				),
				'timeout' => self::TIMEOUT_TOKEN,
			]
		);

		$data = $this->decode_response( $response );
		if ( is_wp_error( $data ) ) {
			return $this->token_error( $data );
		}

		if ( empty( $data['access_token'] ) || ! is_string( $data['access_token'] ) ) {
			return new WP_Error( 'cloudprint_token_error', __( 'CloudPrint did not return an access token.', 'shipping-desk' ) );
		}

		$expires_in = isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 900;
		if ( $expires_in < 1 ) {
			$expires_in = 900;
		}

		$ttl         = max( 30, $expires_in - self::TOKEN_MARGIN );
		$this->token = (string) $data['access_token'];

		set_transient(
			$cache_key,
			[
				'access_token' => $this->token,
				'expires_at'   => time() + $ttl,
			],
			$ttl
		);

		return $this->token;
	}

	/**
	 * Turn a token-endpoint failure into something an operator can act on.
	 *
	 * "invalid_client" is accurate and useless. The two cases worth naming are a wrong secret
	 * (the usual paste error) and a client app that was not granted the scopes this plugin
	 * needs, because the second one cannot be fixed by re-pasting the credentials.
	 *
	 * @param WP_Error $error Decoded failure from decode_response().
	 * @return WP_Error
	 */
	protected function token_error( WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 401 === $status ) {
			return new WP_Error(
				'cloudprint_auth_failed',
				__( 'CloudPrint rejected the Client ID or Client Secret. Check both, then save again.', 'shipping-desk' )
			);
		}

		if ( false !== stripos( $error->get_error_message(), 'invalid_scope' ) ) {
			return new WP_Error(
				'cloudprint_scope_missing',
				sprintf(
					/* translators: %s: space-separated OAuth scopes */
					__( 'The CloudPrint client app is missing a permission this plugin needs. Grant it these scopes: %s', 'shipping-desk' ),
					(string) apply_filters( 'shipping_desk_cloudprint_scope', self::SCOPE )
				)
			);
		}

		return new WP_Error( 'cloudprint_token_error', $error->get_error_message() );
	}

	/**
	 * Perform an authenticated request and decode the answer.
	 *
	 * A Bearer token can expire between two calls, so a 401 refreshes the token once and retries
	 * the original request once. The retry reuses the same arguments, which is what keeps an
	 * Idempotency-Key identical and a retried create from producing a second job.
	 *
	 * @param string $method GET or POST.
	 * @param string $path   Path beginning with a slash, query string included.
	 * @param array  $args   wp_remote_* arguments; 'request_id' is lifted into a header.
	 * @return array|WP_Error
	 */
	public function request( $method, $path, array $args = [] ) {
		$method = strtoupper( (string) $method );

		$token = $this->get_access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = $this->send( $method, $path, $args, $token );

		if ( ! is_wp_error( $response ) && 401 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$this->forget_token();

			$token = $this->get_access_token();
			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$response = $this->send( $method, $path, $args, $token );
		}

		return $this->decode_response( $response );
	}

	/**
	 * One HTTP call with the Bearer token and a request id attached.
	 *
	 * @param string $method GET or POST.
	 * @param string $path   Path and query string.
	 * @param array  $args   wp_remote_* arguments.
	 * @param string $token  Bearer token.
	 * @return array|WP_Error Raw wp_remote_* response.
	 */
	protected function send( $method, $path, array $args, $token ) {
		$request_id = isset( $args['request_id'] ) ? trim( (string) $args['request_id'] ) : '';
		unset( $args['request_id'] );

		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : [];
		unset( $args['headers'] );

		$headers = array_merge(
			[
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
				// CloudPrint returns this on every response; sending one as well makes a support
				// request findable from either side.
				'X-Request-Id'  => '' !== $request_id ? substr( $request_id, 0, 128 ) : $this->request_id(),
			],
			$headers
		);

		$args['headers'] = $headers;
		if ( ! isset( $args['timeout'] ) ) {
			$args['timeout'] = 'GET' === $method ? self::TIMEOUT_READ : self::TIMEOUT_PRINT;
		}

		$url = self::BASE_URL . $path;

		return 'GET' === $method ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args );
	}

	/**
	 * A caller-generated request id for tracing, when the caller has nothing better.
	 *
	 * @return string
	 */
	protected function request_id() {
		return 'shipping-desk-' . substr( md5( uniqid( '', true ) ), 0, 16 );
	}

	/**
	 * Decode a response body and turn a failure into a readable WP_Error.
	 *
	 * CloudPrint answers errors as `{error, error_code, message, details:{reason}}`. The message
	 * is preferred, `details.reason` is appended because it is the part that says *why* a route
	 * was refused, and a 5xx carries the request id, which is the only thing support can search.
	 *
	 * @param array|WP_Error $response Raw wp_remote_* response.
	 * @return array|WP_Error Decoded body, or a WP_Error carrying the HTTP status.
	 */
	protected function decode_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = trim( (string) wp_remote_retrieve_body( $response ) );
		$data = '' === $body ? [] : json_decode( $body, true );

		if ( $code >= 200 && $code < 300 ) {
			if ( is_array( $data ) ) {
				return $data;
			}
			// A 2xx with an unreadable body is still an accepted request; the caller checks for
			// the field it needs rather than treating this as a failure.
			return [ 'raw' => $body ];
		}

		$message = '';
		if ( is_array( $data ) ) {
			foreach ( [ 'message', 'error_description', 'error' ] as $key ) {
				if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
					$message = $data[ $key ];
					break;
				}
			}
			if ( ! empty( $data['details']['reason'] ) && is_string( $data['details']['reason'] ) ) {
				$message = '' === $message
					? $data['details']['reason']
					: $message . ' (' . $data['details']['reason'] . ')';
			}
		}

		if ( '' === $message ) {
			$message = sprintf(
				/* translators: %d: HTTP status code */
				__( 'CloudPrint returned HTTP %d.', 'shipping-desk' ),
				$code
			);
		} elseif ( $code >= 500 ) {
			// An operator needs to see the difference between "the printer refused this" and
			// "CloudPrint is unwell"; only the second is worth reporting to support.
			$message = sprintf(
				/* translators: 1: HTTP status code, 2: error message from CloudPrint */
				__( 'CloudPrint returned HTTP %1$d: %2$s', 'shipping-desk' ),
				$code,
				$message
			);
		}

		if ( $code >= 500 ) {
			$request_id = trim( (string) wp_remote_retrieve_header( $response, 'x-request-id' ) );
			if ( '' !== $request_id ) {
				$message = sprintf(
					/* translators: 1: error message, 2: CloudPrint request id */
					__( '%1$s (request %2$s)', 'shipping-desk' ),
					$message,
					$request_id
				);
			}
		}

		return new WP_Error( 'cloudprint_error', $message, [ 'status' => $code ] );
	}

	/**
	 * Every printer visible to this account's connected agents.
	 *
	 * The list is one stable id per physical queue, which is what a setting must store: a queue
	 * name is display text and can be renamed.
	 *
	 * Paging stops at MAX_PRINTER_PAGES. A workflow that prints labels has a handful of printers,
	 * and an account with hundreds would otherwise make the settings page wait on five calls
	 * before showing one list.
	 *
	 * @return array|WP_Error Flat list of printer arrays.
	 */
	public function get_printers() {
		$printers = [];
		$cursor   = '';

		for ( $page = 0; $page < self::MAX_PRINTER_PAGES; $page++ ) {
			$path = self::PRINTERS_PATH . '?limit=100';
			if ( '' !== $cursor ) {
				$path .= '&cursor=' . rawurlencode( $cursor );
			}

			$result = $this->request( 'GET', $path );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( ! empty( $result['printers'] ) && is_array( $result['printers'] ) ) {
				foreach ( $result['printers'] as $printer ) {
					if ( is_array( $printer ) ) {
						$printers[] = $printer;
					}
				}
			}

			$cursor = isset( $result['next_cursor'] ) ? trim( (string) $result['next_cursor'] ) : '';
			if ( '' === $cursor ) {
				break;
			}
		}

		return $printers;
	}

	/**
	 * Which account and client app the current token represents.
	 *
	 * A valid token pointed at the wrong account prints labels in the wrong building, so this is
	 * the one call that proves the wiring before a label is spent.
	 *
	 * @return array|WP_Error
	 */
	public function get_client_context() {
		return $this->request( 'GET', self::CONTEXT_PATH );
	}

	/**
	 * Send a PDF that is already in memory.
	 *
	 * Inline base64 keeps the label's bytes out of CloudPrint's fetch path: the carrier's own
	 * URL can be signed, short-lived or unreachable from outside, and a label that is already
	 * downloaded cannot fail to download again.
	 *
	 * @param string $printer_id CloudPrint printer UUID.
	 * @param string $title      Job title, used as the document filename.
	 * @param string $bytes      PDF bytes.
	 * @param array  $options    Print options, plus idempotency_key and request_id.
	 * @return array|WP_Error    The created print job.
	 */
	public function send_pdf_base64( $printer_id, $title, $bytes, array $options = [] ) {
		$bytes = (string) $bytes;
		if ( '' === $bytes ) {
			return new WP_Error( 'cloudprint_empty_document', __( 'There was no label file to send to CloudPrint.', 'shipping-desk' ) );
		}

		/*
		 * What is uploaded has to pass CloudPrint's document inspection, and one carrier's label
		 * does not - see prepare_document(). A document that needs no change is sent byte for
		 * byte, so this is not a re-encoding step.
		 */
		list( $bytes ) = $this->prepare_document( $bytes );

		return $this->create_job(
			self::BASE64_PATH,
			[
				'document_base64'   => base64_encode( $bytes ),
				'document_filename' => $this->document_filename( $title ),
				'document_format'   => 'pdf',
			],
			$printer_id,
			$options
		);
	}

	/**
	 * The bytes to upload, with a name tree CloudPrint's inspection refuses removed.
	 *
	 * CloudPrint inspects every document before a job exists and answers **422** - "the document
	 * did not pass security checks" - for malware, a malformed or encrypted structure, active
	 * content, embedded files and unsafe page dimensions.
	 *
	 * EasyPost's USPS labels are drawn by FPDF and their catalog carries an *empty* embedded-files
	 * name tree:
	 *
	 *     /Names << /EmbeddedFiles << /Names [ ] >> >>
	 *
	 * Nothing was attached - the tree has no entries - but to an inspector looking for embedded
	 * files it is indistinguishable from one that holds them, and the label is refused. That is
	 * why every USPS label from EasyPost was refused while UPS labels printed: UPS labels are
	 * ReportLab's and carry no name tree at all.
	 *
	 * Only that empty tree is removed, and only when the document holds no actual attachment: a
	 * document with a `/Filespec` or an `/EmbeddedFile` stream is sent untouched, because removing
	 * a file the carrier really attached would be a worse answer than a refused print. The
	 * replacement is the same length as what it replaces, so every cross-reference offset stays
	 * correct - no rebuild, no re-encoding, and nothing of the page or its ink is touched.
	 *
	 * @param string $bytes PDF bytes.
	 * @return array [ bytes, changed? ]
	 */
	protected function prepare_document( $bytes ) {
		$bytes = (string) $bytes;

		if ( 0 !== strpos( $bytes, '%PDF' ) || false === strpos( $bytes, '/EmbeddedFiles' ) ) {
			return [ $bytes, false ];
		}

		// A real attachment is content, and this is not the place to decide to drop it.
		if ( false !== strpos( $bytes, '/Filespec' ) || preg_match( '#/Type\s*/EmbeddedFile\b#', $bytes ) ) {
			return [ $bytes, false ];
		}

		$patterns = [
			// The tree, together with the /Names dictionary that held nothing else. An empty
			// /Names left behind would be a second thing for an inspector to look at.
			'#/Names\s*<<\s*/EmbeddedFiles\s*<<\s*(?:/Names\s*\[\s*\]|/Kids\s*\[\s*\])\s*>>\s*>>#',
			// Just the entry, when /Names also holds a tree that does matter.
			'#/EmbeddedFiles\s*<<\s*(?:/Names\s*\[\s*\]|/Kids\s*\[\s*\])\s*>>#',
		];

		foreach ( $patterns as $pattern ) {
			if ( ! preg_match( $pattern, $bytes, $match, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}

			$found    = $match[0][0];
			$prepared = substr( $bytes, 0, $match[0][1] )
				. str_repeat( ' ', strlen( $found ) )
				. substr( $bytes, $match[0][1] + strlen( $found ) );

			if ( $this->document_is_intact( $bytes, $prepared ) ) {
				return [ $prepared, true ];
			}
		}

		return [ $bytes, false ];
	}

	/**
	 * Whether an in-place edit left the file's structure exactly as it was.
	 *
	 * Every entry in a cross-reference table is a byte offset, so an edit that changes the length
	 * of the file silently corrupts it. These are the four things that would break: the header,
	 * the length, the object count, and `startxref` still landing on the table it names. A bytes
	 * swap that fails any of them is not used, and the original document is sent instead.
	 *
	 * @param string $before Original bytes.
	 * @param string $after  Edited bytes.
	 * @return bool
	 */
	protected function document_is_intact( $before, $after ) {
		if ( 0 !== strpos( $after, '%PDF' ) || strlen( $before ) !== strlen( $after ) ) {
			return false;
		}

		if ( preg_match_all( '#\d+\s+\d+\s+obj#', $before ) !== preg_match_all( '#\d+\s+\d+\s+obj#', $after ) ) {
			return false;
		}

		if ( ! preg_match( '#startxref\s+(\d+)#', $before, $was ) || ! preg_match( '#startxref\s+(\d+)#', $after, $is ) ) {
			return false;
		}

		if ( $was[1] !== $is[1] ) {
			return false;
		}

		// The table itself - or, for a cross-reference stream, the object that holds it.
		$at = substr( $after, (int) $is[1], 4 );

		return 'xref' === $at || 1 === preg_match( '#^\d#', $at );
	}

	/**
	 * Send a PDF CloudPrint fetches itself.
	 *
	 * The fallback for a provider whose label exists only as a URL. CloudPrint requires a public
	 * https address and rejects localhost, private networks and embedded credentials, so the
	 * scheme is checked here rather than paying for a round trip to be told.
	 *
	 * @param string $printer_id CloudPrint printer UUID.
	 * @param string $title      Job title, used as the document filename.
	 * @param string $url        Public https URL of the PDF.
	 * @param array  $options    Print options, plus idempotency_key and request_id.
	 * @return array|WP_Error    The created print job.
	 */
	public function send_pdf_url( $printer_id, $title, $url, array $options = [] ) {
		$url    = trim( (string) $url );
		$parts  = wp_parse_url( $url );
		$scheme = is_array( $parts ) && isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';

		if ( '' === $url || 'https' !== $scheme ) {
			return new WP_Error(
				'cloudprint_insecure_document_url',
				__( 'CloudPrint can only fetch a label from a public https address, so this one was not sent.', 'shipping-desk' )
			);
		}

		return $this->create_job(
			self::URL_PATH,
			[
				'document_url'      => $url,
				'document_filename' => $this->document_filename( $title ),
				'document_format'   => 'pdf',
			],
			$printer_id,
			$options
		);
	}

	/**
	 * Build and POST a print job.
	 *
	 * The defaults are what a 4x6 shipping label wants: one copy, the shipping_label intent, and
	 * no scaling, because the PDF's page box is already the label's true size. Media size and DPI
	 * are left to the printer's own profile, exactly as the PrintNode path leaves them - sending a
	 * media size the printer is not loaded with is a way to print a label at the wrong size.
	 *
	 * @param string $path       Endpoint path.
	 * @param array  $document   document_* fields for this transport.
	 * @param string $printer_id CloudPrint printer UUID.
	 * @param array  $options    Caller overrides.
	 * @return array|WP_Error
	 */
	protected function create_job( $path, array $document, $printer_id, array $options ) {
		$printer_id = trim( (string) $printer_id );
		if ( '' === $printer_id ) {
			return new WP_Error( 'cloudprint_printer_missing', __( 'CloudPrint printer not selected.', 'shipping-desk' ) );
		}

		$payload = array_merge(
			[
				'printer_id'  => $printer_id,
				'copies'      => 1,
				'intent'      => 'shipping_label',
				'color_mode'  => 'default',
				'duplex_mode' => 'default',
				'scale_mode'  => 'none',
				'orientation' => 'default',
			],
			$document,
			$this->print_options( $options )
		);

		$args = [
			'headers' => [ 'Content-Type' => 'application/json' ],
			'body'    => wp_json_encode( $payload ),
			'timeout' => self::TIMEOUT_PRINT,
		];

		// A create is the one request worth making idempotent: a timeout after CloudPrint accepted
		// it must not become a second label. The caller supplies the key, so its retry rules are
		// the caller's business.
		if ( ! empty( $options['idempotency_key'] ) ) {
			$key = trim( (string) $options['idempotency_key'] );
			if ( '' !== $key ) {
				$args['headers']['Idempotency-Key'] = substr( $key, 0, 128 );
			}
		}

		if ( ! empty( $options['request_id'] ) ) {
			$args['request_id'] = (string) $options['request_id'];
		}

		return $this->request( 'POST', $path, $args );
	}

	/**
	 * Whitelist and clamp the print options CloudPrint accepts.
	 *
	 * Only what the caller actually passed is sent, so the API's own defaults stay in charge of
	 * everything this plugin has no opinion about.
	 *
	 * @param array $options Raw caller options.
	 * @return array
	 */
	protected function print_options( array $options ) {
		$clean = [];

		if ( isset( $options['copies'] ) && is_numeric( $options['copies'] ) ) {
			$clean['copies'] = (int) max( 1, min( 99, (int) $options['copies'] ) );
		}

		$enums = [
			'intent'      => [ 'document', 'shipping_label', 'product_label', 'invoice', 'packing_slip', 'a4_document', 'receipt' ],
			'color_mode'  => [ 'default', 'monochrome', 'color' ],
			'duplex_mode' => [ 'default', 'simplex', 'duplex_long_edge', 'duplex_short_edge' ],
			'scale_mode'  => [ 'none', 'fit' ],
			'orientation' => [ 'default', 'portrait', 'landscape' ],
		];

		foreach ( $enums as $key => $allowed ) {
			if ( isset( $options[ $key ] ) && in_array( (string) $options[ $key ], $allowed, true ) ) {
				$clean[ $key ] = (string) $options[ $key ];
			}
		}

		$numbers = [
			'media_width_mm'   => [ 1, 2000 ],
			'media_height_mm'  => [ 1, 2000 ],
			'offset_x_mm'      => [ -2000, 2000 ],
			'offset_y_mm'      => [ -2000, 2000 ],
			'margin_top_mm'    => [ 0, 2000 ],
			'margin_right_mm'  => [ 0, 2000 ],
			'margin_bottom_mm' => [ 0, 2000 ],
			'margin_left_mm'   => [ 0, 2000 ],
		];

		foreach ( $numbers as $key => $range ) {
			if ( isset( $options[ $key ] ) && is_numeric( $options[ $key ] ) ) {
				$clean[ $key ] = (float) max( $range[0], min( $range[1], (float) $options[ $key ] ) );
			}
		}

		if ( isset( $options['dpi'] ) && is_numeric( $options['dpi'] ) ) {
			$clean['dpi'] = (int) max( 72, min( 2400, (int) $options['dpi'] ) );
		}

		return $clean;
	}

	/**
	 * A safe filename for the document CloudPrint stores.
	 *
	 * CloudPrint has no job title; the filename is what its dashboard shows an operator, so the
	 * label's title goes there. The extension is what format detection reads.
	 *
	 * @param string $title Job title.
	 * @return string
	 */
	protected function document_filename( $title ) {
		$title = trim( (string) $title );
		if ( '' === $title ) {
			$title = 'label';
		}

		$title = sanitize_file_name( $title );
		if ( '' === $title ) {
			$title = 'label';
		}

		if ( ! preg_match( '/\.pdf$/i', $title ) ) {
			$title .= '.pdf';
		}

		return $title;
	}
}
