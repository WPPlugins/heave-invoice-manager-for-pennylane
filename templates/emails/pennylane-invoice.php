<?php
/**
 * “Facture Pennylane” email (HTML).
 *
 * Overridable by the theme at woocommerce/emails/pennylane-invoice.php.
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

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email hook.
?>

<p>
	<?php
	printf(
		/* translators: %s: customer first name. */
		esc_html__( 'Hello %s,', 'heave-invoice-manager-for-pennylane' ),
		esc_html( $order->get_billing_first_name() )
	);
	?>
</p>

<p>
	<?php
	printf(
		/* translators: 1: invoice number, 2: order number. */
		esc_html__( 'Please find attached your invoice %1$s for your order #%2$s.', 'heave-invoice-manager-for-pennylane' ),
		esc_html( $invoice_number ),
		esc_html( $order->get_order_number() )
	);
	?>
</p>

<p><?php echo esc_html__( 'You can also download it at any time from your “My account” area.', 'heave-invoice-manager-for-pennylane' ); ?></p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email hook.
