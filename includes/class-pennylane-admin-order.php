<?php
/**
 * Order screen: a “Pennylane invoice” box showing the link status, VAT
 * anomalies, and the actions (fetch / finalize / create a draft / email).
 *
 * - Fetch & email: `edit_shop_orders`. Finalize & create (accounting writes in
 *   Pennylane): `manage_woocommerce`. Every AJAX call checks a nonce.
 * - The script (assets/js/order.js) is enqueued only on the order edit screen.
 * - Compatible with HPOS and legacy order storage.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Admin_Order {

	const ACTION      = 'pennylane_sync_fetch_invoice';
	const AJAX        = 'pennylane_sync_fetch_order';
	const AJAX_EMAIL  = 'pennylane_sync_send_invoice_email';
	const AJAX_CREATE = 'pennylane_sync_create_invoice';
	const NONCE       = 'pennylane_sync_order_nonce';

	public function init(): void {
		add_action( 'add_meta_boxes', array( $this, 'register_metabox' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( $this, 'ajax_fetch' ) );
		add_action( 'wp_ajax_' . self::AJAX_EMAIL, array( $this, 'ajax_send_email' ) );
		add_action( 'wp_ajax_' . self::AJAX_CREATE, array( $this, 'ajax_create' ) );

		// Order actions dropdown entry.
		add_filter( 'woocommerce_order_actions', array( $this, 'add_order_action' ) );
		add_action( 'woocommerce_order_action_' . self::ACTION, array( $this, 'run_order_action' ) );
	}

	private static function screen_id(): string {
		return function_exists( 'wc_get_page_screen_id' ) ? (string) wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
	}

	public function register_metabox(): void {
		add_meta_box(
			'pennylane_sync_invoice',
			__( 'Pennylane invoice', 'heave-invoice-manager-for-pennylane' ),
			array( $this, 'render_metabox' ),
			self::screen_id(),
			'side',
			'high'
		);
	}

	public function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::screen_id() !== $screen->id ) {
			return;
		}
		Pennylane_Sync_Admin_Page::enqueue_common();
		wp_enqueue_script( 'isp-order', plugin_dir_url( PENNYLANE_SYNC_FILE ) . 'assets/js/order.js', array( 'isp-common' ), PENNYLANE_SYNC_VERSION, true );
		wp_localize_script(
			'isp-order',
			'ISPOrder',
			array(
				'actions' => array(
					'fetch'  => self::AJAX,
					'create' => self::AJAX_CREATE,
					'email'  => self::AJAX_EMAIL,
				),
				'i18n'    => array(
					/* translators: 1: draft amount, 2: order total. */
					'draftVsOrder'    => __( 'Draft: %1$s — order: %2$s.', 'heave-invoice-manager-for-pennylane' ),
					'amountsDiffer'   => __( 'The amounts differ: check the draft in Pennylane before finalizing.', 'heave-invoice-manager-for-pennylane' ),
					/* translators: 1: draft date, 2: new date. */
					'redateInfo'      => __( 'Dated %1$s: will be dated %2$s when finalized.', 'heave-invoice-manager-for-pennylane' ),
					'confirmFinalize' => __( 'Finalize this invoice in Pennylane? IRREVERSIBLE: it gets its final number and can no longer be edited. Recording the payment stays to be done in Pennylane.', 'heave-invoice-manager-for-pennylane' ),
					/* translators: 1: draft date, 2: new date. */
					'redateConfirm'   => __( 'The draft is dated %1$s: its date will be moved to %2$s (Pennylane refuses to finalize an invoice dated before the last finalized one).', 'heave-invoice-manager-for-pennylane' ),
					'mismatchConfirm' => __( '⚠ The draft amount does not match the order total.', 'heave-invoice-manager-for-pennylane' ),
					'confirmCreate'   => __( 'Create a DRAFT invoice in Pennylane for this order? The Pennylane customer is found by email (or created); the lines are the items, shipping and fees with their VAT. You can review and fix it in Pennylane before finalizing.', 'heave-invoice-manager-for-pennylane' ),
					'resendConfirm'   => __( 'This invoice was already emailed. Send it to the customer again?', 'heave-invoice-manager-for-pennylane' ),
					'resend'          => __( 'Email again', 'heave-invoice-manager-for-pennylane' ),
					'emailSent'       => __( 'Customer email: sent ✓', 'heave-invoice-manager-for-pennylane' ),
				),
			)
		);
	}

	/**
	 * Box content. $arg is a WC_Order (HPOS) or a WP_Post (legacy).
	 *
	 * @param mixed $arg
	 */
	public function render_metabox( $arg ): void {
		$order = $arg instanceof \WC_Order ? $arg : wc_get_order( is_object( $arg ) && isset( $arg->ID ) ? (int) $arg->ID : 0 );
		if ( ! $order ) {
			echo '<p>' . esc_html__( 'Order unavailable.', 'heave-invoice-manager-for-pennylane' ) . '</p>';
			return;
		}

		$order_id = $order->get_id();
		$inv_id   = Pennylane_Sync_Order_Matcher::get_invoice_id( $order );
		$inv_num  = Pennylane_Sync_Order_Matcher::get_invoice_number( $order );
		// Literal meta key: the email class is only loaded by the WC mailer.
		$emailed = $inv_id > 0 && (int) $order->get_meta( '_pennylane_invoice_emailed' ) === $inv_id;
		$vat     = Pennylane_Sync_Vat_Checker::analyze( $order );
		?>
		<div class="isp-box" id="isp-order-box" data-order="<?php echo esc_attr( (string) $order_id ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>">
			<?php if ( ! empty( $vat['issues'] ) ) : ?>
				<div class="isp-alert">
					<strong><?php esc_html_e( '⚠ VAT anomaly', 'heave-invoice-manager-for-pennylane' ); ?></strong>
					<?php foreach ( $vat['issues'] as $issue ) : ?>
						<br /><?php echo esc_html( $issue['label'] ); ?>
					<?php endforeach; ?>
					<br /><small>
						<?php
						printf(
							/* translators: 1: expected total incl. tax, 2: charged total. */
							esc_html__( 'Expected total: %1$s (charged: %2$s)', 'heave-invoice-manager-for-pennylane' ),
							esc_html( number_format_i18n( $vat['exp_ttc'], 2 ) ),
							esc_html( number_format_i18n( $vat['ttc'], 2 ) )
						);
						?>
					</small>
				</div>
			<?php endif; ?>

			<p>
				<?php if ( $inv_id > 0 ) : ?>
					<span class="isp-badge isp-badge--ok"><?php esc_html_e( '✓ Invoice linked', 'heave-invoice-manager-for-pennylane' ); ?></span>
					<?php if ( '' !== $inv_num ) : ?>
						<code><?php echo esc_html( $inv_num ); ?></code>
					<?php endif; ?>
					<br /><a href="<?php echo esc_url( Pennylane_Sync_Download::url_for_order( $order_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Download the PDF', 'heave-invoice-manager-for-pennylane' ); ?></a>
					<br /><small id="isp-order-email-status"><?php echo $emailed ? esc_html__( 'Customer email: sent ✓', 'heave-invoice-manager-for-pennylane' ) : esc_html__( 'Customer email: not sent', 'heave-invoice-manager-for-pennylane' ); ?></small>
					<?php $skip = $emailed ? '' : Pennylane_Sync_Email::skipped_message( $order, $inv_id ); ?>
					<?php if ( '' !== $skip ) : ?>
						<br /><small class="isp-email-skip"><?php echo esc_html( $skip ); ?></small>
					<?php endif; ?>
				<?php else : ?>
					<span class="isp-badge isp-badge--warn"><?php esc_html_e( 'No invoice linked', 'heave-invoice-manager-for-pennylane' ); ?></span>
					<?php $auto = Pennylane_Sync_Auto_Creator::status_message( $order ); ?>
					<?php if ( '' !== $auto ) : ?>
						<br /><small class="isp-email-skip"><?php echo esc_html( $auto ); ?></small>
					<?php endif; ?>
				<?php endif; ?>
			</p>

			<div class="isp-actions">
				<button type="button" class="button" id="isp-order-fetch"><?php echo $inv_id > 0 ? esc_html__( 'Refresh', 'heave-invoice-manager-for-pennylane' ) : esc_html__( 'Fetch the invoice', 'heave-invoice-manager-for-pennylane' ); ?></button>
				<?php if ( $inv_id > 0 ) : ?>
					<button type="button" class="button" id="isp-order-email" data-emailed="<?php echo $emailed ? '1' : '0'; ?>"><?php echo $emailed ? esc_html__( 'Email again', 'heave-invoice-manager-for-pennylane' ) : esc_html__( 'Email to customer', 'heave-invoice-manager-for-pennylane' ); ?></button>
				<?php endif; ?>
				<button type="button" class="button button-primary" id="isp-order-finalize" hidden><?php esc_html_e( 'Finalize in Pennylane', 'heave-invoice-manager-for-pennylane' ); ?></button>
				<button type="button" class="button" id="isp-order-create" hidden><?php esc_html_e( 'Create the invoice (draft)', 'heave-invoice-manager-for-pennylane' ); ?></button>
			</div>
			<span class="isp-msg" id="isp-order-msg" aria-live="polite"></span>
		</div>
		<?php
	}

	/**
	 * AJAX: fetch the invoice for one order.
	 */
	public function ajax_fetch(): void {
		check_ajax_referer( self::NONCE );

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : null;

		if ( ! $order || ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied or order not found.', 'heave-invoice-manager-for-pennylane' ) ), 403 );
		}

		// finalize=1 is sent only after the browser confirmation of a
		// “Finalize” button: explicit intent for an irreversible action,
		// which also requires the shop-manager capability (a role that may
		// edit orders must not be able to issue a definitive invoice).
		$finalize = isset( $_POST['finalize'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['finalize'] ) );
		if ( $finalize && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Finalizing is reserved to shop managers.', 'heave-invoice-manager-for-pennylane' ) ), 403 );
		}

		$result = $this->fetch_for_order( $order, $finalize );
		if ( 'ok' === $result['status'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}
		unset( $result['status'] );
		wp_send_json_error( $result );
	}

	/**
	 * AJAX: create a DRAFT invoice in Pennylane for one paid order that has
	 * none (ADR 0009). Sent only after a browser confirmation, for one order
	 * or for each order of a dashboard batch (ADR 0014). The response
	 * mirrors the draft fields of the fetch AJAX so the UI can offer
	 * “Finalize” straight away.
	 */
	public function ajax_create(): void {
		check_ajax_referer( self::NONCE );

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : null;
		// Writes accounting data (customer + invoice) in Pennylane: shop managers only.
		if ( ! $order || ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied or order not found.', 'heave-invoice-manager-for-pennylane' ) ), 403 );
		}

		$client = new Pennylane_Sync_Api_Client();
		if ( ! $client->has_token() ) {
			wp_send_json_error( array( 'message' => __( 'Pennylane API token not configured.', 'heave-invoice-manager-for-pennylane' ) ) );
		}

		$invoice = Pennylane_Sync_Invoice_Creator::create_for_order( $order, $client );
		if ( is_wp_error( $invoice ) ) {
			wp_send_json_error( array( 'message' => $invoice->get_error_message() ) );
		}
		Pennylane_Sync_Auto_Creator::mark_created_manually( $order );

		$check = Pennylane_Sync_Finalizer::amount_check( $invoice, $order );
		$raw   = $invoice['currency_amount'] ?? ( $invoice['amount'] ?? null );
		wp_send_json_success(
			array(
				'message'      => sprintf(
					/* translators: %s: Pennylane customer name. */
					__( 'Draft created in Pennylane for the customer “%s” ✓ Review it, then finalize it.', 'heave-invoice-manager-for-pennylane' ),
					(string) ( $invoice['isp_customer_name'] ?? '' )
				),
				'draft'        => true,
				'can_finalize' => $order->is_paid(),
				'amount'       => $check['amount'],
				'order_total'  => self::amount( (float) $order->get_total(), (string) $order->get_currency() ),
				'matches'      => $check['matches'],
				'raw_amount'   => is_numeric( $raw ) ? (float) $raw : null,
				'currency'     => $check['currency'],
			)
		);
	}

	/**
	 * AJAX: manually send the invoice email for one order (explicit admin
	 * intent — works even when the automatic email is disabled, and re-sends).
	 */
	public function ajax_send_email(): void {
		check_ajax_referer( self::NONCE );

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;

		if ( $order_id <= 0 || ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied or order not found.', 'heave-invoice-manager-for-pennylane' ) ), 403 );
		}

		// The email instances live in the WC mailer (lazy-loaded here).
		$emails = WC()->mailer()->get_emails();
		$email  = $emails['Pennylane_Sync_Email_Invoice'] ?? null;
		if ( ! $email instanceof Pennylane_Sync_Email_Invoice ) {
			wp_send_json_error( array( 'message' => __( 'The “Pennylane invoice” email is unavailable.', 'heave-invoice-manager-for-pennylane' ) ) );
		}

		$result = $email->send_manual( $order_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => __( 'Invoice emailed ✓', 'heave-invoice-manager-for-pennylane' ) ) );
	}

	private static function amount( float $value, string $currency ): string {
		return number_format_i18n( $value, 2 ) . ' ' . $currency;
	}

	/**
	 * Core fetch: look up the invoice by external_reference and link it.
	 *
	 * When Pennylane only holds a DRAFT, nothing is finalized unless $finalize
	 * is true (confirmed “Finalize” button): the response then carries
	 * `draft` details (amount check, whether the order is paid) so the UI can
	 * offer the button. The automatic finalization lives in the cron only.
	 *
	 * @return array<string,mixed> status 'ok' | 'error' | 'draft' | 'absent', message, …
	 */
	private function fetch_for_order( \WC_Order $order, bool $finalize = false ): array {
		$reference = Pennylane_Sync_Order_Matcher::reference_for_order( $order );
		if ( '' === $reference ) {
			return array(
				'status'  => 'error',
				'message' => __( 'Order number not found for matching (check the order number meta key).', 'heave-invoice-manager-for-pennylane' ),
			);
		}

		$client = new Pennylane_Sync_Api_Client();
		if ( ! $client->has_token() ) {
			return array(
				'status'  => 'error',
				'message' => __( 'Pennylane API token not configured.', 'heave-invoice-manager-for-pennylane' ),
			);
		}

		$result = $client->get(
			'/customer_invoices',
			array(
				'limit'  => 20,
				'filter' => Pennylane_Sync_Api_Client::filter( 'external_reference', 'eq', $reference ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return array(
				'status'  => 'error',
				'message' => $result->get_error_message(),
			);
		}

		// Linkable candidate: the most recent finalized invoice for this exact
		// reference (credit notes and cancelled invoices never qualify).
		$items  = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
		$chosen = null;
		$draft  = null;
		foreach ( $items as $invoice ) {
			if ( ! is_array( $invoice ) || ! empty( $invoice['credit_note'] ) ) {
				continue;
			}
			if ( trim( (string) ( $invoice['external_reference'] ?? '' ) ) !== $reference ) {
				continue;
			}
			if ( ! empty( $invoice['draft'] ) ) {
				$draft = $draft ?? $invoice;
				continue;
			}
			if ( ! Pennylane_Sync_Order_Matcher::invoice_matches_order( $invoice, $order ) ) {
				continue; // Cancelled.
			}
			if ( null === $chosen || (int) ( $invoice['id'] ?? 0 ) > (int) ( $chosen['id'] ?? 0 ) ) {
				$chosen = $invoice;
			}
		}

		// The invoice linked so far is not the candidate: check it with
		// Pennylane and unlink it if it no longer belongs to this order.
		$unlinked = false;
		$current  = Pennylane_Sync_Order_Matcher::get_invoice_id( $order );
		if ( $current > 0 && ( null === $chosen || (int) ( $chosen['id'] ?? 0 ) !== $current ) ) {
			$check    = Pennylane_Sync_Order_Matcher::verify_link( $order, $client, true );
			$unlinked = 'revoked' === $check['state'];
		}
		$unlinked_note = $unlinked ? ' ' . __( 'The invoice linked before no longer matches this order in Pennylane: it was unlinked (see the order notes).', 'heave-invoice-manager-for-pennylane' ) : '';

		// Only a draft exists (ADR 0008).
		if ( null === $chosen && null !== $draft ) {
			if ( ! $finalize ) {
				$check = Pennylane_Sync_Finalizer::amount_check( $draft, $order );
				$dates = Pennylane_Sync_Finalizer::date_check( $draft );
				$paid  = $order->is_paid();
				return array(
					'status'       => 'draft',
					'message'      => ( $paid
						? __( 'The invoice is a DRAFT in Pennylane. The order is paid: you can finalize it.', 'heave-invoice-manager-for-pennylane' )
						: __( 'The invoice is a DRAFT in Pennylane. The order is not paid: it cannot be finalized.', 'heave-invoice-manager-for-pennylane' ) ) . $unlinked_note,
					'draft'        => true,
					'can_finalize' => $paid && current_user_can( 'manage_woocommerce' ),
					'amount'       => $check['amount'],
					'order_total'  => self::amount( (float) $order->get_total(), (string) $order->get_currency() ),
					'matches'      => $check['matches'],
					'draft_date'   => $dates['date'],
					'redate_to'    => '' !== $dates['redate_to'] ? wp_date( get_option( 'date_format' ), (int) strtotime( $dates['redate_to'] . ' 12:00:00' ) ) : '',
				);
			}
			$chosen = Pennylane_Sync_Finalizer::finalize_manual( $draft, $client, $order );
			if ( is_wp_error( $chosen ) ) {
				return array(
					'status'  => 'error',
					'message' => $chosen->get_error_message(),
				);
			}
		}

		if ( null === $chosen ) {
			$paid = $order->is_paid();
			return array(
				'status'     => 'absent',
				'message'    => ( $paid
					? __( 'No invoice in Pennylane for this paid order. You can create one (as a draft).', 'heave-invoice-manager-for-pennylane' )
					: __( 'No invoice in Pennylane (expected: the order is not paid).', 'heave-invoice-manager-for-pennylane' ) ) . $unlinked_note,
				'absent'     => true,
				'can_create' => $paid && current_user_can( 'manage_woocommerce' ),
			);
		}

		Pennylane_Sync_Order_Matcher::link_invoice_to_order( $order->get_id(), $chosen, true );
		$linked = wc_get_order( $order->get_id() ); // Reload: linking saved another instance.
		if ( ! $linked instanceof \WC_Order || Pennylane_Sync_Order_Matcher::get_invoice_id( $linked ) !== (int) ( $chosen['id'] ?? 0 ) ) {
			return array(
				'status'  => 'error',
				'message' => __( 'The invoice found in Pennylane does not match this order (reference, status or credit note): not linked.', 'heave-invoice-manager-for-pennylane' ),
			);
		}
		return array(
			'status'  => 'ok',
			'message' => ( $finalize && null !== $draft
				? __( 'Invoice finalized in Pennylane and linked ✓', 'heave-invoice-manager-for-pennylane' )
				: __( 'Invoice linked ✓', 'heave-invoice-manager-for-pennylane' ) ) . $unlinked_note,
		);
	}

	// --- Order actions dropdown ---------------------------------------------

	/**
	 * @param array<string,string> $actions
	 * @return array<string,string>
	 */
	public function add_order_action( array $actions ): array {
		$actions[ self::ACTION ] = __( 'Fetch the Pennylane invoice', 'heave-invoice-manager-for-pennylane' );
		return $actions;
	}

	public function run_order_action( \WC_Order $order ): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$this->fetch_for_order( $order );
	}
}
