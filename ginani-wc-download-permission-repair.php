<?php
/**
 * Plugin Name: Ginani WooCommerce Download Permission Repair
 * Plugin URI: https://ginani.net
 * Description: Admin-only WooCommerce repair tool that scans completed and processing orders and adds missing customer download permissions without deleting existing permissions.
 * Version: 1.1.0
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

		const VERSION       = '1.1.0';
		const NONCE_ACTION  = 'ginani_repair_wc_downloads';
		const AJAX_ACTION   = 'ginani_repair_wc_downloads';
		const BATCH_SIZE    = 25;
		const MENU_SLUG     = 'ginani-repair-wc-downloads';
		const LOG_SOURCE    = 'ginani-download-repair';
		const ASSET_HANDLE  = 'ginani-repair-wc-downloads';

		// -------------------------------------------------------------------------
		// Bootstrap
		// -------------------------------------------------------------------------

		public static function init() {
			add_action( 'before_woocommerce_init',   [ __CLASS__, 'declare_hpos_compatibility' ] );
			add_action( 'admin_menu',                [ __CLASS__, 'add_admin_page' ] );
			add_action( 'admin_enqueue_scripts',     [ __CLASS__, 'enqueue_assets' ] );
			add_action( 'wp_ajax_' . self::AJAX_ACTION, [ __CLASS__, 'ajax_repair_downloads' ] );
			add_filter(
				'plugin_action_links_' . plugin_basename( __FILE__ ),
				[ __CLASS__, 'plugin_action_links' ]
			);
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
						'modeLive'       => __( 'Mode: LIVE REPAIR. Missing permissions will be added.', 'ginani-wc-download-permission-repair' ),
						'statusLine'     => __( 'Order statuses: completed, processing.', 'ginani-wc-download-permission-repair' ),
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
	let currentXhr     = null;
	let totals         = {};

	function resetTotals() {
		totals = {
			scanned_orders:       0,
			checked_downloads:    0,
			existing_permissions: 0,
			missing_permissions:  0,
			created_permissions:  0,
			skipped_items:        0,
			errors:               0
		};
	}

	function log(msg) {
		const $box = $('#ginani_repair_log');
		$box.append(msg + "\n");
		$box[0].scrollTop = $box[0].scrollHeight;
	}

	function setRunning(state) {
		running = state;
		$('#ginani_start_repair').prop('disabled', state);
		$('#ginani_stop_repair').prop('disabled', !state);
		if (!state) {
			currentXhr     = null;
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
		if (currentXhr) {
			currentXhr.abort();
		}
	}

	function processBatch() {
		if (abortRequested) {
			log(cfg.i18n.separator);
			log(cfg.i18n.aborted);
			setRunning(false);
			return;
		}

		currentXhr = $.post(cfg.ajaxUrl, {
			action:             cfg.action,
			nonce:              cfg.nonce,
			page:               page,
			product_id:         $('#ginani_product_id').val(),
			date_from:          $('#ginani_date_from').val(),
			date_to:            $('#ginani_date_to').val(),
			dry_run:            $('#ginani_dry_run').is(':checked') ? 1 : 0,
			use_product_expiry: $('#ginani_use_product_expiry').is(':checked') ? 1 : 0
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
			totals.errors               += d.errors;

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

			if (d.done) {
				log(cfg.i18n.separator);
				log(cfg.i18n.finished);
				log(cfg.i18n.totalOrders  + ' ' + totals.scanned_orders);
				log(cfg.i18n.totalChecked + ' ' + totals.checked_downloads);
				log(cfg.i18n.existing     + ' ' + totals.existing_permissions);
				log(cfg.i18n.missing      + ' ' + totals.missing_permissions);
				log(cfg.i18n.created      + ' ' + totals.created_permissions);
				log(cfg.i18n.skipped      + ' ' + totals.skipped_items);
				log(cfg.i18n.errors       + ' ' + totals.errors);
				setRunning(false);
				return;
			}

			page++;
			// Brief yield so the browser can repaint the log between batches.
			setTimeout(processBatch, 200);
		})
		.fail(function (xhr, status) {
			if (status === 'abort') {
				log(cfg.i18n.separator);
				log(cfg.i18n.aborted);
			} else {
				log(cfg.i18n.ajaxFailed);
				log(xhr.responseText ? xhr.responseText : cfg.i18n.noResponse);
			}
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
					<?php esc_html_e( 'This admin-only tool scans completed and processing orders and adds missing download permissions. It does not delete existing permissions.', 'ginani-wc-download-permission-repair' ); ?>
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
									<?php esc_html_e( 'Optional. Enter the affected product ID to repair only that product. Leave blank to scan all downloadable products in completed and processing orders.', 'ginani-wc-download-permission-repair' ); ?>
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
							<th scope="row"><?php esc_html_e( 'Expiry handling', 'ginani-wc-download-permission-repair' ); ?></th>
							<td>
								<label>
									<input type="checkbox" id="ginani_use_product_expiry">
									<?php esc_html_e( 'Apply product download expiry rules.', 'ginani-wc-download-permission-repair' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'Leave unchecked if restored files should remain available. If checked, old orders may still be expired if the product has download expiry days set.', 'ginani-wc-download-permission-repair' ); ?>
								</p>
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
			$dry_run            = ! empty( $_POST['dry_run'] );
			$use_product_expiry = ! empty( $_POST['use_product_expiry'] );

			$args = [
				'status'   => [ 'completed', 'processing' ],
				'limit'    => self::BATCH_SIZE,
				'paged'    => $page,
				'paginate' => true,
				'orderby'  => 'date',
				'order'    => 'ASC',
				'type'     => 'shop_order',
			];

			$date_created = self::build_date_created_query( $date_from, $date_to );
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
				'errors'               => 0,
				'done'                 => false,
			];

			if ( empty( $orders ) ) {
				$stats['done'] = true;
				wp_send_json_success( $stats );
			}

			// Fetch all existing permissions for this batch in a single query
			// to avoid one SELECT per download (N+1).
			$order_ids      = array_map( static fn( $o ) => $o->get_id(), $orders );
			$existing_perms = self::get_existing_permissions_for_orders( $order_ids );

			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}

				$stats['scanned_orders']++;

				foreach ( $order->get_items( 'line_item' ) as $item ) {
					$products = self::get_downloadable_products_from_order_item( $item );

					if ( empty( $products ) ) {
						$stats['skipped_items']++;
						continue;
					}

					foreach ( $products as $product ) {
						if ( ! $product instanceof WC_Product ) {
							$stats['skipped_items']++;
							continue;
						}

						if ( $product_id_filter && ! self::product_matches_filter( $product, $product_id_filter ) ) {
							continue;
						}

						if ( ! $product->is_downloadable() ) {
							$stats['skipped_items']++;
							continue;
						}

						$downloads = $product->get_downloads();

						if ( empty( $downloads ) ) {
							$stats['skipped_items']++;
							continue;
						}

						foreach ( $downloads as $download_id => $download ) {
							$stats['checked_downloads']++;

							$perm_key = $order->get_id() . '|' . $product->get_id() . '|' . $download_id;

							if ( isset( $existing_perms[ $perm_key ] ) ) {
								$stats['existing_permissions']++;
								continue;
							}

							$stats['missing_permissions']++;

							if ( $dry_run ) {
								continue;
							}

							$created = self::create_download_permission(
								$order,
								$product,
								$download_id,
								$use_product_expiry
							);

							if ( $created ) {
								$stats['created_permissions']++;
								// Mark as existing so a duplicate in the same batch is not double-created.
								$existing_perms[ $perm_key ] = true;
							} else {
								$stats['errors']++;
							}
						}
					}
				}
			}

			$stats['done'] = $page >= $max_pages;
			wp_send_json_success( $stats );
		}

		// -------------------------------------------------------------------------
		// Query helpers
		// -------------------------------------------------------------------------

		private static function build_date_created_query( $date_from, $date_to ) {
			$from_ts = '';
			$to_ts   = '';

			if ( $date_from && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from ) ) {
				$from_ts = strtotime( $date_from . ' 00:00:00' );
			}

			if ( $date_to && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) ) {
				$to_ts = strtotime( $date_to . ' 23:59:59' );
			}

			if ( $from_ts && $to_ts ) {
				return $from_ts . '...' . $to_ts;
			}
			if ( $from_ts ) {
				return '>' . $from_ts;
			}
			if ( $to_ts ) {
				return '<' . $to_ts;
			}

			return '';
		}

		/**
		 * One query per batch: returns a set of "order_id|product_id|download_id" keys
		 * that already have a permission row, so callers can check with isset().
		 *
		 * @param int[] $order_ids
		 * @return array<string,true>
		 */
		private static function get_existing_permissions_for_orders( array $order_ids ) {
			global $wpdb;

			if ( empty( $order_ids ) ) {
				return [];
			}

			$placeholders = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );

			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT order_id, product_id, download_id
					 FROM {$wpdb->prefix}woocommerce_downloadable_product_permissions
					 WHERE order_id IN ({$placeholders})",
					...$order_ids
				)
			);

			$map = [];
			foreach ( $rows as $row ) {
				$map[ $row->order_id . '|' . $row->product_id . '|' . $row->download_id ] = true;
			}

			return $map;
		}

		// -------------------------------------------------------------------------
		// Product resolution
		// -------------------------------------------------------------------------

		/**
		 * Returns the downloadable product(s) for a line item.
		 *
		 * For simple products and variations WC core's own permission-grant logic is
		 * followed: use $item->get_product() directly. This means a variation's own
		 * download files are used (not its parent's), which is what WC core does in
		 * wc_downloadable_product_permissions(). The parent is only fetched when
		 * get_product() itself fails (e.g. the product was deleted after purchase).
		 *
		 * WC Product Bundles child products are added when that plugin is active.
		 *
		 * @param WC_Order_Item_Product $item
		 * @return WC_Product[] Keyed by product ID.
		 */
		private static function get_downloadable_products_from_order_item( $item ) {
			$products = [];

			if ( ! $item instanceof WC_Order_Item_Product ) {
				return $products;
			}

			$product = $item->get_product();

			if ( $product instanceof WC_Product ) {
				$products[ $product->get_id() ] = $product;
			} else {
				// Product was deleted after the order was placed; fall back to the
				// parent product ID stored in the order item.
				$parent_id = absint( $item->get_product_id() );
				if ( $parent_id ) {
					$parent = wc_get_product( $parent_id );
					if ( $parent instanceof WC_Product ) {
						$products[ $parent->get_id() ] = $parent;
					}
				}
			}

			// WC Product Bundles support.
			if ( $product instanceof WC_Product && method_exists( $product, 'get_bundled_items' ) ) {
				foreach ( (array) $product->get_bundled_items() as $bundled_item ) {
					if ( ! is_object( $bundled_item ) ) {
						continue;
					}

					$child = null;

					if ( method_exists( $bundled_item, 'get_product' ) ) {
						$child = $bundled_item->get_product();
					} elseif ( method_exists( $bundled_item, 'get_product_id' ) ) {
						$child_id = absint( $bundled_item->get_product_id() );
						$child    = $child_id ? wc_get_product( $child_id ) : null;
					}

					if ( $child instanceof WC_Product ) {
						$products[ $child->get_id() ] = $child;
					}
				}
			}

			return $products;
		}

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

		private static function create_download_permission(
			WC_Order $order,
			WC_Product $product,
			$download_id,
			$use_product_expiry = false
		) {
			try {
				if ( ! class_exists( 'WC_Customer_Download' ) ) {
					return false;
				}

				$permission = new WC_Customer_Download();
				$permission->set_download_id( $download_id );
				$permission->set_product_id( $product->get_id() );
				$permission->set_user_id( $order->get_user_id() );
				$permission->set_order_id( $order->get_id() );
				$permission->set_order_key( $order->get_order_key() );
				$permission->set_user_email( $order->get_billing_email() );

				$download_limit = $product->get_download_limit();
				if ( '' === $download_limit || -1 === intval( $download_limit ) ) {
					$permission->set_downloads_remaining( '' );
				} else {
					$permission->set_downloads_remaining( absint( $download_limit ) );
				}

				$permission->set_access_granted( current_time( 'mysql' ) );

				if ( $use_product_expiry ) {
					$expiry_days = absint( $product->get_download_expiry() );

					if ( $expiry_days > 0 ) {
						// Prefer completed date, then paid, then created.
						$base_date = $order->get_date_completed()
							?? $order->get_date_paid()
							?? $order->get_date_created();

						if ( $base_date ) {
							// Pass a Unix timestamp so WC_Data::set_date_prop() treats it
							// as UTC — avoids a timezone double-conversion that occurs when
							// a formatted string is passed (WC interprets strings in site
							// local time, timestamps in UTC).
							$permission->set_access_expires(
								$base_date->getTimestamp() + ( DAY_IN_SECONDS * $expiry_days )
							);
						}
					}
				}

				$permission->save();
				return true;

			} catch ( Exception $e ) {
				wc_get_logger()->error(
					sprintf(
						'Order %d, product %d: %s',
						$order->get_id(),
						$product->get_id(),
						$e->getMessage()
					),
					[ 'source' => self::LOG_SOURCE ]
				);
				return false;
			}
		}
	}

	Ginani_WC_Download_Permission_Repair::init();
}
