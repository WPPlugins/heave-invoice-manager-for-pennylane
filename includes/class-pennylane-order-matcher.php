<?php
/**
 * Maps a Pennylane external_reference (the WebToffee formatted order number,
 * e.g. "2026-00767") back to a WooCommerce order, and stores the link.
 *
 * The link is what grants a customer access to an invoice PDF, so it is
 * guarded (see ADR 0013):
 * - only a finalized, non-cancelled invoice (never a credit note) whose
 *   external_reference equals the order's reference can be linked;
 * - one invoice belongs to one order: linking it elsewhere releases it;
 * - a link is revoked when the invoice is cancelled, deleted or re-referenced
 *   in Pennylane (checked on refresh, range runs, downloads and emails);
 * - the cached PDF is bound to the invoice id it was fetched for.
 *
 * Uses the WooCommerce CRUD / order query so it works under both HPOS and the
 * legacy post storage. No raw SQL.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Order_Matcher {

	const META_INVOICE_ID     = '_pennylane_invoice_id';
	const META_INVOICE_NUMBER = '_pennylane_invoice_number';
	const META_INVOICE_FILE   = '_pennylane_invoice_file';
	// Invoice id the cached PDF was fetched for: a cache entry is only served
	// while it equals the linked invoice id.
	const META_FILE_INVOICE = '_pennylane_invoice_file_id';

	// How long a successful link check is trusted before the download proxy
	// asks Pennylane again (one API call per invoice per window).
	const VERIFY_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * Find the WooCommerce order id whose formatted number equals $reference.
	 *
	 * The query result is re-checked against the order meta: if the meta
	 * filter were ignored, unrelated orders must not be returned. A reference
	 * shared by several orders is ambiguous and matches none.
	 *
	 * @return int 0 if not found or ambiguous.
	 */
	public static function find_order_id( string $reference ): int {
		$reference = trim( $reference );
		if ( '' === $reference ) {
			return 0;
		}

		$matches = self::meta_holders( $reference );

		if ( count( $matches ) > 1 ) {
			self::log( sprintf( 'Reference %s is shared by several orders: no invoice linked.', $reference ) );
			return 0;
		}
		if ( 1 !== count( $matches ) ) {
			return 0;
		}

		// An order without the meta resolves its reference through the composed
		// order number (see reference_for_order()). If such an order carries the
		// same string, the reference is ambiguous even though the meta is unique.
		$other = self::other_reference_holder( $reference, $matches[0] );
		if ( $other > 0 ) {
			self::log( sprintf( 'Reference %s is also the order number of order #%d: no invoice linked.', $reference, $other ) );
			return 0;
		}
		return $matches[0];
	}

	/**
	 * Ids of the orders whose configured meta strictly equals the reference
	 * (up to three, enough to detect duplicates).
	 *
	 * The formatted order number only exists as order meta: a meta lookup is
	 * the only way to resolve it (ids only, WC order query so it uses the HPOS
	 * meta table when enabled).
	 *
	 * @return int[]
	 */
	private static function meta_holders( string $reference ): array {
		$meta_key = Pennylane_Sync_Settings::order_meta_key();
		$ids      = wc_get_orders(
			array(
				'limit'      => 3,
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => $meta_key,
						'value' => $reference,
					),
				),
			)
		);

		$matches = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$order = wc_get_order( (int) $id );
			if ( $order instanceof \WC_Order && trim( (string) $order->get_meta( $meta_key ) ) === $reference ) {
				$matches[] = (int) $id;
			}
		}
		return $matches;
	}

	/**
	 * Id of an order other than $exclude_id that also claims this reference:
	 * another order carrying it in the configured meta, or an order without
	 * the meta whose composed order number is the reference (the fallback of
	 * reference_for_order()). 0 when the reference belongs to one order only.
	 *
	 * Two orders must never share a reference: the invoice would be served to
	 * the wrong customer. Every link path checks this through
	 * invoice_matches_order().
	 */
	public static function other_reference_holder( string $reference, int $exclude_id ): int {
		foreach ( self::meta_holders( $reference ) as $id ) {
			if ( $id !== $exclude_id ) {
				return $id;
			}
		}
		if ( ctype_digit( $reference ) ) {
			$id = (int) $reference;
			if ( $id > 0 && $id !== $exclude_id ) {
				$order = wc_get_order( $id );
				if ( $order instanceof \WC_Order
					&& '' === trim( (string) $order->get_meta( Pennylane_Sync_Settings::order_meta_key() ) )
					&& trim( (string) $order->get_order_number() ) === $reference ) {
					return $id;
				}
			}
		}
		return 0;
	}

	/**
	 * Whether an invoice payload may be linked to this order: finalized, not
	 * cancelled, not a credit note, and carrying the order's reference.
	 *
	 * @param array<string,mixed> $invoice Pennylane invoice payload.
	 */
	public static function invoice_matches_order( array $invoice, \WC_Order $order ): bool {
		if ( ! empty( $invoice['draft'] ) || ! empty( $invoice['credit_note'] ) ) {
			return false;
		}
		if ( 'cancelled' === ( isset( $invoice['status'] ) ? (string) $invoice['status'] : '' ) ) {
			return false;
		}
		$reference = isset( $invoice['external_reference'] ) ? trim( (string) $invoice['external_reference'] ) : '';
		if ( '' === $reference || self::reference_for_order( $order ) !== $reference ) {
			return false;
		}
		// The reference must belong to this order alone (meta or composed number).
		return 0 === self::other_reference_holder( $reference, $order->get_id() );
	}

	/**
	 * Persist the invoice link on an order. Returns true when a (new) link was written.
	 *
	 * When the order already holds another invoice, the newer one (higher
	 * Pennylane id) wins, unless $replace is set by a caller that has checked
	 * every invoice for the reference (order screen refresh).
	 *
	 * @param array<string,mixed> $invoice Pennylane invoice payload.
	 */
	public static function link_invoice_to_order( int $order_id, array $invoice, bool $replace = false ): bool {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		$invoice_id = isset( $invoice['id'] ) ? (int) $invoice['id'] : 0;
		if ( $invoice_id <= 0 || ! self::invoice_matches_order( $invoice, $order ) ) {
			return false;
		}

		$already = (int) $order->get_meta( self::META_INVOICE_ID );
		if ( $already === $invoice_id ) {
			self::remember_verified( $order_id, $invoice_id );
			// No change — but still announce, so the invoice email (which
			// dedupes per invoice id) can catch up on a link that predates the
			// feature or a send that failed (admin refresh, pending retry).
			// The payload rides along so listeners (paid-status push) can read
			// the invoice state without another API call.
			do_action( 'pennylane_sync_invoice_linked', $order_id, $invoice_id, $invoice );
			return false;
		}
		if ( $already > 0 && ! $replace && $invoice_id < $already ) {
			return false; // Keep the newer invoice already linked.
		}

		// The invoice now references this order: no other order keeps it.
		self::release_from_other_orders( $invoice_id, $order_id );

		if ( $already > 0 ) {
			self::drop_invoice_file( $order );
			$order->add_order_note(
				sprintf(
					/* translators: 1: previous Pennylane invoice id, 2: new Pennylane invoice id. */
					__( 'Pennylane invoice #%1$d replaced by invoice #%2$d.', 'heave-invoice-manager-for-pennylane' ),
					$already,
					$invoice_id
				)
			);
		}

		$order->update_meta_data( self::META_INVOICE_ID, $invoice_id );
		if ( isset( $invoice['invoice_number'] ) ) {
			$order->update_meta_data( self::META_INVOICE_NUMBER, sanitize_text_field( (string) $invoice['invoice_number'] ) );
		} else {
			$order->delete_meta_data( self::META_INVOICE_NUMBER );
		}
		$order->save();

		self::remember_verified( $order_id, $invoice_id );
		do_action( 'pennylane_sync_invoice_linked', $order_id, $invoice_id, $invoice );

		return true;
	}

	/**
	 * Remove the invoice link (and its cached PDF) from an order, with an
	 * order note explaining why. The customer loses access to the PDF.
	 */
	public static function unlink_invoice( \WC_Order $order, string $reason ): void {
		$invoice_id = self::get_invoice_id( $order );
		if ( $invoice_id <= 0 ) {
			return;
		}
		self::drop_invoice_file( $order );
		$order->delete_meta_data( self::META_INVOICE_ID );
		$order->delete_meta_data( self::META_INVOICE_NUMBER );
		$order->add_order_note(
			sprintf(
				/* translators: 1: Pennylane invoice id, 2: reason. */
				__( 'Pennylane invoice #%1$d unlinked: %2$s', 'heave-invoice-manager-for-pennylane' ),
				$invoice_id,
				$reason
			)
		);
		$order->save();

		delete_transient( self::verified_key( $order->get_id(), $invoice_id ) );
		Pennylane_Sync_Api_Client::clear_pdf_url_cache( $invoice_id );
		do_action( 'pennylane_sync_invoice_unlinked', $order->get_id(), $invoice_id );
	}

	/**
	 * Check with Pennylane that the order's linked invoice still belongs to
	 * it, and unlink it when it does not (deleted, cancelled, credit note,
	 * reference changed). A recent successful check is reused unless $fresh.
	 *
	 * @return array{state:string,invoice:array<string,mixed>|null} state is
	 *         'ok', 'revoked' (link removed), 'none' (no link) or 'unknown'
	 *         (Pennylane unreachable: the link is left as is).
	 */
	public static function verify_link( \WC_Order $order, Pennylane_Sync_Api_Client $client, bool $fresh = false ): array {
		$invoice_id = self::get_invoice_id( $order );
		if ( $invoice_id <= 0 ) {
			return array( 'state' => 'none', 'invoice' => null );
		}
		if ( ! $fresh && get_transient( self::verified_key( $order->get_id(), $invoice_id ) ) ) {
			return array( 'state' => 'ok', 'invoice' => null );
		}

		$invoice = $client->get_invoice( $invoice_id );
		if ( is_wp_error( $invoice ) ) {
			$data = $invoice->get_error_data();
			if ( is_array( $data ) && 404 === (int) ( $data['status'] ?? 0 ) ) {
				self::unlink_invoice( $order, __( 'the invoice no longer exists in Pennylane.', 'heave-invoice-manager-for-pennylane' ) );
				return array( 'state' => 'revoked', 'invoice' => null );
			}
			return array( 'state' => 'unknown', 'invoice' => null );
		}

		if ( ! self::invoice_matches_order( $invoice, $order ) ) {
			self::unlink_invoice( $order, self::mismatch_reason( $invoice ) );
			return array( 'state' => 'revoked', 'invoice' => $invoice );
		}

		self::remember_verified( $order->get_id(), $invoice_id );
		return array( 'state' => 'ok', 'invoice' => $invoice );
	}

	/**
	 * Order note text for an invoice that no longer matches its order.
	 *
	 * @param array<string,mixed> $invoice
	 */
	private static function mismatch_reason( array $invoice ): string {
		if ( ! empty( $invoice['credit_note'] ) ) {
			return __( 'it is a credit note.', 'heave-invoice-manager-for-pennylane' );
		}
		if ( 'cancelled' === ( isset( $invoice['status'] ) ? (string) $invoice['status'] : '' ) ) {
			return __( 'the invoice was cancelled in Pennylane.', 'heave-invoice-manager-for-pennylane' );
		}
		if ( ! empty( $invoice['draft'] ) ) {
			return __( 'the invoice is a draft again in Pennylane.', 'heave-invoice-manager-for-pennylane' );
		}
		return __( 'the invoice no longer references this order in Pennylane.', 'heave-invoice-manager-for-pennylane' );
	}

	/**
	 * Unlink an invoice from every order other than $keep_order_id.
	 */
	private static function release_from_other_orders( int $invoice_id, int $keep_order_id ): void {
		$ids = wc_get_orders(
			array(
				'limit'      => 10,
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => self::META_INVOICE_ID,
						'value' => (string) $invoice_id,
					),
				),
			)
		);
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( (int) $id === $keep_order_id ) {
				continue;
			}
			$other = wc_get_order( (int) $id );
			if ( $other instanceof \WC_Order && self::get_invoice_id( $other ) === $invoice_id ) {
				self::unlink_invoice( $other, __( 'the invoice now references another order in Pennylane.', 'heave-invoice-manager-for-pennylane' ) );
			}
		}
	}

	private static function verified_key( int $order_id, int $invoice_id ): string {
		return 'pennylane_link_ok_' . $order_id . '_' . $invoice_id;
	}

	private static function remember_verified( int $order_id, int $invoice_id ): void {
		set_transient( self::verified_key( $order_id, $invoice_id ), 1, self::VERIFY_TTL );
	}

	private static function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'heave-invoice-manager-for-pennylane' ) );
		}
	}

	/**
	 * The order's external reference as Pennylane knows it: the configured meta
	 * (formatted number), with a fallback on the composed order number. Shared
	 * by the admin fetch button and the dashboard's Pennylane-side check.
	 */
	public static function reference_for_order( \WC_Order $order ): string {
		$ref = trim( (string) $order->get_meta( Pennylane_Sync_Settings::order_meta_key() ) );
		return '' !== $ref ? $ref : trim( (string) $order->get_order_number() );
	}

	public static function get_invoice_id( \WC_Order $order ): int {
		return (int) $order->get_meta( self::META_INVOICE_ID );
	}

	public static function get_invoice_number( \WC_Order $order ): string {
		return (string) $order->get_meta( self::META_INVOICE_NUMBER );
	}

	/**
	 * Cache token of the PDF for the invoice currently linked to the order.
	 * Empty when the cached file belongs to another (or an unknown) invoice.
	 */
	public static function get_invoice_file( \WC_Order $order ): string {
		$invoice_id = self::get_invoice_id( $order );
		if ( $invoice_id <= 0 || (int) $order->get_meta( self::META_FILE_INVOICE ) !== $invoice_id ) {
			return '';
		}
		return (string) $order->get_meta( self::META_INVOICE_FILE );
	}

	/**
	 * Stored cache token whatever invoice it belongs to (cleanup only).
	 */
	public static function get_invoice_file_raw( \WC_Order $order ): string {
		return (string) $order->get_meta( self::META_INVOICE_FILE );
	}

	/**
	 * Persist the local cache token for an order's PDF, bound to the invoice
	 * id it was fetched for. The previous cached file (if any, and different)
	 * is deleted so token rotation never leaves orphan PDFs waiting for the
	 * TTL purge. A token fetched for an invoice that is no longer the linked
	 * one is discarded.
	 */
	public static function set_invoice_file( int $order_id, string $token, int $invoice_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || $invoice_id <= 0 || self::get_invoice_id( $order ) !== $invoice_id ) {
			Pennylane_Sync_Storage::delete( $token );
			return;
		}
		$previous = self::get_invoice_file_raw( $order );
		if ( '' !== $previous && $previous !== $token ) {
			Pennylane_Sync_Storage::delete( $previous );
		}
		$order->update_meta_data( self::META_INVOICE_FILE, $token );
		$order->update_meta_data( self::META_FILE_INVOICE, $invoice_id );
		$order->save();
	}

	/**
	 * Delete the cached PDF and its metas. The caller saves the order.
	 */
	private static function drop_invoice_file( \WC_Order $order ): void {
		$token = self::get_invoice_file_raw( $order );
		if ( '' !== $token ) {
			Pennylane_Sync_Storage::delete( $token );
		}
		$order->delete_meta_data( self::META_INVOICE_FILE );
		$order->delete_meta_data( self::META_FILE_INVOICE );
	}
}
