<?php
/**
 * Admin page: WooCommerce > Pennylane, with four tabs (Dashboard, VAT checks,
 * Sync & tools, Settings). Scripts and styles are enqueued only on this page;
 * all strings reach the scripts through wp_localize_script().
 *
 * Access: `manage_woocommerce`. Every AJAX endpoint behind these screens
 * checks a nonce and the capability again (see Pennylane_Sync_Plugin).
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Admin_Page {

	const SLUG = 'heave-invoice-manager-for-pennylane';
	const TABS = array( 'dashboard', 'vat', 'tools', 'settings' );

	private string $hook = '';

	public function init(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy_content' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PENNYLANE_SYNC_FILE ), array( $this, 'action_links' ) );
	}

	public function add_menu(): void {
		$this->hook = (string) add_submenu_page(
			'woocommerce',
			__( 'Invoice Manager for Pennylane', 'heave-invoice-manager-for-pennylane' ),
			__( 'Pennylane', 'heave-invoice-manager-for-pennylane' ),
			'manage_woocommerce',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public static function url( string $tab = '' ): string {
		$url = admin_url( 'admin.php?page=' . self::SLUG );
		return '' !== $tab ? add_query_arg( 'tab', $tab, $url ) : $url;
	}

	/**
	 * @param array<int|string,string> $links
	 * @return array<int|string,string>
	 */
	public function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Settings', 'heave-invoice-manager-for-pennylane' ) . '</a>' );
		return $links;
	}

	private function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		if ( in_array( $tab, self::TABS, true ) ) {
			return $tab;
		}
		return '' !== Pennylane_Sync_Settings::api_token() ? 'dashboard' : 'settings';
	}

	/**
	 * Register the shared style + helper script (also used by the order
	 * screen box) and pass them the AJAX endpoint, nonce and base strings.
	 */
	public static function enqueue_common(): void {
		$base = plugin_dir_url( PENNYLANE_SYNC_FILE ) . 'assets/';
		wp_enqueue_style( 'isp-admin', $base . 'css/admin.css', array(), PENNYLANE_SYNC_VERSION );
		wp_enqueue_script( 'isp-common', $base . 'js/common.js', array(), PENNYLANE_SYNC_VERSION, true );
		wp_localize_script(
			'isp-common',
			'ISPCommon',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'pennylane_sync_admin' ),
				'locale'  => str_replace( '_', '-', get_user_locale() ),
				'i18n'    => array(
					'networkError' => __( 'Network error.', 'heave-invoice-manager-for-pennylane' ),
					'error'        => __( 'Error.', 'heave-invoice-manager-for-pennylane' ),
				),
			)
		);
	}

	private static function script( string $handle, string $file, string $object, array $data ): void {
		wp_enqueue_script( $handle, plugin_dir_url( PENNYLANE_SYNC_FILE ) . 'assets/js/' . $file, array( 'isp-common' ), PENNYLANE_SYNC_VERSION, true );
		wp_localize_script( $handle, $object, $data );
	}

	public function enqueue( string $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}
		self::enqueue_common();

		switch ( $this->current_tab() ) {
			case 'dashboard':
				self::script( 'isp-dashboard', 'dashboard.js', 'ISPDashboard', $this->dashboard_data() );
				break;
			case 'vat':
				self::script( 'isp-vat', 'vat.js', 'ISPVat', array( 'i18n' => Pennylane_Sync_Controls::script_strings() ) );
				break;
			case 'tools':
				self::script( 'isp-tools', 'tools.js', 'ISPTools', array( 'i18n' => $this->tools_strings() ) );
				break;
		}
	}

	/**
	 * Suggested text for the site's privacy policy (Settings > Privacy).
	 */
	public function privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p>' . esc_html__( 'This store uses Pennylane (pennylane.com) for invoicing. Order data needed to issue and match invoices — order number and amounts, and, when an invoice is created from the store, the customer\'s name, email address and billing address — is sent to Pennylane. Invoice PDFs are retrieved from Pennylane and may be emailed to the customer. Paid invoices are kept by Pennylane for the legal retention period.', 'heave-invoice-manager-for-pennylane' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Invoice Manager for Pennylane', 'heave-invoice-manager-for-pennylane' ), wp_kses_post( $content ) );
	}

	// --- Page ---------------------------------------------------------------

	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab    = $this->current_tab();
		$labels = array(
			'dashboard' => __( 'Dashboard', 'heave-invoice-manager-for-pennylane' ),
			'vat'       => __( 'VAT checks', 'heave-invoice-manager-for-pennylane' ),
			'tools'     => __( 'Sync & tools', 'heave-invoice-manager-for-pennylane' ),
			'settings'  => __( 'Settings', 'heave-invoice-manager-for-pennylane' ),
		);
		?>
		<div class="wrap isp-wrap">
			<div class="isp-header">
				<h1><?php esc_html_e( 'Invoice Manager for Pennylane', 'heave-invoice-manager-for-pennylane' ); ?></h1>
				<div class="isp-status"><?php $this->render_status(); $this->render_email_status(); ?></div>
			</div>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Sections', 'heave-invoice-manager-for-pennylane' ); ?>">
				<?php foreach ( $labels as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $key ) ); ?>" class="nav-tab<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $key ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			settings_errors();
			switch ( $tab ) {
				case 'dashboard':
					$this->render_dashboard();
					break;
				case 'vat':
					Pennylane_Sync_Controls::render_tab();
					break;
				case 'tools':
					$this->render_tools();
					break;
				default:
					$this->render_settings();
			}
			?>
		</div>
		<?php
	}

	private function render_status(): void {
		if ( '' === Pennylane_Sync_Settings::api_token() ) {
			echo '<span class="isp-badge isp-badge--err">' . esc_html__( 'API token missing', 'heave-invoice-manager-for-pennylane' ) . '</span>';
			return;
		}
		echo '<span class="isp-badge isp-badge--ok">' . esc_html__( 'Connected to Pennylane', 'heave-invoice-manager-for-pennylane' ) . '</span>';

		$state = Pennylane_Sync_Engine::get_state();
		if ( empty( $state['last_run'] ) ) {
			echo '<span class="isp-badge">' . esc_html__( 'No sync yet', 'heave-invoice-manager-for-pennylane' ) . '</span>';
			return;
		}
		$ago = sprintf(
			/* translators: %s: human-readable time difference, e.g. "5 mins". */
			__( 'Last sync %s ago', 'heave-invoice-manager-for-pennylane' ),
			human_time_diff( (int) $state['last_run'] )
		);
		$ok = 'ok' === $state['last_status'];
		echo '<span class="isp-badge isp-badge--' . ( $ok ? 'ok' : 'err' ) . '">' . esc_html( $ok ? $ago : $ago . ' — ' . __( 'error', 'heave-invoice-manager-for-pennylane' ) ) . '</span>';
	}

	/**
	 * Reminds that the customer invoice email is off (it is opt-in). Reads the
	 * WooCommerce email option directly to avoid loading the mailer on each page.
	 */
	private function render_email_status(): void {
		$settings = get_option( 'woocommerce_pennylane_invoice_settings', array() );
		if ( is_array( $settings ) && isset( $settings['enabled'] ) && 'yes' === $settings['enabled'] ) {
			return;
		}
		$url = admin_url( 'admin.php?page=wc-settings&tab=email&section=pennylane_invoice' );
		echo '<a class="isp-badge isp-badge--warn" href="' . esc_url( $url ) . '">' . esc_html__( 'Invoice email to customers is off', 'heave-invoice-manager-for-pennylane' ) . '</a>';
	}

	private function render_dashboard(): void {
		?>
		<div class="isp-card" id="isp-dashboard">
			<h2><?php esc_html_e( 'Pennylane invoices of your orders', 'heave-invoice-manager-for-pennylane' ); ?></h2>
			<p class="isp-intro"><?php esc_html_e( 'For every order of the period: is there an invoice in Pennylane, and in which state? Link existing invoices, create a missing one as a draft, or finalize drafts of paid orders. Recording payments stays a manual step in Pennylane.', 'heave-invoice-manager-for-pennylane' ); ?></p>
			<div class="isp-toolbar">
				<label><?php esc_html_e( 'From', 'heave-invoice-manager-for-pennylane' ); ?> <input type="date" id="isp-dash-from" /></label>
				<label><?php esc_html_e( 'To', 'heave-invoice-manager-for-pennylane' ); ?> <input type="date" id="isp-dash-to" /></label>
				<select id="isp-dash-scope" aria-label="<?php esc_attr_e( 'Orders to include', 'heave-invoice-manager-for-pennylane' ); ?>">
					<option value="paid"><?php esc_html_e( 'Paid orders', 'heave-invoice-manager-for-pennylane' ); ?></option>
					<option value="all"><?php esc_html_e( 'All orders', 'heave-invoice-manager-for-pennylane' ); ?></option>
				</select>
				<button type="button" class="button button-primary" id="isp-dash-run"><?php esc_html_e( 'Analyze', 'heave-invoice-manager-for-pennylane' ); ?></button>
			</div>
			<p class="isp-progress" id="isp-dash-progress" aria-live="polite"></p>
			<div class="isp-tiles" id="isp-dash-tiles"></div>
			<div class="isp-toolbar" id="isp-dash-actions"></div>
			<div id="isp-dash-result"></div>
		</div>
		<?php
	}

	private function render_tools(): void {
		$state   = Pennylane_Sync_Engine::get_state();
		$api_log = array_reverse( Pennylane_Sync_Api_Client::get_log() );
		$dash    = '—';
		?>
		<div id="isp-tools">
			<div class="isp-grid">
				<div class="isp-card">
					<h2><?php esc_html_e( 'Synchronization', 'heave-invoice-manager-for-pennylane' ); ?></h2>
					<p class="isp-intro"><?php esc_html_e( 'Every 20 minutes, new Pennylane invoices are matched to their WooCommerce order (by external reference).', 'heave-invoice-manager-for-pennylane' ); ?></p>
					<table class="isp-kv">
						<tr><th scope="row"><?php esc_html_e( 'Last run', 'heave-invoice-manager-for-pennylane' ); ?></th><td><?php echo esc_html( $state['last_run'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['last_run'] ) : $dash ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Last status', 'heave-invoice-manager-for-pennylane' ); ?></th><td><?php echo esc_html( $state['last_status'] ? $state['last_status'] : $dash ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Invoices linked (total)', 'heave-invoice-manager-for-pennylane' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) $state['linked_total'] ) ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Consecutive failures', 'heave-invoice-manager-for-pennylane' ); ?></th><td><?php echo esc_html( number_format_i18n( (int) $state['consecutive_failures'] ) ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Last error', 'heave-invoice-manager-for-pennylane' ); ?></th><td><?php echo esc_html( $state['last_error'] ? $state['last_error'] : $dash ); ?></td></tr>
					</table>
					<div class="isp-toolbar">
						<button type="button" class="button" id="isp-test-connection"><?php esc_html_e( 'Test the connection', 'heave-invoice-manager-for-pennylane' ); ?></button>
						<span id="isp-test-result" aria-live="polite"></span>
					</div>
				</div>

				<div class="isp-card">
					<h2><?php esc_html_e( 'Fetch invoices for a date range', 'heave-invoice-manager-for-pennylane' ); ?></h2>
					<p class="isp-intro"><?php esc_html_e( 'Goes through the Pennylane invoices issued between two dates and links those whose WooCommerce order is found. Use it to catch up on history or fill gaps.', 'heave-invoice-manager-for-pennylane' ); ?></p>
					<div class="isp-toolbar">
						<label><?php esc_html_e( 'From', 'heave-invoice-manager-for-pennylane' ); ?> <input type="date" id="isp-range-from" /></label>
						<label><?php esc_html_e( 'To', 'heave-invoice-manager-for-pennylane' ); ?> <input type="date" id="isp-range-to" /></label>
						<button type="button" class="button button-primary" id="isp-run-range"><?php esc_html_e( 'Start', 'heave-invoice-manager-for-pennylane' ); ?></button>
					</div>
					<p class="isp-progress" id="isp-range-result" aria-live="polite"></p>
				</div>

				<div class="isp-card">
					<h2><?php esc_html_e( 'Matching diagnostic', 'heave-invoice-manager-for-pennylane' ); ?></h2>
					<p class="isp-intro"><?php esc_html_e( 'Enter an order ID to list its meta data and find the key holding the formatted order number (e.g. 2026-00767). Copy that key into the “Order number meta key” setting. Sensitive values are masked.', 'heave-invoice-manager-for-pennylane' ); ?></p>
					<div class="isp-toolbar">
						<label><?php esc_html_e( 'Order ID', 'heave-invoice-manager-for-pennylane' ); ?> <input type="number" min="1" id="isp-diag-order" class="small-text" /></label>
						<button type="button" class="button" id="isp-run-diag"><?php esc_html_e( 'Inspect', 'heave-invoice-manager-for-pennylane' ); ?></button>
					</div>
					<div id="isp-diag-result"></div>
				</div>

				<div class="isp-card">
					<h2><?php esc_html_e( 'PDF storage', 'heave-invoice-manager-for-pennylane' ); ?></h2>
					<p class="isp-intro"><?php esc_html_e( 'Checks that the cache folder (uploads/pennylane-invoices/) only holds PDFs and its protection files — no script — and repairs the protection files if needed.', 'heave-invoice-manager-for-pennylane' ); ?></p>
					<div class="isp-toolbar">
						<button type="button" class="button" id="isp-run-storage"><?php esc_html_e( 'Check the storage folder', 'heave-invoice-manager-for-pennylane' ); ?></button>
					</div>
					<div id="isp-storage-result"></div>
				</div>
			</div>

			<?php if ( ! empty( $api_log ) ) : ?>
				<div class="isp-card" style="margin-top:20px">
					<h2><?php esc_html_e( 'Recent API errors', 'heave-invoice-manager-for-pennylane' ); ?></h2>
					<p class="isp-intro"><?php esc_html_e( 'HTTP 429 means the Pennylane rate limit was hit (25 requests per 5 seconds per account). If downloads fail while this list stays empty, the block happens before WordPress (firewall, CDN, server).', 'heave-invoice-manager-for-pennylane' ); ?></p>
					<div class="isp-table-wrap">
						<table class="widefat striped isp-table">
							<thead><tr>
								<th><?php esc_html_e( 'When', 'heave-invoice-manager-for-pennylane' ); ?></th>
								<th><?php esc_html_e( 'HTTP code', 'heave-invoice-manager-for-pennylane' ); ?></th>
								<th><?php esc_html_e( 'Type', 'heave-invoice-manager-for-pennylane' ); ?></th>
								<th><?php esc_html_e( 'Requests left', 'heave-invoice-manager-for-pennylane' ); ?></th>
							</tr></thead>
							<tbody>
							<?php foreach ( $api_log as $row ) : ?>
								<tr>
									<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' H:i:s', (int) ( $row['time'] ?? 0 ) ) ); ?></td>
									<td><?php echo esc_html( (string) ( $row['code'] ?? '' ) ); ?></td>
									<td><?php echo esc_html( (string) ( $row['kind'] ?? '' ) ); ?></td>
									<td><?php echo esc_html( (string) ( $row['remaining'] ?? '' ) ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_settings(): void {
		$settings      = Pennylane_Sync_Settings::all();
		$has_token     = '' !== Pennylane_Sync_Settings::api_token();
		$from_constant = Pennylane_Sync_Settings::token_is_from_constant();
		$o             = Pennylane_Sync_Settings::OPTION;
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'pennylane_sync_group' ); ?>
			<div class="isp-card">
				<h2><?php esc_html_e( 'Pennylane connection', 'heave-invoice-manager-for-pennylane' ); ?></h2>
				<p class="isp-intro">
					<?php
					printf(
						/* translators: %s: Pennylane menu path. */
						esc_html__( 'Create an API token in Pennylane (%s). Read access to customer invoices and customers is enough to display invoices; write access to customer invoices is needed to finalize or create them, and write access to customers to create a missing customer.', 'heave-invoice-manager-for-pennylane' ),
						'<em>' . esc_html__( 'Settings > Connectivity > Developers', 'heave-invoice-manager-for-pennylane' ) . '</em>'
					);
					?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="isp_api_token"><?php esc_html_e( 'API token', 'heave-invoice-manager-for-pennylane' ); ?></label></th>
						<td>
							<?php if ( $from_constant ) : ?>
								<input type="text" class="regular-text" value="<?php esc_attr_e( 'Defined in wp-config.php', 'heave-invoice-manager-for-pennylane' ); ?>" disabled />
								<p class="description"><?php esc_html_e( 'The token comes from the PENNYLANE_SYNC_API_TOKEN constant, which takes precedence over this setting.', 'heave-invoice-manager-for-pennylane' ); ?></p>
							<?php else : ?>
								<input type="password" id="isp_api_token" name="<?php echo esc_attr( $o ); ?>[api_token]" class="regular-text" autocomplete="new-password" value=""
									placeholder="<?php echo $has_token ? esc_attr__( '•••••••••• (leave empty to keep)', 'heave-invoice-manager-for-pennylane' ) : esc_attr__( 'Paste your token', 'heave-invoice-manager-for-pennylane' ); ?>" />
								<p class="description"><?php esc_html_e( 'Stored in the database. For better security, define PENNYLANE_SYNC_API_TOKEN in wp-config.php instead.', 'heave-invoice-manager-for-pennylane' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="isp_meta_key"><?php esc_html_e( 'Order number meta key', 'heave-invoice-manager-for-pennylane' ); ?></label></th>
						<td>
							<input type="text" id="isp_meta_key" name="<?php echo esc_attr( $o ); ?>[order_meta_key]" class="regular-text" value="<?php echo esc_attr( (string) $settings['order_meta_key'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Order meta holding the number sent to Pennylane as the invoice external reference (e.g. 2026-00767). Check it with the matching diagnostic (Sync & tools tab): a wrong key could link an invoice to the wrong customer.', 'heave-invoice-manager-for-pennylane' ); ?></p>
						</td>
					</tr>
				</table>
			</div>

			<div class="isp-card">
				<h2><?php esc_html_e( 'Invoices', 'heave-invoice-manager-for-pennylane' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Invoice creation', 'heave-invoice-manager-for-pennylane' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Invoice creation', 'heave-invoice-manager-for-pennylane' ); ?></legend>
								<label><input type="radio" name="<?php echo esc_attr( $o ); ?>[invoice_creation]" value="pennylane" <?php checked( 'plugin' !== $settings['invoice_creation'] ); ?> /> <?php esc_html_e( 'Pennylane’s WooCommerce connection creates my invoices', 'heave-invoice-manager-for-pennylane' ); ?></label><br />
								<label><input type="radio" name="<?php echo esc_attr( $o ); ?>[invoice_creation]" value="plugin" <?php checked( 'plugin' === $settings['invoice_creation'] ); ?> /> <?php esc_html_e( 'This plugin creates a draft invoice when an order is paid', 'heave-invoice-manager-for-pennylane' ); ?></label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Choose only one: if both create invoices, every order gets two. With the plugin, only orders created after you turn it on are concerned: use the dashboard to create invoices for older orders. Needs write access to customer invoices and customers.', 'heave-invoice-manager-for-pennylane' ); ?></p>
							<?php if ( 'plugin' === $settings['invoice_creation'] && (int) $settings['auto_create_since'] > 0 ) : ?>
								<p class="description">
									<?php
									printf(
										/* translators: %s: date and time. */
										esc_html__( 'Automatic creation on since %s.', 'heave-invoice-manager-for-pennylane' ),
										esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $settings['auto_create_since'] ) )
									);
									?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Draft finalization', 'heave-invoice-manager-for-pennylane' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[finalize_drafts]" value="1" <?php checked( ! empty( $settings['finalize_drafts'] ) ); ?> /> <?php esc_html_e( 'Automatically finalize the draft invoice once its WooCommerce order is paid', 'heave-invoice-manager-for-pennylane' ); ?></label>
							<p class="description"><?php esc_html_e( 'Unchecked: drafts are finalized by hand, with a confirmation, from the order screen or the dashboard. Checked: the background sync finalizes them too, and a draft created automatically by the plugin is finalized right away. Only for paid orders; finalizing is irreversible (final invoice number). Recording the payment stays manual in Pennylane.', 'heave-invoice-manager-for-pennylane' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="isp_retention"><?php esc_html_e( 'PDF cache (days)', 'heave-invoice-manager-for-pennylane' ); ?></label></th>
						<td>
							<input type="number" min="1" id="isp_retention" class="small-text" name="<?php echo esc_attr( $o ); ?>[retention_days]" value="<?php echo esc_attr( (string) $settings['retention_days'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Cached PDFs older than this are deleted daily and downloaded again on demand. Pennylane remains the source of truth.', 'heave-invoice-manager-for-pennylane' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Invoice email', 'heave-invoice-manager-for-pennylane' ); ?></th>
						<td>
							<p class="description" style="margin-top:0">
								<?php
								printf(
									/* translators: %s: link to the WooCommerce email settings. */
									esc_html__( 'Sending the invoice PDF to the customer is a WooCommerce email (“Pennylane invoice”, off by default): enable it in %s.', 'heave-invoice-manager-for-pennylane' ),
									'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email' ) ) . '">' . esc_html__( 'WooCommerce > Settings > Emails', 'heave-invoice-manager-for-pennylane' ) . '</a>'
								);
								?>
							</p>
						</td>
					</tr>
				</table>
			</div>

			<div class="isp-card">
				<h2><?php esc_html_e( 'Alerts', 'heave-invoice-manager-for-pennylane' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="isp_email"><?php esc_html_e( 'Alert email', 'heave-invoice-manager-for-pennylane' ); ?></label></th>
						<td><input type="email" id="isp_email" class="regular-text" name="<?php echo esc_attr( $o ); ?>[notify_email]" value="<?php echo esc_attr( (string) $settings['notify_email'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="isp_threshold"><?php esc_html_e( 'Failures before alert', 'heave-invoice-manager-for-pennylane' ); ?></label></th>
						<td>
							<input type="number" min="1" id="isp_threshold" class="small-text" name="<?php echo esc_attr( $o ); ?>[failure_threshold]" value="<?php echo esc_attr( (string) $settings['failure_threshold'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Number of consecutive failed sync runs before an alert email is sent (then a daily reminder while the outage lasts).', 'heave-invoice-manager-for-pennylane' ); ?></p>
						</td>
					</tr>
				</table>
			</div>
			<?php submit_button(); ?>
		</form>
		<?php
	}

	// --- Script data ----------------------------------------------------------

	/**
	 * @return array<string,mixed>
	 */
	private function dashboard_data(): array {
		return array(
			'fetchNonce' => wp_create_nonce( Pennylane_Sync_Admin_Order::NONCE ),
			'actions'    => array(
				'fetch'  => Pennylane_Sync_Admin_Order::AJAX,
				'create' => Pennylane_Sync_Admin_Order::AJAX_CREATE,
			),
			'i18n'       => array(
				'noOrders'           => __( 'No order in this period.', 'heave-invoice-manager-for-pennylane' ),
				'choosePeriod'       => __( 'Choose a period.', 'heave-invoice-manager-for-pennylane' ),
				'safetyStop'         => __( 'Safety stop (period too long).', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: number of invoices read so far. */
				'readingInvoices'    => __( 'Reading Pennylane invoices… %s', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: number of orders left to check. */
				'checkingOrders'     => __( 'Checking orders one by one… %s', 'heave-invoice-manager-for-pennylane' ),
				'checkInterrupted'   => __( 'check interrupted, run “Analyze” again.', 'heave-invoice-manager-for-pennylane' ),
				'colOrder'           => __( 'Order', 'heave-invoice-manager-for-pennylane' ),
				'colDate'            => __( 'Date', 'heave-invoice-manager-for-pennylane' ),
				'colWc'              => __( 'WooCommerce status', 'heave-invoice-manager-for-pennylane' ),
				'colCustomer'        => __( 'Customer', 'heave-invoice-manager-for-pennylane' ),
				'colTotal'           => __( 'Total', 'heave-invoice-manager-for-pennylane' ),
				'colInvoice'         => __( 'Pennylane invoice', 'heave-invoice-manager-for-pennylane' ),
				'colLink'            => __( 'Link', 'heave-invoice-manager-for-pennylane' ),
				'notPaid'            => __( 'not paid', 'heave-invoice-manager-for-pennylane' ),
				'stAbsent'           => __( 'No invoice', 'heave-invoice-manager-for-pennylane' ),
				'stAbsentUnpaid'     => __( 'No invoice (expected: not paid)', 'heave-invoice-manager-for-pennylane' ),
				'stNoref'            => __( 'Reference not found (meta key?)', 'heave-invoice-manager-for-pennylane' ),
				'stDraft'            => __( 'Draft', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: date. */
				'datedOn'            => __( 'dated %s', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: draft amount. */
				'draftMismatch'      => __( '%s ≠ order total', 'heave-invoice-manager-for-pennylane' ),
				'stFinalized'        => __( 'Finalized — awaiting payment', 'heave-invoice-manager-for-pennylane' ),
				'stPartial'          => __( 'Partially paid', 'heave-invoice-manager-for-pennylane' ),
				'stPaid'             => __( 'Paid', 'heave-invoice-manager-for-pennylane' ),
				'stCancelled'        => __( 'Cancelled in Pennylane', 'heave-invoice-manager-for-pennylane' ),
				'linked'             => __( 'linked', 'heave-invoice-manager-for-pennylane' ),
				'btnFinalize'        => __( 'Finalize + link', 'heave-invoice-manager-for-pennylane' ),
				'btnFetch'           => __( 'Link', 'heave-invoice-manager-for-pennylane' ),
				'btnCreate'          => __( 'Create (draft)', 'heave-invoice-manager-for-pennylane' ),
				'finalizeBlocked'    => __( 'Finalization blocked: order not paid', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: number of invoices. */
				'btnLinkAll'         => __( 'Link all (%s)', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: number of drafts. */
				'btnFinalizeAll'     => __( 'Finalize drafts (%s)', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: number of orders. */
				'btnCreateAll'       => __( 'Create drafts (%s)', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: number of orders. */
				'confirmCreateAll'   => __( 'Create DRAFT invoices in Pennylane for %s paid order(s) without invoice? They are created one by one; each draft stays to be reviewed, then finalized.', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: number of drafts. */
				'skippedDrafts'      => __( '%s draft(s) left out of the batch (different or unknown amount): finalize them one by one.', 'heave-invoice-manager-for-pennylane' ),
				'tilesOrders'        => __( 'Orders', 'heave-invoice-manager-for-pennylane' ),
				'tilesNoInvoice'     => __( 'Paid without invoice', 'heave-invoice-manager-for-pennylane' ),
				'tilesDrafts'        => __( 'Drafts', 'heave-invoice-manager-for-pennylane' ),
				'tilesToLink'        => __( 'To link', 'heave-invoice-manager-for-pennylane' ),
				'tilesPaid'          => __( 'Paid in Pennylane', 'heave-invoice-manager-for-pennylane' ),
				'tilesNoRef'         => __( 'Without reference', 'heave-invoice-manager-for-pennylane' ),
				/* translators: 1: order number, 2: order total. */
				'confirmCreate'      => __( 'Create a DRAFT invoice in Pennylane for order #%1$s (%2$s)?', 'heave-invoice-manager-for-pennylane' ),
				'createDetails'      => __( 'The customer is found by email (or created); lines are the items, shipping and fees with their VAT. Review the draft in Pennylane, then finalize it here.', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: order number. */
				'confirmFinalize'    => __( 'Finalize the invoice of order #%s in Pennylane?', 'heave-invoice-manager-for-pennylane' ),
				/* translators: 1: draft amount, 2: order total. */
				'draftVsOrder'       => __( 'Draft: %1$s — order: %2$s', 'heave-invoice-manager-for-pennylane' ),
				/* translators: 1: draft date, 2: today. */
				'redate'             => __( 'Draft dated %1$s: its date will be moved to %2$s.', 'heave-invoice-manager-for-pennylane' ),
				'mismatchWarn'       => __( '⚠ The draft amount does not match the order total.', 'heave-invoice-manager-for-pennylane' ),
				'irreversible'       => __( 'IRREVERSIBLE: the invoice gets its final number and can no longer be edited. Recording the payment stays to be done in Pennylane.', 'heave-invoice-manager-for-pennylane' ),
				/* translators: %s: number of orders. */
				'confirmFinalizeAll' => __( 'Finalize in Pennylane the drafts of %s paid order(s) (amounts checked identical)?', 'heave-invoice-manager-for-pennylane' ),
				/* translators: 1: number of drafts, 2: today. */
				'redateAll'          => __( '%1$s draft(s) dated before today will be dated %2$s.', 'heave-invoice-manager-for-pennylane' ),
			),
		);
	}

	/**
	 * @return array<string,string>
	 */
	private function tools_strings(): array {
		return array(
			'rangeStart'      => __( 'Starting…', 'heave-invoice-manager-for-pennylane' ),
			'safetyStop'      => __( 'Safety stop (too many pages).', 'heave-invoice-manager-for-pennylane' ),
			/* translators: 1: page, 2: invoices processed, 3: matched, 4: newly linked. */
			'rangeProgress'   => __( 'Page %1$s — %2$s invoices processed, %3$s matched (%4$s new)…', 'heave-invoice-manager-for-pennylane' ),
			/* translators: 1: invoices examined, 2: matched, 3: newly linked. */
			'rangeDone'       => __( '✓ Done: %1$s invoices examined, %2$s matched to an order (%3$s new).', 'heave-invoice-manager-for-pennylane' ),
			/* translators: %s: order ID. */
			'diagOrder'       => __( 'Order #%s', 'heave-invoice-manager-for-pennylane' ),
			'diagNumber'      => __( 'displayed number:', 'heave-invoice-manager-for-pennylane' ),
			'diagKey'         => __( 'Configured key:', 'heave-invoice-manager-for-pennylane' ),
			'empty'           => __( '(empty)', 'heave-invoice-manager-for-pennylane' ),
			'colKey'          => __( 'Meta key', 'heave-invoice-manager-for-pennylane' ),
			'colValue'        => __( 'Value', 'heave-invoice-manager-for-pennylane' ),
			'folderPresent'   => __( 'Folder present', 'heave-invoice-manager-for-pennylane' ),
			/* translators: %s: number of files. */
			'pdfCount'        => __( '%s PDF file(s)', 'heave-invoice-manager-for-pennylane' ),
			'htaccessOk'      => __( '.htaccess protection present (Apache covered)', 'heave-invoice-manager-for-pennylane' ),
			'htaccessMissing' => __( '.htaccess MISSING — on Apache the PDFs could be reached by URL. Check the permissions of uploads/pennylane-invoices/, then run this check again.', 'heave-invoice-manager-for-pennylane' ),
			'indexFile'       => __( 'index.html present', 'heave-invoice-manager-for-pennylane' ),
			/* translators: 1: number of files, 2: file names. */
			'unexpected'      => __( '%1$s UNEXPECTED file(s): %2$s', 'heave-invoice-manager-for-pennylane' ),
			'noUnexpected'    => __( 'No unexpected file (PDF only)', 'heave-invoice-manager-for-pennylane' ),
		);
	}
}
