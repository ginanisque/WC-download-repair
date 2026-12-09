<?php
/**
 * Plugin Name: Ginani WooCommerce Download Permission Repair
 * Plugin URI: https://ginani.net
 * Description: Admin-only WooCommerce repair tool that scans completed and processing orders and restores missing customer permissions and replaces existing download files while keeping their links.
 * Version: 1.2.0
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

		const VERSION       = '1.2.0';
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
						'statusLine'     => __( 'Checking completed and processing orders against WooCommerce download rules.', 'ginani-wc-download-permission-repair' ),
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
						'blockedOrders' => __( 'Orders blocked by WooCommerce download rules:', 'ginani-wc-download-permission-repair' ),
						'expiredPermissions' => __( 'Missing permissions past their configured expiry:', 'ginani-wc-download-permission-repair' ),
						'selectReplacement' => __( 'Load the product files, select an existing file, and choose its replacement.', 'ginani-wc-download-permission-repair' ),
						'unknownError'   => __( 'Unknown error.', 'ginani-wc-download-permission-repair' ),
						'ajaxFailed'     => __( 'AJAX request failed.', 'ginani-wc-download-permission-repair' ),
						'noResponse'     => __( 'No response text.', 'ginani-wc-download-permission-repair' ),
					],
				]
			);

			if ( current_user_can( 'upload_files' ) ) {
				wp_enqueue_media();
			}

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
	const replacement = $('#ginani_replace_file');
	const replacementFields = $('#ginani_replacement_fields');
	const downloadRow = $('#ginani_download_row');
	const productId = $('#ginani_product_id');
	let loadedProduct = '';

	function resetTotals() {
		totals = {
			scanned_orders:       0,
			checked_downloads:    0,
			existing_permissions: 0,
			missing_permissions:  0,
			created_permissions:  0,
			skipped_items:        0,
			unusable_files:       0,
			unverified_files:     0,
			blocked_orders:       0,
			expired_permissions:  0,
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
		$('#ginani_stop_repair').prop('disabled', !state || replacement.is(':checked'));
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
		$('#ginani_repair_log').text('');
		setRunning(true);

		const dryRun = $('#ginani_dry_run').is(':checked');
		if (replacement.is(':checked')) {
			runReplacement(dryRun);
			return;
		}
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
			override_expiry:    $('#ginani_override_expiry').is(':checked') ? 1 : 0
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
			totals.unusable_files       += d.unusable_files;
			totals.unverified_files     += d.unverified_files;
			totals.blocked_orders       += d.blocked_orders;
			totals.expired_permissions  += d.expired_permissions;
			d.file_issues.forEach(issue => log(issue));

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
				log(cfg.i18n.unusableFiles + ' ' + totals.unusable_files);
				log(cfg.i18n.unverifiedFiles + ' ' + totals.unverified_files);
				log(cfg.i18n.blockedOrders + ' ' + totals.blocked_orders);
				log(cfg.i18n.expiredPermissions + ' ' + totals.expired_permissions);
				log(cfg.i18n.errors       + ' ' + totals.errors);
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

	function replacementRequest(operation, fields) {
		return $.post(cfg.ajaxUrl, Object.assign({
			action: cfg.action,
			nonce: cfg.nonce,
			operation: operation,
			product_id: productId.val()
		}, fields));
	}

	function clearDownloadRows() {
		loadedProduct = '';
		downloadRow.empty();
	}

	function runReplacement(dryRun) {
		const selected = downloadRow.find(':selected');
		if (loadedProduct !== productId.val() || !selected.val() || !$('#ginani_new_file').val()) {
			log(cfg.i18n.selectReplacement);
			setRunning(false);
			return;
		}

		replacementRequest('replace', {
			download_id: selected.val(),
			old_file: selected.data('file'),
			new_file: $('#ginani_new_file').val(),
			dry_run: dryRun ? 1 : 0
		}).done(function (response) {
			log(response.data && response.data.message || cfg.i18n.unknownError);
			if (response.success && !dryRun) clearDownloadRows();
		}).fail(function () {
			log(cfg.i18n.ajaxFailed);
		}).always(function () {
			setRunning(false);
		});
	}

	$(function () {
		replacement.on('change', function () {
			replacementFields.prop('hidden', !this.checked);
		}).trigger('change');

		productId.on('input', clearDownloadRows);
		$('#ginani_load_rows').on('click', function () {
			const requestedProduct = productId.val();
			clearDownloadRows();
			replacementRequest('list').done(function (response) {
				if (requestedProduct !== productId.val() || running) return;
				if (!response.success) {
					log(response.data.message);
					return;
				}
				loadedProduct = requestedProduct;
				response.data.rows.forEach(function (row) {
					$('<option>').val(row.id).text(row.name + ' (' + row.file + ')')
						.data('file', row.file).appendTo(downloadRow);
				});
			}).fail(function () {
				log(cfg.i18n.ajaxFailed);
			});
		});

		$('#ginani_pick_file').on('click', function () {
			const media = wp.media({ multiple: false });
			media.on('select', function () {
				$('#ginani_new_file').val(media.state().get('selection').first().get('url'));
			});
			media.open();
		});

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
									<input type="checkbox" id="ginani_override_expiry">
									<?php esc_html_e( 'Restore missing permissions without an expiry.', 'ginani-wc-download-permission-repair' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'By default, repair uses the current product expiry and the original order dates. Existing permissions are unchanged.', 'ginani-wc-download-permission-repair' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'File replacement', 'ginani-wc-download-permission-repair' ); ?></th>
							<td>
								<label>
									<input type="checkbox" id="ginani_replace_file">
									<?php esc_html_e( 'Replace an existing download file', 'ginani-wc-download-permission-repair' ); ?>
								</label>
								<div id="ginani_replacement_fields" hidden>
									<p class="description"><?php esc_html_e( 'Enter the exact product or variation ID above. This updates the selected file for all customers with its link. Order date filters apply to permission repair only.', 'ginani-wc-download-permission-repair' ); ?></p>
									<p>
										<button type="button" class="button" id="ginani_load_rows"><?php esc_html_e( 'Load existing files', 'ginani-wc-download-permission-repair' ); ?></button>
										<label for="ginani_download_row"><?php esc_html_e( 'Existing file', 'ginani-wc-download-permission-repair' ); ?></label>
										<select id="ginani_download_row"></select>
									</p>
									<p>
										<label for="ginani_new_file"><?php esc_html_e( 'Replacement file URL', 'ginani-wc-download-permission-repair' ); ?></label>
										<input type="url" id="ginani_new_file" class="regular-text">
										<?php if ( current_user_can( 'upload_files' ) ) : ?>
											<button type="button" class="button" id="ginani_pick_file"><?php esc_html_e( 'Choose or upload file', 'ginani-wc-download-permission-repair' ); ?></button>
										<?php endif; ?>
									</p>
								</div>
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
			$override_expiry    = ! empty( $_POST['override_expiry'] );
			$operation          = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

			if ( in_array( $operation, [ 'list', 'replace' ], true ) ) {
				self::handle_file_replacement( $operation, $product_id_filter, ! isset( $_POST['dry_run'] ) || $dry_run );
			}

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
				'unusable_files'       => 0,
				'unverified_files'     => 0,
				'blocked_orders'       => 0,
				'expired_permissions'  => 0,
				'file_issues'          => [],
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
					$products = self::get_downloadable_products_from_order_item( $item );
					if ( ! $products || $quantity <= 0 ) {
						$stats['skipped_items']++;
						continue;
					}

					$line_product_id = $item->get_variation_id() ?: $item->get_product_id();
					foreach ( $products as $product ) {
						if ( $product_id_filter && ! self::product_matches_filter( $product, $product_id_filter ) ) {
							continue;
						}

						$product_id = $product->get_id();
						$purchased[ $product_id ]['product'] = $product;
						$quantity_key = $product_id === $line_product_id ? 'line_quantity' : 'inferred_quantity';
						$purchased[ $product_id ][ $quantity_key ] = ( $purchased[ $product_id ][ $quantity_key ] ?? 0 ) + $quantity;
					}
				}

				foreach ( $purchased as $product_id => $purchase ) {
					$product = $purchase['product'];
					if ( ! $product->is_downloadable() ) {
						$stats['skipped_items']++;
						continue;
					}

					if ( ! isset( $file_checks[ $product_id ] ) ) {
						$file_checks[ $product_id ] = self::check_product_files( $product, $stats['file_issues'] );
					}

					if ( ! $file_checks[ $product_id ] ) {
						$stats['skipped_items']++;
						continue;
					}

					$quantity = $purchase['line_quantity'] ?? $purchase['inferred_quantity'];
					$expiry = $override_expiry ? null : self::get_permission_expiry( $order, $product );
					foreach ( $file_checks[ $product_id ] as $download_id => $state ) {
						$stats['checked_downloads']++;
						if ( 'unusable' === $state ) {
							$stats['unusable_files']++;
							continue;
						}
						if ( 'unverified' === $state ) {
							$stats['unverified_files']++;
						}

						$perm_key = $order->get_id() . '|' . $product_id . '|' . $download_id;
						if ( isset( $existing_perms[ $perm_key ] ) ) {
							$stats['existing_permissions']++;
							continue;
						}

						$stats['missing_permissions']++;
						if ( $expiry && $expiry <= time() ) {
							$stats['expired_permissions']++;
							continue;
						}
						if ( $dry_run ) {
							continue;
						}

						$result = self::create_download_permission( $order, $product, $download_id, $quantity, $expiry );
						if ( 'error' === $result ) {
							$stats['errors']++;
							continue;
						}
						$stats[ 'created' === $result ? 'created_permissions' : 'existing_permissions' ]++;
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

		private static function handle_file_replacement( $operation, $product_id, $dry_run ) {
			if ( ! $product_id || ! current_user_can( 'edit_post', $product_id ) ) {
				wp_send_json_error( [ 'message' => __( 'Enter a product or variation ID you can edit.', 'ginani-wc-download-permission-repair' ) ] );
			}

			$product = wc_get_product( $product_id );
			if ( ! $product || ! $product->is_downloadable() ) {
				wp_send_json_error( [ 'message' => __( 'Choose a downloadable product or variation.', 'ginani-wc-download-permission-repair' ) ] );
			}

			// WooCommerce can omit invalid files from the loaded product. Read the stored
			// list so a broken row can be selected without losing its ID or its siblings.
			$files = get_post_meta( $product_id, '_downloadable_files', true );
			if ( ! is_array( $files ) || ! $files ) {
				wp_send_json_error( [ 'message' => __( 'This product has no existing file rows to replace.', 'ginani-wc-download-permission-repair' ) ] );
			}

			if ( 'list' === $operation ) {
				$rows = [];
				foreach ( $files as $id => $file ) {
					if ( isset( $file['file'] ) && is_string( $file['file'] ) ) {
						$rows[] = [ 'id' => (string) $id, 'name' => $file['name'] ?? (string) $id, 'file' => $file['file'] ];
					}
				}
				wp_send_json_success( [ 'rows' => $rows ] );
			}

			$id = isset( $_POST['download_id'] ) && is_string( $_POST['download_id'] ) ? wp_unslash( $_POST['download_id'] ) : '';
			$old_file = isset( $_POST['old_file'] ) && is_string( $_POST['old_file'] ) ? wp_unslash( $_POST['old_file'] ) : null;
			$new_file = isset( $_POST['new_file'] ) && is_string( $_POST['new_file'] ) ? esc_url_raw( trim( wp_unslash( $_POST['new_file'] ) ), [ 'http', 'https' ] ) : '';
			if ( ! isset( $files[ $id ]['file'] ) || $old_file !== $files[ $id ]['file'] ) {
				wp_send_json_error( [ 'message' => __( 'The selected file changed. Reload the product files and try again.', 'ginani-wc-download-permission-repair' ) ] );
			}

			$uploads = wp_get_upload_dir();
			$upload_url = trailingslashit( $uploads['baseurl'] );
			$upload_root = realpath( $uploads['basedir'] );
			$parsed = WC_Download_Handler::parse_file_path( $new_file );
			$path = $parsed['file_path'] ? realpath( $parsed['file_path'] ) : false;
			if ( ! $upload_root || 0 !== strpos( $new_file, $upload_url ) || ! $path || 0 !== strpos( $path, trailingslashit( $upload_root ) ) ) {
				wp_send_json_error( [ 'message' => __( 'Choose a replacement stored in this site’s uploads directory.', 'ginani-wc-download-permission-repair' ) ] );
			}

			$download = new WC_Product_Download();
			$download->set_id( $id );
			$download->set_file( $new_file );
			if ( 'usable' !== self::check_file( $download ) ) {
				wp_send_json_error( [ 'message' => __( 'WooCommerce cannot use this replacement. Check that the file is readable, its type is allowed, and its download directory is approved.', 'ginani-wc-download-permission-repair' ) ] );
			}

			if ( $dry_run ) {
				wp_send_json_success(
					[ 'message' => sprintf( __( 'Dry run for product #%1$d, file %2$s: %3$s → %4$s. The download ID and customer permissions will be preserved.', 'ginani-wc-download-permission-repair' ), $product_id, $id, $old_file, $new_file ) ]
				);
			}

			if ( $old_file !== $new_file ) {
				$updated = $files;
				$updated[ $id ]['file'] = $new_file;

				// Compare the full stored list so a concurrent edit cannot overwrite
				// another replacement or a product editor's changes.
				if ( ! update_post_meta( $product_id, '_downloadable_files', wp_slash( $updated ), $files ) ) {
					wp_send_json_error( [ 'message' => __( 'The file could not be saved. Reload the product files and try again.', 'ginani-wc-download-permission-repair' ) ] );
				}

				WC_Cache_Helper::invalidate_cache_group( 'product_' . $product_id );
				wc_delete_product_transients( $product_id );
			}

			wp_send_json_success( [ 'message' => __( 'The file points to the replacement. Its download ID and customer permissions are unchanged.', 'ginani-wc-download-permission-repair' ) ] );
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

		private static function get_permission_expiry( WC_Order $order, WC_Product $product ) {
			$days = (int) $product->get_download_expiry();
			$base_date = $order->get_date_completed() ?? $order->get_date_paid() ?? $order->get_date_created();
			if ( $days <= 0 || ! $base_date ) {
				return null;
			}

			$date = clone $base_date;
			$date->modify( '+' . $days . ' days' );
			return $date->getTimestamp();
		}

		private static function create_download_permission( WC_Order $order, WC_Product $product, $download_id, $quantity, $expiry ) {
			global $wpdb;

			// Serialize two repair requests for the same entitlement, then recheck the row.
			$lock = 'ginani:' . md5( $wpdb->prefix . '|' . $order->get_id() . '|' . $product->get_id() . '|' . $download_id );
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
				if ( $expiry ) {
					$permission->set_access_expires( $expiry );
				}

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
