<?php
/**
 * Customer-facing display in “Mon compte”.
 *
 * Reads only the order meta written by the sync engine — no Pennylane API call
 * happens during page render. The download link points at the secure proxy.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Account {

	public function init(): void {
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'orders_list_action' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_detail_block' ) );
	}

	/**
	 * Statuses for which no invoice is ever expected → show nothing.
	 */
	private function is_expected( \WC_Order $order ): bool {
		return ! in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded' ), true );
	}

	/**
	 * Add a “Télécharger ma facture” button to the orders-list Actions column.
	 *
	 * @param array<string,array<string,string>> $actions
	 * @return array<string,array<string,string>>
	 */
	public function orders_list_action( array $actions, \WC_Order $order ): array {
		if ( ! $this->is_expected( $order ) ) {
			return $actions;
		}
		if ( Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) <= 0 ) {
			return $actions; // Not yet available → no button in the compact list.
		}

		$actions['pennylane_invoice'] = array(
			'url'  => Pennylane_Sync_Download::url_for_order( $order->get_id() ),
			'name' => __( 'Download my invoice', 'heave-invoice-manager-for-pennylane' ),
		);

		return $actions;
	}

	/**
	 * Render a “Votre facture” block on the single order view.
	 *
	 * The hook also fires on the order-received (thank-you) page, where the
	 * viewer may be a guest: the proxy has no nopriv handler, so the link would
	 * be a dead end — render nothing for anonymous viewers.
	 */
	public function order_detail_block( \WC_Order $order ): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		if ( ! $order instanceof \WC_Order || ! $this->is_expected( $order ) ) {
			return;
		}
		// The order-received page can be viewed by a logged-in non-owner holding
		// the order key: the proxy would refuse them, so show nothing.
		$is_owner = (int) $order->get_customer_id() === get_current_user_id();
		if ( ! $is_owner && ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$has_invoice = Pennylane_Sync_Order_Matcher::get_invoice_id( $order ) > 0;
		?>
		<section class="pennylane-invoice woocommerce-order-details" style="margin-top:1.5em">
			<h2 class="woocommerce-column__title"><?php echo esc_html__( 'Your invoice', 'heave-invoice-manager-for-pennylane' ); ?></h2>
			<?php if ( $has_invoice ) : ?>
				<p>
					<a class="button" href="<?php echo esc_url( Pennylane_Sync_Download::url_for_order( $order->get_id() ) ); ?>">
						<?php echo esc_html__( 'Download my invoice (PDF)', 'heave-invoice-manager-for-pennylane' ); ?>
					</a>
				</p>
			<?php else : ?>
				<p class="pennylane-invoice--pending">
					<?php echo esc_html__( 'Your invoice is being issued. It will appear here shortly.', 'heave-invoice-manager-for-pennylane' ); ?>
				</p>
			<?php endif; ?>
		</section>
		<?php
	}
}
