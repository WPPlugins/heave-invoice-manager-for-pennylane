<?php
/**
 * Plugin Name:          Heave Invoice Manager for Pennylane
 * Description:          Connects WooCommerce to Pennylane: customers download their invoices from “My account”, invoices are matched to orders automatically, and VAT or payment anomalies are detected.
 * Version:              1.1.0
 * Requires at least:    6.6
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Heave
 * Author URI:           https://heave.studio/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          heave-invoice-manager-for-pennylane
 * WC requires at least: 8.0
 * WC tested up to:      11.1
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

/**
 * Declare compatibility with WooCommerce features: HPOS (High-Performance
 * Order Storage) and the Cart & Checkout blocks (the plugin adds nothing to
 * the checkout UI; it listens to both classic and Store API checkouts).
 * Registered before the migration guard so it also holds while inert.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $isp_feature ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( $isp_feature, __FILE__, true );
			}
		}
	}
);

/*
 * Migration guard: this plugin was first distributed privately under other
 * names (“Pennylane Sync”, then “Invoice Sync for Pennylane”). All declare
 * the same classes, so while an old one is active this one stays inert — no
 * fatal error — and asks for it to be deactivated, on the Plugins screen
 * only. Settings and order data are shared (same option and meta names):
 * nothing is lost when switching.
 */
$pennylane_sync_legacy_active = static function (): bool {
	$active  = (array) get_option( 'active_plugins', array() );
	$network = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
	$legacy  = array(
		'pennylane-sync/pennylane-sync.php',
		'invoice-sync-for-pennylane/invoice-sync-for-pennylane.php',
		'heave-invoice-sync-for-pennylane/heave-invoice-sync-for-pennylane.php',
	);
	return array() !== array_intersect( $legacy, array_merge( $active, $network ) ) || class_exists( 'Pennylane_Sync_Plugin', false );
};
if ( $pennylane_sync_legacy_active() ) {
	unset( $pennylane_sync_legacy_active );
	add_action(
		'admin_notices',
		static function () {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-warning"><p>';
			echo esc_html__( 'Invoice Manager for Pennylane replaces an older version of this plugin (“Pennylane Sync” or “Invoice Sync for Pennylane”): deactivate it to finish switching. Do not delete it from the Plugins screen, as that would erase the shared settings. Your settings and order data are kept.', 'heave-invoice-manager-for-pennylane' );
			echo '</p></div>';
		}
	);
	return;
}
unset( $pennylane_sync_legacy_active );

define( 'PENNYLANE_SYNC_VERSION', '1.1.0' );
define( 'PENNYLANE_SYNC_FILE', __FILE__ );
define( 'PENNYLANE_SYNC_DIR', plugin_dir_path( __FILE__ ) );
define( 'PENNYLANE_SYNC_CRON_HOOK', 'pennylane_sync_cron' );
define( 'PENNYLANE_SYNC_SCHEDULE', 'pennylane_sync_20min' );
define( 'PENNYLANE_SYNC_PURGE_HOOK', 'pennylane_sync_purge' );

require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-settings.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-storage.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-api-client.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-order-matcher.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-sync-engine.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-account.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-download.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-email.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-finalizer.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-invoice-creator.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-auto-creator.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-vat-checker.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-controls.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-admin-page.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-admin-order.php';
require_once PENNYLANE_SYNC_DIR . 'includes/class-pennylane-plugin.php';

/**
 * Register a 20-minute cron schedule.
 */
add_filter(
	'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
	static function ( array $schedules ): array {
		$schedules[ PENNYLANE_SYNC_SCHEDULE ] = array(
			'interval' => 20 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 20 minutes (Invoice Manager for Pennylane)', 'heave-invoice-manager-for-pennylane' ),
		);
		return $schedules;
	}
);

/**
 * Boot the plugin once all plugins are loaded (so WooCommerce is available).
 * The “Requires Plugins: woocommerce” header already makes WordPress refuse
 * activation without WooCommerce, hence no admin notice here: just stay idle.
 */
add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		Pennylane_Sync_Plugin::instance()->init();
	}
);

// Activation: schedule crons + create the protected storage directory.
register_activation_hook(
	__FILE__,
	static function () {
		Pennylane_Sync_Plugin::schedule_events();
		Pennylane_Sync_Storage::ensure_protected();
		// The settings hold the API token: keep them out of the autoloaded options.
		add_option( Pennylane_Sync_Settings::OPTION, array(), '', false );
		wp_set_option_autoload( Pennylane_Sync_Settings::OPTION, false );
	}
);

// Deactivation: clear the plugin's scheduled events.
register_deactivation_hook(
	__FILE__,
	static function () {
		foreach ( array( PENNYLANE_SYNC_CRON_HOOK, PENNYLANE_SYNC_PURGE_HOOK ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		// Legacy cleanup: 0.6.0 scheduled deferred invoice emails as single
		// events on this hook. Harmless if none exist.
		wp_unschedule_hook( 'pennylane_sync_invoice_linked' );
		// Queued automatic invoice creations (ADR 0014).
		Pennylane_Sync_Auto_Creator::unschedule_all();
	}
);
