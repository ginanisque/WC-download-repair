<?php
/**
 * Plugin Name: Ginani WooCommerce Download Permission Repair
 * Plugin URI: https://ginani.net
 * Description: Admin-only WooCommerce repair tool that scans completed orders and restores missing customer permissions and synchronizes customer permissions with current product files.
 * Version: 1.4.3
 * Author: Ginani
 * Author URI: https://ginani.net
 * License: GPL-2.0-or-later
 * Text Domain: ginani-wc-download-permission-repair
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * WC tested up to: 9.9
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Ginani_WC_Download_Permission_Repair' ) ) {

	final class Ginani_WC_Download_Permission_Repair {

		const VERSION       = '1.4.3';
		const NONCE_ACTION  = 'ginani_repair_wc_downloads';
		const AJAX_ACTION   = 'ginani_repair_wc_downloads';
		const BATCH_SIZE    = 25;
		const MENU_SLUG     = 'ginani-repair-wc-downloads';
		const LOG_SOURCE    = 'ginani-download-repair';
		const REPLACEMENT_META = '_ginani_download_replacements';

		private static $previous_files = [];

		const ASSET_HANDLE  = 'ginani-repair-wc-downloads';

		// -------------------------------------------------------------------------
		// Bootstrap
		// -------------------------------------------------------------------------

		public static function init() {
			add_action( 'before_woocommerce_init',   [ __CLASS__, 'declare_hpos_compatibility' ] );
			add_filter( 'pre_option_woocommerce_downloads_grant_access_after_payment', [ __CLASS__, 'require_completion_for_automatic_grants' ] );
			add_filter( 'woocommerce_downloadable_file_permission', [ __CLASS__, 'make_completed_download_permanent' ], PHP_INT_MAX, 3 );
			add_filter( 'woocommerce_order_is_download_permitted', [ __CLASS__, 'require_completed_order' ], PHP_INT_MAX, 2 );
			add_action( 'woocommerce_before_product_object_save', [ __CLASS__, 'remember_product_files' ] );
			add_action( 'woocommerce_after_product_object_save', [ __CLASS__, 'record_product_replacements' ] );
			add_action( 'admin_menu',                [ __CLASS__, 'add_admin_page' ] );
			add_action( 'admin_enqueue_scripts',     [ __CLASS__, 'enqueue_assets' ] );
			add_action( 'wp_ajax_' . self::AJAX_ACTION, [ __CLASS__, 'ajax_repair_downloads' ] );
			add_filter(
				'plugin_action_links_' . plugin_basename( __FILE__ ),
				[ __CLASS__, 'plugin_action_links' ]
			);
		}

		public static function require_completion_for_automatic_grants() {
			return 'no';
		}

		public static function make_completed_download_permanent( $permission, $product, $order ) {
			if ( $permission instanceof WC_Customer_Download && $order instanceof WC_Order && $order->has_status( 'completed' ) ) {
				$permission->set_access_expires( null );
			}
			return $permission;
		}

		public static function require_completed_order( $permitted, WC_Order $order ) {
			return $permitted && $order->has_status( 'completed' );
		}

		public static function declare_hpos_compatibility() {
			if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
					'custom_order_tables',
					__FILE__,
					true
				);
			}
		}

		// -------------------------------------------------------------------------
		// Admin menu & assets
		// -------------------------------------------------------------------------

		public static function plugin_action_links( $links ) {
			if ( current_user_can( 'manage_woocommerce' ) ) {
				$url = admin_url( 'tools.php?page=' . self::MENU_SLUG );
				array_unshift(
					$links,
					'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open Repair Tool', 'ginani-wc-download-permission-repair' ) . '</a>'
				);
			}

			return $links;
		}

		public static function add_admin_page() {
			add_management_page(
				esc_html__( 'Repair WooCommerce Downloads', 'ginani-wc-download-permission-repair' ),
				esc_html__( 'Repair WC Downloads', 'ginani-wc-download-permission-repair' ),
				'manage_woocommerce',
				self::MENU_SLUG,
				[ __CLASS__, 'render_admin_page' ]
			);
		}

		public static function enqueue_assets( $hook ) {
			if ( 'tools_page_' . self::MENU_SLUG !== $hook ) {
				return;
			}

			// Inline-only style: no external file, registered so wp_add_inline_style works.
			wp_register_style( self::ASSET_HANDLE, false, [], self::VERSION );
			wp_enqueue_style( self::ASSET_HANDLE );
			wp_add_inline_style( self::ASSET_HANDLE, self::get_inline_css() );

			// Inline-only script depending on jQuery (always present in WP admin).
			wp_register_script( self::ASSET_HANDLE, false, [ 'jquery' ], self::VERSION, true );
			wp_enqueue_script( self::ASSET_HANDLE );

			// Pass PHP values into JS (runs before the inline script below).
			wp_localize_script(
				self::ASSET_HANDLE,
				'ginaniRepair',
				[
					'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
					'nonce'     => wp_create_nonce( self::NONCE_ACTION ),
					'action'    => self::AJAX_ACTION,
					'batchSize' => self::BATCH_SIZE,
					'i18n'      => [
						'alreadyRunning' => __( 'A repair is already running.', 'ginani-wc-download-permission-repair' ),
						'starting'       => __( 'Starting repair...', 'ginani-wc-download-permission-repair' ),
						'modeDryRun'     => __( 'Mode: DRY RUN. No changes will be made.', 'ginani-wc-download-permission-repair' ),
						'modeLive'       => __( 'Mode: LIVE REPAIR. Applying changes for the selected repair options.', 'ginani-wc-download-permission-repair' ),
						'statusLine'     => __( 'Checking completed orders against WooCommerce download rules.', 'ginani-wc-download-permission-repair' ),
						/* translators: %d: batch size */
						'batchSizeLine'  => sprintf( __( 'Batch size: %d orders.', 'ginani-wc-download-permission-repair' ), self::BATCH_SIZE ),
						'abortPending'   => __( 'Stop requested — waiting for current batch to finish...', 'ginani-wc-download-permission-repair' ),
						'aborted'        => __( 'Repair stopped by user.', 'ginani-wc-download-permission-repair' ),
						'finished'       => __( 'Finished.', 'ginani-wc-download-permission-repair' ),
						'separator'      => '----------------------------------------',
						'totalOrders'    => __( 'Total orders scanned:', 'ginani-wc-download-permission-repair' ),
						'totalChecked'   => __( 'Total downloads checked:', 'ginani-wc-download-permission-repair' ),
						'existing'       => __( 'Existing permissions found:', 'ginani-wc-download-permission-repair' ),
						'missing'        => __( 'Missing permissions found:', 'ginani-wc-download-permission-repair' ),
						'created'        => __( 'Permissions created:', 'ginani-wc-download-permission-repair' ),
						'skipped'        => __( 'Skipped items:', 'ginani-wc-download-permission-repair' ),
						'errors'         => __( 'Errors:', 'ginani-wc-download-permission-repair' ),
						'unusableFiles' => __( 'Unusable file references:', 'ginani-wc-download-permission-repair' ),
						'unverifiedFiles' => __( 'File references requiring a delivery test:', 'ginani-wc-download-permission-repair' ),
						'missingBillingEmail' => __( 'Orders skipped because a valid billing email is missing:', 'ginani-wc-download-permission-repair' ),
						'blockedOrders' => __( 'Orders blocked by WooCommerce download rules:', 'ginani-wc-download-permission-repair' ),
						'updatedCustomers' => __( 'Permission customer details corrected (planned in dry run):', 'ginani-wc-download-permission-repair' ),
						'clearedExpiries' => __( 'Expiry dates cleared (planned in dry run):', 'ginani-wc-download-permission-repair' ),
						'availableProducts' => __( 'Products with verified local download files:', 'ginani-wc-download-permission-repair' ),
						'projectedAccess' => __( 'Order-file grants projected to be usable:', 'ginani-wc-download-permission-repair' ),
						'confirmedAccess' => __( 'Usable order-file grants:', 'ginani-wc-download-permission-repair' ),
						'blockedAccess' => __( 'Order-file grants requiring review:', 'ginani-wc-download-permission-repair' ),
						'noAvailableProducts' => __( 'No local product files were verified in this run.', 'ginani-wc-download-permission-repair' ),
						'obsoletePermissions' => __( 'Historical permissions retained for review:', 'ginani-wc-download-permission-repair' ),
						'migratedPermissions' => __( 'Permissions carried over (planned in dry run):', 'ginani-wc-download-permission-repair' ),
						'unknownError'   => __( 'Unknown error.', 'ginani-wc-download-permission-repair' ),
						'ajaxFailed'     => __( 'AJAX request failed.', 'ginani-wc-download-permission-repair' ),
						'noResponse'     => __( 'No response text.', 'ginani-wc-download-permission-repair' ),
					],
				]
			);

			wp_add_inline_script( self::ASSET_HANDLE, self::get_inline_js() );
		}

		private static function get_inline_css() {
			return '
				#ginani-repair-wrap .ginani-card {
					background: #fff;
					border: 1px solid #ccd0d4;
					padding: 16px 20px;
					max-width: 820px;
					margin-top: 20px;
					box-shadow: 0 1px 1px rgba(0,0,0,.04);
				}
				#ginani-repair-wrap .ginani-card h2 { margin-top: 0; }
				#ginani-repair-wrap .ginani-actions { display: flex; gap: 8px; align-items: center; margin-top: 16px; }
				#ginani_repair_log {
					background: #111;
					color: #0f0;
					padding: 16px;
					min-height: 260px;
					max-width: 980px;
					overflow: auto;
					white-space: pre-wrap;
					font-family: monospace;
					font-size: 13px;
					line-height: 1.5;
				}
			';
		}

		private static function get_inline_js() {
			// Nowdoc (single-quoted) so PHP never interpolates the JS source.
			// Closing marker must sit at column 0 (PHP heredoc rule).
			return <<<'JS'
(function ($) {
	'use strict';

	const cfg = window.ginaniRepair;
	let page           = 1;
	let running        = false;
	let abortRequested = false;
	let totals         = {};
	const availableProducts = new Map();

	function resetTotals() {
		totals = {
			scanned_orders:       0,
			checked_downloads:    0,
			existing_permissions: 0,
			missing_permissions:  0,
			created_permissions:  0,
			skipped_items:        0,
			obsolete_permissions: 0,
			migrated_permissions:  0,
			usable_grants:        0,
			blocked_grants:       0,
			unusable_files:       0,
			unverified_files:     0,
			blocked_orders:       0,
			missing_billing_email: 0,
			cleared_expiries:      0,
			updated_customers:    0,
			errors:               0
		};
	}

	function log(msg) {
		const $box = $('#ginani_repair_log');
		$box[0].appendChild(document.createTextNode(msg + "\n"));
		$box[0].scrollTop = $box[0].scrollHeight;
	}

	function setRunning(state) {
		running = state;
		$('#ginani_start_repair').prop('disabled', state);
		$('#ginani_stop_repair').prop('disabled', !state);
		$('#ginani-repair-wrap .form-table :input').prop('disabled', state);
		if (!state) {
			abortRequested = false;
		}
	}

	function startRepair() {
		if (running) {
			log(cfg.i18n.alreadyRunning);
			return;
		}

		page           = 1;
		abortRequested = false;
		resetTotals();
		availableProducts.clear();
		$('#ginani_repair_log').text('');
		setRunning(true);

		const dryRun = $('#ginani_dry_run').is(':checked');
		log(cfg.i18n.starting);
		log(dryRun ? cfg.i18n.modeDryRun : cfg.i18n.modeLive);
		log(cfg.i18n.statusLine);
		log(cfg.i18n.batchSizeLine);
		log(cfg.i18n.separator);

		processBatch();
	}

	function stopRepair() {
		if (!running) return;
		abortRequested = true;
		log(cfg.i18n.abortPending);
	}

	function processBatch() {
		if (abortRequested) {
			log(cfg.i18n.separator);
			log(cfg.i18n.aborted);
			setRunning(false);
			return;
		}

		$.post(cfg.ajaxUrl, {
			action:             cfg.action,
			nonce:              cfg.nonce,
			page:               page,
			product_id:         $('#ginani_product_id').val(),
			date_from:          $('#ginani_date_from').val(),
			date_to:            $('#ginani_date_to').val(),
			dry_run:            $('#ginani_dry_run').is(':checked') ? 1 : 0,
			sync_current_files: $('#ginani_sync_current_files').is(':checked') ? 1 : 0
		})
		.done(function (response) {
			if (!response || !response.success) {
				log('ERROR: ' + (response && response.data && response.data.message
					? response.data.message
					: cfg.i18n.unknownError));
				setRunning(false);
				return;
			}

			const d = response.data;

			totals.scanned_orders       += d.scanned_orders;
			totals.checked_downloads    += d.checked_downloads;
			totals.existing_permissions += d.existing_permissions;
			totals.missing_permissions  += d.missing_permissions;
			totals.created_permissions  += d.created_permissions;
			totals.skipped_items        += d.skipped_items;
			totals.obsolete_permissions += d.obsolete_permissions;
			totals.migrated_permissions  += d.migrated_permissions;
			totals.errors               += d.errors;
			totals.usable_grants        += d.usable_grants;
			totals.blocked_grants       += d.blocked_grants;
			totals.unusable_files       += d.unusable_files;
			totals.unverified_files     += d.unverified_files;
			totals.blocked_orders       += d.blocked_orders;
			totals.missing_billing_email += d.missing_billing_email;
			totals.cleared_expiries      += d.cleared_expiries;
			totals.updated_customers    += d.updated_customers;
			d.file_issues.forEach(issue => log(issue));
			Object.values(d.available_products).forEach(product => availableProducts.set(product.id, product));

			log(
				'Batch '      + page +
				' | Orders: ' + d.scanned_orders +
				' | Checked: '  + d.checked_downloads +
				' | Existing: ' + d.existing_permissions +
				' | Missing: '  + d.missing_permissions +
				' | Created: '  + d.created_permissions +
				' | Skipped: '  + d.skipped_items +
				' | Errors: '   + d.errors
			);

			if (d.done || abortRequested) {
				log(cfg.i18n.separator);
				log(abortRequested ? cfg.i18n.aborted : cfg.i18n.finished);
				log(cfg.i18n.totalOrders  + ' ' + totals.scanned_orders);
				log(cfg.i18n.totalChecked + ' ' + totals.checked_downloads);
				log(cfg.i18n.existing     + ' ' + totals.existing_permissions);
				log(cfg.i18n.missing      + ' ' + totals.missing_permissions);
				log(cfg.i18n.created      + ' ' + totals.created_permissions);
				log(cfg.i18n.skipped      + ' ' + totals.skipped_items);
				log(cfg.i18n.obsoletePermissions + ' ' + totals.obsolete_permissions);
				log(cfg.i18n.migratedPermissions + ' ' + totals.migrated_permissions);
				log(($('#ginani_dry_run').is(':checked') ? cfg.i18n.projectedAccess : cfg.i18n.confirmedAccess) + ' ' + totals.usable_grants);
				log(cfg.i18n.blockedAccess + ' ' + totals.blocked_grants);
				log(cfg.i18n.unusableFiles + ' ' + totals.unusable_files);
				log(cfg.i18n.unverifiedFiles + ' ' + totals.unverified_files);
				log(cfg.i18n.missingBillingEmail + ' ' + totals.missing_billing_email);
				log(cfg.i18n.blockedOrders + ' ' + totals.blocked_orders);
				log(cfg.i18n.updatedCustomers + ' ' + totals.updated_customers);
				log(cfg.i18n.clearedExpiries + ' ' + totals.cleared_expiries);
				log(cfg.i18n.errors       + ' ' + totals.errors);
				log(cfg.i18n.separator);
				log(availableProducts.size ? cfg.i18n.availableProducts : cfg.i18n.noAvailableProducts);
				availableProducts.forEach(product => log('#' + product.id + ' ' + product.name + ' (' + product.verified + '/' + product.configured + ')'));
				setRunning(false);
				return;
			}

			page++;
			// Brief yield so the browser can repaint the log between batches.
			setTimeout(processBatch, 200);
		})
		.fail(function (xhr) {
			log(cfg.i18n.ajaxFailed);
			log(xhr.responseText || cfg.i18n.noResponse);
			setRunning(false);
		});
	}

	$(function () {
		$('#ginani_start_repair').on('click', function (e) {
			e.preventDefault();
			startRepair();
		});

		$('#ginani_stop_repair').on('click', function (e) {
			e.preventDefault();
			stopRepair();
		});

		$('#ginani_clear_log').on('click', function (e) {
			e.preventDefault();
			if (!running) {
				$('#ginani_repair_log').text('');
			}
		});
	});
})(jQuery);
JS;
		}

		// -------------------------------------------------------------------------
		// Admin page HTML
		// -------------------------------------------------------------------------

		public static function render_admin_page() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You do not have permission to access this page.', 'ginani-wc-download-permission-repair' ) );
			}

			if ( ! class_exists( 'WooCommerce' ) ) {
				?>
				<div class="wrap">
					<h1><?php esc_html_e( 'Repair WooCommerce Downloads', 'ginani-wc-download-permission-repair' ); ?></h1>
					<p><?php esc_html_e( 'WooCommerce is not active.', 'ginani-wc-download-permission-repair' ); ?></p>
				</div>
				<?php
				return;
			}
			?>
			<div id="ginani-repair-wrap" class="wrap">
				<h1><?php esc_html_e( 'Repair WooCommerce Download Permissions', 'ginani-wc-download-permission-repair' ); ?></h1>

				<p>
					<?php esc_html_e( 'This admin-only tool scans completed orders and adds missing download permissions. It does not delete existing permissions.', 'ginani-wc-download-permission-repair' ); ?>
				</p>

				<div class="notice notice-warning inline">
					<p>
						<strong><?php esc_html_e( 'Important:', 'ginani-wc-download-permission-repair' ); ?></strong>
						<?php esc_html_e( 'Back up your database before running a live repair. Run a dry run first.', 'ginani-wc-download-permission-repair' ); ?>
					</p>
				</div>

				<div class="ginani-card">
					<h2><?php esc_html_e( 'Repair Settings', 'ginani-wc-download-permission-repair' ); ?></h2>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="ginani_product_id"><?php esc_html_e( 'Product ID', 'ginani-wc-download-permission-repair' ); ?></label>
							</th>
							<td>
								<input type="number" id="ginani_product_id" value="" min="1" style="width:180px;">
								<p class="description">
									<?php esc_html_e( 'Optional. Enter the affected product ID to repair only that product. Leave blank to scan all downloadable products in completed orders.', 'ginani-wc-download-permission-repair' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="ginani_date_from"><?php esc_html_e( 'From date', 'ginani-wc-download-permission-repair' ); ?></label>
							</th>
							<td>
								<input type="date" id="ginani_date_from" value="">
								<p class="description">
									<?php esc_html_e( 'Optional. Check only orders created on or after this date.', 'ginani-wc-download-permission-repair' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="ginani_date_to"><?php esc_html_e( 'To date', 'ginani-wc-download-permission-repair' ); ?></label>
							</th>
							<td>
								<input type="date" id="ginani_date_to" value="">
								<p class="description">
									<?php esc_html_e( 'Optional. Check only orders created on or before this date.', 'ginani-wc-download-permission-repair' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row"><?php esc_html_e( 'Mode', 'ginani-wc-download-permission-repair' ); ?></th>
							<td>
								<label>
									<input type="checkbox" id="ginani_dry_run" checked>
									<?php esc_html_e( 'Dry run only. Do not make changes.', 'ginani-wc-download-permission-repair' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'Run this first. If the result looks right, untick it and run the repair again.', 'ginani-wc-download-permission-repair' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row"><?php esc_html_e( 'Bulk regeneration', 'ginani-wc-download-permission-repair' ); ?></th>
							<td>
								<label>
									<input type="checkbox" id="ginani_sync_current_files">
									<?php esc_html_e( 'Sync older orders with the current product files', 'ginani-wc-download-permission-repair' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Enter the affected product or variation ID. Sync carries over existing permissions when a replacement was recorded. Unmatched historical permissions and files still listed on the product are kept.', 'ginani-wc-download-permission-repair' ); ?></p>
							</td>
						</tr>
					</table>

					<div class="ginani-actions">
						<button class="button button-primary" id="ginani_start_repair">
							<?php esc_html_e( 'Start Repair', 'ginani-wc-download-permission-repair' ); ?>
						</button>
						<button class="button button-secondary" id="ginani_stop_repair" disabled>
							<?php esc_html_e( 'Stop', 'ginani-wc-download-permission-repair' ); ?>
						</button>
						<button class="button" id="ginani_clear_log">
							<?php esc_html_e( 'Clear Log', 'ginani-wc-download-permission-repair' ); ?>
						</button>
					</div>
				</div>

				<h2><?php esc_html_e( 'Progress', 'ginani-wc-download-permission-repair' ); ?></h2>
				<pre id="ginani_repair_log"></pre>
			</div>
			<?php
		}

		// -------------------------------------------------------------------------
		// AJAX handler
		// -------------------------------------------------------------------------

		public static function ajax_repair_downloads() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_send_json_error( [ 'message' => 'Permission denied.' ] );
			}

			check_ajax_referer( self::NONCE_ACTION, 'nonce' );

			if ( ! class_exists( 'WooCommerce' ) ) {
				wp_send_json_error( [ 'message' => 'WooCommerce is not active.' ] );
			}

			$page               = isset( $_POST['page'] )       ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;
			$product_id_filter  = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) )     : 0;
			$date_from          = isset( $_POST['date_from'] )  ? sanitize_text_field( wp_unslash( $_POST['date_from'] ) ) : '';
			$date_to            = isset( $_POST['date_to'] )    ? sanitize_text_field( wp_unslash( $_POST['date_to'] ) )   : '';
			$dry_run            = ( $_POST['dry_run'] ?? '' ) !== '0';
			$sync_current_files = ! empty( $_POST['sync_current_files'] );
			if ( $sync_current_files && ( ! $product_id_filter || ! current_user_can( 'edit_post', $product_id_filter ) || ! wc_get_product( $product_id_filter ) ) ) {
				wp_send_json_error( [ 'message' => __( 'Enter the ID of the product or variation you can edit to run bulk regeneration.', 'ginani-wc-download-permission-repair' ) ] );
			}

			$args = [
				'status'   => [ 'completed' ],
				'limit'    => self::BATCH_SIZE,
				'paged'    => $page,
				'paginate' => true,
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'type'     => 'shop_order',
			];

			$date_created = self::build_date_created_query( $date_from, $date_to );
			if ( is_wp_error( $date_created ) ) {
				wp_send_json_error( [ 'message' => $date_created->get_error_message() ] );
			}
			if ( $date_created ) {
				$args['date_created'] = $date_created;
			}

			$result    = wc_get_orders( $args );
			$orders    = [];
			$max_pages = 1;

			if ( is_object( $result ) && isset( $result->orders ) ) {
				$orders    = $result->orders;
				$max_pages = isset( $result->max_num_pages ) ? max( 1, absint( $result->max_num_pages ) ) : 1;
			} elseif ( is_array( $result ) ) {
				$orders = $result;
			}

			$stats = [
				'scanned_orders'       => 0,
				'checked_downloads'    => 0,
				'existing_permissions' => 0,
				'missing_permissions'  => 0,
				'created_permissions'  => 0,
				'skipped_items'        => 0,
				'obsolete_permissions' => 0,
				'migrated_permissions'  => 0,
				'usable_grants'        => 0,
				'blocked_grants'       => 0,
				'unusable_files'       => 0,
				'unverified_files'     => 0,
				'blocked_orders'       => 0,
				'missing_billing_email' => 0,
				'cleared_expiries'     => 0,
				'updated_customers'   => 0,
				'file_issues'          => [],
				'available_products'  => [],
				'errors'               => 0,
				'done'                 => false,
			];

			if ( empty( $orders ) ) {
				$stats['done'] = true;
				wp_send_json_success( $stats );
			}

			$file_checks = [];
			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}

				$stats['scanned_orders']++;
				if ( ! $order->is_download_permitted() ) {
					$stats['blocked_orders']++;
					continue;
				}

				$purchased = [];
				foreach ( $order->get_items( 'line_item' ) as $item ) {
					$quantity = (int) $item->get_quantity();
					$product = $item->get_product();
					if ( ! $product instanceof WC_Product || $quantity <= 0 ) {
						$stats['skipped_items']++;
						continue;
					}
					if ( $product_id_filter && ! self::product_matches_filter( $product, $product_id_filter ) ) {
						continue;
					}

					$product_id = $product->get_id();
					$purchased[ $product_id ]['product'] = $product;
					$purchased[ $product_id ]['quantity'] = ( $purchased[ $product_id ]['quantity'] ?? 0 ) + $quantity;
				}

				$missing_email = ! is_email( $order->get_billing_email() );
				$reported_missing_email = false;
				foreach ( $purchased as $product_id => $purchase ) {
					$product = $purchase['product'];
					if ( ! $product->is_downloadable() ) {
						$stats['skipped_items']++;
						continue;
					}

					if ( ! isset( $file_checks[ $product_id ] ) ) {
						$file_checks[ $product_id ] = self::check_product_files( $product, $stats['file_issues'] );
						$counts = array_count_values( $file_checks[ $product_id ] );
						if ( ! empty( $counts['usable'] ) ) {
							$stats['available_products'][] = [
								'id'         => $product_id,
								'name'       => $product->get_name(),
								'verified'   => $counts['usable'],
								'configured' => count( $file_checks[ $product_id ] ),
							];
						}
					}

					if ( ! $file_checks[ $product_id ] ) {
						$stats['skipped_items']++;
						continue;
					}

					if ( $missing_email ) {
						if ( ! $reported_missing_email ) {
							$stats['missing_billing_email']++;
							$stats['file_issues'][] = sprintf( __( 'Order #%s: add the verified billing email before repairing its download permissions.', 'ginani-wc-download-permission-repair' ), $order->get_order_number() );
							$reported_missing_email = true;
						}
						continue;
					}

					if ( $sync_current_files && ! current_user_can( 'edit_post', $product_id ) ) {
						$stats['skipped_items']++;
						continue;
					}
					self::repair_order_downloads( $order, $product, $file_checks[ $product_id ], $purchase['quantity'], $sync_current_files, $dry_run, $stats );
				}
			}

			$stats['done'] = $page >= $max_pages;
			wp_send_json_success( $stats );
		}

		// -------------------------------------------------------------------------
		// Query helpers
		// -------------------------------------------------------------------------

		private static function build_date_created_query( $date_from, $date_to ) {
			$dates = [];
			foreach ( [ 'from' => $date_from, 'to' => $date_to ] as $edge => $value ) {
				if ( '' === $value ) {
					continue;
				}
				$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );
				if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
					return new WP_Error( 'invalid_date', __( 'Enter a valid order date.', 'ginani-wc-download-permission-repair' ) );
				}
				$dates[ $edge ] = ( 'to' === $edge ? $date->setTime( 23, 59, 59 ) : $date )->getTimestamp();
			}

			if ( isset( $dates['from'], $dates['to'] ) ) {
				if ( $dates['from'] > $dates['to'] ) {
					return new WP_Error( 'invalid_range', __( 'The start date must be on or before the end date.', 'ginani-wc-download-permission-repair' ) );
				}
				return $dates['from'] . '...' . $dates['to'];
			}
			if ( isset( $dates['from'] ) ) {
				return '>=' . $dates['from'];
			}
			return isset( $dates['to'] ) ? '<=' . $dates['to'] : '';
		}

		// -------------------------------------------------------------------------
		// Product resolution
		// -------------------------------------------------------------------------

		private static function product_matches_filter( WC_Product $product, $product_id_filter ) {
			if ( ! $product_id_filter ) {
				return true;
			}

			if ( absint( $product->get_id() ) === absint( $product_id_filter ) ) {
				return true;
			}

			if ( $product->is_type( 'variation' ) && absint( $product->get_parent_id() ) === absint( $product_id_filter ) ) {
				return true;
			}

			return false;
		}

		// -------------------------------------------------------------------------
		// Permission creation
		// -------------------------------------------------------------------------

		public static function remember_product_files( WC_Product $product ) {
			if ( $product->get_id() && array_key_exists( 'downloads', $product->get_changes() ) ) {
				self::$previous_files[ $product->get_id() ] = (array) get_post_meta( $product->get_id(), '_downloadable_files', true );
			}
		}

		public static function record_product_replacements( WC_Product $product ) {
			$product_id = $product->get_id();
			if ( ! isset( self::$previous_files[ $product_id ] ) ) {
				return;
			}

			$previous = self::$previous_files[ $product_id ];
			unset( self::$previous_files[ $product_id ] );
			$current = (array) get_post_meta( $product_id, '_downloadable_files', true );
			$removed = array_diff_key( $previous, $current );
			$added = array_diff_key( $current, $previous );
			if ( ! $removed || ! $added ) {
				return;
			}

			$group_by_name = static function ( array $files ) {
				$groups = [];
				foreach ( $files as $id => $file ) {
					$name = trim( $file['name'] ?? '' );
					if ( '' !== $name ) {
						$groups[ $name ][] = $id;
					}
				}
				return $groups;
			};
			$before = $group_by_name( $previous );
			$after = $group_by_name( $current );
			$replacements = (array) get_post_meta( $product_id, self::REPLACEMENT_META, true );
			$original = $replacements;
			foreach ( $before as $name => $old_ids ) {
				$new_ids = $after[ $name ] ?? [];
				if ( 1 !== count( $old_ids ) || 1 !== count( $new_ids ) ) {
					continue;
				}
				$old_id = $old_ids[0];
				$new_id = $new_ids[0];
				if ( ! isset( $removed[ $old_id ], $added[ $new_id ] ) ) {
					continue;
				}
				foreach ( $replacements as $ancestor => $target ) {
					if ( $target === $old_id ) {
						$replacements[ $ancestor ] = $new_id;
					}
				}
				$replacements[ $old_id ] = $new_id;
				unset( $replacements[ $new_id ] );
			}
			if ( $original !== $replacements ) {
				update_post_meta( $product_id, self::REPLACEMENT_META, wp_slash( $replacements ) );
			}
		}

		private static function repair_order_downloads( WC_Order $order, WC_Product $product, array $files, $quantity, $sync_current_files, $dry_run, array &$stats ) {
			$permissions = WC_Data_Store::load( 'customer-download' )->get_downloads(
				[
					'order_id'   => $order->get_id(),
					'product_id' => $product->get_id(),
				]
			);
			$current = [];
			$predecessors = [];
			$obsolete = [];
			$replacements = (array) get_post_meta( $product->get_id(), self::REPLACEMENT_META, true );
			foreach ( $permissions as $permission ) {
				$id = $permission->get_download_id();
				if ( isset( $files[ $id ] ) ) {
					$current[ $id ][] = $permission;
					continue;
				}
				$obsolete[ $permission->get_id() ] = $permission;
				if ( isset( $replacements[ $id ], $files[ $replacements[ $id ] ] ) ) {
					$predecessors[ $replacements[ $id ] ][] = $permission;
				}
			}

			// Snapshot the existence of historical grants. A partially successful sync
			// must not make another file eligible for a fresh limit in this request.
			$has_history = (bool) $obsolete;
			foreach ( $files as $id => $state ) {
				$stats['checked_downloads']++;
				if ( 'unusable' === $state ) {
					$stats['unusable_files']++;
					self::report_blocked_grant( $order, $product, $id, __( 'The configured file is unusable.', 'ginani-wc-download-permission-repair' ), $stats );
					continue;
				}

				$delivery_unverified = 'unverified' === $state;
				if ( $delivery_unverified ) {
					$stats['unverified_files']++;
					if ( ! isset( $current[ $id ] ) ) {
						self::report_blocked_grant( $order, $product, $id, __( 'Verify the external file before creating or moving a grant.', 'ginani-wc-download-permission-repair' ), $stats );
						continue;
					}
				}

				if ( ! $order->get_order_key() ) {
					self::report_blocked_grant( $order, $product, $id, __( 'The order has no download key.', 'ginani-wc-download-permission-repair' ), $stats );
					continue;
				}

				$candidates = $current[ $id ] ?? [];
				$is_current = (bool) $candidates;
				$stats[ $is_current ? 'existing_permissions' : 'missing_permissions' ]++;
				if ( ! $is_current && $sync_current_files ) {
					$candidates = $predecessors[ $id ] ?? [];
				}

				if ( count( $candidates ) > 1 ) {
					self::report_blocked_grant( $order, $product, $id, __( 'Multiple grants match this file. Review them before changing access.', 'ginani-wc-download-permission-repair' ), $stats );
					continue;
				}

				if ( $candidates ) {
					$permission = $candidates[0];
					if ( ! self::repair_existing_grant( $permission, $order, $id, $dry_run, $stats ) ) {
						self::report_blocked_grant( $order, $product, $id, __( 'The existing permission could not be updated. Retry the repair.', 'ginani-wc-download-permission-repair' ), $stats );
						continue;
					}
					if ( ! $is_current ) {
						unset( $obsolete[ $permission->get_id() ] );
						$stats['migrated_permissions']++;
					}

					$limit = $permission->get_downloads_remaining();
					if ( '' !== $limit && (int) $limit <= 0 ) {
						self::report_blocked_grant( $order, $product, $id, __( 'The customer has reached the download limit.', 'ginani-wc-download-permission-repair' ), $stats );
					} elseif ( $delivery_unverified ) {
						self::report_blocked_grant( $order, $product, $id, __( 'Grant checked. External file delivery still needs a customer-link test.', 'ginani-wc-download-permission-repair' ), $stats );
					} else {
						$stats['usable_grants']++;
					}
					continue;
				}

				if ( $has_history ) {
					$reason = ! $sync_current_files && ! empty( $predecessors[ $id ] )
						? __( 'A recorded replacement is available. Enable bulk sync to carry the existing grant over.', 'ginani-wc-download-permission-repair' )
						: __( 'An older grant exists without a confirmed replacement for this file. No new limit was issued.', 'ginani-wc-download-permission-repair' );
					self::report_blocked_grant( $order, $product, $id, $reason, $stats );
					continue;
				}

				if ( 0 === (int) $product->get_download_limit() ) {
					self::report_blocked_grant( $order, $product, $id, __( 'The configured download limit is zero.', 'ginani-wc-download-permission-repair' ), $stats );
					continue;
				}

				if ( $dry_run ) {
					$stats['usable_grants']++;
					continue;
				}
				$result = self::create_download_permission( $order, $product, $id, $quantity );
				if ( 'created' === $result ) {
					$stats['created_permissions']++;
					$stats['usable_grants']++;
				} else {
					$stats[ 'existing' === $result ? 'existing_permissions' : 'errors' ]++;
					self::report_blocked_grant( $order, $product, $id, __( 'The grant could not be confirmed. Retry the repair.', 'ginani-wc-download-permission-repair' ), $stats );
				}
			}
			$stats['obsolete_permissions'] += count( $obsolete );
		}

		private static function report_blocked_grant( WC_Order $order, WC_Product $product, $file_id, $reason, array &$stats ) {
			$stats['blocked_grants']++;
			$stats['file_issues'][] = sprintf(
				__( 'Order #%1$s, product #%2$d, file %3$s: %4$s', 'ginani-wc-download-permission-repair' ),
				$order->get_order_number(),
				$product->get_id(),
				$file_id,
				$reason
			);
		}

		private static function repair_existing_grant( WC_Customer_Download $permission, WC_Order $order, $new_id, $dry_run, array &$stats ) {
			global $wpdb;

			$old_id = $permission->get_download_id();
			$migrating = $old_id !== (string) $new_id;
			$had_expiry = (bool) $permission->get_access_expires();
			$identity_changed = $permission->get_user_id() !== $order->get_customer_id()
				|| $permission->get_user_email() !== $order->get_billing_email()
				|| $permission->get_order_key() !== $order->get_order_key();
			if ( ! $migrating && ! $had_expiry && ! $identity_changed ) {
				return true;
			}

			if ( ! $dry_run ) {
				$product_id = $permission->get_product_id();
				$lock = self::permission_lock_name( $order->get_id(), $product_id, $new_id );
				if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
					$stats['errors']++;
					return false;
				}

				try {
					if ( $migrating ) {
						$conflict = WC_Data_Store::load( 'customer-download' )->get_downloads(
							[
								'order_id'    => $order->get_id(),
								'product_id'  => $product_id,
								'download_id' => $new_id,
								'limit'       => 1,
								'return'      => 'ids',
							]
						);
						if ( $conflict ) {
							$stats['errors']++;
							return false;
						}
					}

					// Update only entitlement metadata to preserve concurrent download activity.
					$result = $wpdb->update(
						$wpdb->prefix . 'woocommerce_downloadable_product_permissions',
						[
							'download_id'    => $new_id,
							'access_expires' => null,
							'user_email'     => $order->get_billing_email(),
							'user_id'        => $order->get_customer_id(),
							'order_key'      => $order->get_order_key(),
						],
						[
							'permission_id' => $permission->get_id(),
							'order_id'      => $order->get_id(),
							'product_id'    => $product_id,
							'download_id'   => $old_id,
						],
						[ '%s', '%s', '%s', '%d', '%s' ],
						[ '%d', '%d', '%d', '%s' ]
					);
					if ( 1 !== $result ) {
						$stats['errors']++;
						return false;
					}
				} finally {
					$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
				}
			}

			$stats['cleared_expiries'] += (int) $had_expiry;
			$stats['updated_customers'] += (int) $identity_changed;
			return true;
		}

		private static function permission_lock_name( $order_id, $product_id, $file_id ) {
			global $wpdb;
			return 'ginani:' . md5( $wpdb->prefix . '|' . $order_id . '|' . $product_id . '|' . $file_id );
		}

		private static function check_file( WC_Product_Download $download ) {
			if ( '' === trim( $download->get_file() ) ) {
				return 'unusable';
			}

			try {
				// Passing false keeps dry runs and repairs from adding approved directories.
				$download->check_is_valid( false );
			} catch ( Exception $e ) {
				return 'unusable';
			}

			if ( 'shortcode' === $download->get_type_of_file_path() ) {
				return 'unverified';
			}

			$parsed = WC_Download_Handler::parse_file_path( $download->get_file() );
			if ( $parsed['remote_file'] ) {
				return 'unverified';
			}

			$path = $parsed['file_path'];
			return $path && is_file( $path ) && is_readable( $path ) ? 'usable' : 'unusable';
		}

		private static function check_product_files( WC_Product $product, array &$issues ) {
			$downloads = $product->get_downloads();
			$stored = get_post_meta( $product->get_id(), '_downloadable_files', true );
			$checks = [];
			$names = [];
			foreach ( is_array( $stored ) ? $stored : [] as $file ) {
				$name = trim( $file['name'] ?? '' );
				if ( '' !== $name ) {
					$names[ $name ] = ( $names[ $name ] ?? 0 ) + 1;
				}
			}
			foreach ( $names as $name => $count ) {
				if ( $count > 1 ) {
					$issues[] = sprintf( __( 'Product #%1$d has %2$d file rows named %3$s. Review the product before syncing versions.', 'ginani-wc-download-permission-repair' ), $product->get_id(), $count, $name );
				}
			}

			// Include invalid stored rows that WooCommerce removed from get_downloads().
			foreach ( array_keys( $downloads + ( is_array( $stored ) ? $stored : [] ) ) as $id ) {
				$download = $downloads[ $id ] ?? null;
				$state = $download instanceof WC_Product_Download ? self::check_file( $download ) : 'unusable';
				$checks[ $id ] = $state;
				if ( 'unusable' === $state ) {
					$label = $stored[ $id ]['name'] ?? $id;
					$issues[] = sprintf( __( 'Product #%1$d, file %2$s: missing, disabled, unreadable, or outside an approved download directory.', 'ginani-wc-download-permission-repair' ), $product->get_id(), $label );
				}
			}

			return $checks;
		}

		private static function create_download_permission( WC_Order $order, WC_Product $product, $download_id, $quantity ) {
			global $wpdb;

			// Serialize two repair requests for the same entitlement, then recheck the row.
			$lock = self::permission_lock_name( $order->get_id(), $product->get_id(), $download_id );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
				return 'error';
			}

			try {
				$existing = WC_Data_Store::load( 'customer-download' )->get_downloads(
					[
						'order_id'    => $order->get_id(),
						'product_id'  => $product->get_id(),
						'download_id' => $download_id,
						'limit'       => 1,
						'return'      => 'ids',
					]
				);
				if ( $existing ) {
					return 'existing';
				}

				$permission = new WC_Customer_Download();
				$permission->set_download_id( $download_id );
				$permission->set_product_id( $product->get_id() );
				$permission->set_user_id( $order->get_customer_id() );
				$permission->set_order_id( $order->get_id() );
				$permission->set_order_key( $order->get_order_key() );
				$permission->set_user_email( $order->get_billing_email() );

				$limit = (int) $product->get_download_limit();
				$permission->set_downloads_remaining( $limit < 0 ? '' : $limit * $quantity );
				$permission->set_access_granted( time() );

				return $permission->save() ? 'created' : 'error';
			} catch ( Exception $e ) {
				wc_get_logger()->error(
					sprintf( 'Order %d, product %d: %s', $order->get_id(), $product->get_id(), $e->getMessage() ),
					[ 'source' => self::LOG_SOURCE ]
				);
				return 'error';
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}

	Ginani_WC_Download_Permission_Repair::init();
}
