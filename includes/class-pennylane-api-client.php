<?php
/**
 * Pennylane API v2 client.
 *
 * Security notes:
 * - Uses wp_remote_* with TLS verification left ON (never sslverify=false).
 * - The bearer token is sent in the Authorization header and is never written
 *   to logs or error messages.
 * - All callers receive WP_Error on failure; no exceptions leak the token.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Api_Client {

	const BASE = 'https://app.pennylane.com/api/external/v2';

	private string $token;

	public function __construct( ?string $token = null ) {
		$raw         = null !== $token ? $token : Pennylane_Sync_Settings::api_token();
		// Same rule as on save, also covering the wp-config constant: the token
		// goes into an HTTP header, printable ASCII only.
		$this->token = (string) preg_replace( '/[^\x21-\x7E]/', '', $raw );
	}

	public function has_token(): bool {
		return '' !== $this->token;
	}

	/**
	 * Perform a GET request against the API.
	 *
	 * @param string              $path  Path beginning with '/'.
	 * @param array<string,mixed> $query Query args.
	 * @return array<string,mixed>|WP_Error Decoded JSON body or error.
	 */
	public function get( string $path, array $query = array() ) {
		return $this->request( 'GET', $path, $query );
	}

	/**
	 * Perform a PUT request: body-less (finalize) or with a partial JSON body
	 * (draft update). Needs the write scope `customer_invoices:all`.
	 *
	 * @param array<string,mixed>|null $payload
	 * @return array<string,mixed>|WP_Error Decoded JSON body (empty array on 204) or error.
	 */
	public function put( string $path, ?array $payload = null ) {
		return $this->request( 'PUT', $path, array(), $payload );
	}

	/**
	 * Perform a POST with a JSON body (creation endpoints). Needs the matching
	 * write scope on the token (`customer_invoices:all`, `customers:all`).
	 *
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>|WP_Error Decoded JSON body or error.
	 */
	public function post( string $path, array $body ) {
		return $this->request( 'POST', $path, array(), $body );
	}

	/**
	 * Shared request path: auth, encoding, error taxonomy, rate-limit logging.
	 *
	 * @param array<string,mixed>      $query
	 * @param array<string,mixed>|null $payload JSON body (POST only).
	 * @return array<string,mixed>|WP_Error
	 */
	private function request( string $method, string $path, array $query = array(), ?array $payload = null ) {
		if ( ! $this->has_token() ) {
			return new WP_Error( 'pennylane_no_token', __( 'Pennylane API token not configured.', 'heave-invoice-manager-for-pennylane' ) );
		}

		$url = self::BASE . $path;
		if ( ! empty( $query ) ) {
			// Build the query string ourselves with RFC3986 encoding so the JSON
			// `filter` value (brackets, quotes, braces) is encoded exactly once.
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}

		$args = array(
			'method'    => $method,
			'timeout'     => 20,
			'sslverify'   => true,
			'redirection' => 0, // The API never redirects; never relay the bearer token elsewhere.
			'headers'   => array(
				'Authorization' => 'Bearer ' . $this->token,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $payload ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $payload );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			// Strip any chance of the token surfacing in a transport error.
			self::log_api_error( 0, 'transport: ' . $response->get_error_code(), null );
			return new WP_Error( 'pennylane_http', __( 'Could not connect to Pennylane.', 'heave-invoice-manager-for-pennylane' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( 401 === $code || 403 === $code ) {
			self::log_api_error( $code, 'auth', $response );
			return new WP_Error( 'pennylane_auth', __( 'Pennylane authentication refused (invalid token or insufficient scope).', 'heave-invoice-manager-for-pennylane' ), array( 'status' => $code ) );
		}
		if ( 429 === $code ) {
			$retry = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			self::log_api_error( $code, 'rate-limit', $response );
			return new WP_Error(
				'pennylane_rate',
				__( 'Pennylane rate limit reached (25 requests per 5 seconds per account).', 'heave-invoice-manager-for-pennylane' ),
				array(
					'status'      => $code,
					'retry_after' => $retry > 0 ? $retry : 5,
				)
			);
		}
		if ( $code < 200 || $code >= 300 ) {
			self::log_api_error( $code, 'http', $response );
			return new WP_Error(
				'pennylane_status',
				sprintf( /* translators: %d: HTTP status code. */ __( 'Unexpected Pennylane response (HTTP %d).', 'heave-invoice-manager-for-pennylane' ), $code ),
				array(
					'status' => $code,
					'detail' => self::error_detail( $body ),
				)
			);
		}

		// 204 No Content and other empty successes.
		if ( '' === trim( $body ) ) {
			return array();
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'pennylane_json', __( 'Unreadable Pennylane response.', 'heave-invoice-manager-for-pennylane' ) );
		}

		return $data;
	}

	/**
	 * Pennylane's own explanation of a refused request (e.g. why a draft can't
	 * be finalized), flattened to one plain-text line for the admin. The error
	 * body never carries the token; it is still stripped of markup and capped.
	 */
	private static function error_detail( string $body ): string {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return '';
		}
		$parts = array();
		foreach ( array( 'message', 'error', 'details', 'errors' ) as $key ) {
			if ( ! isset( $data[ $key ] ) ) {
				continue;
			}
			$value = $data[ $key ];
			if ( is_scalar( $value ) ) {
				if ( '' !== (string) $value ) {
					$parts[] = (string) $value;
				}
				continue;
			}
			if ( is_array( $value ) ) {
				array_walk_recursive(
					$value,
					static function ( $leaf, $field ) use ( &$parts ): void {
						if ( is_scalar( $leaf ) && '' !== (string) $leaf ) {
							$parts[] = ( is_string( $field ) ? $field . ': ' : '' ) . (string) $leaf;
						}
					}
				);
			}
		}
		$text = trim( wp_strip_all_tags( implode( ' ; ', array_unique( $parts ) ) ) );
		return mb_substr( $text, 0, 400 );
	}

	/**
	 * Build a Pennylane filter string from a field/operator/value triple.
	 *
	 * @param mixed $value Scalar or array (for the `in` operator).
	 */
	public static function filter( string $field, string $operator, mixed $value ): string {
		return wp_json_encode(
			array(
				array(
					'field'    => $field,
					'operator' => $operator,
					'value'    => $value,
				),
			)
		);
	}

	/**
	 * Lightweight connectivity check.
	 *
	 * @return true|WP_Error
	 */
	public function test_connection() {
		$result = $this->get( '/customer_invoices', array( 'limit' => 1 ) );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Fetch a single invoice by Pennylane id.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public function get_invoice( int $id ) {
		return $this->get( '/customer_invoices/' . $id );
	}

	const LOG_OPTION = 'pennylane_sync_api_log';
	const LOG_MAX    = 15;

	/**
	 * Record an API error to a small rolling log (visible in settings) and to
	 * the PHP error log. Never logs the token or full URLs.
	 *
	 * @param int                   $code     HTTP status (0 for transport error).
	 * @param string                $kind     Short category.
	 * @param array<mixed>|null     $response wp_remote response (for headers).
	 */
	private static function log_api_error( int $code, string $kind, $response ): void {
		$remaining = '';
		$reset     = '';
		if ( is_array( $response ) ) {
			$remaining = (string) wp_remote_retrieve_header( $response, 'ratelimit-remaining' );
			$reset     = (string) wp_remote_retrieve_header( $response, 'ratelimit-reset' );
		}

		$log   = get_option( self::LOG_OPTION, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'time'      => time(),
			'code'      => $code,
			'kind'      => $kind,
			'remaining' => $remaining,
			'reset'     => $reset,
		);
		if ( count( $log ) > self::LOG_MAX ) {
			$log = array_slice( $log, -self::LOG_MAX );
		}
		update_option( self::LOG_OPTION, $log, false );

		// WooCommerce > Status > Logs (source "heave-invoice-manager-for-pennylane").
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning(
				sprintf( 'Pennylane API error code=%d kind=%s remaining=%s reset=%s', $code, $kind, $remaining, $reset ),
				array( 'source' => 'heave-invoice-manager-for-pennylane' )
			);
		}
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_log(): array {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	const PDF_URL_TTL = 10 * MINUTE_IN_SECONDS;

	private static function pdf_cache_key( int $id ): string {
		return 'pennylane_pdf_url_' . $id;
	}

	/**
	 * Resolve a public PDF URL for an invoice id.
	 *
	 * Caches the resolved URL briefly so repeated downloads don't make a second
	 * API round-trip. Pass $force to bypass the cache (e.g. after a stale URL).
	 *
	 * @return string|WP_Error
	 */
	public function get_invoice_pdf_url( int $id, bool $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::pdf_cache_key( $id ) );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		$invoice = $this->get_invoice( $id );
		if ( is_wp_error( $invoice ) ) {
			return $invoice;
		}
		$url = isset( $invoice['public_file_url'] ) ? (string) $invoice['public_file_url'] : '';
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return new WP_Error( 'pennylane_no_pdf', __( 'No PDF link available for this invoice.', 'heave-invoice-manager-for-pennylane' ) );
		}

		set_transient( self::pdf_cache_key( $id ), $url, self::PDF_URL_TTL );
		return $url;
	}

	public static function clear_pdf_url_cache( int $id ): void {
		delete_transient( self::pdf_cache_key( $id ) );
	}
}
