<?php
/**
 * Uninstall cleanup.
 *
 * Removes plugin options only. Per-order invoice meta is intentionally left in
 * place (harmless, and re-derivable by a future re-sync); wiping meta across all
 * orders on uninstall would be an expensive, surprising operation.
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'pennylane_sync_settings' );
delete_option( 'pennylane_sync_state' );
delete_option( 'pennylane_sync_watermark_id' );
delete_option( 'pennylane_sync_pending' );
delete_option( 'pennylane_sync_db_version' );
delete_option( 'pennylane_sync_api_log' );
delete_option( 'pennylane_sync_controls' );
// Settings of the « Facture Pennylane » WC_Email (stored by WooCommerce).
delete_option( 'woocommerce_pennylane_invoice_settings' );

// Binding between WooCommerce accounts and Pennylane customers (user meta).
delete_metadata( 'user', 0, '_pennylane_customer_id', '', true );

// Transients: cached public PDF links (pennylane_pdf_url_*) and creation
// locks (pennylane_creating_*). Short-lived, but a public invoice link must
// not outlive the plugin.
global $wpdb;
foreach ( array( '_transient_pennylane_', '_transient_timeout_pennylane_' ) as $pennylane_sync_transient ) {
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $pennylane_sync_transient ) . '%' )
	);
}
unset( $pennylane_sync_transient );

// Remove the local PDF cache directory and its files.
require_once __DIR__ . '/includes/class-pennylane-storage.php';
if ( class_exists( 'Pennylane_Sync_Storage' ) ) {
	Pennylane_Sync_Storage::delete_all();
}
