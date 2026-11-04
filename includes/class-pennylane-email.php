<?php
/**
 * Wires the invoice email into WooCommerce's mailer.
 *
 * Two registrations:
 * 1. `woocommerce_email_actions`: declares `pennylane_sync_invoice_linked` as
 *    a transactional-email trigger. WooCommerce then listens to it and lazy-
 *    loads the mailer when the event fires — required for sends initiated from
 *    cron, where the mailer is not otherwise loaded.
 * 2. `woocommerce_email_classes`: registers the WC_Email subclass (loaded
 *    lazily, once WC_Email exists) so it appears in WooCommerce > Réglages >
 *    Emails with its own enable switch (OFF by default) and editable texts.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Email {

	/** Why the last automatic send of an invoice did not happen: "<invoice id>|<reason>|<window days>". */
	const META_SKIPPED = '_pennylane_invoice_email_skipped';

	/**
	 * Human explanation of a skipped automatic send (order note + order box).
	 */
	public static function skip_message( string $reason, int $days = 0 ): string {
		switch ( $reason ) {
			case 'disabled':
				return __( 'Invoice email not sent automatically: the “Pennylane invoice” email is disabled (WooCommerce > Settings > Emails).', 'heave-invoice-manager-for-pennylane' );
			case 'window':
				return sprintf(
					/* translators: %d: automatic sending window, in days. */
					__( 'Invoice email not sent automatically: the order is older than the automatic sending window (%d days). Use the “Email to customer” button.', 'heave-invoice-manager-for-pennylane' ),
					$days
				);
			case 'no_recipient':
				return __( 'Invoice email not sent: the order has no billing email.', 'heave-invoice-manager-for-pennylane' );
			default:
				return __( 'Invoice email not sent: PDF temporarily unavailable or mail error. Use the “Email to customer” button to retry.', 'heave-invoice-manager-for-pennylane' );
		}
	}

	/**
	 * Recorded reason why the given invoice was not emailed automatically, or ''.
	 */
	public static function skipped_message( \WC_Order $order, int $invoice_id ): string {
		$parts = explode( '|', (string) $order->get_meta( self::META_SKIPPED ) );
		if ( count( $parts ) < 2 || (int) $parts[0] !== $invoice_id ) {
			return '';
		}
		return self::skip_message( $parts[1], (int) ( $parts[2] ?? 0 ) );
	}

	/**
	 * Record a skipped automatic send. At most one order note per invoice and
	 * reason, so repeated sync runs do not flood the order history.
	 */
	public static function record_skip( \WC_Order $order, int $invoice_id, string $reason, int $days = 0, bool $note = true ): void {
		$value = $invoice_id . '|' . $reason . '|' . $days;
		if ( (string) $order->get_meta( self::META_SKIPPED ) === $value ) {
			return;
		}
		$order->update_meta_data( self::META_SKIPPED, $value );
		$order->save();
		if ( $note ) {
			$order->add_order_note( self::skip_message( $reason, $days ) );
		}
	}

	public function init(): void {
		add_filter(
			'woocommerce_email_actions',
			static function ( array $actions ): array {
				$actions[] = 'pennylane_sync_invoice_linked';
				return $actions;
			}
		);

		add_filter(
			'woocommerce_email_classes',
			static function ( array $emails ): array {
				require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-email-invoice.php';
				$emails['Pennylane_Sync_Email_Invoice'] = new Pennylane_Sync_Email_Invoice();
				return $emails;
			}
		);
	}
}
