<?php
/**
 * Sync engine: pulls Pennylane invoices and links them to WooCommerce orders.
 *
 * - Incremental cron run: walks invoices sorted by -id until it reaches the
 *   highest id seen on a previous run (stored watermark), so each run only
 *   processes genuinely new invoices.
 * - Pending retry list (see ADR 0004): invoices seen but not linkable yet
 *   (draft, or order not found) fall below the watermark forever, so they are
 *   remembered and re-fetched on every run until linked, deleted, or expired.
 * - Manual range run: re-scans invoices issued between two dates (history
 *   backfill / gap filling).
 * - On failure: increments a consecutive-failure counter and, past the
 *   configured threshold, emails an alert (then a daily reminder while the
 *   outage lasts). Successful runs reset the counter.
 *
 * Only finalized invoices (draft = false) are linked. Credit notes are
 * ignored; a cancelled invoice is ignored and unlinked from its order.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Engine {

	const STATE_OPTION     = 'pennylane_sync_state';
	const WATERMARK_OPTION = 'pennylane_sync_watermark_id';
	const PENDING_OPTION   = 'pennylane_sync_pending';
	const PAGE_LIMIT       = 100;
	const MAX_PAGES        = 50; // Safety bound per run.

	// Pending list bounds: newest entries win, and an invoice still draft or
	// unmatched after the retention window stops being retried (the manual
	// range tool remains available for those).
	const PENDING_MAX       = 200;
	const PENDING_RETENTION = 45 * DAY_IN_SECONDS;

	// With the 20-min schedule, 72 consecutive failures ≈ one day: send a
	// reminder email daily while the outage lasts (not just once at threshold).
	const FAILURES_PER_REMINDER = 72;

	/**
	 * @return array<string,mixed>
	 */
	public static function get_state(): array {
		$defaults = array(
			'last_run'             => 0,
			'last_status'          => '',
			'last_error'           => '',
			'linked_total'         => 0,
			'consecutive_failures' => 0,
		);
		$state = get_option( self::STATE_OPTION, array() );
		return wp_parse_args( is_array( $state ) ? $state : array(), $defaults );
	}

	private static function save_state( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Cron entrypoint: incremental sync.
	 */
	public function run_incremental(): void {
		$client = new Pennylane_Sync_Api_Client();
		if ( ! $client->has_token() ) {
			$this->record_failure( __( 'API token not configured.', 'heave-invoice-manager-for-pennylane' ) );
			return;
		}

		$watermark   = (int) get_option( self::WATERMARK_OPTION, 0 );
		$cursor      = null;
		$linked      = 0;
		$highest     = $watermark;
		$pages       = 0;
		$new_pending = array();

		do {
			$query = array(
				'limit' => self::PAGE_LIMIT,
				'sort'  => '-id',
			);
			if ( $cursor ) {
				$query['cursor'] = $cursor;
			}

			$result = $client->get( '/customer_invoices', $query );
			if ( is_wp_error( $result ) ) {
				$this->record_failure( $result->get_error_message() );
				return;
			}

			$items = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
			if ( empty( $items ) ) {
				break;
			}

			$reached_known = false;
			foreach ( $items as $invoice ) {
				$id = isset( $invoice['id'] ) ? (int) $invoice['id'] : 0;
				if ( $id <= $watermark ) {
					$reached_known = true;
					break;
				}
				$highest = max( $highest, $id );
				$status  = $this->process_invoice( $invoice, $client );
				if ( 'linked' === $status ) {
					$linked++;
				} elseif ( 'skipped' === $status || 'unmatched' === $status ) {
					// Draft, missing reference, or order not found yet: the
					// watermark will move past this id, so remember it for the
					// retry pass (ADR 0004).
					$new_pending[ $id ] = time();
				}
			}

			$cursor = ( isset( $result['has_more'] ) && $result['has_more'] && isset( $result['next_cursor'] ) ) ? (string) $result['next_cursor'] : null;
			$pages++;
		} while ( ! $reached_known && $cursor && $pages < self::MAX_PAGES );

		if ( $highest > $watermark ) {
			update_option( self::WATERMARK_OPTION, $highest, false );
		}

		// Retry invoices remembered on previous runs, then enqueue this run's.
		$linked += $this->retry_pending( $client );
		$this->add_pending( $new_pending );

		$this->record_success( $linked );
	}

	/**
	 * Re-fetch pending invoices (draft/unmatched on earlier runs) and try to
	 * link them again. One list call per 100 ids. Entries leave the list when
	 * linked, deleted in Pennylane, or older than PENDING_RETENTION.
	 *
	 * @return int Number of invoices newly linked.
	 */
	private function retry_pending( Pennylane_Sync_Api_Client $client ): int {
		$pending = get_option( self::PENDING_OPTION, array() );
		$pending = is_array( $pending ) ? $pending : array();
		if ( empty( $pending ) ) {
			return 0;
		}

		$now = time();
		foreach ( $pending as $id => $first_seen ) {
			if ( $now - (int) $first_seen > self::PENDING_RETENTION ) {
				unset( $pending[ $id ] );
			}
		}

		$linked = 0;
		foreach ( array_chunk( array_map( 'intval', array_keys( $pending ) ), self::PAGE_LIMIT ) as $chunk ) {
			$result = $client->get(
				'/customer_invoices',
				array(
					'limit'  => self::PAGE_LIMIT,
					'filter' => Pennylane_Sync_Api_Client::filter( 'id', 'in', $chunk ),
				)
			);
			if ( is_wp_error( $result ) ) {
				break; // Keep the list intact; next run retries.
			}

			$items    = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
			$returned = array();
			foreach ( $items as $invoice ) {
				$id              = isset( $invoice['id'] ) ? (int) $invoice['id'] : 0;
				$returned[ $id ] = true;
				$status          = $this->process_invoice( $invoice, $client );
				if ( 'linked' === $status || 'unchanged' === $status || 'ignored' === $status ) {
					unset( $pending[ $id ] );
					if ( 'linked' === $status ) {
						$linked++;
					}
				}
			}
			// Ids the API no longer returns were deleted in Pennylane → drop.
			foreach ( $chunk as $id ) {
				if ( ! isset( $returned[ $id ] ) ) {
					unset( $pending[ $id ] );
				}
			}
		}

		update_option( self::PENDING_OPTION, $pending, false );
		return $linked;
	}

	/**
	 * Merge newly seen draft/unmatched invoice ids into the pending list,
	 * keeping first-seen timestamps and capping the size (newest ids win).
	 *
	 * @param array<int,int> $new_entries invoice id => first-seen timestamp.
	 */
	private function add_pending( array $new_entries ): void {
		if ( empty( $new_entries ) ) {
			return;
		}
		$pending = get_option( self::PENDING_OPTION, array() );
		$pending = is_array( $pending ) ? $pending : array();

		foreach ( $new_entries as $id => $seen ) {
			if ( ! isset( $pending[ $id ] ) ) {
				$pending[ $id ] = (int) $seen;
			}
		}

		if ( count( $pending ) > self::PENDING_MAX ) {
			krsort( $pending, SORT_NUMERIC );
			$pending = array_slice( $pending, 0, self::PENDING_MAX, true );
		}

		update_option( self::PENDING_OPTION, $pending, false );
	}

	/**
	 * Daily cron: purge cached PDFs older than the configured retention.
	 */
	public function run_purge(): void {
		$days    = (int) Pennylane_Sync_Settings::get( 'retention_days', 30 );
		$removed = Pennylane_Sync_Storage::purge_older_than( $days );
		Pennylane_Sync_Storage::purge_exports();

		$state                = self::get_state();
		$state['last_purge']  = time();
		$state['purged_last'] = $removed;
		self::save_state( $state );
	}

	/**
	 * Process ONE page of a date-range run (for live progress in the UI).
	 *
	 * @return array{ok:bool,scanned?:int,matched?:int,linked?:int,cursor?:?string,done?:bool,message?:string}
	 */
	public function run_range_chunk( string $from, string $to, string $cursor ) {
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from : '';
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to : '';
		if ( '' === $from || '' === $to ) {
			return array(
				'ok'      => false,
				'message' => __( 'Invalid dates (expected format YYYY-MM-DD).', 'heave-invoice-manager-for-pennylane' ),
			);
		}

		$client = new Pennylane_Sync_Api_Client();
		if ( ! $client->has_token() ) {
			return array(
				'ok'      => false,
				'message' => __( 'API token not configured.', 'heave-invoice-manager-for-pennylane' ),
			);
		}

		$filter = wp_json_encode(
			array(
				array(
					'field'    => 'date',
					'operator' => 'gteq',
					'value'    => $from,
				),
				array(
					'field'    => 'date',
					'operator' => 'lteq',
					'value'    => $to,
				),
			)
		);

		$query = array(
			'limit'  => self::PAGE_LIMIT,
			'sort'   => '-id',
			'filter' => $filter,
		);
		if ( '' !== $cursor ) {
			$query['cursor'] = $cursor;
		}

		$result = $client->get( '/customer_invoices', $query );
		if ( is_wp_error( $result ) ) {
			return array(
				'ok'      => false,
				'message' => $result->get_error_message(),
			);
		}

		$items   = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
		$scanned = 0;
		$matched = 0;
		$linked  = 0;
		foreach ( $items as $invoice ) {
			$scanned++;
			$status = $this->process_invoice( $invoice, $client );
			if ( 'linked' === $status ) {
				$linked++;
				$matched++;
			} elseif ( 'unchanged' === $status ) {
				$matched++;
			}
		}

		$next = ( isset( $result['has_more'] ) && $result['has_more'] && isset( $result['next_cursor'] ) ) ? (string) $result['next_cursor'] : null;

		return array(
			'ok'      => true,
			'scanned' => $scanned,
			'matched' => $matched,
			'linked'  => $linked,
			'cursor'  => $next,
			'done'    => ( null === $next ),
		);
	}

	/**
	 * Validate, match and link a single invoice payload.
	 *
	 * @param array<string,mixed> $invoice
	 * @return string One of 'linked', 'unchanged', 'unmatched', 'skipped'
	 *                (retried later) or 'ignored' (never linkable).
	 */
	private function process_invoice( array $invoice, Pennylane_Sync_Api_Client $client ): string {
		// Credit notes carry the reference of the invoice they cancel: they
		// must never be linked (the customer would get the credit note).
		if ( ! empty( $invoice['credit_note'] ) ) {
			return 'ignored';
		}
		// Drafts: finalize them when the matching order is paid and the option
		// is on (ADR 0008) — the finalized payload then links immediately.
		// Otherwise skip (the pending list retries on later runs).
		if ( ! empty( $invoice['draft'] ) ) {
			$finalized = Pennylane_Sync_Finalizer::maybe_finalize( $invoice, $client );
			if ( null === $finalized ) {
				return 'skipped';
			}
			$invoice = $finalized;
		}
		$reference = isset( $invoice['external_reference'] ) ? trim( (string) $invoice['external_reference'] ) : '';
		if ( '' === $reference ) {
			return 'skipped';
		}
		$order_id = Pennylane_Sync_Order_Matcher::find_order_id( $reference );

		// Cancelled: never linked, and removed from the order that holds it.
		if ( 'cancelled' === ( isset( $invoice['status'] ) ? (string) $invoice['status'] : '' ) ) {
			$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
			$id    = isset( $invoice['id'] ) ? (int) $invoice['id'] : 0;
			if ( $order instanceof \WC_Order && $id > 0 && Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) === $id ) {
				Pennylane_Sync_Order_Matcher::unlink_invoice( $order, __( 'the invoice was cancelled in Pennylane.', 'heave-invoice-manager-for-pennylane' ) );
			}
			return 'ignored';
		}

		if ( $order_id <= 0 ) {
			return 'unmatched';
		}

		$status = Pennylane_Sync_Order_Matcher::link_invoice_to_order( $order_id, $invoice ) ? 'linked' : 'unchanged';

		// Eagerly cache the PDF so downloads are served from disk (no live call).
		// The payload already carries public_file_url → no extra API request.
		$this->maybe_cache_pdf( $order_id, $invoice );

		return $status;
	}

	/**
	 * Download and cache the invoice PDF locally if not already present —
	 * only when this invoice is the one linked to the order.
	 *
	 * @param array<string,mixed> $invoice
	 */
	private function maybe_cache_pdf( int $order_id, array $invoice ): void {
		$order      = wc_get_order( $order_id );
		$invoice_id = isset( $invoice['id'] ) ? (int) $invoice['id'] : 0;
		if ( ! $order instanceof \WC_Order || $invoice_id <= 0 || Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) !== $invoice_id ) {
			return;
		}
		$token = Pennylane_Sync_Order_Matcher::get_invoice_file( $order );
		if ( '' !== $token && Pennylane_Sync_Storage::exists( $token ) ) {
			return; // Already cached.
		}
		$url = isset( $invoice['public_file_url'] ) ? (string) $invoice['public_file_url'] : '';
		if ( '' === $url ) {
			return;
		}
		$new_token = Pennylane_Sync_Storage::store_from_url( $url );
		if ( '' !== $new_token ) {
			Pennylane_Sync_Order_Matcher::set_invoice_file( $order_id, $new_token, $invoice_id );
		}
	}

	private function record_success( int $linked ): void {
		$state                         = self::get_state();
		$state['last_run']             = time();
		$state['last_status']          = 'ok';
		$state['last_error']           = '';
		$state['linked_total']         = (int) $state['linked_total'] + $linked;
		$state['consecutive_failures'] = 0;
		self::save_state( $state );
	}

	private function record_failure( string $error ): void {
		$state                         = self::get_state();
		$state['last_run']             = time();
		$state['last_status']          = 'error';
		$state['last_error']           = $error;
		$state['consecutive_failures'] = (int) $state['consecutive_failures'] + 1;
		self::save_state( $state );

		// First alert exactly at threshold, then a reminder roughly once a day
		// while the outage lasts — a weeks-long failure must not stay silent
		// after a single email.
		$threshold = (int) Pennylane_Sync_Settings::get( 'failure_threshold', 3 );
		$failures  = (int) $state['consecutive_failures'];
		if ( $failures === $threshold || ( $failures > $threshold && 0 === ( $failures - $threshold ) % self::FAILURES_PER_REMINDER ) ) {
			$this->notify_failure( $failures, $error );
		}
	}

	private function notify_failure( int $count, string $error ): void {
		$email = (string) Pennylane_Sync_Settings::get( 'notify_email', get_option( 'admin_email' ) );
		if ( ! is_email( $email ) ) {
			return;
		}
		$subject = __( '[Heave Invoice Manager for Pennylane] Repeated sync failures', 'heave-invoice-manager-for-pennylane' );
		$body    = sprintf(
			/* translators: 1: failure count, 2: error message. */
			__( "Pennylane sync failed %1\$d times in a row.\n\nLast error: %2\$s\n\nCheck the API token and the Pennylane status.", 'heave-invoice-manager-for-pennylane' ),
			$count,
			$error
		);
		wp_mail( $email, $subject, $body );
	}
}
