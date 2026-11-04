<?php
/**
 * “Facture Pennylane” email (plain text).
 *
 * Overridable by the theme at woocommerce/emails/plain/pennylane-invoice.php.
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $invoice_number
 * @var string   $additional_content
 * @var WC_Email $email
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

echo esc_html( wp_strip_all_tags( $email_heading ) ) . "\n\n";

printf(
	/* translators: %s: customer first name. */
	esc_html__( 'Hello %s,', 'heave-invoice-manager-for-pennylane' ),
	esc_html( $order->get_billing_first_name() )
);
echo "\n\n";

printf(
	/* translators: 1: invoice number, 2: order number. */
	esc_html__( 'Please find attached your invoice %1$s for your order #%2$s.', 'heave-invoice-manager-for-pennylane' ),
	esc_html( $invoice_number ),
	esc_html( $order->get_order_number() )
);
echo "\n\n";

echo esc_html__( 'You can also download it at any time from your “My account” area.', 'heave-invoice-manager-for-pennylane' ) . "\n";

if ( $additional_content ) {
	echo "\n" . esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n";
}

echo "\n" . esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email filter.
