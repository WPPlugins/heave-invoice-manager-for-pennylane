<?php
/**
 * Finalizes Pennylane draft invoices when their WooCommerce order is paid.
 *
 * Context (see ADR 0008): invoices are created in Pennylane via the API as
 * DRAFTS. The shop's rule is: order paid in WooCommerce → invoice finalized in
 * Pennylane. The next step (finalized → cash-in / “encaissée”) is a manual,
 * deliberate action in Pennylane and is NEVER performed by this plugin.
 *
 * Two entry points, one guarded path:
 * - automatic (`maybe_finalize`, cron / pending retry / date range): only
 *   when the opt-in setting `finalize_drafts` is on (OFF by default).
 * - manual (`finalize_manual`, “Finaliser” buttons on the order screen and
 *   the dashboard, behind a browser confirmation): explicit admin intent, so
 *   it works even with the setting off — like the manual invoice email.
 *
 * Invariants on both paths:
 * - Finalizing is irreversible (definitive legal number, no more edits), so
 *   the matching WooCommerce order MUST be paid (`is_paid()`), whoever asks.
 * - Only a draft, never a credit note.
 * - Needs the write scope `customer_invoices` on the token.
 * - No failure state on the automatic path: a failed finalize is retried on
 *   the next cron pass, the draft staying in the pending list until it links.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Finalizer {

	public static function enabled(): bool {
		return (bool) Pennylane_Sync_Settings::get( 'finalize_drafts', false );
	}

	/**
	 * Automatic path. Returns the FINALIZED invoice payload so the caller can
	 * link it straight away, or null when not applicable / failed.
	 *
	 * @param array<string,mixed> $invoice Draft invoice payload.
	 * @return array<string,mixed>|null
	 */
	public static function maybe_finalize( array $invoice, Pennylane_Sync_Api_Client $client ): ?array {
		if ( ! self::enabled() ) {
			return null;
		}
		$reference = isset( $invoice['external_reference'] ) ? trim( (string) $invoice['external_reference'] ) : '';
		$order_id  = '' !== $reference ? Pennylane_Sync_Order_Matcher::find_order_id( $reference ) : 0;
		$order     = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return null;
		}

		$result = self::finalize( $invoice, $client, $order, __( 'Pennylane invoice finalized automatically (order paid)', 'heave-invoice-manager-for-pennylane' ) );
		return is_wp_error( $result ) ? null : $result;
	}

	/**
	 * Manual path (explicit admin action, confirmed in the browser). Bypasses
	 * the opt-in setting but never the "order is paid" invariant.
	 *
	 * @param array<string,mixed> $invoice Draft invoice payload.
	 * @return array<string,mixed>|WP_Error Finalized payload, or why not.
	 */
	public static function finalize_manual( array $invoice, Pennylane_Sync_Api_Client $client, \WC_Order $order ) {
		$user = wp_get_current_user();
		$note = sprintf(
			/* translators: %s: admin display name. */
			__( 'Pennylane invoice finalized manually by %s (order paid)', 'heave-invoice-manager-for-pennylane' ),
			$user && $user->exists() ? $user->display_name : __( 'an administrator', 'heave-invoice-manager-for-pennylane' )
		);
		return self::finalize( $invoice, $client, $order, $note );
	}

	/**
	 * Shared guarded finalize + order note.
	 *
	 * @param array<string,mixed> $invoice
	 * @return array<string,mixed>|WP_Error
	 */
	private static function finalize( array $invoice, Pennylane_Sync_Api_Client $client, \WC_Order $order, string $note ) {
		if ( empty( $invoice['draft'] ) || ! empty( $invoice['credit_note'] ) ) {
			return new WP_Error( 'pennylane_not_draft', __( 'This invoice is not a draft.', 'heave-invoice-manager-for-pennylane' ) );
		}
		$invoice_id = isset( $invoice['id'] ) ? (int) $invoice['id'] : 0;
		if ( $invoice_id <= 0 ) {
			return new WP_Error( 'pennylane_no_id', __( 'Missing Pennylane invoice ID.', 'heave-invoice-manager-for-pennylane' ) );
		}
		if ( ! $order->is_paid() ) {
			return new WP_Error( 'pennylane_unpaid', __( 'Order not paid in WooCommerce: finalization refused.', 'heave-invoice-manager-for-pennylane' ) );
		}

		// Chronological numbering: Pennylane refuses to finalize an invoice
		// dated before the last finalized one. A draft is issued the day it is
		// finalized, so bring an older date (and a passed deadline) to today.
		$dates = self::date_check( $invoice );
		if ( '' !== $dates['redate_to'] ) {
			$update = array( 'date' => $dates['redate_to'] );
			if ( (string) ( $invoice['deadline'] ?? '' ) < $dates['redate_to'] ) {
				$update['deadline'] = $dates['redate_to'];
			}
			$redated = $client->put( '/customer_invoices/' . $invoice_id, $update );
			if ( is_wp_error( $redated ) ) {
				$data   = $redated->get_error_data();
				$detail = is_array( $data ) ? (string) ( $data['detail'] ?? '' ) : '';
				return new WP_Error(
					'pennylane_redate',
					__( 'Could not set the draft to today\'s date before finalizing', 'heave-invoice-manager-for-pennylane' ) . ': ' . ( '' !== $detail ? '“' . $detail . '”' : $redated->get_error_message() )
				);
			}
			$note .= sprintf(
				/* translators: 1: former draft date, 2: new date. */
				__( ' — date moved from %1$s to %2$s (chronological numbering)', 'heave-invoice-manager-for-pennylane' ),
				$dates['date'],
				wp_date( get_option( 'date_format' ), (int) strtotime( $dates['redate_to'] . ' 12:00:00' ) )
			);
		}

		$result = $client->put( '/customer_invoices/' . $invoice_id . '/finalize' );
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
			if ( 403 === $status || 401 === $status ) {
				return new WP_Error( 'pennylane_scope', __( 'Pennylane refuses the finalization: the API token has no write access to invoices (scope customer_invoices).', 'heave-invoice-manager-for-pennylane' ) );
			}
			$detail = is_array( $data ) ? (string) ( $data['detail'] ?? '' ) : '';
			if ( 422 === $status ) {
				return new WP_Error(
					'pennylane_unprocessable',
					'' !== $detail
						/* translators: %s: Pennylane's own error message. */
						? sprintf( __( 'Pennylane refuses to finalize this draft: “%s”. Fix it in Pennylane, then try again.', 'heave-invoice-manager-for-pennylane' ), $detail )
						: __( 'Pennylane refuses to finalize this draft (422) without saying why. Open it in Pennylane and try “Finalize” there: the message shown will give the cause.', 'heave-invoice-manager-for-pennylane' )
				);
			}
			return '' !== $detail ? new WP_Error( $result->get_error_code(), $result->get_error_message() . ' — ' . $detail ) : $result;
		}

		$number = isset( $result['invoice_number'] ) ? sanitize_text_field( (string) $result['invoice_number'] ) : '';
		$order->add_order_note( $note . ( '' !== $number ? ': ' . $number : '' ) . '.' );

		// The API echoes the finalized invoice (draft=false, definitive number).
		// Fall back to a fresh GET if the echo ever comes back empty.
		// The reference is carried over when the echo omits it: linking checks it.
		$carry = array( 'external_reference' => $invoice['external_reference'] ?? '' );
		if ( ! empty( $result['id'] ) ) {
			return $result + $carry;
		}
		$fresh = $client->get_invoice( $invoice_id );
		return is_wp_error( $fresh ) ? new WP_Error( 'pennylane_refetch', __( 'Invoice finalized, but it could not be read back: click “Fetch the invoice” to link it.', 'heave-invoice-manager-for-pennylane' ) ) : $fresh + $carry;
	}

	/**
	 * Draft date as shown to the admin, and the date it will be moved to at
	 * finalization ('' when already today or later).
	 *
	 * @param array<string,mixed> $invoice
	 * @return array{date:string,redate_to:string}
	 */
	public static function date_check( array $invoice ): array {
		$raw   = isset( $invoice['date'] ) ? substr( (string) $invoice['date'], 0, 10 ) : '';
		$today = wp_date( 'Y-m-d' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
			return array(
				'date'      => '',
				'redate_to' => '',
			);
		}
		return array(
			'date'      => wp_date( get_option( 'date_format' ), (int) strtotime( $raw . ' 12:00:00' ) ),
			'redate_to' => $raw < $today ? $today : '',
		);
	}

	/**
	 * Amount check shown before a manual finalize: the draft total vs the order
	 * total, in the invoice currency. A mismatch doesn't block (the admin
	 * decides) but is flagged, and excluded from bulk finalization.
	 *
	 * @param array<string,mixed> $invoice
	 * @return array{amount:string,currency:string,matches:bool|null}
	 */
	public static function amount_check( array $invoice, \WC_Order $order ): array {
		$raw      = isset( $invoice['currency_amount'] ) ? (string) $invoice['currency_amount'] : ( isset( $invoice['amount'] ) ? (string) $invoice['amount'] : '' );
		$currency = isset( $invoice['currency'] ) ? strtoupper( (string) $invoice['currency'] ) : '';
		if ( '' === $raw || ! is_numeric( $raw ) ) {
			return array(
				'amount'   => '',
				'currency' => $currency,
				'matches'  => null,
			);
		}
		$same_currency = '' === $currency || strtoupper( (string) $order->get_currency() ) === $currency;
		return array(
			'amount'   => number_format_i18n( (float) $raw, 2 ) . ( '' !== $currency ? ' ' . $currency : '' ),
			'currency' => $currency,
			'matches'  => $same_currency ? abs( (float) $raw - (float) $order->get_total() ) < 0.01 : null,
		);
	}
}
