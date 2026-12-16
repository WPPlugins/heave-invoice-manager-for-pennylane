<?php
/**
 * Secure invoice PDF proxy.
 *
 * The download link carries only the WooCommerce order id (+ a nonce). The
 * Pennylane invoice id is read server-side from the order meta — never trusted
 * from the request — which prevents enumerating other customers' invoices (IDOR).
 *
 * Access checks, in order:
 *   1. User must be logged in.
 *   2. Nonce bound to the specific order must verify.
 *   3. The order must belong to the current user, OR the user must hold
 *      `manage_woocommerce` (shop manager / admin).
 *
 * The PDF is streamed from Pennylane through the server; the public_file_url is
 * never exposed to the browser (see ADR 0001).
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Download {

	const ACTION = 'pennylane_download_invoice';

	public function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		// No nopriv handler: anonymous users must not reach this at all.
	}

	/**
	 * Build a signed download URL for an order, for the current user.
	 */
	public static function url_for_order( int $order_id ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION . '&order_id=' . $order_id ),
			self::ACTION . '_' . $order_id
		);
	}

	public function handle(): void {
		if ( ! is_user_logged_in() ) {
			auth_redirect();
			exit;
		}

		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		if ( $order_id <= 0 ) {
			wp_die( esc_html__( 'Invalid order.', 'heave-invoice-manager-for-pennylane' ), '', array( 'response' => 400 ) );
		}

		// Nonce bound to this specific order.
		check_admin_referer( self::ACTION . '_' . $order_id );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) { // Also rejects refunds, which have no customer.
			wp_die( esc_html__( 'Order not found.', 'heave-invoice-manager-for-pennylane' ), '', array( 'response' => 404 ) );
		}

		// Ownership: the order's customer must be the current user, unless staff.
		$is_owner = ( (int) $order->get_customer_id() === get_current_user_id() && get_current_user_id() > 0 );
		if ( ! $is_owner && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( "You are not allowed to access this invoice.", 'heave-invoice-manager-for-pennylane' ), '', array( 'response' => 403 ) );
		}

		$invoice_id = Pennylane_Sync_Order_Matcher::get_invoice_id( $order );
		if ( $invoice_id <= 0 ) {
			wp_die( esc_html__( "The invoice for this order is not available yet.", 'heave-invoice-manager-for-pennylane' ), '', array( 'response' => 404 ) );
		}

		$body = self::resolve_pdf_body( $order, $invoice_id );
		if ( '' === $body ) {
			// The link check may just have revoked a stale invoice link.
			if ( Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) !== $invoice_id ) {
				wp_die( esc_html__( "The invoice for this order is not available yet.", 'heave-invoice-manager-for-pennylane' ), '', array( 'response' => 404 ) );
			}
			$this->graceful_unavailable();
		}

		$this->stream_pdf( $body, $order );
		exit;
	}

	/**
	 * Resolve the PDF bytes for an order's invoice: link check, local cache,
	 * then on-demand fetch (2 attempts, the 2nd with a forced-fresh URL),
	 * caching the result. Shared by the download proxy and the invoice email —
	 * both MUST go through the same validated path.
	 *
	 * The link is checked with Pennylane first (reused for VERIFY_TTL unless
	 * $fresh): a cancelled, deleted or re-referenced invoice is unlinked and
	 * nothing is returned. When Pennylane is unreachable, a cached PDF of the
	 * linked invoice is still served.
	 *
	 * @return string '' on failure; otherwise validated PDF bytes.
	 */
	public static function resolve_pdf_body( \WC_Order $order, int $invoice_id, bool $fresh = false ): string {
		if ( $invoice_id <= 0 || Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) !== $invoice_id ) {
			return '';
		}

		$client = new Pennylane_Sync_Api_Client();
		$check  = Pennylane_Sync_Order_Matcher::verify_link( $order, $client, $fresh );
		if ( 'ok' !== $check['state'] && 'unknown' !== $check['state'] ) {
			return '';
		}

		// 1. Fast path: the locally cached PDF of THIS invoice (no download).
		$token = Pennylane_Sync_Order_Matcher::get_invoice_file( $order );
		if ( '' !== $token && Pennylane_Sync_Storage::exists( $token ) ) {
			$body = Pennylane_Sync_Storage::read( $token );
			if ( null !== $body && Pennylane_Sync_Storage::looks_like_pdf( $body ) ) {
				return $body;
			}
			// Corrupt / non-PDF cache entry: drop it and fall through to a
			// fresh fetch instead of serving garbage as application/pdf.
			Pennylane_Sync_Storage::delete( $token );
		}
		if ( 'ok' !== $check['state'] ) {
			return ''; // Pennylane unreachable and nothing cached.
		}

		// 2. Lazy fallback: fetch on demand, cache, then return.
		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			$pdf_url = $client->get_invoice_pdf_url( $invoice_id, $attempt > 1 );
			if ( is_wp_error( $pdf_url ) ) {
				continue;
			}
			$bytes = self::fetch_pdf_bytes( $pdf_url );
			if ( ! is_wp_error( $bytes ) && '' !== $bytes ) {
				// Cache the bytes we already have for next time.
				$new_token = Pennylane_Sync_Storage::store_bytes( $bytes );
				if ( '' !== $new_token ) {
					Pennylane_Sync_Order_Matcher::set_invoice_file( $order->get_id(), $new_token, $invoice_id );
				}
				return $bytes;
			}
			Pennylane_Sync_Api_Client::clear_pdf_url_cache( $invoice_id );
		}

		return '';
	}

	/**
	 * Customer-facing filename for an order's invoice PDF. Built from the
	 * invoice number — NEVER from the storage token (the token is the access
	 * barrier of the cache directory and must not leak in filenames).
	 */
	public static function invoice_filename( \WC_Order $order ): string {
		$number = Pennylane_Sync_Order_Matcher::get_invoice_number( $order );
		return 'facture-' . ( '' !== $number ? sanitize_file_name( $number ) : (string) $order->get_id() ) . '.pdf';
	}

	/**
	 * Fetch the PDF bytes from a (Pennylane) URL — through the single
	 * locked-down fetcher (https, SSRF-safe, size-capped, PDF-validated).
	 *
	 * @return string|WP_Error
	 */
	private static function fetch_pdf_bytes( string $pdf_url ) {
		return Pennylane_Sync_Storage::fetch_pdf( $pdf_url );
	}

	/**
	 * Friendly "try again" page instead of a raw 502/gateway error.
	 */
	private function graceful_unavailable(): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( 503 );
		header( 'Retry-After: 30' );
		wp_die(
			esc_html__( 'Your invoice is temporarily unavailable (invoicing service busy). Please try again in a few moments.', 'heave-invoice-manager-for-pennylane' ),
			esc_html__( 'Invoice unavailable', 'heave-invoice-manager-for-pennylane' ),
			array( 'response' => 503 )
		);
	}

	/**
	 * Stream already-fetched PDF bytes as an attachment.
	 */
	private function stream_pdf( string $body, \WC_Order $order ): void {
		$filename = self::invoice_filename( $order );

		// Discard any buffered output (stray notices/whitespace) so the binary
		// PDF is not corrupted or polluted with leaked text.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $body ) );
		header( 'X-Content-Type-Options: nosniff' );

		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw binary PDF.
	}
}
