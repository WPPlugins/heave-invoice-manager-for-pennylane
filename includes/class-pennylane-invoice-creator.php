<?php
/**
 * Creates a DRAFT customer invoice in Pennylane for a paid WooCommerce order
 * that has none (see ADR 0009).
 *
 * Always a draft: the admin reviews it in Pennylane, then finalizes it with
 * the existing “Finaliser” button (ADR 0008). A draft can be edited or
 * deleted, so a wrong guess here (VAT, customer) costs a correction, not an
 * accounting entry.
 *
 * Guard rails:
 * - Started by a confirmed button (one order or a dashboard batch), or, when
 *   the plugin is set to create invoices, by Pennylane_Sync_Auto_Creator once
 *   the order is paid (ADR 0014). Never by the matching cron.
 * - The order must be paid.
 * - Never a second invoice: an exact `external_reference eq` lookup runs just
 *   before creating, and a short per-order lock stops double clicks.
 * - Customer: the one bound to the WooCommerce account (user meta) when
 *   there is one. Otherwise an existing Pennylane customer with the billing
 *   email AND the order's name is reused only from the manual button (a
 *   manager confirms), then bound to the account; the automatic creation
 *   refuses, since email and name are typed by the buyer. An email known
 *   under another name aborts. Otherwise created (company when the order has
 *   a company name, individual otherwise) and bound. Needs `customers:all`.
 * - Lines mirror the order: one per product (price excl. tax, after
 *   discounts), shipping and fees; VAT code from the WooCommerce tax rate.
 *   An unmapped rate aborts: better no invoice than a wrong VAT.
 * - Invoice date = today (the issue date). Pennylane refuses to finalize an
 *   invoice dated before the last finalized one.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Invoice_Creator {

	/** User meta: id of the Pennylane customer bound to a WooCommerce account. */
	const USER_META_CUSTOMER = '_pennylane_customer_id';

	/** WooCommerce rate (%) => Pennylane vat_rate code (France). */
	const VAT_CODES = array(
		'20'  => 'FR_200',
		'10'  => 'FR_100',
		'8.5' => 'FR_85',
		'5.5' => 'FR_55',
		'2.1' => 'FR_21',
		'0'   => 'exempt',
	);

	/**
	 * @param bool $automatic True when started by the automatic creation
	 *                        (order note wording only).
	 * @return array<string,mixed>|WP_Error The created draft invoice payload.
	 */
	public static function create_for_order( \WC_Order $order, Pennylane_Sync_Api_Client $client, bool $automatic = false ) {
		if ( ! $order->is_paid() ) {
			return new WP_Error( 'pennylane_unpaid', __( 'Order not paid in WooCommerce: creation refused.', 'heave-invoice-manager-for-pennylane' ) );
		}
		$reference = Pennylane_Sync_Order_Matcher::reference_for_order( $order );
		if ( '' === $reference ) {
			return new WP_Error( 'pennylane_noref', __( 'Order number not found (meta key): an invoice cannot be tied to this order.', 'heave-invoice-manager-for-pennylane' ) );
		}

		$lock = 'pennylane_creating_' . $order->get_id();
		if ( get_transient( $lock ) ) {
			return new WP_Error( 'pennylane_busy', __( 'Creation already in progress for this order.', 'heave-invoice-manager-for-pennylane' ) );
		}
		set_transient( $lock, 1, 2 * MINUTE_IN_SECONDS );

		$result = self::create( $order, $client, $reference, $automatic );

		delete_transient( $lock );
		return $result;
	}

	/**
	 * @return array<string,mixed>|WP_Error
	 */
	private static function create( \WC_Order $order, Pennylane_Sync_Api_Client $client, string $reference, bool $automatic ) {
		// 1. Never a duplicate: exact lookup right before creating.
		$existing = $client->get(
			'/customer_invoices',
			array(
				'limit'  => 5,
				'filter' => Pennylane_Sync_Api_Client::filter( 'external_reference', 'eq', $reference ),
			)
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		foreach ( (array) ( $existing['items'] ?? array() ) as $invoice ) {
			if ( is_array( $invoice ) && empty( $invoice['credit_note'] ) ) {
				return new WP_Error( 'pennylane_exists', __( 'An invoice already exists in Pennylane for this order: run “Analyze” again or link it.', 'heave-invoice-manager-for-pennylane' ) );
			}
		}

		// 2. Lines first: a VAT problem must abort before creating a customer.
		$lines = self::lines( $order );
		if ( is_wp_error( $lines ) ) {
			return $lines;
		}

		// 3. Customer.
		$customer = self::customer( $order, $client, $automatic );
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}
		$customer_id = $customer['id'];

		// 4. Draft invoice.
		$created = $order->get_date_created();
		$today   = wp_date( 'Y-m-d' );
		$result  = $client->post(
			'/customer_invoices',
			array(
				'customer_id'         => $customer_id,
				'date'                => $today,
				'deadline'            => $today,
				'draft'               => true,
				'currency'            => strtoupper( (string) $order->get_currency() ),
				'external_reference'  => $reference,
				'pdf_invoice_subject' => $created
					/* translators: 1: order number, 2: order date. */
					? sprintf( __( 'Order %1$s of %2$s', 'heave-invoice-manager-for-pennylane' ), $reference, wp_date( get_option( 'date_format' ), $created->getTimestamp() ) )
					/* translators: %s: order number. */
					: sprintf( __( 'Order %s', 'heave-invoice-manager-for-pennylane' ), $reference ),
				'invoice_lines'       => $lines,
			)
		);
		if ( is_wp_error( $result ) ) {
			return self::explain( $result, __( 'Pennylane refuses to create the invoice', 'heave-invoice-manager-for-pennylane' ), 'customer_invoices:all' );
		}
		if ( empty( $result['id'] ) ) {
			return new WP_Error( 'pennylane_create_empty', __( 'Unexpected Pennylane response after creation: check in Pennylane before trying again.', 'heave-invoice-manager-for-pennylane' ) );
		}

		if ( $automatic ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: Pennylane customer name. */
					__( 'Draft invoice created automatically in Pennylane for the customer “%s” (order paid).', 'heave-invoice-manager-for-pennylane' ),
					$customer['name']
				)
			);
		} else {
			$user = wp_get_current_user();
			$order->add_order_note(
				sprintf(
					/* translators: 1: admin display name, 2: Pennylane customer name. */
					__( 'Draft invoice created in Pennylane by %1$s for the customer “%2$s” (to review, then finalize).', 'heave-invoice-manager-for-pennylane' ),
					$user && $user->exists() ? $user->display_name : __( 'an administrator', 'heave-invoice-manager-for-pennylane' ),
					$customer['name']
				)
			);
		}

		// The echo may omit fields the finalizer relies on: carry them over.
		$result += array(
			'draft'              => true,
			'external_reference' => $reference,
		);
		$result['isp_customer_name'] = $customer['name'];
		return $result;
	}

	/**
	 * Invoice lines from the order items. Totals are excl. tax and already net
	 * of coupons, so no discount objects are needed.
	 *
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private static function lines( \WC_Order $order ) {
		$lines    = array();
		$fallback = '';
		$pending  = array(); // Zero-amount product lines, VAT resolved at the end.

		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$type  = $item->get_type();
			$total = (float) $item->get_total();
			$qty   = 'line_item' === $type ? (float) $item->get_quantity() : 1.0;
			if ( $qty <= 0 ) {
				continue;
			}
			if ( 'line_item' !== $type && abs( $total ) < 0.005 ) {
				continue; // Free shipping / zero fee: nothing to invoice.
			}

			$label = wp_strip_all_tags( (string) $item->get_name() );
			if ( 'shipping' === $type ) {
				/* translators: %s: shipping method name. */
				$label = sprintf( __( 'Shipping: %s', 'heave-invoice-manager-for-pennylane' ), $label );
			}

			$line = array(
				'label'                   => '' !== $label ? mb_substr( $label, 0, 250 ) : __( 'Item', 'heave-invoice-manager-for-pennylane' ),
				'quantity'                => $qty,
				'unit'                    => 'line_item' === $type ? __( 'piece', 'heave-invoice-manager-for-pennylane' ) : __( 'flat fee', 'heave-invoice-manager-for-pennylane' ),
				'raw_currency_unit_price' => number_format( $total / $qty, 6, '.', '' ),
			);

			if ( abs( $total ) < 0.005 ) {
				$pending[] = count( $lines );
				$lines[]   = $line;
				continue;
			}

			$code = self::vat_code( $item );
			if ( is_wp_error( $code ) ) {
				return $code;
			}
			$line['vat_rate'] = $code;
			$fallback         = '' !== $fallback ? $fallback : $code;
			$lines[]          = $line;
		}

		if ( empty( $lines ) ) {
			return new WP_Error( 'pennylane_no_lines', __( 'The order has no billable line.', 'heave-invoice-manager-for-pennylane' ) );
		}
		foreach ( $pending as $index ) {
			$lines[ $index ]['vat_rate'] = '' !== $fallback ? $fallback : 'exempt';
		}
		return $lines;
	}

	/**
	 * Pennylane VAT code for one item: the WooCommerce rate when the item has
	 * exactly one, else the tax/total ratio. Unmapped → error (no guessing).
	 *
	 * @return string|WP_Error
	 */
	private static function vat_code( \WC_Order_Item $item ) {
		$total = (float) $item->get_total();
		$tax   = (float) $item->get_total_tax();
		$taxes = $item->get_taxes();
		$ids   = array();
		foreach ( (array) ( $taxes['total'] ?? array() ) as $rate_id => $amount ) {
			if ( '' !== $amount && abs( (float) $amount ) >= 0.005 ) {
				$ids[] = (int) $rate_id;
			}
		}
		if ( count( $ids ) > 1 ) {
			return new WP_Error(
				'pennylane_vat_multi',
				/* translators: %s: item name. */
				sprintf( __( 'The line “%s” carries several taxes: create this invoice by hand in Pennylane.', 'heave-invoice-manager-for-pennylane' ), $item->get_name() )
			);
		}

		$percent = null;
		if ( 1 === count( $ids ) && class_exists( 'WC_Tax' ) ) {
			$percent = (float) WC_Tax::get_rate_percent_value( $ids[0] );
			if ( $percent <= 0 ) {
				$percent = null; // Rate deleted since: fall back on the ratio.
			}
		}
		$exact = null !== $percent;
		if ( null === $percent ) {
			$percent = abs( $tax ) < 0.005 ? 0.0 : $tax / $total * 100;
		}

		// Exact WooCommerce rate: strict match. Ratio: allow cent rounding.
		$tolerance = $exact ? 0.01 : 0.3;
		foreach ( self::VAT_CODES as $rate => $code ) {
			if ( abs( $percent - (float) $rate ) <= $tolerance ) {
				return $code;
			}
		}
		return new WP_Error(
			'pennylane_vat_unknown',
			/* translators: 1: VAT percent, 2: item name. */
			sprintf( __( 'Unsupported VAT rate (%1$s %%) on “%2$s”: create this invoice by hand in Pennylane.', 'heave-invoice-manager-for-pennylane' ), number_format_i18n( $percent, 2 ), $item->get_name() )
		);
	}

	/**
	 * Pennylane customer for the order.
	 *
	 * Email and name are typed by the buyer at checkout, so neither proves that
	 * the order belongs to an existing Pennylane customer: a buyer who knows
	 * another customer's email and name could otherwise have their order
	 * invoiced on that customer's record. The binding that counts is the one
	 * the plugin recorded on the WooCommerce account (user meta): it is written
	 * when the plugin creates the customer, or when a shop manager confirms the
	 * reuse by creating the invoice from the order screen.
	 *
	 * - Account already bound to a Pennylane customer: that customer, no lookup.
	 * - Existing customer with the billing email and the same name: reused
	 *   only from the manual button ($automatic false), and bound to the account.
	 *   The automatic creation refuses and asks for that confirmation.
	 * - Email known under another name: aborts.
	 * - Otherwise the customer is created (and bound to the account).
	 *
	 * @param bool $automatic True when started by the automatic creation (no
	 *                        manager behind the action).
	 * @return array{id:int,name:string}|WP_Error
	 */
	private static function customer( \WC_Order $order, Pennylane_Sync_Api_Client $client, bool $automatic ) {
		$user_id = (int) $order->get_customer_id();
		$bound   = $user_id > 0 ? (int) get_user_meta( $user_id, self::USER_META_CUSTOMER, true ) : 0;
		if ( $bound > 0 ) {
			$known = $client->get( '/customers/' . $bound );
			if ( ! is_wp_error( $known ) && is_array( $known ) && (int) ( $known['id'] ?? 0 ) === $bound ) {
				return array(
					'id'   => $bound,
					'name' => self::customer_label( $known ),
				);
			}
			// Customer deleted or merged in Pennylane: forget the binding.
			delete_user_meta( $user_id, self::USER_META_CUSTOMER );
		}

		$email = sanitize_email( (string) $order->get_billing_email() );
		if ( '' !== $email ) {
			$found = $client->get(
				'/customers',
				array(
					'limit'  => 20,
					'filter' => Pennylane_Sync_Api_Client::filter( 'emails', 'in', array( $email ) ),
				)
			);
			if ( is_wp_error( $found ) ) {
				return self::explain( $found, __( 'Could not look up the Pennylane customer', 'heave-invoice-manager-for-pennylane' ), 'customers:readonly' );
			}
			$other = null;
			foreach ( (array) ( $found['items'] ?? array() ) as $customer ) {
				if ( ! is_array( $customer ) || empty( $customer['id'] ) ) {
					continue;
				}
				if ( self::same_customer( $customer, $order ) ) {
					$label = self::customer_label( $customer );
					if ( $automatic ) {
						return new WP_Error(
							'pennylane_customer_unbound',
							sprintf(
								/* translators: %s: name of the existing Pennylane customer. */
								__( 'A Pennylane customer with this email and name already exists (“%s”) but has never been linked to this WooCommerce account. Check it is the same customer, then create the invoice from the “Pennylane invoice” box to confirm.', 'heave-invoice-manager-for-pennylane' ),
								'' !== $label ? $label : __( 'no name', 'heave-invoice-manager-for-pennylane' )
							)
						);
					}
					self::bind_customer( $user_id, (int) $customer['id'] );
					return array(
						'id'   => (int) $customer['id'],
						'name' => $label,
					);
				}
				$other = $other ?? $customer;
			}
			if ( null !== $other ) {
				$label = self::customer_label( $other );
				return new WP_Error(
					'pennylane_customer_mismatch',
					sprintf(
						/* translators: 1: billing email, 2: name of the existing Pennylane customer. */
						__( 'A Pennylane customer already uses the email %1$s under another name (“%2$s”). Check this customer in Pennylane, then create the invoice by hand.', 'heave-invoice-manager-for-pennylane' ),
						$email,
						'' !== $label ? $label : __( 'no name', 'heave-invoice-manager-for-pennylane' )
					)
				);
			}
		}

		$created = self::create_customer( $order, $client, $email );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		self::bind_customer( $user_id, $created );
		$company = trim( (string) $order->get_billing_company() );
		return array(
			'id'   => $created,
			'name' => '' !== $company ? $company : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
		);
	}

	/**
	 * Remember which Pennylane customer belongs to a WooCommerce account.
	 * Guest orders (no account) cannot be bound.
	 */
	private static function bind_customer( int $user_id, int $customer_id ): void {
		if ( $user_id > 0 && $customer_id > 0 ) {
			update_user_meta( $user_id, self::USER_META_CUSTOMER, $customer_id );
		}
	}

	/**
	 * Display name of a Pennylane customer payload.
	 *
	 * @param array<string,mixed> $customer
	 */
	private static function customer_label( array $customer ): string {
		$name = trim( (string) ( $customer['name'] ?? '' ) );
		if ( '' === $name ) {
			$name = trim( (string) ( $customer['first_name'] ?? '' ) . ' ' . (string) ( $customer['last_name'] ?? '' ) );
		}
		return sanitize_text_field( $name );
	}

	/**
	 * Whether a Pennylane customer bears the order's billing name (company
	 * name, or first + last name in either order). Case, accents and
	 * punctuation are ignored.
	 *
	 * @param array<string,mixed> $customer
	 */
	private static function same_customer( array $customer, \WC_Order $order ): bool {
		$first  = (string) $order->get_billing_first_name();
		$last   = (string) $order->get_billing_last_name();
		$wanted = array(
			(string) $order->get_billing_company(),
			$first . ' ' . $last,
			$last . ' ' . $first,
		);
		$c_first = (string) ( $customer['first_name'] ?? '' );
		$c_last  = (string) ( $customer['last_name'] ?? '' );
		$have    = array(
			(string) ( $customer['name'] ?? '' ),
			$c_first . ' ' . $c_last,
			$c_last . ' ' . $c_first,
		);
		$wanted = array_filter( array_map( array( __CLASS__, 'normalize_name' ), $wanted ) );
		$have   = array_filter( array_map( array( __CLASS__, 'normalize_name' ), $have ) );
		return array() !== array_intersect( $wanted, $have );
	}

	private static function normalize_name( string $name ): string {
		$name = strtolower( remove_accents( $name ) );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $name ) );
	}

	/**
	 * Create the Pennylane customer from the order's billing details.
	 *
	 * @return int|WP_Error
	 */
	private static function create_customer( \WC_Order $order, Pennylane_Sync_Api_Client $client, string $email ) {
		$address = array(
			'address'        => trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
			'postal_code'    => (string) $order->get_billing_postcode(),
			'city'           => (string) $order->get_billing_city(),
			'country_alpha2' => strtoupper( (string) $order->get_billing_country() ),
		);
		foreach ( $address as $value ) {
			if ( '' === trim( $value ) ) {
				return new WP_Error( 'pennylane_address', __( 'Customer missing in Pennylane and incomplete billing address on the order: it cannot be created. Complete the address or create the customer in Pennylane.', 'heave-invoice-manager-for-pennylane' ) );
			}
		}

		$emails  = '' !== $email ? array( $email ) : array();
		$company = trim( (string) $order->get_billing_company() );
		if ( '' !== $company ) {
			$result = $client->post(
				'/company_customers',
				array(
					'name'            => $company,
					'emails'          => $emails,
					'billing_address' => $address,
				)
			);
		} else {
			$first = trim( (string) $order->get_billing_first_name() );
			$last  = trim( (string) $order->get_billing_last_name() );
			if ( '' === $first || '' === $last ) {
				return new WP_Error( 'pennylane_name', __( 'Customer missing in Pennylane and billing first or last name missing: it cannot be created.', 'heave-invoice-manager-for-pennylane' ) );
			}
			$result = $client->post(
				'/individual_customers',
				array(
					'first_name'      => $first,
					'last_name'       => $last,
					'emails'          => $emails,
					'billing_address' => $address,
				)
			);
		}
		if ( is_wp_error( $result ) ) {
			return self::explain( $result, __( 'Pennylane refused to create the customer', 'heave-invoice-manager-for-pennylane' ), 'customers:all' );
		}
		if ( empty( $result['id'] ) ) {
			return new WP_Error( 'pennylane_customer_empty', __( 'Unexpected Pennylane response after creating the customer.', 'heave-invoice-manager-for-pennylane' ) );
		}
		return (int) $result['id'];
	}

	/**
	 * Turn an API error into an actionable message: scope for 401/403,
	 * Pennylane's own detail otherwise. The error data (HTTP status) is kept:
	 * the automatic creation uses it to tell a temporary failure from a
	 * definitive one.
	 */
	private static function explain( WP_Error $error, string $what, string $scope ): WP_Error {
		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		if ( 401 === $status || 403 === $status ) {
			return new WP_Error(
				'pennylane_scope',
				/* translators: 1: what failed, 2: required API scope. */
				sprintf( __( '%1$s: the API token lacks the required access (scope %2$s). Add it in Pennylane > Settings > Connectivity > Developers.', 'heave-invoice-manager-for-pennylane' ), $what, $scope )
			);
		}
		$detail = is_array( $data ) ? (string) ( $data['detail'] ?? '' ) : '';
		return new WP_Error( $error->get_error_code(), $what . ': ' . ( '' !== $detail ? '“' . $detail . '”' : $error->get_error_message() ), $data );
	}
}
