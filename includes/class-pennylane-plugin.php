<?php
/**
 * Plugin orchestrator: wires components, the cron callback, and admin AJAX.
 *
 * AJAX endpoints are gated by an admin nonce (`pennylane_sync_admin`) AND the
 * `manage_woocommerce` capability. They are registered only for logged-in users
 * (no nopriv).
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Plugin {

	private static ?Pennylane_Sync_Plugin $instance = null;

	public static function instance(): Pennylane_Sync_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	const DB_VERSION_OPTION = 'pennylane_sync_db_version';

	public function init(): void {
		$this->maybe_upgrade();
		// Self-healing: a lost event (another plugin cleared it, migration from
		// “Pennylane Sync”) is rescheduled on the next request.
		self::schedule_events();
		( new Pennylane_Sync_Settings() )->init();
		( new Pennylane_Sync_Account() )->init();
		( new Pennylane_Sync_Download() )->init();
		// Registered outside is_admin(): the invoice email fires from cron.
		( new Pennylane_Sync_Email() )->init();
		// Same: the VAT real-time alert fires at checkout (front end).
		( new Pennylane_Sync_Controls() )->init();
		// Same: payments are confirmed on the front end, by webhooks or cron.
		( new Pennylane_Sync_Auto_Creator() )->init();

		if ( is_admin() ) {
			( new Pennylane_Sync_Admin_Page() )->init();
			( new Pennylane_Sync_Admin_Order() )->init();
			add_action( 'wp_ajax_pennylane_sync_test', array( $this, 'ajax_test' ) );
			add_action( 'wp_ajax_pennylane_sync_range', array( $this, 'ajax_range' ) );
			add_action( 'wp_ajax_pennylane_sync_diag', array( $this, 'ajax_diag' ) );
			add_action( 'wp_ajax_pennylane_sync_storage', array( $this, 'ajax_storage_check' ) );
			add_action( 'wp_ajax_pennylane_sync_overview', array( $this, 'ajax_overview' ) );
			add_action( 'wp_ajax_pennylane_sync_overview_scan', array( $this, 'ajax_overview_scan' ) );
			add_action( 'wp_ajax_pennylane_sync_overview_check', array( $this, 'ajax_overview_check' ) );
		}

		add_action( PENNYLANE_SYNC_CRON_HOOK, array( $this, 'run_cron' ) );
		add_action( PENNYLANE_SYNC_PURGE_HOOK, array( $this, 'run_purge' ) );

		// Delete the cached PDF when its order is deleted (RGPD). Covers HPOS
		// (woocommerce_before_delete_order) and legacy posts (before_delete_post).
		add_action( 'woocommerce_before_delete_order', array( $this, 'on_order_deleted' ) );
		add_action( 'before_delete_post', array( $this, 'on_order_deleted' ) );
	}

	public function run_cron(): void {
		( new Pennylane_Sync_Engine() )->run_incremental();
	}

	public function run_purge(): void {
		( new Pennylane_Sync_Engine() )->run_purge();
	}

	/**
	 * Remove a cached PDF file when its order is deleted.
	 *
	 * @param int|mixed $order_id
	 */
	public function on_order_deleted( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		// before_delete_post fires for every post type, refunds included:
		// only real orders carry an invoice (and the matcher expects one).
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$token = Pennylane_Sync_Order_Matcher::get_invoice_file_raw( $order );
		if ( '' !== $token ) {
			Pennylane_Sync_Storage::delete( $token );
		}
	}

	/**
	 * Run version-to-version migrations. WordPress does not do this for us; we
	 * compare the stored DB version against the code version and apply changes
	 * once per upgrade. Keeping the plugin slug + main file stable across
	 * versions is what lets WordPress treat each upload as the SAME plugin.
	 */
	private function maybe_upgrade(): void {
		$installed = (string) get_option( self::DB_VERSION_OPTION, '' );
		if ( $installed === PENNYLANE_SYNC_VERSION ) {
			return;
		}

		// 0.2.1: the default order meta key changed from the (incorrect)
		// `_order_number_formatted` to `_order_number`. Repair installs that
		// persisted the old default so matching keeps working after upgrade.
		if ( '' !== $installed && version_compare( $installed, '0.2.1', '<' ) ) {
			$settings = get_option( Pennylane_Sync_Settings::OPTION, array() );
			if ( is_array( $settings ) && isset( $settings['order_meta_key'] ) && '_order_number_formatted' === $settings['order_meta_key'] ) {
				$settings['order_meta_key'] = '_order_number';
				update_option( Pennylane_Sync_Settings::OPTION, $settings );
			}
		}

		// Refresh the storage protection files on every upgrade.
		Pennylane_Sync_Storage::ensure_protected();

		// 1.1.0: the settings (API token) are no longer autoloaded on every request.
		wp_set_option_autoload( Pennylane_Sync_Settings::OPTION, false );

		update_option( self::DB_VERSION_OPTION, PENNYLANE_SYNC_VERSION, false );
	}

	/**
	 * Schedule the sync (every 20 min) and the daily purge if missing.
	 * Idempotent: wp_next_scheduled() reads the cached cron option.
	 */
	public static function schedule_events(): void {
		if ( ! wp_next_scheduled( PENNYLANE_SYNC_CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, PENNYLANE_SYNC_SCHEDULE, PENNYLANE_SYNC_CRON_HOOK );
		}
		if ( ! wp_next_scheduled( PENNYLANE_SYNC_PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', PENNYLANE_SYNC_PURGE_HOOK );
		}
	}

	/**
	 * Capability guard for admin AJAX. Each handler verifies the nonce itself
	 * (check_ajax_referer) right before calling this.
	 */
	private function require_manager(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'heave-invoice-manager-for-pennylane' ) ), 403 );
		}
	}

	public function ajax_test(): void {
		check_ajax_referer( 'pennylane_sync_admin' );
		$this->require_manager();

		$client = new Pennylane_Sync_Api_Client();
		$result = $client->test_connection();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => __( 'Connection successful ✓', 'heave-invoice-manager-for-pennylane' ) ) );
	}

	public function ajax_range(): void {
		check_ajax_referer( 'pennylane_sync_admin' );
		$this->require_manager();

		$from   = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
		$to     = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		$cursor = isset( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( $_POST['cursor'] ) ) : '';

		$chunk = ( new Pennylane_Sync_Engine() )->run_range_chunk( $from, $to, $cursor );
		if ( empty( $chunk['ok'] ) ) {
			wp_send_json_error( array( 'message' => $chunk['message'] ?? __( 'Error.', 'heave-invoice-manager-for-pennylane' ) ) );
		}
		wp_send_json_success( $chunk );
	}

	/**
	 * Dashboard, step 1: list ALL paid orders of a period, with their local
	 * link state. Paged (100 per call) so the UI can walk large periods
	 * without timing out. Unpaid/cancelled orders are out of scope: no
	 * invoice is expected for them.
	 */
	public function ajax_overview(): void {
		check_ajax_referer( 'pennylane_sync_admin' );
		$this->require_manager();

		$from  = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
		$to    = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		$paged = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;
		$scope = isset( $_POST['scope'] ) && 'all' === sanitize_key( wp_unslash( $_POST['scope'] ) ) ? 'all' : 'paid';

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid dates (expected format YYYY-MM-DD).', 'heave-invoice-manager-for-pennylane' ) ) );
		}

		// 'all' = every real order status (checkout drafts are abandoned carts,
		// not orders). Unpaid rows are shown for context: no invoice is
		// expected for them and they can never be finalized.
		$statuses = 'all' === $scope
			? array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ) )
			: wc_get_is_paid_statuses();

		$limit  = 100;
		$orders = wc_get_orders(
			array(
				'limit'        => $limit,
				'paged'        => $paged,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'status'       => $statuses,
				'date_created' => $from . '...' . $to,
			)
		);
		$orders = is_array( $orders ) ? $orders : array();

		$rows = array();
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$created = $order->get_date_created();
			$name    = trim( $order->get_formatted_billing_full_name() );
			$rows[]  = array(
				'id'      => $order->get_id(),
				'number'  => $order->get_order_number(),
				'date'    => $created ? wp_date( get_option( 'date_format' ), $created->getTimestamp() ) : '—',
				'status'  => wc_get_order_status_name( $order->get_status() ),
				'wc'      => $order->get_status(),
				'paid'    => $order->is_paid(),
				'name'    => '' !== $name ? $name : (string) $order->get_billing_email(),
				'total'   => html_entity_decode( wp_strip_all_tags( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ),
				'edit'    => $order->get_edit_order_url(),
				'linked'  => Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) > 0,
				'inv_num' => Pennylane_Sync_Order_Matcher::get_invoice_number( $order ),
				'ref'     => Pennylane_Sync_Order_Matcher::reference_for_order( $order ),
				'raw'     => (float) $order->get_total(),
				'cur'     => strtoupper( (string) $order->get_currency() ),
				'auto'    => Pennylane_Sync_Auto_Creator::status_message( $order ),
			);
		}

		wp_send_json_success(
			array(
				'rows'  => $rows,
				'more'  => count( $orders ) === $limit,
				'paged' => $paged,
			)
		);
	}

	/**
	 * Dashboard state of one Pennylane invoice:
	 * - 'draft'     : draft, not linkable (finalizable when the option is on).
	 * - 'finalized' : finalized, cash-in still pending (manual in Pennylane).
	 * - 'partial'   : partially paid.
	 * - 'paid'      : fully paid / “encaissée”.
	 * - 'cancelled' : cancelled in Pennylane.
	 * The UI adds, per order: 'absent' (no invoice at all — the real billing
	 * gap) and 'noref' (no external reference: meta key issue).
	 *
	 * @param array<string,mixed> $invoice
	 */
	private static function invoice_state( array $invoice ): string {
		$pl_status = isset( $invoice['status'] ) ? (string) $invoice['status'] : '';
		if ( ! empty( $invoice['draft'] ) || 'draft' === $pl_status ) {
			return 'draft';
		}
		if ( 'cancelled' === $pl_status ) {
			return 'cancelled';
		}
		if ( ! empty( $invoice['paid'] ) || 'paid' === $pl_status ) {
			return 'paid';
		}
		if ( 'partially_paid' === $pl_status ) {
			return 'partial';
		}
		return 'finalized';
	}

	/**
	 * Fold invoices into ref => {state, number}. When several invoices share a
	 * reference, the most advanced state wins (a draft never masks the real
	 * invoice); credit notes don't count as "having an invoice".
	 *
	 * @param array<int,mixed> $items
	 * @return array<string,array{state:string,number:string}>
	 */
	private static function fold_invoices( array $items ): array {
		$rank  = array(
			'draft'     => 0,
			'cancelled' => 1,
			'finalized' => 2,
			'partial'   => 3,
			'paid'      => 4,
		);
		$found = array();
		foreach ( $items as $invoice ) {
			if ( ! is_array( $invoice ) || ! empty( $invoice['credit_note'] ) ) {
				continue;
			}
			$ref = isset( $invoice['external_reference'] ) ? trim( (string) $invoice['external_reference'] ) : '';
			if ( '' === $ref ) {
				continue;
			}
			$state = self::invoice_state( $invoice );
			if ( ! isset( $found[ $ref ] ) || $rank[ $state ] > $rank[ $found[ $ref ]['state'] ] ) {
				$amount        = $invoice['currency_amount'] ?? ( $invoice['amount'] ?? '' );
				$tax           = $invoice['currency_tax'] ?? ( $invoice['tax'] ?? '' );
				$found[ $ref ] = array(
					'tax'      => is_numeric( $tax ) ? (float) $tax : null,
					'state'    => $state,
					'number'   => isset( $invoice['invoice_number'] ) ? sanitize_text_field( (string) $invoice['invoice_number'] ) : '',
					'amount'   => is_numeric( $amount ) ? (float) $amount : null,
					'currency' => isset( $invoice['currency'] ) ? strtoupper( sanitize_text_field( (string) $invoice['currency'] ) ) : '',
					'date'     => isset( $invoice['date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', (string) $invoice['date'] ) ? substr( (string) $invoice['date'], 0, 10 ) : '',
				);
			}
		}
		return $found;
	}

	/**
	 * Dashboard, step 2: read ONE page (100) of the Pennylane invoices dated
	 * around the period, indexed by external reference. The API only accepts
	 * `eq` on external_reference (no `in`), so a date-window scan is the only
	 * batched lookup: one call per 100 invoices. The window runs past the
	 * period because invoices are issued after the order.
	 */
	public function ajax_overview_scan(): void {
		check_ajax_referer( 'pennylane_sync_admin' );
		$this->require_manager();

		$from   = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
		$to     = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		$cursor = isset( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( $_POST['cursor'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid dates (expected format YYYY-MM-DD).', 'heave-invoice-manager-for-pennylane' ) ) );
		}

		$client = new Pennylane_Sync_Api_Client();
		if ( ! $client->has_token() ) {
			wp_send_json_error( array( 'message' => __( 'Pennylane API token not configured.', 'heave-invoice-manager-for-pennylane' ) ) );
		}

		$query = array(
			'limit'  => 100,
			'filter' => wp_json_encode(
				array(
					array(
						'field'    => 'date',
						'operator' => 'gteq',
						'value'    => gmdate( 'Y-m-d', (int) strtotime( $from . ' -2 days' ) ),
					),
					array(
						'field'    => 'date',
						'operator' => 'lteq',
						'value'    => gmdate( 'Y-m-d', (int) strtotime( $to . ' +15 days' ) ),
					),
				)
			),
		);
		if ( '' !== $cursor ) {
			$query['cursor'] = $cursor;
		}

		$result = $client->get( '/customer_invoices', $query );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		$items = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
		$next  = ( ! empty( $result['has_more'] ) && ! empty( $result['next_cursor'] ) ) ? (string) $result['next_cursor'] : '';

		wp_send_json_success(
			array(
				'found'   => (object) self::fold_invoices( $items ),
				'scanned' => count( $items ),
				'cursor'  => $next,
				'done'    => '' === $next,
			)
		);
	}

	/**
	 * Dashboard, step 3 (fallback): exact per-order lookup
	 * (`external_reference eq`) for the orders the date-window scan did not
	 * find — invoices dated outside the window, or truly absent. Up to 10
	 * orders per call, spaced to stay under the rate limit (25 req / 5 s).
	 */
	public function ajax_overview_check(): void {
		check_ajax_referer( 'pennylane_sync_admin' );
		$this->require_manager();

		$raw = isset( $_POST['order_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['order_ids'] ) ) : '';
		$ids = array_slice( array_values( array_filter( array_map( 'absint', explode( ',', $raw ) ) ) ), 0, 10 );
		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No order to check.', 'heave-invoice-manager-for-pennylane' ) ) );
		}

		$client = new Pennylane_Sync_Api_Client();
		if ( ! $client->has_token() ) {
			wp_send_json_error( array( 'message' => __( 'Pennylane API token not configured.', 'heave-invoice-manager-for-pennylane' ) ) );
		}

		$states = array();
		$first  = true;
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			$ref   = $order ? Pennylane_Sync_Order_Matcher::reference_for_order( $order ) : '';
			if ( '' === $ref ) {
				$states[ $id ] = array(
					'state'  => 'noref',
					'number' => '',
				);
				continue;
			}
			if ( ! $first ) {
				usleep( 250000 );
			}
			$first  = false;
			$result = $client->get(
				'/customer_invoices',
				array(
					'limit'  => 20,
					'filter' => Pennylane_Sync_Api_Client::filter( 'external_reference', 'eq', $ref ),
				)
			);
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}
			$items         = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
			$found         = self::fold_invoices( $items );
			$states[ $id ] = $found[ $ref ] ?? array(
				'state'  => 'absent',
				'number' => '',
			);
		}

		wp_send_json_success( array( 'states' => (object) $states ) );
	}

	public function ajax_storage_check(): void {
		check_ajax_referer( 'pennylane_sync_admin' );
		$this->require_manager();
		// (Re)create the directory + protection files, then report — so the
		// check also repairs a missing/altered .htaccess.
		Pennylane_Sync_Storage::ensure_protected();
		wp_send_json_success( Pennylane_Sync_Storage::audit() );
	}

	/**
	 * Meta values the diagnostic must never display: our PDF cache token (the
	 * access barrier of the cache directory) and anything that looks like a
	 * credential stored by another plugin (payment tokens, secrets…).
	 */
	private static function is_secret_meta( string $key ): bool {
		if ( Pennylane_Sync_Order_Matcher::META_INVOICE_FILE === $key ) {
			return true;
		}
		return (bool) preg_match( '/token|secret|passw|api[_-]?key|private|signature|nonce|card|iban|stripe_source/i', $key );
	}

	/**
	 * Diagnostic: dump an order's meta so the operator can identify which key
	 * holds the formatted number that equals the Pennylane external_reference.
	 */
	public function ajax_diag(): void {
		check_ajax_referer( 'pennylane_sync_admin' );
		$this->require_manager();

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'heave-invoice-manager-for-pennylane' ) ) );
		}

		$configured = Pennylane_Sync_Settings::order_meta_key();

		$rows = array();
		foreach ( $order->get_meta_data() as $meta ) {
			$value = $meta->value;
			if ( ! is_scalar( $value ) ) {
				continue; // Skip arrays/objects for readability.
			}
			$key    = (string) $meta->key;
			$rows[] = array(
				'key'   => $key,
				'value' => self::is_secret_meta( $key ) ? __( '(masked)', 'heave-invoice-manager-for-pennylane' ) : (string) $value,
			);
		}

		wp_send_json_success(
			array(
				'order_id'       => $order->get_id(),
				'order_number'   => $order->get_order_number(), // Composed (WebToffee-filtered) number.
				'configured_key' => $configured,
				'configured_val' => self::is_secret_meta( $configured ) ? __( '(masked)', 'heave-invoice-manager-for-pennylane' ) : (string) $order->get_meta( $configured ),
				'meta'           => $rows,
			)
		);
	}
}
