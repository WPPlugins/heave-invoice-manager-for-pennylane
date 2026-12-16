<?php
/**
 * Automatic creation of the Pennylane invoice when an order is paid (ADR 0014).
 *
 * Only when the “Invoice creation” setting says the plugin creates invoices
 * (`invoice_creation` = `plugin`). By default Pennylane's WooCommerce
 * connection creates them and this class does nothing.
 *
 * Flow:
 * - Payment (`woocommerce_payment_complete`, or a change to a paid status)
 *   queues ONE background action a minute later: the customer's checkout never
 *   waits for Pennylane. Action Scheduler (shipped with WooCommerce) runs it;
 *   WP-Cron is the fallback.
 * - Only orders created after the mode was turned on: old orders are caught up
 *   from the dashboard, never by a status change.
 * - The action creates a DRAFT through Pennylane_Sync_Invoice_Creator (same
 *   guard rails as the button). When automatic finalization is on (ADR 0008),
 *   the draft is finalized and linked right away.
 * - Temporary failures are retried (10 min, then 1 h). Definitive ones, or
 *   retries exhausted, leave a `failed` state with the reason, an order note
 *   and one alert email.
 *
 * State per order, in the meta `_pennylane_auto_create`:
 * {state, attempts, error, time} with state one of queued, retry, created,
 * finalized, exists, failed.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Auto_Creator {

	const HOOK  = 'pennylane_sync_auto_create';
	const GROUP = 'heave-invoice-manager-for-pennylane';
	const META  = '_pennylane_auto_create';
	const DELAY = MINUTE_IN_SECONDS;

	/** Delay before attempt 2, attempt 3. More attempts than this: failed. */
	const RETRY_DELAYS = array( 10 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS );

	/** Error codes worth a new attempt (network, rate limit, lock, odd echo). */
	const TEMPORARY_CODES = array( 'pennylane_http', 'pennylane_rate', 'pennylane_busy', 'pennylane_create_empty' );

	public static function enabled(): bool {
		return 'plugin' === Pennylane_Sync_Settings::get( 'invoice_creation', 'pennylane' );
	}

	public function init(): void {
		add_action( 'woocommerce_payment_complete', array( $this, 'on_paid' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 20, 3 );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * @param int|mixed $order_id
	 */
	public function on_paid( $order_id ): void {
		$this->maybe_queue( (int) $order_id );
	}

	/**
	 * @param int|mixed    $order_id
	 * @param string|mixed $from
	 * @param string|mixed $to
	 */
	public function on_status_changed( $order_id, $from, $to ): void {
		if ( in_array( (string) $to, wc_get_is_paid_statuses(), true ) ) {
			$this->maybe_queue( (int) $order_id );
		}
	}

	/**
	 * Queue the creation for one order, once.
	 */
	public function maybe_queue( int $order_id ): void {
		if ( ! self::enabled() ) {
			return;
		}
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order || ! self::eligible( $order ) ) {
			return;
		}
		self::set_state( $order, 'queued', 0 );
		self::schedule( $order_id, self::DELAY );
	}

	/**
	 * Whether a paid order should get an automatic invoice now: no invoice
	 * linked, no automatic attempt yet, created after the mode was turned on.
	 */
	public static function eligible( \WC_Order $order ): bool {
		if ( ! $order->is_paid() || Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) > 0 ) {
			return false;
		}
		if ( '' !== self::get_state( $order )['state'] ) {
			return false;
		}
		$since   = (int) Pennylane_Sync_Settings::get( 'auto_create_since', 0 );
		$created = $order->get_date_created();
		return $since > 0 && $created && $created->getTimestamp() >= $since;
	}

	private static function schedule( int $order_id, int $delay ): void {
		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) ) {
			$args = array( 'order_id' => $order_id );
			if ( ! as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
				as_schedule_single_action( time() + $delay, self::HOOK, $args, self::GROUP );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK, array( $order_id ) ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK, array( $order_id ) );
		}
	}

	/**
	 * Cancel every queued creation (deactivation).
	 */
	public static function unschedule_all(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Background action: create the draft, finalize it when the option is on.
	 *
	 * @param int|mixed $order_id
	 */
	public function run( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! self::enabled() ) {
			// Mode turned off since the order was queued: forget it.
			$order->delete_meta_data( self::META );
			$order->save();
			return;
		}
		if ( Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) > 0 ) {
			self::set_state( $order, 'exists', 0 );
			return;
		}

		$attempts = self::get_state( $order )['attempts'] + 1;
		$client   = new Pennylane_Sync_Api_Client();
		if ( ! $client->has_token() ) {
			$this->fail( $order, $attempts, __( 'Pennylane API token not configured.', 'heave-invoice-manager-for-pennylane' ) );
			return;
		}

		$invoice = Pennylane_Sync_Invoice_Creator::create_for_order( $order, $client, true );
		if ( is_wp_error( $invoice ) ) {
			$this->handle_error( $order, $attempts, $invoice );
			return;
		}

		self::set_state( $order, 'created', $attempts );
		if ( ! Pennylane_Sync_Finalizer::enabled() ) {
			return; // Stays a draft: the sync links it once finalized.
		}
		// A failed finalization is retried by the sync (pending list, ADR 0008).
		$finalized = Pennylane_Sync_Finalizer::maybe_finalize( $invoice, $client );
		if ( null === $finalized ) {
			return;
		}
		Pennylane_Sync_Order_Matcher::link_invoice_to_order( $order->get_id(), $finalized );
		$order = wc_get_order( $order->get_id() ); // Reload: linking saved another instance.
		if ( $order instanceof \WC_Order ) {
			self::set_state( $order, 'finalized', $attempts );
		}
	}

	private function handle_error( \WC_Order $order, int $attempts, WP_Error $error ): void {
		$code = (string) $error->get_error_code();

		if ( 'pennylane_exists' === $code ) {
			self::set_state( $order, 'exists', $attempts );
			$order->add_order_note( __( 'Automatic invoice creation skipped: an invoice already exists in Pennylane for this order. If Pennylane’s WooCommerce connection also creates your invoices, keep only one of the two (Settings > Invoice creation).', 'heave-invoice-manager-for-pennylane' ) );
			return;
		}
		if ( 'pennylane_unpaid' === $code ) {
			// No longer paid (cancelled or refunded meanwhile): nothing to do.
			$order->delete_meta_data( self::META );
			$order->save();
			return;
		}
		if ( self::is_temporary( $error ) && $attempts <= count( self::RETRY_DELAYS ) ) {
			self::set_state( $order, 'retry', $attempts, $error->get_error_message() );
			self::schedule( $order->get_id(), self::RETRY_DELAYS[ $attempts - 1 ] );
			return;
		}
		$this->fail( $order, $attempts, $error->get_error_message() );
	}

	/**
	 * Network, rate limit, lock or a Pennylane server error: worth retrying.
	 * Anything else (VAT, address, customer, scope, 4xx) will fail the same way.
	 */
	public static function is_temporary( WP_Error $error ): bool {
		if ( in_array( (string) $error->get_error_code(), self::TEMPORARY_CODES, true ) ) {
			return true;
		}
		$data = $error->get_error_data();
		return is_array( $data ) && (int) ( $data['status'] ?? 0 ) >= 500;
	}

	private function fail( \WC_Order $order, int $attempts, string $message ): void {
		self::set_state( $order, 'failed', $attempts, $message );
		$order->add_order_note(
			sprintf(
				/* translators: %s: reason given by Pennylane or by the plugin. */
				__( 'Automatic invoice creation failed: %s Fix the cause, then create the invoice from the “Pennylane invoice” box.', 'heave-invoice-manager-for-pennylane' ),
				rtrim( $message, '. ' ) . '.'
			)
		);

		$email = (string) Pennylane_Sync_Settings::get( 'notify_email', get_option( 'admin_email' ) );
		if ( ! is_email( $email ) ) {
			return;
		}
		wp_mail(
			$email,
			sprintf(
				/* translators: %s: order number. */
				__( '[Invoice Manager for Pennylane] Invoice not created for order #%s', 'heave-invoice-manager-for-pennylane' ),
				$order->get_order_number()
			),
			sprintf(
				/* translators: 1: order number, 2: reason, 3: order edit URL. */
				__( "The draft invoice of order #%1\$s could not be created automatically in Pennylane.\n\nReason: %2\$s\n\nFix the cause, then create the invoice from the order screen:\n%3\$s", 'heave-invoice-manager-for-pennylane' ),
				$order->get_order_number(),
				$message,
				$order->get_edit_order_url()
			)
		);
	}

	/**
	 * @return array{state:string,attempts:int,error:string,time:int}
	 */
	public static function get_state( \WC_Order $order ): array {
		$raw = $order->get_meta( self::META );
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'state'    => isset( $raw['state'] ) ? (string) $raw['state'] : '',
			'attempts' => isset( $raw['attempts'] ) ? (int) $raw['attempts'] : 0,
			'error'    => isset( $raw['error'] ) ? (string) $raw['error'] : '',
			'time'     => isset( $raw['time'] ) ? (int) $raw['time'] : 0,
		);
	}

	private static function set_state( \WC_Order $order, string $state, int $attempts, string $error = '' ): void {
		$order->update_meta_data(
			self::META,
			array(
				'state'    => $state,
				'attempts' => $attempts,
				'error'    => $error,
				'time'     => time(),
			)
		);
		$order->save();
	}

	/**
	 * After a manual creation: an earlier automatic failure no longer applies.
	 */
	public static function mark_created_manually( \WC_Order $order ): void {
		if ( '' !== self::get_state( $order )['state'] ) {
			self::set_state( $order, 'created', self::get_state( $order )['attempts'] );
		}
	}

	/**
	 * Short status for the order box and the dashboard; '' when nothing to say.
	 */
	public static function status_message( \WC_Order $order ): string {
		$state = self::get_state( $order );
		switch ( $state['state'] ) {
			case 'queued':
				return __( 'Automatic invoice creation scheduled.', 'heave-invoice-manager-for-pennylane' );
			case 'retry':
				return sprintf(
					/* translators: %s: reason of the last failure. */
					__( 'Automatic invoice creation will be retried: %s', 'heave-invoice-manager-for-pennylane' ),
					$state['error']
				);
			case 'failed':
				return sprintf(
					/* translators: %s: reason of the failure. */
					__( 'Automatic invoice creation failed: %s', 'heave-invoice-manager-for-pennylane' ),
					$state['error']
				);
			case 'exists':
				return __( 'Automatic invoice creation skipped: an invoice already existed in Pennylane.', 'heave-invoice-manager-for-pennylane' );
			default:
				return '';
		}
	}
}
