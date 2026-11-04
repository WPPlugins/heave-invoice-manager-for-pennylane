<?php
/**
 * “Facture Pennylane” customer email (WC_Email).
 *
 * Sends the invoice PDF as an attachment when an invoice gets linked to an
 * order (see ADR 0005). Registered in WooCommerce > Réglages > Emails, where
 * it can be enabled (OFF by default), and its subject/heading customised.
 *
 * Security model:
 * - Disabled by default; nothing changes on upgrade until explicitly enabled.
 * - Recipient comes exclusively from the order's billing email — never from
 *   API data or the request.
 * - The attachment is exported under a customer-facing filename in a random
 *   tmp-* subdir; the storage token (the cache's access barrier) never leaks.
 * - Sent once per invoice id (order meta `_pennylane_invoice_emailed`); a
 *   corrected invoice (new id on the same order) is sent again.
 * - Auto-send window: automatic sends happen only while the order is younger
 *   than N days (default 30). History backfills (range runs months later) must
 *   never surprise customers with old invoices — those go through the manual
 *   send button on the order screen, which bypasses window, dedupe AND the
 *   enable switch (explicit admin intent).
 * - PDF bytes go through the same validated path as the download proxy
 *   (magic-bytes check, TLS verified).
 *
 * This file is loaded lazily from the `woocommerce_email_classes` filter, so
 * WC_Email is guaranteed to exist.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Email_Invoice extends WC_Email {

	const META_EMAILED = '_pennylane_invoice_emailed';

	public function __construct() {
		$this->id             = 'pennylane_invoice';
		$this->customer_email = true;
		$this->title          = __( 'Pennylane invoice', 'heave-invoice-manager-for-pennylane' );
		$this->description    = __( 'Sends customers their PDF invoice as an attachment as soon as it is linked to their order. Disabled by default.', 'heave-invoice-manager-for-pennylane' );
		$this->template_html  = 'emails/pennylane-invoice.php';
		$this->template_plain = 'emails/plain/pennylane-invoice.php';
		$this->template_base  = PENNYLANE_SYNC_DIR . 'templates/';
		$this->placeholders   = array(
			'{order_number}'   => '',
			'{invoice_number}' => '',
		);

		// Fired by WooCommerce's transactional-email dispatcher (the base
		// action is registered via the `woocommerce_email_actions` filter).
		add_action( 'pennylane_sync_invoice_linked_notification', array( $this, 'trigger' ), 10, 2 );

		parent::__construct();
	}

	public function get_default_subject() {
		return __( 'Your invoice {invoice_number}', 'heave-invoice-manager-for-pennylane' );
	}

	public function get_default_heading() {
		return __( 'Your invoice', 'heave-invoice-manager-for-pennylane' );
	}

	/**
	 * Opt-in feature: default the enable switch to OFF, unlike core emails.
	 * Adds the auto-send window setting (see ADR 0005, amendement 0.7.0).
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		if ( isset( $this->form_fields['enabled'] ) ) {
			$this->form_fields['enabled']['default'] = 'no';
		}
		$this->form_fields['auto_send_window_days'] = array(
			'title'             => __( 'Automatic sending window (days)', 'heave-invoice-manager-for-pennylane' ),
			'type'              => 'number',
			'default'           => '30',
			'custom_attributes' => array(
				'min'  => '0',
				'step' => '1',
			),
			'description'       => __( 'The email is sent automatically only if the order is less than N days old when its invoice is linked. Beyond that (history catch-up), nothing is sent on its own: use the “Email to customer” button on the order. 0 = always send automatically.', 'heave-invoice-manager-for-pennylane' ),
		);
	}

	/**
	 * Automatic send, fired when an invoice gets linked. Sends immediately —
	 * the natural gate is the invoice's own availability — but only within the
	 * auto-send window, so history backfills never email customers months later.
	 *
	 * @param int|mixed $order_id   WooCommerce order id.
	 * @param int|mixed $invoice_id Pennylane invoice id (authoritative, passed
	 *                              server-side by the matcher — never request data).
	 */
	public function trigger( $order_id, $invoice_id ): void {
		$order_id   = (int) $order_id;
		$invoice_id = (int) $invoice_id;
		if ( $order_id <= 0 || $invoice_id <= 0 ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// Once per invoice: remember WHICH invoice was emailed, so a corrected
		// invoice (different id linked to the same order) goes out again.
		if ( (int) $order->get_meta( self::META_EMAILED ) === $invoice_id ) {
			return;
		}

		// Stale-event guard: the order meta is the authority. An event for an
		// invoice that was since replaced (corrected invoice) must not send
		// the outdated PDF — the replacement announced its own event.
		if ( Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) !== $invoice_id ) {
			return;
		}

		// Auto-send window: a link written long after the order (manual range
		// backfill, late pending retry) must not surprise the customer with an
		// email months later. Beyond the window, only the manual button sends.
		// Every skip below is recorded so a missing email can be explained from
		// the order screen. Window first, and without an order note: history
		// backfills are expected to skip, they must not flood order notes.
		$window_days = max( 0, (int) $this->get_option( 'auto_send_window_days', '30' ) );
		if ( $window_days > 0 ) {
			$created = $order->get_date_created();
			$age     = time() - ( $created ? $created->getTimestamp() : time() );
			if ( $age > $window_days * DAY_IN_SECONDS ) {
				Pennylane_Sync_Email::record_skip( $order, $invoice_id, 'window', $window_days, false );
				return;
			}
		}

		if ( ! $this->is_enabled() ) {
			Pennylane_Sync_Email::record_skip( $order, $invoice_id, 'disabled' );
			return;
		}

		if ( '' === (string) $order->get_billing_email() ) {
			Pennylane_Sync_Email::record_skip( $order, $invoice_id, 'no_recipient' );
			return;
		}

		if ( ! $this->do_send( $order, $invoice_id, false ) ) {
			Pennylane_Sync_Email::record_skip( $order, $invoice_id, 'failed' );
		}
	}

	/**
	 * Manual send from the order screen. Explicit admin intent: bypasses the
	 * enable switch, the dedupe flag (deliberate re-send) and the window.
	 *
	 * @return true|WP_Error
	 */
	public function send_manual( int $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'pennylane_email_order', __( 'Order not found.', 'heave-invoice-manager-for-pennylane' ) );
		}
		$invoice_id = Pennylane_Sync_Order_Matcher::get_invoice_id( $order );
		if ( $invoice_id <= 0 ) {
			return new WP_Error( 'pennylane_email_no_invoice', __( 'No invoice linked to this order.', 'heave-invoice-manager-for-pennylane' ) );
		}
		if ( '' === (string) $order->get_billing_email() ) {
			return new WP_Error( 'pennylane_email_no_recipient', __( 'The order has no billing email.', 'heave-invoice-manager-for-pennylane' ) );
		}
		if ( ! $this->do_send( $order, $invoice_id, true ) ) {
			if ( Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) !== $invoice_id ) {
				return new WP_Error( 'pennylane_email_unlinked', __( 'The invoice no longer matches this order in Pennylane: it was unlinked (see the order notes). Nothing was sent.', 'heave-invoice-manager-for-pennylane' ) );
			}
			return new WP_Error( 'pennylane_email_failed', __( 'Sending failed (PDF temporarily unavailable or mail error).', 'heave-invoice-manager-for-pennylane' ) );
		}
		return true;
	}

	/**
	 * Shared send path (auto + manual): resolve the PDF, export the attachment
	 * under a customer-facing name, send, record which invoice was emailed.
	 *
	 * $fresh asks Pennylane again that the invoice still belongs to the order
	 * (manual sends). Automatic sends follow a link that was just checked.
	 */
	private function do_send( \WC_Order $order, int $invoice_id, bool $fresh ): bool {
		$this->recipient = $order->get_billing_email();
		if ( ! $this->get_recipient() ) {
			return false;
		}

		$invoice_number = Pennylane_Sync_Order_Matcher::get_invoice_number( $order );

		$this->object                           = $order;
		$this->placeholders['{order_number}']   = $order->get_order_number();
		$this->placeholders['{invoice_number}'] = '' !== $invoice_number ? $invoice_number : $order->get_order_number();

		// Same validated resolution path as the download proxy. On auto sends a
		// failure needs no state: the matcher re-announces the link on later
		// runs, so the send is retried by itself.
		$body = Pennylane_Sync_Download::resolve_pdf_body( $order, $invoice_id, $fresh );
		if ( '' === $body ) {
			return false;
		}

		$path = Pennylane_Sync_Storage::export_for_attachment( $body, Pennylane_Sync_Download::invoice_filename( $order ) );
		if ( '' === $path ) {
			return false;
		}

		$this->setup_locale();
		$sent = $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), array( $path ) );
		$this->restore_locale();

		Pennylane_Sync_Storage::cleanup_export( $path );

		if ( $sent ) {
			$order->update_meta_data( self::META_EMAILED, $invoice_id );
			$order->delete_meta_data( Pennylane_Sync_Email::META_SKIPPED );
			$order->save();
		}
		return (bool) $sent;
	}

	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			array(
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'invoice_number'     => $this->placeholders['{invoice_number}'],
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => false,
				'email'              => $this,
			),
			'',
			$this->template_base
		);
	}

	public function get_content_plain() {
		return wc_get_template_html(
			$this->template_plain,
			array(
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'invoice_number'     => $this->placeholders['{invoice_number}'],
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => true,
				'email'              => $this,
			),
			'',
			$this->template_base
		);
	}
}
