<?php
/**
 * “VAT checks” tab (see ADR 0010): VAT anomaly detection on WooCommerce
 * orders, WooCommerce ↔ Pennylane amount comparison, money collected through
 * the payment gateway, filters + CSV export, and a real-time alert on new
 * orders.
 *
 * - Settings live in their own option (`pennylane_sync_controls`, own
 *   Settings API group) so saving this tab never resets the main settings.
 * - The period scan is read-only and local (100 orders per AJAX call); the
 *   Pennylane comparison reuses the dashboard's invoice scan endpoint.
 * - The CSV is built in the browser from the scanned rows (nothing written
 *   on the server).
 * - Real-time alert (opt-in): once per order, an order note + an email to the
 *   alert address when a new order has a VAT anomaly.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Controls {

	const GROUP        = 'pennylane_sync_controls_group';
	const META_ALERTED = '_pennylane_vat_alerted';

	public function init(): void {
		// Real-time alert: classic checkout, block checkout, and later status
		// changes (manual orders, bank transfers).
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'maybe_alert' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'maybe_alert' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_alert' ), 20, 1 );

		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'register' ) );
			add_action( 'wp_ajax_pennylane_sync_vat_scan', array( $this, 'ajax_scan' ) );
		}
	}

	public function register(): void {
		add_filter(
			'option_page_capability_' . self::GROUP,
			static function (): string {
				return 'manage_woocommerce';
			}
		);
		register_setting(
			self::GROUP,
			Pennylane_Sync_Vat_Checker::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Pennylane_Sync_Vat_Checker::defaults(),
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public function sanitize( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = Pennylane_Sync_Vat_Checker::defaults();

		$out['domestic_countries'] = implode( ', ', Pennylane_Sync_Vat_Checker::domestic_countries( array( 'domestic_countries' => sanitize_text_field( (string) ( $input['domestic_countries'] ?? '' ) ) ) ) );
		if ( '' === $out['domestic_countries'] ) {
			$out['domestic_countries'] = 'FR';
		}
		$rates        = Pennylane_Sync_Vat_Checker::rates( array( 'rates' => sanitize_text_field( (string) ( $input['rates'] ?? '' ) ) ) );
		$out['rates'] = implode( ' ; ', array_map( static fn( $r ) => (string) $r, $rates ) );

		$out['country_basis']   = isset( $input['country_basis'] ) && 'shipping' === $input['country_basis'] ? 'shipping' : 'billing';
		$out['vat_number_meta'] = isset( $input['vat_number_meta'] ) ? sanitize_text_field( (string) $input['vat_number_meta'] ) : '';
		$out['realtime_alert']  = ! empty( $input['realtime_alert'] );
		foreach ( array( 'fee_meta', 'net_meta' ) as $key ) {
			$value       = isset( $input[ $key ] ) ? sanitize_text_field( (string) $input[ $key ] ) : '';
			$out[ $key ] = '' !== $value ? $value : Pennylane_Sync_Vat_Checker::defaults()[ $key ];
		}
		return $out;
	}

	/**
	 * Real-time alert, once per order. Accepts an order id or a WC_Order
	 * (block checkout passes the object).
	 *
	 * @param int|\WC_Order|mixed $order_or_id
	 */
	public function maybe_alert( $order_or_id ): void {
		$settings = Pennylane_Sync_Vat_Checker::settings();
		if ( empty( $settings['realtime_alert'] ) ) {
			return;
		}
		$order = $order_or_id instanceof \WC_Order ? $order_or_id : wc_get_order( (int) $order_or_id );
		if ( ! $order || $order->get_meta( self::META_ALERTED ) ) {
			return;
		}
		if ( in_array( $order->get_status(), array( 'cancelled', 'failed', 'refunded', 'checkout-draft' ), true ) ) {
			return;
		}

		$result = Pennylane_Sync_Vat_Checker::analyze( $order, $settings );
		if ( empty( $result['issues'] ) ) {
			return;
		}

		$labels = wp_list_pluck( $result['issues'], 'label' );
		$order->update_meta_data( self::META_ALERTED, time() );
		$order->save();
		$order->add_order_note( __( 'VAT anomaly detected:', 'heave-invoice-manager-for-pennylane' ) . ' ' . implode( ' | ', $labels ) );

		$email = (string) Pennylane_Sync_Settings::get( 'notify_email', get_option( 'admin_email' ) );
		if ( ! is_email( $email ) ) {
			return;
		}
		wp_mail(
			$email,
			/* translators: %s: order number. */
			sprintf( __( '[Heave Invoice Manager for Pennylane] VAT anomaly on order #%s', 'heave-invoice-manager-for-pennylane' ), $order->get_order_number() ),
			sprintf(
				/* translators: 1: order number, 2: anomalies, 3: amounts, 4: edit link. */
				__( "Order #%1\$s has a VAT anomaly:\n\n- %2\$s\n\n%3\$s\n\nOrder: %4\$s\n\nFix the order (or the WooCommerce tax settings) before invoicing.", 'heave-invoice-manager-for-pennylane' ),
				$order->get_order_number(),
				implode( "\n- ", $labels ),
				sprintf(
					/* translators: 1: total incl. tax, 2: VAT, 3: expected total incl. tax, 4: expected VAT. */
					__( 'Charged: %1$s incl. tax, of which %2$s VAT — expected: %3$s incl. tax, of which %4$s VAT.', 'heave-invoice-manager-for-pennylane' ),
					self::money( $result['ttc'] ),
					self::money( $result['tax'] ),
					self::money( $result['exp_ttc'] ),
					self::money( $result['exp_tax'] )
				),
				$order->get_edit_order_url()
			)
		);
	}

	/**
	 * Period scan, 100 orders per call. Returns every order (the Pennylane
	 * comparison needs them all), each with its local VAT issues.
	 */
	public function ajax_scan(): void {
		check_ajax_referer( 'pennylane_sync_admin' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'heave-invoice-manager-for-pennylane' ) ), 403 );
		}

		$from  = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
		$to    = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
		$paged = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;
		$scope = isset( $_POST['scope'] ) && 'all' === sanitize_key( wp_unslash( $_POST['scope'] ) ) ? 'all' : 'paid';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid dates (expected format YYYY-MM-DD).', 'heave-invoice-manager-for-pennylane' ) ) );
		}

		$statuses = 'all' === $scope
			? array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', 'wc-cancelled', 'wc-failed' ) ) )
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
		$orders   = is_array( $orders ) ? $orders : array();
		$settings = Pennylane_Sync_Vat_Checker::settings();

		$rows = array();
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$check   = Pennylane_Sync_Vat_Checker::analyze( $order, $settings );
			$created = $order->get_date_created();
			$name    = trim( $order->get_formatted_billing_full_name() );
			$company = trim( (string) $order->get_billing_company() );
			$rows[]  = array(
				'id'      => $order->get_id(),
				'number'  => $order->get_order_number(),
				'ref'     => Pennylane_Sync_Order_Matcher::reference_for_order( $order ),
				'inv_num' => Pennylane_Sync_Order_Matcher::get_invoice_number( $order ),
				'date'    => $created ? wp_date( get_option( 'date_format' ), $created->getTimestamp() ) : '',
				'status'  => wc_get_order_status_name( $order->get_status() ),
				'name'    => '' !== $company ? $company . ( '' !== $name ? ' (' . $name . ')' : '' ) : $name,
				'email'   => (string) $order->get_billing_email(),
				'country' => $check['country'],
				'cur'     => strtoupper( (string) $order->get_currency() ),
				'ht'      => $check['ht'],
				'tax'     => $check['tax'],
				'ttc'     => $check['ttc'],
				'exp_tax' => $check['exp_tax'],
				'exp_ttc' => $check['exp_ttc'],
				'issues'  => $check['issues'],
				'edit'    => $order->get_edit_order_url(),
				'pay'     => $check['pay'],
			);
		}

		wp_send_json_success(
			array(
				'rows' => $rows,
				'more' => count( $orders ) === $limit,
			)
		);
	}

	private static function money( float $value ): string {
		return wp_strip_all_tags( html_entity_decode( wc_price( $value ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Strings for assets/js/vat.js.
	 *
	 * @return array<string,mixed>
	 */
	public static function script_strings(): array {
		return array(
			'types'          => array(
				'no_vat'             => __( 'No VAT (domestic customer)', 'heave-invoice-manager-for-pennylane' ),
				'line_no_vat'        => __( 'Line without VAT', 'heave-invoice-manager-for-pennylane' ),
				'bad_rate'           => __( 'Wrong VAT rate', 'heave-invoice-manager-for-pennylane' ),
				'intracom_no_number' => __( 'Intra-EU without VAT number', 'heave-invoice-manager-for-pennylane' ),
				'pl_mismatch'        => __( 'WooCommerce / Pennylane gap', 'heave-invoice-manager-for-pennylane' ),
				'pay_vs_order'       => __( 'Charged ≠ order total', 'heave-invoice-manager-for-pennylane' ),
				'pay_mismatch'       => __( 'Collected ≠ invoiced', 'heave-invoice-manager-for-pennylane' ),
			),
			'plStates'       => array(
				'draft'     => __( 'Draft (no number yet)', 'heave-invoice-manager-for-pennylane' ),
				'finalized' => __( 'Finalized', 'heave-invoice-manager-for-pennylane' ),
				'partial'   => __( 'Partially paid', 'heave-invoice-manager-for-pennylane' ),
				'paid'      => __( 'Paid', 'heave-invoice-manager-for-pennylane' ),
				'cancelled' => __( 'Cancelled', 'heave-invoice-manager-for-pennylane' ),
				'absent'    => __( 'No invoice', 'heave-invoice-manager-for-pennylane' ),
				'noref'     => __( 'Reference not found', 'heave-invoice-manager-for-pennylane' ),
			),
			'cols'           => array(
				'order'     => __( 'Order', 'heave-invoice-manager-for-pennylane' ),
				'date'      => __( 'Date', 'heave-invoice-manager-for-pennylane' ),
				'invoice'   => __( 'Pennylane invoice', 'heave-invoice-manager-for-pennylane' ),
				'customer'  => __( 'Customer', 'heave-invoice-manager-for-pennylane' ),
				'country'   => __( 'Country', 'heave-invoice-manager-for-pennylane' ),
				'ht'        => __( 'Excl. tax', 'heave-invoice-manager-for-pennylane' ),
				'tax'       => __( 'VAT', 'heave-invoice-manager-for-pennylane' ),
				'ttc'       => __( 'Incl. tax', 'heave-invoice-manager-for-pennylane' ),
				'expTtc'    => __( 'Expected incl. tax', 'heave-invoice-manager-for-pennylane' ),
				'plTtc'     => __( 'Pennylane incl. tax', 'heave-invoice-manager-for-pennylane' ),
				'collected' => __( 'Collected (gateway)', 'heave-invoice-manager-for-pennylane' ),
				'issues'    => __( 'Anomalies', 'heave-invoice-manager-for-pennylane' ),
			),
			'tiles'          => array(
				'analysed'   => __( 'Orders analysed', 'heave-invoice-manager-for-pennylane' ),
				'withIssues' => __( 'With an anomaly', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: number of orders. */
				'collected'  => __( 'Collected via the gateway (%s orders)', 'heave-invoice-manager-for-pennylane' ),
				'fees'       => __( 'Gateway fees', 'heave-invoice-manager-for-pennylane' ),
				'net'        => __( 'Net paid out', 'heave-invoice-manager-for-pennylane' ),
			),
			'net'            => __( 'net', 'heave-invoice-manager-for-pennylane' ),
			'fee'            => __( 'fee', 'heave-invoice-manager-for-pennylane' ),
			'refunded'       => __( 'refunded', 'heave-invoice-manager-for-pennylane' ),
			'noAnomaly'      => __( '✓ No anomaly in this period for the selected types.', 'heave-invoice-manager-for-pennylane' ),
			/* translators: %s: number of rows. */
			'exportCsv'      => __( 'Export CSV (%s)', 'heave-invoice-manager-for-pennylane' ),
			/* translators: %s: number of invoices read so far. */
			'readingInvoices' => __( 'Reading Pennylane invoices… %s', 'heave-invoice-manager-for-pennylane' ),
			/* translators: %s: number of orders left. */
			'lookupMissing'  => __( 'Looking up missing invoices… %s', 'heave-invoice-manager-for-pennylane' ),
			/* translators: %s: error message. */
			'plIncomplete'   => __( 'Pennylane comparison incomplete: %s', 'heave-invoice-manager-for-pennylane' ),
			'safetyStop'     => __( 'Safety stop (period too long).', 'heave-invoice-manager-for-pennylane' ),
			/* translators: 1: Pennylane amount, 2: WooCommerce amount. */
			'gapTtc'         => __( 'incl. tax %1$s ≠ %2$s', 'heave-invoice-manager-for-pennylane' ),
			/* translators: 1: Pennylane VAT, 2: WooCommerce VAT. */
			'gapTax'         => __( 'VAT %1$s ≠ %2$s', 'heave-invoice-manager-for-pennylane' ),
			/* translators: %s: list of differences. */
			'plMismatch'     => __( 'Pennylane vs WooCommerce: %s', 'heave-invoice-manager-for-pennylane' ),
			'draftSuffix'    => __( ' (draft)', 'heave-invoice-manager-for-pennylane' ),
			/* translators: 1: collected, 2: net paid out, 3: fee, 4: invoiced, 5: gap. */
			'payMismatch'    => __( 'Collected %1$s (net %2$s + fee %3$s) ≠ invoiced in Pennylane %4$s — gap %5$s', 'heave-invoice-manager-for-pennylane' ),
			/* translators: %s: refunded amount. */
			'refundedSuffix' => __( ' (refunded %s)', 'heave-invoice-manager-for-pennylane' ),
			'csvFile'        => __( 'vat-anomalies', 'heave-invoice-manager-for-pennylane' ),
			'csvHead'        => array(
				__( 'Order', 'heave-invoice-manager-for-pennylane' ),
				__( 'Date', 'heave-invoice-manager-for-pennylane' ),
				__( 'Status', 'heave-invoice-manager-for-pennylane' ),
				__( 'Pennylane invoice number', 'heave-invoice-manager-for-pennylane' ),
				__( 'Pennylane invoice status', 'heave-invoice-manager-for-pennylane' ),
				__( 'Customer', 'heave-invoice-manager-for-pennylane' ),
				__( 'Email', 'heave-invoice-manager-for-pennylane' ),
				__( 'Country', 'heave-invoice-manager-for-pennylane' ),
				__( 'Excl. tax', 'heave-invoice-manager-for-pennylane' ),
				__( 'VAT', 'heave-invoice-manager-for-pennylane' ),
				__( 'Incl. tax', 'heave-invoice-manager-for-pennylane' ),
				__( 'Expected VAT', 'heave-invoice-manager-for-pennylane' ),
				__( 'Expected incl. tax', 'heave-invoice-manager-for-pennylane' ),
				__( 'Incl. tax gap', 'heave-invoice-manager-for-pennylane' ),
				__( 'Pennylane incl. tax', 'heave-invoice-manager-for-pennylane' ),
				__( 'Pennylane VAT', 'heave-invoice-manager-for-pennylane' ),
				__( 'Collected (gross)', 'heave-invoice-manager-for-pennylane' ),
				__( 'Gateway fee', 'heave-invoice-manager-for-pennylane' ),
				__( 'Net paid out', 'heave-invoice-manager-for-pennylane' ),
				__( 'Refunded', 'heave-invoice-manager-for-pennylane' ),
				__( 'Invoiced − collected', 'heave-invoice-manager-for-pennylane' ),
				__( 'Anomalies', 'heave-invoice-manager-for-pennylane' ),
			),
		);
	}

	/**
	 * Tab content (called by the admin page when tab=vat).
	 */
	public static function render_tab(): void {
		$s = Pennylane_Sync_Vat_Checker::settings();
		$o = Pennylane_Sync_Vat_Checker::OPTION;
		?>
		<div class="isp-card" id="isp-vat">
			<h2><?php esc_html_e( 'Detect anomalies', 'heave-invoice-manager-for-pennylane' ); ?></h2>
			<p class="isp-intro"><?php esc_html_e( 'Checks the orders of the period with the rules below (read-only, nothing is changed). With “Compare with Pennylane”, each order is also compared with its invoice (total, VAT) and with the money actually collected by the payment gateway.', 'heave-invoice-manager-for-pennylane' ); ?></p>
			<div class="isp-toolbar">
				<label><?php esc_html_e( 'From', 'heave-invoice-manager-for-pennylane' ); ?> <input type="date" id="isp-vat-from" /></label>
				<label><?php esc_html_e( 'To', 'heave-invoice-manager-for-pennylane' ); ?> <input type="date" id="isp-vat-to" /></label>
				<select id="isp-vat-scope" aria-label="<?php esc_attr_e( 'Orders to include', 'heave-invoice-manager-for-pennylane' ); ?>">
					<option value="paid"><?php esc_html_e( 'Paid orders', 'heave-invoice-manager-for-pennylane' ); ?></option>
					<option value="all"><?php esc_html_e( 'All (except cancelled / failed)', 'heave-invoice-manager-for-pennylane' ); ?></option>
				</select>
				<label><input type="checkbox" id="isp-vat-pl" checked /> <?php esc_html_e( 'Compare with Pennylane', 'heave-invoice-manager-for-pennylane' ); ?></label>
				<button type="button" class="button button-primary" id="isp-vat-run"><?php esc_html_e( 'Analyze', 'heave-invoice-manager-for-pennylane' ); ?></button>
			</div>
			<p class="isp-progress" id="isp-vat-progress" aria-live="polite"></p>
			<div class="isp-tiles" id="isp-vat-tiles"></div>
			<div class="isp-chips" id="isp-vat-filters"></div>
			<div id="isp-vat-result"></div>
		</div>

		<form method="post" action="options.php">
			<?php settings_fields( self::GROUP ); ?>
			<div class="isp-card">
				<h2><?php esc_html_e( 'VAT rules', 'heave-invoice-manager-for-pennylane' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="isp_dom"><?php esc_html_e( 'Countries that must be charged VAT', 'heave-invoice-manager-for-pennylane' ); ?></label></th>
						<td>
							<input type="text" id="isp_dom" class="regular-text" name="<?php echo esc_attr( $o ); ?>[domestic_countries]" value="<?php echo esc_attr( (string) $s['domestic_countries'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Country codes (e.g. FR, MC). An order from these countries MUST carry VAT. Other countries (intra-EU, export) may be VAT-free.', 'heave-invoice-manager-for-pennylane' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="isp_rates"><?php esc_html_e( 'Expected VAT rates (%)', 'heave-invoice-manager-for-pennylane' ); ?></label></th>
						<td>
							<input type="text" id="isp_rates" class="regular-text" name="<?php echo esc_attr( $o ); ?>[rates]" value="<?php echo esc_attr( (string) $s['rates'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Separated by “;” (e.g. 20 ; 10 ; 5.5). The first one is the standard rate, used to compute expected amounts. Any line taxed at another rate is reported.', 'heave-invoice-manager-for-pennylane' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Reference country', 'heave-invoice-manager-for-pennylane' ); ?></th>
						<td>
							<fieldset>
								<label><input type="radio" name="<?php echo esc_attr( $o ); ?>[country_basis]" value="billing" <?php checked( 'billing', $s['country_basis'] ); ?> /> <?php esc_html_e( 'Billing address', 'heave-invoice-manager-for-pennylane' ); ?></label><br />
								<label><input type="radio" name="<?php echo esc_attr( $o ); ?>[country_basis]" value="shipping" <?php checked( 'shipping', $s['country_basis'] ); ?> /> <?php esc_html_e( 'Shipping address (when set)', 'heave-invoice-manager-for-pennylane' ); ?></label>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="isp_vatmeta"><?php esc_html_e( 'Intra-EU VAT number meta key', 'heave-invoice-manager-for-pennylane' ); ?></label></th>
						<td>
							<input type="text" id="isp_vatmeta" class="regular-text" name="<?php echo esc_attr( $o ); ?>[vat_number_meta]" value="<?php echo esc_attr( (string) $s['vat_number_meta'] ); ?>" placeholder="_billing_vat_number" />
							<p class="description"><?php esc_html_e( 'Optional. When set, an EU order outside the countries above, without VAT AND without an intra-EU VAT number, is reported (exemption without proof). The key depends on your VAT plugin — the matching diagnostic (Sync & tools tab) helps finding it.', 'heave-invoice-manager-for-pennylane' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Collected amounts', 'heave-invoice-manager-for-pennylane' ); ?></th>
						<td>
							<p><label><?php esc_html_e( 'Gateway fee meta key', 'heave-invoice-manager-for-pennylane' ); ?><br /><input type="text" class="regular-text" name="<?php echo esc_attr( $o ); ?>[fee_meta]" value="<?php echo esc_attr( (string) $s['fee_meta'] ); ?>" /></label></p>
							<p><label><?php esc_html_e( 'Net payout meta key', 'heave-invoice-manager-for-pennylane' ); ?><br /><input type="text" class="regular-text" name="<?php echo esc_attr( $o ); ?>[net_meta]" value="<?php echo esc_attr( (string) $s['net_meta'] ); ?>" /></label></p>
							<p class="description"><?php esc_html_e( 'Collected = net payout + fee, i.e. what the customer actually paid. Defaults match the WooCommerce Stripe Gateway plugin (its legacy keys are read too). The fee is never counted as a gap. Orders without these values (bank transfer…) are not checked for collection.', 'heave-invoice-manager-for-pennylane' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Real-time alert', 'heave-invoice-manager-for-pennylane' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[realtime_alert]" value="1" <?php checked( ! empty( $s['realtime_alert'] ) ); ?> /> <?php esc_html_e( 'Warn me as soon as a new order has a VAT anomaly', 'heave-invoice-manager-for-pennylane' ); ?></label>
							<p class="description"><?php esc_html_e( 'Once per order: an order note and an email to the alert address (Settings tab). Set the rates above first to avoid false alerts.', 'heave-invoice-manager-for-pennylane' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save the VAT rules', 'heave-invoice-manager-for-pennylane' ) ); ?>
			</div>
		</form>
		<?php
	}
}
