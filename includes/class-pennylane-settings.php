<?php
/**
 * Settings storage (the screen itself is Pennylane_Sync_Admin_Page).
 *
 * Security model:
 * - The API token is read from the constant PENNYLANE_SYNC_API_TOKEN if defined
 *   (wp-config.php), otherwise from the option. The constant always wins.
 * - The token is never echoed back into the form. The field shows a placeholder
 *   when a value is already stored; an empty submit keeps the existing token.
 * - Saving requires `manage_woocommerce` and goes through the Settings API
 *   (nonce + sanitize callback).
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Settings {

	const OPTION = 'pennylane_sync_settings';

	/**
	 * Default settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'api_token'         => '',
			'order_meta_key'    => '_order_number',
			'failure_threshold' => 3,
			'retention_days'    => 30,
			'notify_email'      => get_option( 'admin_email' ),
			'finalize_drafts'   => false,
			// Who creates the invoices (ADR 0014): 'pennylane' (its WooCommerce
			// connection) or 'plugin' (draft created when an order is paid).
			'invoice_creation'  => 'pennylane',
			// When 'plugin' was turned on: older orders are never auto-invoiced.
			'auto_create_since' => 0,
		);
	}

	/**
	 * Get all settings merged with defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
	}

	public static function get( string $key, mixed $default_value = null ): mixed {
		$all = self::all();
		return $all[ $key ] ?? $default_value;
	}

	/**
	 * Resolve the API token: constant first, then option.
	 * Returns an empty string if none configured.
	 */
	public static function api_token(): string {
		if ( self::token_is_from_constant() ) {
			return PENNYLANE_SYNC_API_TOKEN;
		}
		return (string) self::get( 'api_token', '' );
	}

	public static function token_is_from_constant(): bool {
		return defined( 'PENNYLANE_SYNC_API_TOKEN' ) && is_string( PENNYLANE_SYNC_API_TOKEN ) && '' !== PENNYLANE_SYNC_API_TOKEN;
	}

	public static function order_meta_key(): string {
		$key = trim( (string) self::get( 'order_meta_key', '_order_number' ) );
		return '' !== $key ? $key : '_order_number';
	}

	public function init(): void {
		add_action( 'admin_init', array( $this, 'register' ) );
	}

	public function register(): void {
		// options.php defaults to `manage_options`; align it with the page's
		// `manage_woocommerce` so shop managers can save too.
		add_filter(
			'option_page_capability_pennylane_sync_group',
			static function (): string {
				return 'manage_woocommerce';
			}
		);

		register_setting(
			'pennylane_sync_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Sanitize settings on save. Preserves the existing token when the field is
	 * left blank, so the secret never needs to be re-typed (or re-rendered).
	 *
	 * @param mixed $input Raw submitted value.
	 * @return array<string,mixed>
	 */
	public function sanitize( mixed $input ): array {
		$current = self::all();
		$input   = is_array( $input ) ? $input : array();
		$out     = self::defaults();

		// The token ends up in an HTTP header: keep printable ASCII only (no
		// CR/LF header injection, no invisible pasted characters).
		$submitted_token  = isset( $input['api_token'] ) ? (string) preg_replace( '/[^\x21-\x7E]/', '', (string) $input['api_token'] ) : '';
		$out['api_token'] = '' !== $submitted_token ? $submitted_token : (string) $current['api_token'];
		if ( self::token_is_from_constant() ) {
			$out['api_token'] = ''; // The constant is the token: keep no copy in the database.
		}

		$out['order_meta_key']    = isset( $input['order_meta_key'] ) ? sanitize_text_field( (string) $input['order_meta_key'] ) : $current['order_meta_key'];
		$out['order_meta_key']    = '' !== $out['order_meta_key'] ? $out['order_meta_key'] : '_order_number';
		$out['failure_threshold'] = isset( $input['failure_threshold'] ) ? max( 1, absint( $input['failure_threshold'] ) ) : (int) $current['failure_threshold'];
		$out['retention_days']    = isset( $input['retention_days'] ) ? max( 1, absint( $input['retention_days'] ) ) : (int) $current['retention_days'];

		$email               = isset( $input['notify_email'] ) ? sanitize_email( (string) $input['notify_email'] ) : '';
		$out['notify_email'] = is_email( $email ) ? $email : (string) $current['notify_email'];

		// Checkbox: absent from the POST when unchecked.
		$out['finalize_drafts'] = ! empty( $input['finalize_drafts'] );

		$mode                    = isset( $input['invoice_creation'] ) ? sanitize_key( (string) $input['invoice_creation'] ) : (string) $current['invoice_creation'];
		$out['invoice_creation'] = 'plugin' === $mode ? 'plugin' : 'pennylane';
		// Start date of the automatic creation: set when the mode is turned on,
		// kept while it stays on, cleared when it is turned off.
		if ( 'plugin' !== $out['invoice_creation'] ) {
			$out['auto_create_since'] = 0;
		} elseif ( 'plugin' === $current['invoice_creation'] && (int) $current['auto_create_since'] > 0 ) {
			$out['auto_create_since'] = (int) $current['auto_create_since'];
		} else {
			$out['auto_create_since'] = time();
		}

		return $out;
	}
}
