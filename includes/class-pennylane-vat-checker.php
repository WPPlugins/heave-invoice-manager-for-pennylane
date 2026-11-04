<?php
/**
 * VAT anomaly rules for WooCommerce orders (see ADR 0010).
 *
 * Pure analysis — no API call, no write. Used by the “Contrôles TVA” tab
 * (period scan + CSV export), the real-time alert on new orders, and the
 * warning in the order meta box.
 *
 * Rules, driven by the `pennylane_sync_controls` option (all modular):
 * - no_vat       : customer in a domestic country (default FR, MC), taxable
 *                  amount, but no VAT at all on the order.
 * - line_no_vat  : domestic order where SOME lines carry VAT and others don't.
 * - bad_rate     : a line whose VAT matches none of the expected rates
 *                  (default 20 %), e.g. 19 HT → 22 TTC instead of 22,80.
 * - intracom_no_number (optional, needs the VAT-number meta key): EU
 *                  customer outside the domestic countries, no VAT charged,
 *                  and no intra-EU VAT number on the order — the exemption
 *                  has no basis.
 *
 * - pay_vs_order : amount collected by the payment provider (Stripe: net paid
 *                  out + fee) ≠ order total — order edited after payment.
 *
 * Foreign orders without VAT are otherwise legitimate (intracom / export)
 * and never flagged. The provider fee is never an anomaly: it is shown, and
 * "collected" means gross (net + fee), i.e. what the customer paid.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Vat_Checker {

	const OPTION = 'pennylane_sync_controls';

	/**
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'domestic_countries' => 'FR, MC',
			'rates'              => '20',
			'country_basis'      => 'billing',
			'vat_number_meta'    => '',
			'realtime_alert'     => false,
			'fee_meta'           => '_stripe_fee',
			'net_meta'           => '_stripe_net',
		);
	}

	/**
	 * What the payment provider actually collected for the order, rebuilt
	 * from the gateway meta: gross = net paid out + provider fee. Defaults are
	 * the WooCommerce Stripe Gateway keys (with its legacy names as fallback);
	 * both keys are configurable for other gateways.
	 *
	 * @param array<string,mixed>|null $settings
	 * @return array{gross:float,fee:float,net:float,currency:string,refunded:float}|null
	 *         null when the order has no provider amounts (bank transfer…).
	 */
	public static function payment( \WC_Order $order, ?array $settings = null ): ?array {
		$settings = $settings ?? self::settings();
		$fee      = self::meta_number( $order, (string) $settings['fee_meta'], 'Stripe Fee' );
		$net      = self::meta_number( $order, (string) $settings['net_meta'], 'Net Revenue From Stripe' );
		if ( null === $fee || null === $net ) {
			return null;
		}
		$currency = strtoupper( trim( (string) $order->get_meta( '_stripe_currency' ) ) );
		return array(
			'gross'    => round( $fee + $net, 2 ),
			'fee'      => round( $fee, 2 ),
			'net'      => round( $net, 2 ),
			'currency' => '' !== $currency ? $currency : strtoupper( (string) $order->get_currency() ),
			'refunded' => round( (float) $order->get_total_refunded(), 2 ),
		);
	}

	private static function meta_number( \WC_Order $order, string $key, string $legacy ): ?float {
		foreach ( array_unique( array_filter( array( trim( $key ), $legacy ) ) ) as $k ) {
			$value = $order->get_meta( $k );
			if ( is_numeric( $value ) ) {
				return (float) $value;
			}
		}
		return null;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function settings(): array {
		$stored = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
	}

	/**
	 * @return string[] ISO alpha-2, upper case.
	 */
	public static function domestic_countries( ?array $settings = null ): array {
		$settings = $settings ?? self::settings();
		$list     = preg_split( '/[\s,;]+/', strtoupper( (string) $settings['domestic_countries'] ) );
		return array_values( array_filter( (array) $list, static fn( $c ) => (bool) preg_match( '/^[A-Z]{2}$/', $c ) ) );
	}

	/**
	 * Expected rates in percent, first one = default for "should have been"
	 * amounts. Separator ';' or spaces; decimal comma or dot ("20 ; 5,5").
	 *
	 * @return float[]
	 */
	public static function rates( ?array $settings = null ): array {
		$settings = $settings ?? self::settings();
		$rates    = array();
		foreach ( (array) preg_split( '/[\s;|]+/', (string) $settings['rates'] ) as $raw ) {
			$raw = str_replace( ',', '.', trim( (string) $raw ) );
			if ( is_numeric( $raw ) && (float) $raw > 0 && (float) $raw < 100 ) {
				$rates[] = (float) $raw;
			}
		}
		return ! empty( $rates ) ? array_values( array_unique( $rates ) ) : array( 20.0 );
	}

	/**
	 * Analyse one order.
	 *
	 * @param array<string,mixed>|null $settings Preloaded settings (scans).
	 * @return array{issues:array<int,array{code:string,label:string}>,country:string,ht:float,tax:float,ttc:float,exp_tax:float,exp_ttc:float}
	 */
	public static function analyze( \WC_Order $order, ?array $settings = null ): array {
		$settings = $settings ?? self::settings();
		$domestic = self::domestic_countries( $settings );
		$rates    = self::rates( $settings );
		$default  = $rates[0];

		$country = strtoupper(
			'shipping' === $settings['country_basis'] && '' !== (string) $order->get_shipping_country()
				? (string) $order->get_shipping_country()
				: (string) $order->get_billing_country()
		);
		$is_domestic = in_array( $country, $domestic, true );

		$issues    = array();
		$ht        = 0.0;
		$tax_sum   = 0.0;
		$exp_tax   = 0.0;
		$taxed     = 0;
		$untaxed   = array();
		$bad_lines = array();

		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$total = (float) $item->get_total();
			$tax   = (float) $item->get_total_tax();
			if ( abs( $total ) < 0.005 ) {
				continue;
			}
			$ht      += $total;
			$tax_sum += $tax;

			if ( abs( $tax ) < 0.005 ) {
				$untaxed[] = (string) $item->get_name();
				$exp_tax  += $is_domestic ? $total * $default / 100 : 0.0;
				continue;
			}

			++$taxed;
			$tolerance = max( 0.02, abs( $total ) * 0.0005 );
			$match     = null;
			foreach ( $rates as $rate ) {
				if ( abs( $tax - $total * $rate / 100 ) <= $tolerance ) {
					$match = $rate;
					break;
				}
			}
			if ( null === $match ) {
				$bad_lines[] = sprintf(
					/* translators: 1: item name, 2: applied rate, 3: expected rate. */
					__( '“%1$s” at %2$s %% instead of %3$s %%', 'heave-invoice-manager-for-pennylane' ),
					$item->get_name(),
					self::pct( $tax / $total * 100 ),
					self::pct( $default )
				);
				$exp_tax += $total * $default / 100;
			} else {
				$exp_tax += $tax;
			}
		}

		if ( $is_domestic && $ht > 0.005 && 0 === $taxed ) {
			$issues[] = array(
				'code'  => 'no_vat',
				/* translators: %s: country code. */
				'label' => sprintf( __( 'No VAT charged (customer in %s)', 'heave-invoice-manager-for-pennylane' ), $country ),
			);
		} elseif ( $is_domestic && $taxed > 0 && ! empty( $untaxed ) ) {
			$issues[] = array(
				'code'  => 'line_no_vat',
				/* translators: %s: comma-separated item names. */
				'label' => sprintf( __( 'Line(s) without VAT: %s', 'heave-invoice-manager-for-pennylane' ), implode( ', ', $untaxed ) ),
			);
		}
		if ( ! empty( $bad_lines ) ) {
			$issues[] = array(
				'code'  => 'bad_rate',
				/* translators: %s: list of wrong lines. */
				'label' => sprintf( __( 'Wrong VAT rate: %s', 'heave-invoice-manager-for-pennylane' ), implode( ' ; ', $bad_lines ) ),
			);
		}

		$meta_key = trim( (string) $settings['vat_number_meta'] );
		if ( '' !== $meta_key && ! $is_domestic && 0 === $taxed && $ht > 0.005 && self::is_eu( $country ) ) {
			if ( '' === trim( (string) $order->get_meta( $meta_key ) ) ) {
				$issues[] = array(
					'code'  => 'intracom_no_number',
					/* translators: %s: country code. */
					'label' => sprintf( __( 'VAT-exempt (customer in %s) without an intra-EU VAT number', 'heave-invoice-manager-for-pennylane' ), $country ),
				);
			}
		}

		$ttc     = (float) $order->get_total();
		$exp_tax = round( $exp_tax, 2 );

		// Collected by the provider ≠ order total: the order was edited after
		// payment (e.g. VAT added on an order paid without it) — the customer
		// paid something else than what will be invoiced.
		// After a refund the gateway lowers the net (fees are not returned), so
		// "total − refunded" is an equally valid match.
		$pay = self::payment( $order, $settings );
		$cur = strtoupper( (string) $order->get_currency() );
		if ( null !== $pay && $pay['currency'] === $cur
			&& abs( $pay['gross'] - $ttc ) >= 0.01
			&& abs( $pay['gross'] - ( $ttc - $pay['refunded'] ) ) >= 0.01 ) {
			$issues[] = array(
				'code'  => 'pay_vs_order',
				'label' => sprintf(
					/* translators: 1: collected gross, 2: provider fee, 3: order total. */
					__( 'Charged %1$s (including a %2$s fee) ≠ order total %3$s', 'heave-invoice-manager-for-pennylane' ),
					self::money( $pay['gross'], $cur ),
					self::money( $pay['fee'], $cur ),
					self::money( $ttc, $cur )
				) . ( $pay['refunded'] > 0 ? sprintf( /* translators: %s: refunded amount. */ __( ' (refunded: %s)', 'heave-invoice-manager-for-pennylane' ), self::money( $pay['refunded'], $cur ) ) : '' ),
			);
		}

		return array(
			'pay'     => $pay,
			'issues'  => $issues,
			'country' => $country,
			'ht'      => round( $ht, 2 ),
			'tax'     => round( $tax_sum, 2 ),
			'ttc'     => $ttc,
			'exp_tax' => $exp_tax,
			'exp_ttc' => round( $ttc - $tax_sum + $exp_tax, 2 ),
		);
	}

	private static function is_eu( string $country ): bool {
		if ( function_exists( 'WC' ) && WC()->countries ) {
			return in_array( $country, (array) WC()->countries->get_european_union_countries( 'eu_vat' ), true );
		}
		return in_array( $country, array( 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MC', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK' ), true );
	}

	private static function money( float $value, string $currency = 'EUR' ): string {
		return number_format_i18n( $value, 2 ) . ' ' . ( 'EUR' === $currency ? '€' : $currency );
	}

	private static function pct( float $value ): string {
		global $wp_locale;
		$decimal = $wp_locale instanceof WP_Locale ? $wp_locale->number_format['decimal_point'] : '.';
		return rtrim( rtrim( number_format_i18n( $value, 2 ), '0' ), $decimal );
	}
}
