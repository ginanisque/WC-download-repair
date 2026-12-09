<?php
/**
 * Plugin Name: Ginani WooCommerce Download Permission Repair
 * Plugin URI: https://ginani.net
 * Description: Admin-only WooCommerce repair tool that scans processing and completed orders and restores missing customer permissions and synchronizes customer permissions with current product files.
 * Version: 1.5.17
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

		const VERSION       = '1.5.17';
		const NONCE_ACTION  = 'ginani_repair_wc_downloads';
		const AJAX_ACTION   = 'ginani_repair_wc_downloads';
		const EMAIL_ACTION  = 'ginani_billing_email_review';
		const REPAIR_STATUSES = [ 'processing', 'completed' ];
		const BATCH_SIZE    = 25;
		const MENU_SLUG     = 'ginani-repair-wc-downloads';
		const LOG_SOURCE    = 'ginani-download-repair';
		const REPLACEMENT_META = '_ginani_download_replacements';

		private static $previous_files = [];
		private static $auto_mapped = [];

		const ASSET_HANDLE  = 'ginani-repair-wc-downloads';

		// -------------------------------------------------------------------------
		// Bootstrap
		// -------------------------------------------------------------------------

		public static function init() {
			add_action( 'before_woocommerce_init',   [ __CLASS__, 'declare_hpos_compatibility' ] );
			add_action( 'woocommerce_before_product_object_save', [ __CLASS__, 'remember_product_files' ] );
			add_action( 'woocommerce_after_product_object_save', [ __CLASS__, 'record_product_replacements' ] );
			add_action( 'admin_menu',                [ __CLASS__, 'add_admin_page' ] );
			add_action( 'admin_enqueue_scripts',     [ __CLASS__, 'enqueue_assets' ] );
			add_action( 'wp_ajax_' . self::AJAX_ACTION, [ __CLASS__, 'ajax_repair_downloads' ] );
			add_action( 'wp_ajax_' . self::EMAIL_ACTION, [ __CLASS__, 'ajax_billing_email_review' ] );
			add_filter(
				'plugin_action_links_' . plugin_basename( __FILE__ ),
				[ __CLASS__, 'plugin_action_links' ]
			);
		}

		private static function unrefunded_quantity( WC_Order $order, WC_Order_Item_Product $item ) {
			return (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item->get_id() ) );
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
					'emailAction' => self::EMAIL_ACTION,
					'batchSize' => self::BATCH_SIZE,
					'i18n'      => [
						'approveEmail' => __( 'Approve billing email for order', 'ginani-wc-download-permission-repair' ),
						'scanningEmails' => __( 'Scanning eligible Processing and Completed orders…', 'ginani-wc-download-permission-repair' ),
						'missingBillingEmailReview' => __( 'Orders missing a valid billing email:', 'ginani-wc-download-permission-repair' ),
						'emailScanInterrupted' => __( 'Scan interrupted. Results below are partial.', 'ginani-wc-download-permission-repair' ),
						'savingEmails' => __( 'Saving approved billing emails…', 'ginani-wc-download-permission-repair' ),
						'emailSaved' => __( 'Saved', 'ginani-wc-download-permission-repair' ),
						'emailFailed' => __( 'Needs review', 'ginani-wc-download-permission-repair' ),
						'emailApplyInterrupted' => __( 'Save interrupted. Confirmed saved:', 'ginani-wc-download-permission-repair' ),
						'emailOrder' => __( 'Order', 'ginani-wc-download-permission-repair' ),
						'emailSuggested' => __( 'Suggested email', 'ginani-wc-download-permission-repair' ),
						'emailManual' => __( 'Billing email for order', 'ginani-wc-download-permission-repair' ),
						'emailManualHint' => __( 'Type the verified billing email. It is saved to the order when you apply.', 'ginani-wc-download-permission-repair' ),
						'emailMatch' => __( 'Match', 'ginani-wc-download-permission-repair' ),
						'emailResult' => __( 'Result', 'ginani-wc-download-permission-repair' ),
						'alreadyRunning' => __( 'A repair is already running.', 'ginani-wc-download-permission-repair' ),
						'starting'       => __( 'Starting repair...', 'ginani-wc-download-permission-repair' ),
						'modeDryRun'     => __( 'Mode: DRY RUN. No changes will be made.', 'ginani-wc-download-permission-repair' ),
						'modeLive'       => __( 'Mode: LIVE REPAIR. Applying changes for the selected repair options.', 'ginani-wc-download-permission-repair' ),
						'statusLine'     => __( 'Checking processing and completed orders against WooCommerce download rules.', 'ginani-wc-download-permission-repair' ),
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
						'autoMapped' => __( 'Retired file replacements auto-mapped:', 'ginani-wc-download-permission-repair' ),
						'updatedCustomersLive' => __( 'Permission customer details corrected:', 'ginani-wc-download-permission-repair' ),
						'clearedExpiriesLive' => __( 'Expiry dates cleared:', 'ginani-wc-download-permission-repair' ),
						'migratedPermissionsLive' => __( 'Permissions carried over:', 'ginani-wc-download-permission-repair' ),
						'availableProducts' => __( 'Products with verified local download files:', 'ginani-wc-download-permission-repair' ),
						'projectedAccess' => __( 'Provisional grants (new grants rechecked after saving):', 'ginani-wc-download-permission-repair' ),
						'bulkProjectedAccess' => __( 'Grants expected to pass bulk checks (customer delivery unchecked):', 'ginani-wc-download-permission-repair' ),
						'bulkCheckedAccess' => __( 'Grants that passed bulk checks (customer delivery unchecked):', 'ginani-wc-download-permission-repair' ),
						'confirmedAccess' => __( 'Order-file grants that passed the single-order checks:', 'ginani-wc-download-permission-repair' ),
						'blockedAccess' => __( 'Order-file grants requiring review:', 'ginani-wc-download-permission-repair' ),
						'blockedReasons' => __( 'Why grants were not created (by reason, most common first):', 'ginani-wc-download-permission-repair' ),
						'noAvailableProducts' => __( 'No local product files were verified in this run.', 'ginani-wc-download-permission-repair' ),
						'obsoletePermissions' => __( 'Historical permissions retained for review:', 'ginani-wc-download-permission-repair' ),
						'migratedPermissions' => __( 'Permissions carried over (planned in dry run):', 'ginani-wc-download-permission-repair' ),
						'historicalGroups' => __( 'Historical file groups in this run:', 'ginani-wc-download-permission-repair' ),
						'noHistoricalGroups' => __( 'This run found no historical grants to review.', 'ginani-wc-download-permission-repair' ),
						'historicalCount' => __( 'Historical grants in this run:', 'ginani-wc-download-permission-repair' ),
						'replacementRecorded' => __( 'Replacement recorded. Run bulk sync to carry over the grants:', 'ginani-wc-download-permission-repair' ),
						'noReplacement' => __( 'No usable current file can be selected.', 'ginani-wc-download-permission-repair' ),
						'chooseReplacement' => __( 'Select a current file', 'ginani-wc-download-permission-repair' ),
						'confirmReplacement' => __( 'Confirm replacement', 'ginani-wc-download-permission-repair' ),
						'alreadyCovered' => __( 'Already has this file. No action needed — older grant kept for reference:', 'ginani-wc-download-permission-repair' ),
						'newestBadge' => __( 'newest', 'ginani-wc-download-permission-repair' ),
						'useNewestAll' => __( 'Use newest file for every older file:', 'ginani-wc-download-permission-repair' ),
						'applyingAll' => __( 'Recording replacements…', 'ginani-wc-download-permission-repair' ),
						'unknownError'   => __( 'Unknown error.', 'ginani-wc-download-permission-repair' ),
						'ajaxFailed'     => __( 'AJAX request failed.', 'ginani-wc-download-permission-repair' ),
						'noResponse'     => __( 'No response text.', 'ginani-wc-download-permission-repair' ),
						'confirmLive'     => __( 'This will permanently update customer download permissions and product file mappings. Make sure you have a backup. Continue?', 'ginani-wc-download-permission-repair' ),
						'statusRunning'   => __( 'Repair in progress…', 'ginani-wc-download-permission-repair' ),
						'statusDone'      => __( 'Run complete.', 'ginani-wc-download-permission-repair' ),
						'statusAborted'   => __( 'Run stopped.', 'ginani-wc-download-permission-repair' ),
						'runSummary'      => __( 'Run summary', 'ginani-wc-download-permission-repair' ),
						'copyLog'         => __( 'Copy log', 'ginani-wc-download-permission-repair' ),
						'logLabel'        => __( 'Log', 'ginani-wc-download-permission-repair' ),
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
					color: #b6ffb6;
					padding: 16px;
					min-height: 260px;
					max-height: 520px;
					overflow: auto;
					white-space: pre-wrap;
					word-break: break-word;
					font-family: monospace;
					font-size: 13px;
					line-height: 1.5;
					margin: 0;
					border-radius: 0 0 4px 4px;
				}
				#ginani-repair-wrap .ginani-log {
					max-width: 980px;
					border: 1px solid #ccd0d4;
					border-radius: 4px;
					background: #111;
				}
				#ginani-repair-wrap .ginani-log-toolbar {
					display: flex;
					gap: 8px;
					align-items: center;
					padding: 8px 10px;
					background: #f6f7f7;
					border-bottom: 1px solid #ccd0d4;
					border-radius: 4px 4px 0 0;
				}
				#ginani-repair-wrap .ginani-log-title {
					font-weight: 600;
					margin-right: auto;
				}
				#ginani-repair-wrap .ginani-status {
					font-weight: 600;
					margin: 0 0 10px;
				}
				#ginani-repair-wrap .ginani-progress {
					height: 6px;
					border-radius: 3px;
					background: #e2e4e7;
					overflow: hidden;
					max-width: 980px;
					margin: 0 0 16px;
				}
				#ginani-repair-wrap .ginani-progress-bar {
					height: 100%;
					width: 40%;
					border-radius: 3px;
					background: #2271b1;
					animation: ginani-progress 1.1s ease-in-out infinite;
				}
				@keyframes ginani-progress {
					0% { margin-left: -40%; }
					100% { margin-left: 100%; }
				}
				#ginani-repair-wrap .ginani-summary {
					max-width: 980px;
					margin: 0 0 16px;
				}
				#ginani-repair-wrap .ginani-summary h3 {
					margin: 0 0 10px;
				}
				#ginani-repair-wrap .ginani-summary-grid {
					display: grid;
					grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
					gap: 10px;
				}
				#ginani-repair-wrap .ginani-stat {
					background: #fff;
					border: 1px solid #ccd0d4;
					border-radius: 4px;
					padding: 10px 12px;
				}
				#ginani-repair-wrap .ginani-stat-value {
					font-size: 22px;
					font-weight: 600;
					line-height: 1.2;
					color: #1d2327;
				}
				#ginani-repair-wrap .ginani-stat-value.ginani-warn { color: #d63638; }
				#ginani-repair-wrap .ginani-stat-label {
					color: #50575e;
					font-size: 12px;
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
	let repairScan     = {};
	let running        = false;
	let abortRequested = false;
	let totals         = {};
	const availableProducts = new Map();
	const historicalGrants = new Map();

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
			auto_mapped_replacements: 0,
			updated_customers:    0,
			errors:               0,
			blocked_reasons:      {}
		};
	}

	function log(msg) {
		const $box = $('#ginani_repair_log');
		$box[0].appendChild(document.createTextNode(msg + "\n"));
		$box[0].scrollTop = $box[0].scrollHeight;
	}

	function copyText(text) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).catch(function () { legacyCopy(text); });
		} else {
			legacyCopy(text);
		}
	}

	function legacyCopy(text) {
		const ta = document.createElement('textarea');
		ta.value = text;
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild(ta);
		ta.select();
		try { document.execCommand('copy'); } catch (err) {}
		document.body.removeChild(ta);
	}

	function setRunning(state) {
		running = state;
		$('#ginani_start_repair').prop('disabled', state);
		$('#ginani_stop_repair').prop('disabled', !state);
		$('#ginani-repair-wrap .form-table :input').prop('disabled', state);
		$('#ginani_progress').prop('hidden', !state);
		if (!state) {
			abortRequested = false;
		}
	}

	function startRepair() {
		if (running) {
			log(cfg.i18n.alreadyRunning);
			return;
		}

		const dryRun = $('#ginani_dry_run').is(':checked');
		if (!dryRun && !window.confirm(cfg.i18n.confirmLive)) {
			return;
		}

		page           = 1;
		repairScan     = { scan_start: 1 };
		abortRequested = false;
		resetTotals();
		availableProducts.clear();
		historicalGrants.clear();
		$('#ginani_historical_results').prop('hidden', true);
		$('#ginani_historical_results tbody').empty();
		$('#ginani_historical_status').text(cfg.i18n.starting);
		$('#ginani_repair_log').text('');
		$('#ginani_summary').prop('hidden', true);
		$('#ginani_summary .ginani-summary-grid').empty();
		setRunning(true);
		$('#ginani_repair_status').text(cfg.i18n.statusRunning);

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
			$('#ginani_repair_status').text(cfg.i18n.statusAborted);
			setRunning(false);
			return;
		}

		$.post(cfg.ajaxUrl, Object.assign({
			action:             cfg.action,
			nonce:              cfg.nonce,
			page:               page,
			order_id:           $('#ginani_order_id').val(),
			product_id:         $('#ginani_product_id').val(),
			date_from:          $('#ginani_date_from').val(),
			date_to:            $('#ginani_date_to').val(),
			dry_run:            $('#ginani_dry_run').is(':checked') ? 1 : 0,
			sync_current_files: $('#ginani_sync_current_files').is(':checked') ? 1 : 0,
			auto_single_file:   $('#ginani_auto_single_file').is(':checked') ? 1 : 0
		}, repairScan))
		.done(function (response) {
			if (!response || !response.success) {
				log('ERROR: ' + (response && response.data && response.data.message
					? response.data.message
					: cfg.i18n.unknownError));
				$('#ginani_repair_status').text(cfg.i18n.ajaxFailed);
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
			totals.auto_mapped_replacements += d.auto_mapped_replacements;
			totals.updated_customers    += d.updated_customers;
			Object.entries(d.blocked_reasons || {}).forEach(([reason, count]) => {
				totals.blocked_reasons[reason] = (totals.blocked_reasons[reason] || 0) + count;
			});
			d.file_issues.forEach(issue => log(issue));
			Object.values(d.available_products).forEach(product => availableProducts.set(product.id, product));
			d.historical_review.forEach(row => {
				const key = row.product_id + ':' + row.old_id;
				if (historicalGrants.has(key)) {
					const group = historicalGrants.get(key);
					group.count++;
					// Only "covered" when every order in the group already has the file.
					group.covered = !!(group.covered && row.covered);
				} else {
					historicalGrants.set(key, Object.assign({ count: 1 }, row));
				}
			});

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
				$('#ginani_repair_status').text(abortRequested ? cfg.i18n.statusAborted : cfg.i18n.statusDone);
				log(cfg.i18n.separator);
				log(abortRequested ? cfg.i18n.aborted : cfg.i18n.finished);
				log(cfg.i18n.totalOrders  + ' ' + totals.scanned_orders);
				log(cfg.i18n.totalChecked + ' ' + totals.checked_downloads);
				log(cfg.i18n.existing     + ' ' + totals.existing_permissions);
				log(cfg.i18n.missing      + ' ' + totals.missing_permissions);
				log(cfg.i18n.created      + ' ' + totals.created_permissions);
				log(cfg.i18n.skipped      + ' ' + totals.skipped_items);
				log(cfg.i18n.obsoletePermissions + ' ' + totals.obsolete_permissions);
				renderHistoricalReview();
				const preview = $('#ginani_dry_run').is(':checked');
				log((preview ? cfg.i18n.migratedPermissions : cfg.i18n.migratedPermissionsLive) + ' ' + totals.migrated_permissions);
				const grantLabel = $('#ginani_order_id').val()
					? (preview ? cfg.i18n.projectedAccess : cfg.i18n.confirmedAccess)
					: (preview ? cfg.i18n.bulkProjectedAccess : cfg.i18n.bulkCheckedAccess);
				log(grantLabel + ' ' + totals.usable_grants);
				log(cfg.i18n.blockedAccess + ' ' + totals.blocked_grants);
				const reasons = Object.entries(totals.blocked_reasons).sort((a, b) => b[1] - a[1]);
				if (reasons.length) {
					log(cfg.i18n.blockedReasons);
					reasons.forEach(([reason, count]) => log('  ' + reason + ' (' + count + ')'));
				}
				log(cfg.i18n.unusableFiles + ' ' + totals.unusable_files);
				log(cfg.i18n.unverifiedFiles + ' ' + totals.unverified_files);
				log(cfg.i18n.missingBillingEmail + ' ' + totals.missing_billing_email);
				log(cfg.i18n.blockedOrders + ' ' + totals.blocked_orders);
				log((preview ? cfg.i18n.updatedCustomers : cfg.i18n.updatedCustomersLive) + ' ' + totals.updated_customers);
				log((preview ? cfg.i18n.clearedExpiries : cfg.i18n.clearedExpiriesLive) + ' ' + totals.cleared_expiries);
				log(cfg.i18n.autoMapped + ' ' + totals.auto_mapped_replacements);
				log(cfg.i18n.errors       + ' ' + totals.errors);
				log(cfg.i18n.separator);
				log(availableProducts.size ? cfg.i18n.availableProducts : cfg.i18n.noAvailableProducts);
				availableProducts.forEach(product => log('#' + product.id + ' ' + product.name + ' (' + product.verified + '/' + product.configured + ')'));
				renderSummary(preview);
				setRunning(false);
				return;
			}

			repairScan = { scan_token: d.scan_token, scan_offset: d.scan_offset };
			page++;
			// Brief yield so the browser can repaint the log between batches.
			setTimeout(processBatch, 200);
		})
		.fail(function (xhr) {
			log(cfg.i18n.ajaxFailed);
			log(xhr.responseText || cfg.i18n.noResponse);
			$('#ginani_repair_status').text(cfg.i18n.ajaxFailed);
			setRunning(false);
		});
	}

	function formatBytes(bytes) {
		const n = Number(bytes) || 0;
		if (n <= 0) return '';
		const units = ['B', 'KB', 'MB', 'GB'];
		let value = n;
		let unit = 0;
		while (value >= 1024 && unit < units.length - 1) {
			value /= 1024;
			unit++;
		}
		return (unit === 0 ? value : value.toFixed(1)) + ' ' + units[unit];
	}

	function optionLabel(option) {
		const meta = [];
		if (option.modified) {
			meta.push(new Date(option.modified * 1000).toISOString().slice(0, 10));
		}
		if (option.size) meta.push(formatBytes(option.size));
		const suffix = meta.length ? ' — ' + meta.join(' · ') : '';
		return option.name + suffix + (option.newest ? ' (' + cfg.i18n.newestBadge + ')' : '');
	}

	function renderHistoricalReview() {
		const review = $('#ginani_historical_results');
		const body = review.find('tbody').empty();
		review.prop('hidden', !historicalGrants.size);
		$('#ginani_historical_status').text(historicalGrants.size
			? cfg.i18n.historicalGroups + ' ' + historicalGrants.size
			: cfg.i18n.noHistoricalGroups);

		// Group by product so a product's retired files are handled together.
		const products = new Map();
		historicalGrants.forEach(group => {
			if (!products.has(group.product_id)) {
				products.set(group.product_id, { id: group.product_id, name: group.product_name, groups: [] });
			}
			products.get(group.product_id).groups.push(group);
		});

		products.forEach(product => {
			const options = (product.groups.find(g => g.options && g.options.length) || { options: [] }).options;
			const newest = options.find(option => option.newest);
			const unmapped = product.groups.filter(group => !group.replacement);
			const grants = product.groups.reduce((sum, group) => sum + group.count, 0);

			const header = $('<tr>').appendTo(body);
			const headCell = $('<td colspan="3">').appendTo(header);
			$('<strong>').text('#' + product.id + ' ' + product.name).appendTo(headCell);
			$('<span>').text(' · ' + product.groups.length + ' older file(s), ' + grants + ' grant(s)').appendTo(headCell);

			if (newest && unmapped.length) {
				const bulk = $('<button type="button" class="button button-small" style="margin-left:12px">')
					.text(cfg.i18n.useNewestAll + ' ' + optionLabel(newest))
					.appendTo(headCell);
				const bulkStatus = $('<span role="status" style="margin-left:8px">').appendTo(headCell);
				bulk.on('click', async () => {
					bulk.prop('disabled', true);
					bulkStatus.text(cfg.i18n.applyingAll);
					let done = 0;
					let failed = 0;
					for (const group of unmapped) {
						try {
							const result = await $.post(cfg.ajaxUrl, {
								action: cfg.action, nonce: cfg.nonce, operation: 'confirm_replacement',
								permission_id: group.permission_id, replacement_id: newest.id
							});
							if (!result.success) throw new Error(result.data.message);
							group.replacement = optionLabel(newest);
							done++;
						} catch (error) {
							failed++;
						}
					}
					bulkStatus.text(done + ' ' + cfg.i18n.emailSaved + (failed ? ' · ' + failed + ' ' + cfg.i18n.emailFailed : ''));
					renderHistoricalReview();
				});
			}

			product.groups.forEach(group => {
				const entry = $('<tr>').appendTo(body);
				const label = '#' + group.product_id + ' ' + group.product_name;
				const details = $('<td>').appendTo(entry);
				$('<div>').text(label).appendTo(details);
				$('<code>').text(group.old_id).appendTo(details);
				const sample = $('<td>').appendTo(entry);
				$('<div>').text(cfg.i18n.historicalCount + ' ' + group.count).appendTo(sample);
				$('<a>').attr('href', group.order_url).text(cfg.i18n.emailOrder + ' #' + group.order_number).appendTo(sample);
				const controls = $('<td>').appendTo(entry);

				if (group.replacement) {
					const message = group.covered ? cfg.i18n.alreadyCovered : cfg.i18n.replacementRecorded;
					$('<span>').text(message + ' ' + group.replacement).appendTo(controls);
					return;
				}
				if (!group.options.length) {
					$('<span>').text(cfg.i18n.noReplacement).appendTo(controls);
					return;
				}

				const select = $('<select>').attr('aria-label', cfg.i18n.chooseReplacement + ' ' + label + ' ' + group.old_id).appendTo(controls);
				$('<option>').val('').text(cfg.i18n.chooseReplacement).appendTo(select);
				group.options.forEach(option => {
					$('<option>').val(option.id).text(optionLabel(option)).appendTo(select);
				});
				const save = $('<button type="button" class="button">').text(cfg.i18n.confirmReplacement).prop('disabled', true).appendTo(controls);
				const feedback = $('<p role="status">').appendTo(controls);
				select.on('change', () => save.prop('disabled', !select.val()));
				save.on('click', async () => {
					save.prop('disabled', true);
					select.prop('disabled', true);
					try {
						const result = await $.post(cfg.ajaxUrl, {
							action: cfg.action, nonce: cfg.nonce, operation: 'confirm_replacement',
							permission_id: group.permission_id, replacement_id: select.val()
						});
						if (!result.success) throw new Error(result.data.message);
						group.replacement = select.find(':selected').text();
						controls.text(cfg.i18n.replacementRecorded + ' ' + group.replacement);
					} catch (error) {
						feedback.text(error.message || cfg.i18n.ajaxFailed);
						select.prop('disabled', false);
						save.prop('disabled', false);
					}
				});
			});
		});
	}

	function labelFor(key, liveKey, preview) {
		return preview ? cfg.i18n[key] : cfg.i18n[liveKey];
	}

	function renderSummary(preview) {
		const items = [
			{ label: cfg.i18n.totalOrders, value: totals.scanned_orders },
			{ label: cfg.i18n.totalChecked, value: totals.checked_downloads },
			{ label: cfg.i18n.existing, value: totals.existing_permissions },
			{ label: cfg.i18n.missing, value: totals.missing_permissions },
			{ label: cfg.i18n.created, value: totals.created_permissions },
			{ label: cfg.i18n.skipped, value: totals.skipped_items },
			{ label: cfg.i18n.obsoletePermissions, value: totals.obsolete_permissions },
			{ label: labelFor('migratedPermissions', 'migratedPermissionsLive', preview), value: totals.migrated_permissions },
			{ label: cfg.i18n.blockedAccess, value: totals.blocked_grants },
			{ label: cfg.i18n.unusableFiles, value: totals.unusable_files },
			{ label: cfg.i18n.unverifiedFiles, value: totals.unverified_files },
			{ label: cfg.i18n.missingBillingEmail, value: totals.missing_billing_email },
			{ label: cfg.i18n.blockedOrders, value: totals.blocked_orders },
			{ label: labelFor('updatedCustomers', 'updatedCustomersLive', preview), value: totals.updated_customers },
			{ label: labelFor('clearedExpiries', 'clearedExpiriesLive', preview), value: totals.cleared_expiries },
			{ label: cfg.i18n.autoMapped, value: totals.auto_mapped_replacements },
			{ label: cfg.i18n.errors, value: totals.errors }
		];

		const grid = $('#ginani_summary .ginani-summary-grid').empty();
		items.forEach(item => {
			const label = String(item.label || '');
			const clean = label.slice(-1) === ':' ? label.slice(0, -1) : label;
			const stat = $('<div class="ginani-stat">').appendTo(grid);
			$('<div class="ginani-stat-value">').text(item.value).appendTo(stat);
			$('<div class="ginani-stat-label">').text(clean).appendTo(stat);
		});
		$('#ginani_summary').prop('hidden', false);
	}

	function initEmailReview() {
		const review = $('#ginani_email_review');
		if (!review.length) return;

		const table = $('#ginani_email_results');
		const body = table.find('tbody');
		const status = $('#ginani_email_status');
		const scan = $('#ginani_email_scan');
		const apply = $('#ginani_email_apply');
		const download = $('#ginani_email_export');
		let rows = [];
		let busy = false;

		function isEmail(value) {
			return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
		}

		function selectedRows() {
			return rows.filter(row => row.checkbox.prop('checked') && isEmail(row.input.val().trim()));
		}

		function refreshButtons() {
			scan.prop('disabled', busy);
			apply.prop('disabled', busy || !selectedRows().length);
			download.prop('disabled', busy || !rows.length);
			body.find('input').prop('disabled', busy);
			rows.forEach(row => row.sync && row.sync());
		}

		function request(fields) {
			return $.post(cfg.ajaxUrl, Object.assign({ action: cfg.emailAction, nonce: cfg.nonce }, fields)).then(response => {
				if (!response.success) throw new Error(response.data.message);
				return response.data;
			});
		}

		function addRow(row) {
			const entry = $('<tr>').appendTo(body);
			const approval = $('<td>').appendTo(entry);
			row.checkbox = $('<input type="checkbox">').attr('aria-label', cfg.i18n.approveEmail + ' #' + row.number).appendTo(approval);
			$('<td>').append($('<a>').attr('href', row.url).text('#' + row.number)).appendTo(entry);

			// Every row is editable: approving the suggestion is one option, typing the
			// verified address is the other. Rows the matcher could not resolve at all
			// previously had no checkbox and no way to be fixed.
			const emailCell = $('<td>').appendTo(entry);
			row.input = $('<input type="email" class="regular-text" style="width:100%" autocomplete="off">')
				.attr('aria-label', cfg.i18n.emailManual + ' #' + row.number)
				.val(row.email || '')
				.appendTo(emailCell);
			if (row.manual_token) {
				$('<p class="description" style="margin:4px 0 0">').text(cfg.i18n.emailManualHint).appendTo(emailCell);
			}

			const evidence = $('<td>').appendTo(entry);
			$('<div>').text(row.reason).appendTo(evidence);
			const details = row.evidence || [];
			details.forEach(detail => $('<div>').text(detail).appendTo(evidence));
			row.result = $('<div>').appendTo(evidence);

			row.sync = function () {
				const valid = isEmail(row.input.val().trim());
				if (!valid) {
					row.checkbox.prop('checked', false);
				}
				row.checkbox.prop('disabled', busy || !valid);
			};
			row.input.on('input', function () {
				row.sync();
				refreshButtons();
			});

			row.sync();
			rows.push(row);
		}

		body.on('change', 'input', refreshButtons);
		scan.on('click', async function () {
			busy = true;
			rows = [];
			body.empty();
			table.prop('hidden', true);
			refreshButtons();
			const dates = { date_from: $('#ginani_date_from').val(), date_to: $('#ginani_date_to').val() };
			let scanned = 0;
			let cursor = { scan_start: 1 };
			status.text(cfg.i18n.scanningEmails);
			try {
				while (true) {
					const data = await request(Object.assign({}, dates, cursor));
					data.rows.forEach(addRow);
					table.prop('hidden', !rows.length);
					scanned += data.scanned;
					status.text(cfg.i18n.totalOrders + ' ' + scanned + ' | ' + cfg.i18n.missingBillingEmailReview + ' ' + rows.length);
					if (data.done) break;
					cursor = { scan_token: data.scan_token, scan_offset: data.scan_offset };
				}
			} catch (error) {
				status.text(cfg.i18n.emailScanInterrupted + ' ' + (error.message || ''));
			} finally {
				busy = false;
				refreshButtons();
			}
		});

		apply.on('click', async function () {
			const selected = selectedRows();
			if (!selected.length) return;
			busy = true;
			refreshButtons();
			let saved = 0;
			let failed = 0;
			status.text(cfg.i18n.savingEmails);
			try {
				for (let offset = 0; offset < selected.length; offset += cfg.batchSize) {
					const batch = selected.slice(offset, offset + cfg.batchSize);
					const approved = {};
					const manual = {};
					batch.forEach(row => {
						const value = row.input.val().trim();
						// Unchanged suggestion uses the suggestion nonce; anything typed or
						// changed goes through the manual path with its own nonce.
						if (row.token && value === (row.email || '')) {
							approved[row.id] = row.token;
						} else {
							manual[row.id] = { email: value, token: row.manual_token };
						}
					});
					const data = await request({ operation: 'apply', approved, manual });
					batch.forEach(row => {
						const result = data.results[row.id];
						row.saveStatus = result === true ? cfg.i18n.emailSaved : (result || cfg.i18n.unknownError);
						row.result.text(row.saveStatus);
						row.checkbox.prop('checked', false);
						if (result === true) {
							saved++;
							row.token = '';
							row.email = row.input.val().trim();
							row.checkbox.remove();
							row.input.prop('readonly', true).removeAttr('aria-invalid');
						} else {
							failed++;
						}
					});
					status.text(cfg.i18n.emailSaved + ' ' + saved + ' | ' + cfg.i18n.emailFailed + ' ' + failed);
				}
			} catch (error) {
				status.text(cfg.i18n.emailApplyInterrupted + ' ' + saved + '. ' + (error.message || ''));
			} finally {
				busy = false;
				refreshButtons();
			}
		});

		download.on('click', function () {
			function csvCell(value) {
				let cell = String(value || '');
				if (/^[\s]*[=+\-@]|^[\t\r\n]/.test(cell)) cell = "'" + cell;
				return '"' + cell.replace(/"/g, '""') + '"';
			}
			const lines = [csvCell(cfg.i18n.emailOrder) + ',' + csvCell(cfg.i18n.emailSuggested) + ',' + csvCell(cfg.i18n.emailMatch) + ',' + csvCell(cfg.i18n.emailResult)];
			rows.forEach(row => lines.push([row.number, row.input ? row.input.val().trim() : row.email, [row.reason].concat(row.evidence || []).join(' | '), row.saveStatus].map(csvCell).join(',')));
			const url = URL.createObjectURL(new Blob(['\ufeff', lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
			const link = $('<a>').attr({ href: url, download: 'missing-billing-emails.csv' }).appendTo(document.body);
			link[0].click();
			link.remove();
			setTimeout(() => URL.revokeObjectURL(url), 1000);
		});
	}


	$(function () {
		initEmailReview();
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

		$('#ginani_copy_log').on('click', function (e) {
			e.preventDefault();
			copyText($('#ginani_repair_log').text());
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
					<?php esc_html_e( 'This admin-only tool scans processing and completed orders and adds missing download permissions. It does not delete existing permissions.', 'ginani-wc-download-permission-repair' ); ?>
				</p>

				<div class="notice notice-warning inline">
					<p>
						<strong><?php esc_html_e( 'Important:', 'ginani-wc-download-permission-repair' ); ?></strong>
						<?php esc_html_e( 'Back up your database before running a live repair. Run a dry run first.', 'ginani-wc-download-permission-repair' ); ?>
					</p>
				</div>

				<p>
					<a href="#ginani_historical_review"><?php esc_html_e( 'Review historical download grants', 'ginani-wc-download-permission-repair' ); ?></a>
					<?php if ( current_user_can( 'edit_shop_orders' ) ) : ?>
						<span aria-hidden="true"> · </span><a href="#ginani_email_review"><?php esc_html_e( 'Review missing billing emails', 'ginani-wc-download-permission-repair' ); ?></a>
					<?php endif; ?>
				</p>

				<div class="ginani-card">
					<h2><?php esc_html_e( 'Repair Settings', 'ginani-wc-download-permission-repair' ); ?></h2>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="ginani_order_id"><?php esc_html_e( 'Order ID', 'ginani-wc-download-permission-repair' ); ?></label>
							</th>
							<td>
								<input type="number" id="ginani_order_id" min="1">
								<p class="description"><?php esc_html_e( 'Optional. Check one order and show why any purchased item was skipped. Use the order ID from the edit screen URL. The date range is used for bulk repair.', 'ginani-wc-download-permission-repair' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="ginani_product_id"><?php esc_html_e( 'Product ID', 'ginani-wc-download-permission-repair' ); ?></label>
							</th>
							<td>
								<input type="number" id="ginani_product_id" value="" min="1" style="width:180px;">
								<p class="description">
									<?php esc_html_e( 'Optional. Enter the affected product ID to repair only that product. Leave blank to scan all downloadable products in processing and completed orders.', 'ginani-wc-download-permission-repair' ); ?>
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
								<p class="description"><?php esc_html_e( 'Leave Product ID blank to sync all products on processing and completed orders in the date range. Sync carries over existing permissions when a replacement was recorded. Unmatched historical permissions and files still listed on the product are kept.', 'ginani-wc-download-permission-repair' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Single-file auto-map', 'ginani-wc-download-permission-repair' ); ?></th>
							<td>
								<label>
									<input type="checkbox" id="ginani_auto_single_file">
									<?php esc_html_e( 'Treat an older grant as replaced when the product has exactly one usable download file', 'ginani-wc-download-permission-repair' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'For products whose file was replaced but whose old-to-new mapping was never recorded. Only applies when exactly one usable file exists, so the replacement is unambiguous; products with more than one file are never auto-mapped. The mapping is saved on the product and the existing grant is carried over with its remaining count. Schedule a backup before running live.', 'ginani-wc-download-permission-repair' ); ?></p>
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
					</div>
				</div>

				<?php if ( current_user_can( 'edit_shop_orders' ) ) : ?>
					<div class="ginani-card" id="ginani_email_review">
						<h2><?php esc_html_e( 'Review missing billing emails', 'ginani-wc-download-permission-repair' ); ?></h2>
						<p><?php esc_html_e( 'Scan eligible Processing and Completed orders using the order dates above. Review each suggested email, then apply the selected emails together. Run download repair afterward.', 'ginani-wc-download-permission-repair' ); ?></p>
						<div class="ginani-actions">
							<button type="button" class="button" id="ginani_email_scan"><?php esc_html_e( 'Scan missing emails', 'ginani-wc-download-permission-repair' ); ?></button>
							<button type="button" class="button" id="ginani_email_export" disabled><?php esc_html_e( 'Download CSV', 'ginani-wc-download-permission-repair' ); ?></button>
							<button type="button" class="button button-primary" id="ginani_email_apply" disabled><?php esc_html_e( 'Apply selected emails', 'ginani-wc-download-permission-repair' ); ?></button>
						</div>
						<p id="ginani_email_status" role="status"></p>
						<table class="widefat striped" id="ginani_email_results" hidden>
							<thead><tr>
								<th scope="col"><?php esc_html_e( 'Approve', 'ginani-wc-download-permission-repair' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Order', 'ginani-wc-download-permission-repair' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Billing email', 'ginani-wc-download-permission-repair' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Match and status', 'ginani-wc-download-permission-repair' ); ?></th>
							</tr></thead>
							<tbody></tbody>
						</table>
					</div>
				<?php endif; ?>

				<div class="ginani-card" id="ginani_historical_review">
					<h2><?php esc_html_e( 'Review historical download grants', 'ginani-wc-download-permission-repair' ); ?></h2>
					<p><?php esc_html_e( 'Run a dry run to list grants for files that are no longer on the product. Confirm a replacement only when you know which current file is the same purchase. A confirmation applies to this old file ID for this product across orders. Run bulk sync afterward to carry the original grants over.', 'ginani-wc-download-permission-repair' ); ?></p>
					<p id="ginani_historical_status" role="status"><?php esc_html_e( 'No scan results yet.', 'ginani-wc-download-permission-repair' ); ?></p>
					<table class="widefat striped" id="ginani_historical_results" hidden>
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Product and old file ID', 'ginani-wc-download-permission-repair' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Grants and sample order', 'ginani-wc-download-permission-repair' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Replacement', 'ginani-wc-download-permission-repair' ); ?></th>
						</tr></thead>
						<tbody></tbody>
					</table>
				</div>

				<h2><?php esc_html_e( 'Progress', 'ginani-wc-download-permission-repair' ); ?></h2>
				<p id="ginani_repair_status" class="ginani-status" role="status" aria-live="polite"><?php esc_html_e( 'Ready. Choose your options and run a dry run first.', 'ginani-wc-download-permission-repair' ); ?></p>
				<div id="ginani_progress" class="ginani-progress" hidden><div class="ginani-progress-bar"></div></div>

				<div id="ginani_summary" class="ginani-summary" hidden>
					<h3><?php esc_html_e( 'Run summary', 'ginani-wc-download-permission-repair' ); ?></h3>
					<div class="ginani-summary-grid"></div>
				</div>

				<div class="ginani-log">
					<div class="ginani-log-toolbar">
						<span class="ginani-log-title"><?php esc_html_e( 'Log', 'ginani-wc-download-permission-repair' ); ?></span>
						<button type="button" class="button button-small" id="ginani_copy_log"><?php esc_html_e( 'Copy log', 'ginani-wc-download-permission-repair' ); ?></button>
						<button type="button" class="button button-small" id="ginani_clear_log"><?php esc_html_e( 'Clear Log', 'ginani-wc-download-permission-repair' ); ?></button>
					</div>
					<pre id="ginani_repair_log" tabindex="0" aria-live="polite"></pre>
				</div>
			</div>
			<?php
		}

		// -------------------------------------------------------------------------
		// AJAX handler
		// -------------------------------------------------------------------------

		public static function ajax_billing_email_review() {
			check_ajax_referer( self::NONCE_ACTION, 'nonce' );
			if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_shop_orders' ) || ! function_exists( 'wc_get_orders' ) ) {
				wp_send_json_error( [ 'message' => __( 'Permission denied.', 'ginani-wc-download-permission-repair' ) ] );
			}

			if ( 'apply' === ( $_POST['operation'] ?? '' ) ) {
				$approved = $_POST['approved'] ?? [];
				$manual   = $_POST['manual'] ?? [];
				if ( ! is_array( $approved ) || ! is_array( $manual ) || ( count( $approved ) + count( $manual ) ) > self::BATCH_SIZE ) {
					wp_send_json_error( [ 'message' => __( 'Invalid approval batch.', 'ginani-wc-download-permission-repair' ) ] );
				}
				$results = [];
				foreach ( $approved as $id => $token ) {
					$id = absint( $id );
					if ( $id && is_string( $token ) ) {
						$results[ $id ] = self::apply_billing_email( $id, wp_unslash( $token ) );
					}
				}
				foreach ( $manual as $id => $payload ) {
					$id = absint( $id );
					if ( ! $id || ! is_array( $payload ) ) {
						continue;
					}
					$email = isset( $payload['email'] ) && is_string( $payload['email'] ) ? wp_unslash( $payload['email'] ) : '';
					$token = isset( $payload['token'] ) && is_string( $payload['token'] ) ? wp_unslash( $payload['token'] ) : '';
					$results[ $id ] = self::apply_manual_billing_email( $id, $email, $token );
				}
				wp_send_json_success( [ 'results' => $results ] );
			}

			$page = max( 1, absint( $_POST['page'] ?? 1 ) );
			$range = self::build_date_created_query(
				sanitize_text_field( wp_unslash( $_POST['date_from'] ?? '' ) ),
				sanitize_text_field( wp_unslash( $_POST['date_to'] ?? '' ) )
			);
			if ( is_wp_error( $range ) ) {
				wp_send_json_error( [ 'message' => $range->get_error_message() ] );
			}
			$args = [
				'type'     => 'shop_order',
				'status'   => self::REPAIR_STATUSES,
				'limit'    => 100,
				'paged'    => $page,
				'paginate' => true,
				'orderby'  => 'ID',
				'order'    => 'ASC',
			];
			if ( $range ) {
				$args['date_created'] = $range;
			}

			[ $orders, $done, $cursor ] = self::get_scan_batch( $args, 'emails' );
			$rows = [];
			foreach ( $orders as $order ) {
				if ( is_email( $order->get_billing_email( 'edit' ) )
					|| ! current_user_can( 'edit_shop_order', $order->get_id() )
					|| ! $order->is_download_permitted() ) {
					continue;
				}
				$suggestion = self::billing_email_suggestion( $order );
				$rows[] = [
					'id'      => $order->get_id(),
					'number'  => $order->get_order_number(),
					'url'     => $order->get_edit_order_url(),
					'email'   => $suggestion['email'] ?? '',
					'reason'  => $suggestion['reason'],
					'evidence' => $suggestion['evidence'] ?? [],
					'token'   => isset( $suggestion['email'] ) ? wp_create_nonce( self::email_approval_action( $order, $suggestion ) ) : '',
					'manual_token' => wp_create_nonce( self::manual_email_action( $order ) ),
				];
			}
			wp_send_json_success( [
				'rows'    => $rows,
				'scanned' => count( $orders ),
				'done'    => $done,
			] + $cursor );
		}

		private static function billing_email_suggestion( WC_Order $order ) {
			$customer_id = $order->get_customer_id();
			if ( $customer_id ) {
				$customer = get_user_by( 'id', $customer_id );
				$details = $customer ? self::account_billing_email( $customer ) : [];
				return $details
					? $details + [ 'account' => $customer_id, 'reason' => __( 'Linked customer account', 'ginani-wc-download-permission-repair' ) ]
					: [ 'reason' => __( 'Linked account has no valid email', 'ginani-wc-download-permission-repair' ) ];
			}

			$first = trim( $order->get_billing_first_name() );
			$last = trim( $order->get_billing_last_name() );
			$phone = preg_replace( '/\D/', '', $order->get_billing_phone() );
			$street = trim( $order->get_billing_address_1() );
			$postcode = trim( $order->get_billing_postcode() );
			$country = $order->get_billing_country();
			$has_address = $street && $postcode && $country;
			if ( ! $first || ! $last ) {
				return [ 'reason' => __( 'Guest order needs a billing first and last name', 'ginani-wc-download-permission-repair' ) ];
			}

			$accounts = get_users( [
				'number' => 51,
				'meta_query' => [
					'relation' => 'OR',
					[
						'relation' => 'AND',
						[ 'key' => 'billing_first_name', 'value' => $first ],
						[ 'key' => 'billing_last_name', 'value' => $last ],
					],
					[
						'relation' => 'AND',
						[ 'key' => 'first_name', 'value' => $first ],
						[ 'key' => 'last_name', 'value' => $last ],
					],
				],
			] );
			$ambiguous = [ 'reason' => __( 'Multiple accounts could match. Review the order manually.', 'ginani-wc-download-permission-repair' ) ];
			if ( count( $accounts ) > 50 ) {
				return $ambiguous;
			}

			$match = null;
			$expected_name = [ mb_strtolower( $first ), mb_strtolower( $last ) ];
			foreach ( $accounts as $account ) {
				$billing_name = [ mb_strtolower( trim( (string) $account->billing_first_name ) ), mb_strtolower( trim( (string) $account->billing_last_name ) ) ];
				$profile_name = [ mb_strtolower( trim( (string) $account->first_name ) ), mb_strtolower( trim( (string) $account->last_name ) ) ];
				if ( $expected_name !== $billing_name && $expected_name !== $profile_name ) {
					continue;
				}

				$account_country = $account->billing_country;
				$account_phone = preg_replace( '/\D/', '', (string) $account->billing_phone );
				$phone_comparable = strlen( $phone ) >= 7 && strlen( $account_phone ) >= 7;
				$phone_matches = $phone_comparable && $phone === $account_phone
					&& ( ! $country || ! $account_country || $country === $account_country );
				$address_comparable = $has_address && $account_country && trim( (string) $account->billing_address_1 ) && trim( (string) $account->billing_postcode );
				$address_matches = $address_comparable && $country === $account_country
					&& 0 === strcasecmp( $street, trim( (string) $account->billing_address_1 ) )
					&& 0 === strcasecmp( $postcode, trim( (string) $account->billing_postcode ) )
					&& 0 === strcasecmp( trim( $order->get_billing_address_2() ), trim( (string) $account->billing_address_2 ) );
				if ( null !== $match ) {
					return $ambiguous;
				}
				$match = self::account_billing_email( $account ) + [
					'account' => $account->ID,
					'reason'  => __( 'Guest match: full name only', 'ginani-wc-download-permission-repair' ),
				];
				if ( $phone_matches ) {
					$match['reason'] = __( 'Guest match: full name and phone', 'ginani-wc-download-permission-repair' );
				} elseif ( $address_matches ) {
					$match['reason'] = __( 'Guest match: full name and billing address', 'ginani-wc-download-permission-repair' );
				}
				if ( $phone_comparable ) {
					$match['evidence'][] = sprintf(
						__( 'Phone endings: order %1$s, account %2$s.', 'ginani-wc-download-permission-repair' ),
						substr( $phone, -4 ),
						substr( $account_phone, -4 )
					);
					if ( ! $phone_matches ) {
						$match['evidence'][] = __( 'The full phone numbers or billing countries differ.', 'ginani-wc-download-permission-repair' );
					}
				}
				if ( $address_comparable ) {
					$match['evidence'][] = $address_matches
						? __( 'Street, postcode, and billing country match.', 'ginani-wc-download-permission-repair' )
						: __( 'The saved billing addresses differ. Review before approving.', 'ginani-wc-download-permission-repair' );
				}
			}

			if ( empty( $match['email'] ) ) {
				return [ 'reason' => __( 'No unique matching account with a valid email was found', 'ginani-wc-download-permission-repair' ) ];
			}
			return $match;
		}

		private static function account_billing_email( WP_User $account ) {
			$is_billing = is_email( $account->billing_email );
			$email = $is_billing ? $account->billing_email : $account->user_email;
			if ( ! is_email( $email ) ) {
				return [];
			}

			return [
				'email' => $email,
				'evidence' => [
					$is_billing
						? sprintf( __( 'Account #%d · billing email', 'ginani-wc-download-permission-repair' ), $account->ID )
						: sprintf( __( 'Account #%d · WordPress account email', 'ginani-wc-download-permission-repair' ), $account->ID ),
				],
			];
		}

		private static function email_approval_action( WC_Order $order, array $suggestion ) {
			return 'ginani_billing_email_' . $order->get_id() . '_' . hash(
				'sha256',
				wp_json_encode( [ $order->get_billing_email( 'edit' ), $order->get_customer_id(), $suggestion ] )
			);
		}

		private static function apply_billing_email( $id, $token ) {
			global $wpdb;
			if ( ! current_user_can( 'edit_shop_order', $id ) ) {
				return __( 'You cannot edit this order.', 'ginani-wc-download-permission-repair' );
			}

			$lock = 'ginani-email:' . md5( $wpdb->prefix . '|' . $id );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
				return __( 'Order is busy. Retry the approval.', 'ginani-wc-download-permission-repair' );
			}

			try {
				$order = wc_get_order( $id );
				if ( ! $order || 'shop_order' !== $order->get_type() || ! $order->has_status( self::REPAIR_STATUSES ) || ! $order->is_download_permitted() || is_email( $order->get_billing_email( 'edit' ) ) ) {
					return __( 'Order status or billing email changed. Scan again.', 'ginani-wc-download-permission-repair' );
				}
				$suggestion = self::billing_email_suggestion( $order );
				if ( empty( $suggestion['email'] ) || ! wp_verify_nonce( $token, self::email_approval_action( $order, $suggestion ) ) ) {
					return __( 'Suggestion changed or expired. Scan again.', 'ginani-wc-download-permission-repair' );
				}
				return self::save_reviewed_billing_email( $order, $suggestion['email'] );
			} catch ( Exception $e ) {
				return __( 'Could not save the order.', 'ginani-wc-download-permission-repair' );
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}

		private static function manual_email_action( WC_Order $order ) {
			return 'ginani_manual_billing_email_' . $order->get_id() . '_' . hash(
				'sha256',
				wp_json_encode( [ $order->get_billing_email( 'edit' ), $order->get_customer_id() ] )
			);
		}

		/**
		 * Save an address an administrator typed, rather than one the matcher suggested.
		 * Same locking and transactional write as the suggestion path.
		 */
		private static function apply_manual_billing_email( $id, $email, $token ) {
			global $wpdb;

			if ( ! current_user_can( 'edit_shop_order', $id ) ) {
				return __( 'You cannot edit this order.', 'ginani-wc-download-permission-repair' );
			}

			$email = sanitize_email( $email );
			if ( '' === $email || ! is_email( $email ) ) {
				return __( 'Enter a valid billing email address.', 'ginani-wc-download-permission-repair' );
			}

			$lock = 'ginani-email:' . md5( $wpdb->prefix . '|' . $id );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
				return __( 'Order is busy. Retry the approval.', 'ginani-wc-download-permission-repair' );
			}

			try {
				$order = wc_get_order( $id );
				if ( ! $order || 'shop_order' !== $order->get_type() || ! $order->has_status( self::REPAIR_STATUSES ) || ! $order->is_download_permitted() || is_email( $order->get_billing_email( 'edit' ) ) ) {
					return __( 'Order status or billing email changed. Scan again.', 'ginani-wc-download-permission-repair' );
				}
				if ( ! wp_verify_nonce( $token, self::manual_email_action( $order ) ) ) {
					return __( 'This form expired. Scan the orders again.', 'ginani-wc-download-permission-repair' );
				}
				return self::save_reviewed_billing_email( $order, $email );
			} catch ( Exception $e ) {
				return __( 'Could not save the order.', 'ginani-wc-download-permission-repair' );
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}

		private static function save_reviewed_billing_email( WC_Order $order, $email ) {
			global $wpdb;

			$id = $order->get_id();
			$hpos = self::uses_hpos();
			$tables = $hpos
				? [ $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_order_addresses' ]
				: [ $wpdb->posts, $wpdb->postmeta ];
			$engines = $wpdb->get_col( $wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s)',
				...$tables
			) );
			if ( [ 'innodb', 'innodb' ] !== array_map( 'strtolower', $engines ) ) {
				return __( 'Bulk approval needs transactional order storage. Edit this order individually.', 'ginani-wc-download-permission-repair' );
			}

			// A range lock also covers a billing email row that does not yet exist.
			if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' )
				|| false === $wpdb->query( 'START TRANSACTION' ) ) {
				return __( 'Could not lock the order for approval. Retry the approval.', 'ginani-wc-download-permission-repair' );
			}

			$committed = false;
			try {
				$stored = self::lock_billing_email_rows( $id, $hpos, 'wc-' . $order->get_status( 'edit' ) );
				$expected = (string) $order->get_billing_email( 'edit' );
				if ( null === $stored || array_diff( $stored, [ $expected ] ) || ! $order->is_download_permitted() ) {
					return __( 'Order status or billing email changed. Scan again.', 'ginani-wc-download-permission-repair' );
				}

				$order->set_billing_email( $email );
				$order->save();
				$stored = self::lock_billing_email_rows( $id, $hpos, 'wc-' . $order->get_status( 'edit' ) );
				if ( ! $stored || array_diff( $stored, [ $email ] ) || false === $wpdb->query( 'COMMIT' ) ) {
					return __( 'Could not save the order.', 'ginani-wc-download-permission-repair' );
				}

				$committed = true;
				return true;
			} finally {
				if ( ! $committed ) {
					$wpdb->query( 'ROLLBACK' );
				}
				// WooCommerce invalidates its caches during save. Clear them again
				// after the transaction so another reader cannot keep a pre-save copy.
				clean_post_cache( $id );
				if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
					wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
				}
			}
		}

		private static function lock_billing_email_rows( $id, $hpos, $expected_status ) {
			global $wpdb;

			if ( $hpos ) {
				$order = $wpdb->get_row( $wpdb->prepare(
					"SELECT status, billing_email FROM {$wpdb->prefix}wc_orders WHERE id = %d AND type = 'shop_order' FOR UPDATE",
					$id
				) );
				if ( ! $order || $expected_status !== $order->status ) {
					return null;
				}

				$addresses = $wpdb->get_col( $wpdb->prepare(
					"SELECT email FROM {$wpdb->prefix}wc_order_addresses WHERE order_id = %d AND address_type = 'billing' FOR UPDATE",
					$id
				) );
				return $wpdb->last_error ? null : array_map( 'strval', array_merge( [ $order->billing_email ], $addresses ) );
			}

			$status = $wpdb->get_var( $wpdb->prepare(
				"SELECT post_status FROM {$wpdb->posts} WHERE ID = %d AND post_type = 'shop_order' FOR UPDATE",
				$id
			) );
			if ( $expected_status !== $status ) {
				return null;
			}

			$values = $wpdb->get_col( $wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} FORCE INDEX (post_id)
				 WHERE post_id = %d AND meta_key = '_billing_email' FOR UPDATE",
				$id
			) );
			return $wpdb->last_error ? null : array_map( 'strval', $values ?: [ '' ] );
		}

		/**
		 * Freeze the order IDs at the start so status changes do not shift later batches.
		 */
		private static function get_scan_batch( array $args, $scope ) {
			$token = isset( $_POST['scan_token'] ) && is_string( $_POST['scan_token'] ) ? wp_unslash( $_POST['scan_token'] ) : '';
			if ( '' === $token && empty( $_POST['scan_start'] ) ) {
				// Preserve compatibility with requests from an older open admin tab.
				$result = wc_get_orders( $args );
				return [ $result->orders, $args['paged'] >= (int) $result->max_num_pages, [] ];
			}

			$prefix = 'ginani_scan_' . $scope . '_' . get_current_user_id() . '_';
			$offset = absint( $_POST['scan_offset'] ?? 0 );
			if ( '' === $token ) {
				$token = wp_generate_uuid4();
				$offset = 0;
				$query = $args;
				unset( $query['paged'] );
				$query['limit'] = -1;
				$query['paginate'] = false;
				$query['return'] = 'ids';
				$ids = wc_get_orders( $query );
				if ( ! set_transient( $prefix . $token, $ids, 2 * HOUR_IN_SECONDS ) ) {
					wp_send_json_error( [ 'message' => __( 'Could not start the scan. Try again.', 'ginani-wc-download-permission-repair' ) ] );
				}
			} else {
				$ids = wp_is_uuid( $token, 4 ) ? get_transient( $prefix . $token ) : false;
				if ( ! is_array( $ids ) ) {
					wp_send_json_error( [ 'message' => __( 'This scan expired. Start a new scan.', 'ginani-wc-download-permission-repair' ) ] );
				}
			}

			$orders = [];
			$batch_ids = array_slice( $ids, $offset, $args['limit'] );
			foreach ( $batch_ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order instanceof WC_Order && $order->has_status( $args['status'] ) ) {
					$orders[] = $order;
				}
			}
			$next_offset = $offset + count( $batch_ids );
			return [
				$orders,
				$next_offset >= count( $ids ),
				[ 'scan_token' => $token, 'scan_offset' => $next_offset ],
			];
		}

		private static function confirm_historical_replacement() {
			global $wpdb;
			$permission_id = absint( $_POST['permission_id'] ?? 0 );
			$new_id = isset( $_POST['replacement_id'] ) && is_string( $_POST['replacement_id'] ) ? wp_unslash( $_POST['replacement_id'] ) : '';
			try {
				$permission = new WC_Customer_Download( $permission_id );
			} catch ( Exception $e ) {
				wp_send_json_error( [ 'message' => __( 'The grant no longer exists. Rescan to review current grants.', 'ginani-wc-download-permission-repair' ) ] );
			}
			$product_id = $permission->get_product_id();
			$order_id = $permission->get_order_id();
			if ( ! $permission->get_id() || ! $product_id || ! $order_id
				|| ! current_user_can( 'edit_post', $product_id ) || ! current_user_can( 'edit_shop_order', $order_id ) ) {
				wp_send_json_error( [ 'message' => __( 'You cannot edit this order or product.', 'ginani-wc-download-permission-repair' ) ] );
			}

			$lock = 'ginani-replacement:' . md5( $wpdb->prefix . '|' . $product_id );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
				wp_send_json_error( [ 'message' => __( 'This product is busy. Try again.', 'ginani-wc-download-permission-repair' ) ] );
			}

			try {
				$result = self::save_historical_replacement( $permission, $new_id );
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( [ 'message' => $result->get_error_message() ] );
			}
			wp_send_json_success();
		}

		private static function save_historical_replacement( WC_Customer_Download $permission, $new_id ) {
			$order = wc_get_order( $permission->get_order_id() );
			$product = wc_get_product( $permission->get_product_id() );
			$old_id = $permission->get_download_id();
			if ( ! $order || ! $product || ! $product->is_downloadable() || ! $order->has_status( self::REPAIR_STATUSES ) || ! $order->is_download_permitted() ) {
				return new WP_Error( 'not_eligible', __( 'This order and product are no longer eligible for repair.', 'ginani-wc-download-permission-repair' ) );
			}
			$purchased = false;
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				$item_product_id = $item->get_variation_id() ?: $item->get_product_id();
				if ( $product->get_id() === $item_product_id && self::unrefunded_quantity( $order, $item ) > 0 ) {
					$purchased = true;
					break;
				}
			}

			$issues = [];
			$files = self::check_product_files( $product, $issues );
			if ( ! $purchased || '' === $old_id || isset( $files[ $old_id ] ) || 'usable' !== ( $files[ $new_id ] ?? '' ) ) {
				return new WP_Error( 'files_changed', __( 'The original grant or replacement is no longer eligible. Rescan to review the current files.', 'ginani-wc-download-permission-repair' ) );
			}

			$product_id = $product->get_id();
			$previous = get_post_meta( $product_id, self::REPLACEMENT_META, true );
			$replacements = is_array( $previous ) ? $previous : [];
			if ( isset( $replacements[ $old_id ] ) ) {
				return $replacements[ $old_id ] === $new_id ? true : new WP_Error( 'replacement_conflict', __( 'A different replacement is already recorded for this file.', 'ginani-wc-download-permission-repair' ) );
			}

			$replacements[ $old_id ] = $new_id;
			$saved = metadata_exists( 'post', $product_id, self::REPLACEMENT_META )
				? update_post_meta( $product_id, self::REPLACEMENT_META, wp_slash( $replacements ), $previous )
				: add_post_meta( $product_id, self::REPLACEMENT_META, wp_slash( $replacements ), true );
			return $saved ? true : new WP_Error( 'replacement_not_saved', __( 'Could not save the replacement. Rescan and try again.', 'ginani-wc-download-permission-repair' ) );
		}

		public static function ajax_repair_downloads() {
			if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_shop_orders' ) ) {
				wp_send_json_error( [ 'message' => __( 'Permission denied.', 'ginani-wc-download-permission-repair' ) ] );
			}

			check_ajax_referer( self::NONCE_ACTION, 'nonce' );

			if ( ! class_exists( 'WooCommerce' ) ) {
				wp_send_json_error( [ 'message' => __( 'WooCommerce is not active.', 'ginani-wc-download-permission-repair' ) ] );
			}

			if ( 'confirm_replacement' === ( $_POST['operation'] ?? '' ) ) {
				self::confirm_historical_replacement();
			}

			$page               = isset( $_POST['page'] )       ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;
			$order_id_filter = absint( $_POST['order_id'] ?? 0 );
			$product_id_filter  = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) )     : 0;
			$date_from          = isset( $_POST['date_from'] )  ? sanitize_text_field( wp_unslash( $_POST['date_from'] ) ) : '';
			$date_to            = isset( $_POST['date_to'] )    ? sanitize_text_field( wp_unslash( $_POST['date_to'] ) )   : '';
			$dry_run            = ( $_POST['dry_run'] ?? '' ) !== '0';
			$sync_current_files = ! empty( $_POST['sync_current_files'] );
			$auto_single_file   = ! empty( $_POST['auto_single_file'] );
			if ( $sync_current_files && $product_id_filter && ( ! current_user_can( 'edit_post', $product_id_filter ) || ! wc_get_product( $product_id_filter ) ) ) {
				wp_send_json_error( [ 'message' => __( 'Enter the ID of the product or variation you can edit to run bulk regeneration.', 'ginani-wc-download-permission-repair' ) ] );
			}

			$args = [
				'status'   => self::REPAIR_STATUSES,
				'limit'    => self::BATCH_SIZE,
				'paged'    => $page,
				'paginate' => true,
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'type'     => 'shop_order',
			];

			if ( $order_id_filter ) {
				$order = wc_get_order( $order_id_filter );
				if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || ! current_user_can( 'edit_shop_order', $order_id_filter ) ) {
					wp_send_json_error( [ 'message' => __( 'Enter the ID of an order you can edit.', 'ginani-wc-download-permission-repair' ) ] );
				}
				$orders = [ $order ];
				$done = true;
				$cursor = [];
			} else {
				$date_created = self::build_date_created_query( $date_from, $date_to );
				if ( is_wp_error( $date_created ) ) {
					wp_send_json_error( [ 'message' => $date_created->get_error_message() ] );
				}
				if ( $date_created ) {
					$args['date_created'] = $date_created;
				}
				[ $orders, $done, $cursor ] = self::get_scan_batch( $args, 'repair' );
			}

			$stats = [
				'scanned_orders'       => 0,
				'checked_downloads'    => 0,
				'existing_permissions' => 0,
				'missing_permissions'  => 0,
				'created_permissions'  => 0,
				'skipped_items'        => 0,
				'obsolete_permissions' => 0,
				'historical_review'    => [],
				'migrated_permissions'  => 0,
				'usable_grants'        => 0,
				'blocked_grants'       => 0,
				'unusable_files'       => 0,
				'unverified_files'     => 0,
				'blocked_orders'       => 0,
				'missing_billing_email' => 0,
				'cleared_expiries'     => 0,
				'updated_customers'   => 0,
				'auto_mapped_replacements' => 0,
				'file_issues'          => [],
				'available_products'  => [],
				'blocked_reasons'      => [],
				'errors'               => 0,
				'done'                 => $done,
			] + $cursor;

			$file_checks = [];
			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
					continue;
				}

				$stats['scanned_orders']++;
				if ( ! $order->has_status( self::REPAIR_STATUSES ) || ! $order->is_download_permitted() ) {
					$stats['blocked_orders']++;
					if ( $order_id_filter ) {
						$stats['file_issues'][] = sprintf( __( 'Order #%1$s: WooCommerce download access is unavailable for this order (status: %2$s).', 'ginani-wc-download-permission-repair' ), $order->get_order_number(), wc_get_order_status_name( $order->get_status() ) );
					}
					continue;
				}

				$purchased = [];
				foreach ( $order->get_items( 'line_item' ) as $item ) {
					$quantity = self::unrefunded_quantity( $order, $item );
					$product = $item->get_product();
					if ( ! $product instanceof WC_Product || $quantity <= 0 ) {
						$stats['skipped_items']++;
						if ( $order_id_filter ) {
							$reason = ! $product instanceof WC_Product
								? __( 'The original product or variation no longer exists.', 'ginani-wc-download-permission-repair' )
								: __( 'No purchased quantity remains after refunds.', 'ginani-wc-download-permission-repair' );
							$stats['file_issues'][] = sprintf( __( 'Order #%1$s, item %2$s: %3$s', 'ginani-wc-download-permission-repair' ), $order->get_order_number(), $item->get_name(), $reason );
						}
						continue;
					}
					if ( $product_id_filter && ! self::product_matches_filter( $product, $product_id_filter ) ) {
						continue;
					}

					$product_id = $product->get_id();
					$purchased[ $product_id ]['product'] = $product;
					$purchased[ $product_id ]['quantity'] = ( $purchased[ $product_id ]['quantity'] ?? 0 ) + $quantity;
				}

				if ( $order_id_filter && $product_id_filter && ! $purchased ) {
					$stats['file_issues'][] = sprintf( __( 'Order #%s: no eligible item matches the selected product ID.', 'ginani-wc-download-permission-repair' ), $order->get_order_number() );
				}
				$missing_email = ! is_email( $order->get_billing_email() );
				$reported_missing_email = false;
				foreach ( $purchased as $product_id => $purchase ) {
					$product = $purchase['product'];
					if ( ! $product->is_downloadable() ) {
						$stats['skipped_items']++;
						if ( $order_id_filter ) {
							$stats['file_issues'][] = sprintf( __( 'Order #%1$s, product #%2$d (%3$s): this product or variation is not marked Downloadable.', 'ginani-wc-download-permission-repair' ), $order->get_order_number(), $product_id, $product->get_name() );
						}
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
						if ( $order_id_filter ) {
							$stats['file_issues'][] = sprintf( __( 'Order #%1$s, product #%2$d (%3$s): no download files are configured on this product or variation.', 'ginani-wc-download-permission-repair' ), $order->get_order_number(), $product_id, $product->get_name() );
						}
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
					self::repair_order_downloads( $order, $product, $file_checks[ $product_id ], $purchase['quantity'], $sync_current_files, $dry_run, $stats, (bool) $order_id_filter, $auto_single_file );
				}
			}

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

		private static function repair_order_downloads( WC_Order $order, WC_Product $product, array $files, $quantity, $sync_current_files, $dry_run, array &$stats, $check_customer_path, $auto_single_file = false ) {
			$permissions = WC_Data_Store::load( 'customer-download' )->get_downloads(
				[
					'order_id'   => $order->get_id(),
					'product_id' => $product->get_id(),
				]
			);
			$current = [];
			$predecessors = [];
			$obsolete = [];
			$auto_map = [];
			$replacements = (array) get_post_meta( $product->get_id(), self::REPLACEMENT_META, true );

			// Optional: with exactly one usable file on the product, a grant for a
			// retired file can only have been replaced by that file, so the mapping
			// is unambiguous. Anything else stays behind the manual review step.
			$auto_target = '';
			if ( $auto_single_file && 1 === count( $files ) && current_user_can( 'edit_post', $product->get_id() ) ) {
				$only_id = array_key_first( $files );
				if ( 'usable' === $files[ $only_id ] ) {
					$auto_target = (string) $only_id;
				}
			}

			foreach ( $permissions as $permission ) {
				$id = $permission->get_download_id();
				if ( isset( $files[ $id ] ) ) {
					$current[ $id ][] = $permission;
					continue;
				}
				$obsolete[ $permission->get_id() ] = $permission;
				$target = $replacements[ $id ] ?? '';
				if ( '' === $target && '' !== $auto_target ) {
					$target = $auto_target;
					$auto_map[ $id ] = $auto_target;
				}
				if ( '' !== $target && isset( $files[ $target ] ) ) {
					$predecessors[ $target ][] = $permission;
				}
			}

			if ( $auto_map ) {
				self::record_auto_replacements( $product, $auto_map, $dry_run, $stats );
			}

			// Snapshot the existence of historical grants. A partially successful sync
			// must not make another file eligible for a fresh limit in this request.
			$has_history = (bool) $obsolete;
			foreach ( $files as $id => $state ) {
				$stats['checked_downloads']++;
				if ( 'unusable' === $state || ( 'stored_path_unreadable' === $state && ! $check_customer_path ) ) {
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
				if ( ! $is_current && ( $sync_current_files || '' !== $auto_target ) ) {
					$candidates = $predecessors[ $id ] ?? [];
				}

				if ( count( $candidates ) > 1 ) {
					self::report_blocked_grant( $order, $product, $id, __( 'Multiple grants match this file. Review them before changing access.', 'ginani-wc-download-permission-repair' ), $stats );
					continue;
				}

				if ( $candidates ) {
					$permission = $candidates[0];
					$delivery_issue = '';
					if ( $check_customer_path ) {
						$projected = clone $permission;
						self::set_permission_recipient( $projected, $order, $id );
						[ $delivery_state, $delivery_issue ] = self::check_customer_file( $order, $product, $projected, $id );
						if ( ! self::allow_delivery_change( $delivery_state, $delivery_issue, $order, $product, $id, $stats, $is_current, $delivery_unverified, $check_customer_path ) ) {
							continue;
						}
					}
					$result = self::repair_existing_grant( $permission, $order, $product, $id, $dry_run, $stats, $check_customer_path );
					if ( is_wp_error( $result ) ) {
						self::allow_delivery_change( $result->get_error_code(), $result->get_error_message(), $order, $product, $id, $stats, false, $delivery_unverified, $check_customer_path );
						continue;
					}
					if ( ! $result ) {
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
						self::report_blocked_grant( $order, $product, $id, $delivery_issue ?: __( 'Grant checked. External file delivery still needs a customer-link test.', 'ginani-wc-download-permission-repair' ), $stats );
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

				$permission = self::build_download_permission( $order, $product, $id, $quantity );
				if ( $check_customer_path ) {
					[ $delivery_state, $delivery_issue ] = self::check_customer_file( $order, $product, $permission, $id );
					if ( ! self::allow_delivery_change( $delivery_state, $delivery_issue, $order, $product, $id, $stats, false, $delivery_unverified, $check_customer_path ) ) {
						continue;
					}
				}
				if ( $dry_run ) {
					$stats['usable_grants']++;
					continue;
				}
				$result = self::create_download_permission( $order, $product, $permission, $check_customer_path );
				if ( is_wp_error( $result ) ) {
					self::allow_delivery_change( $result->get_error_code(), $result->get_error_message(), $order, $product, $id, $stats, false, $delivery_unverified, $check_customer_path );
					continue;
				}
				if ( 'created' === $result ) {
					$stats['created_permissions']++;
					$stats['usable_grants']++;
				} else {
					$stats[ 'existing' === $result ? 'existing_permissions' : 'errors' ]++;
					$reason = __( 'The grant could not be confirmed. Retry the repair.', 'ginani-wc-download-permission-repair' );
					if ( 'ineligible' === $result ) {
						$reason = __( 'The order changed or no longer permits downloads.', 'ginani-wc-download-permission-repair' );
					} elseif ( 'storage' === $result ) {
						$reason = __( 'Live repair requires transactional order and permission storage.', 'ginani-wc-download-permission-repair' );
					}
					self::report_blocked_grant( $order, $product, $id, $reason, $stats );
				}
			}
			$stats['obsolete_permissions'] += count( $obsolete );
			if ( $obsolete ) {
				$options = [];
				if ( current_user_can( 'edit_post', $product->get_id() ) ) {
					foreach ( $product->get_downloads() as $id => $download ) {
						if ( 'usable' === ( $files[ $id ] ?? '' ) ) {
							$options[] = self::describe_download_file( $download );
						}
					}
					// Newest first so the latest version is the obvious choice.
					usort( $options, static function ( $a, $b ) {
						return ( $b['modified'] ?? 0 ) <=> ( $a['modified'] ?? 0 );
					} );
					if ( $options ) {
						$options[0]['newest'] = true;
					}
				}
				foreach ( $obsolete as $permission ) {
					$old_id = $permission->get_download_id();
					$stats['historical_review'][] = [
						'permission_id' => $permission->get_id(),
						'product_id'    => $product->get_id(),
						'product_name'  => $product->get_name(),
						'old_id'        => $old_id,
						'replacement'   => $replacements[ $old_id ] ?? '',
						// True when this order already holds a grant for the replacement
						// file, so there is nothing left to carry over.
						'covered'       => isset( $replacements[ $old_id ], $current[ $replacements[ $old_id ] ] ),
						'order_number'  => $order->get_order_number(),
						'order_url'     => $order->get_edit_order_url(),
						'options'       => $options,
					];
				}
			}
		}

		/**
		 * Describe one file row so the review list can show which version is newest.
		 * Metadata is advisory: unreadable or remote files simply report no dates.
		 */
		private static function describe_download_file( WC_Product_Download $download ) {
			$option = [
				'id'       => $download->get_id(),
				'name'     => $download->get_name(),
				'size'     => 0,
				'modified' => 0,
			];

			try {
				$parsed = WC_Download_Handler::parse_file_path( $download->get_file() );
				if ( empty( $parsed['remote_file'] ) && is_string( $parsed['file_path'] ) && is_file( $parsed['file_path'] ) ) {
					$option['size']     = (int) @filesize( $parsed['file_path'] );
					$option['modified'] = (int) @filemtime( $parsed['file_path'] );
				}
			} catch ( Throwable $e ) {
				// Keep the row usable even when the path cannot be parsed.
			}

			return $option;
		}

		/**
		 * Persist unambiguous single-file replacements so later runs treat them as
		 * normal recorded replacements. A dry run previews the outcome without saving.
		 */
		private static function record_auto_replacements( WC_Product $product, array $auto_map, $dry_run, array &$stats ) {
			$product_id = $product->get_id();
			if ( isset( self::$auto_mapped[ $product_id ] ) ) {
				return;
			}
			self::$auto_mapped[ $product_id ] = true;

			$previous = get_post_meta( $product_id, self::REPLACEMENT_META, true );
			$replacements = is_array( $previous ) ? $previous : [];
			$added = [];
			foreach ( $auto_map as $old_id => $new_id ) {
				if ( isset( $replacements[ $old_id ] ) ) {
					continue;
				}
				$replacements[ $old_id ] = $new_id;
				$added[] = $old_id;
			}
			if ( ! $added ) {
				return;
			}

			if ( $dry_run ) {
				// Preview only — do not persist the mapping.
				$stats['auto_mapped_replacements'] += count( $added );
				return;
			}

			$saved = metadata_exists( 'post', $product_id, self::REPLACEMENT_META )
				? update_post_meta( $product_id, self::REPLACEMENT_META, wp_slash( $replacements ), $previous )
				: add_post_meta( $product_id, self::REPLACEMENT_META, wp_slash( $replacements ), true );
			if ( $saved ) {
				$stats['auto_mapped_replacements'] += count( $added );
			}
		}

		private static function report_blocked_grant( WC_Order $order, WC_Product $product, $file_id, $reason, array &$stats ) {
			$stats['blocked_grants']++;
			$stats['blocked_reasons'][ $reason ] = ( $stats['blocked_reasons'][ $reason ] ?? 0 ) + 1;
			$stats['file_issues'][] = sprintf(
				__( 'Order #%1$s, product #%2$d, file %3$s: %4$s', 'ginani-wc-download-permission-repair' ),
				$order->get_order_number(),
				$product->get_id(),
				$file_id,
				$reason
			);
		}

		private static function repair_existing_grant( WC_Customer_Download $permission, WC_Order $order, WC_Product $product, $new_id, $dry_run, array &$stats, $check_customer_path ) {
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
				$result = self::write_eligible_grant( $order, $product_id, $new_id, static function () use ( $wpdb, $permission, $order, $product, $product_id, $old_id, $new_id, $migrating, $check_customer_path ) {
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
							return 'error';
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
						return 'error';
					}
					if ( $migrating && $check_customer_path ) {
						$saved = new WC_Customer_Download( $permission->get_id() );
						$error = self::saved_grant_delivery_error( $order, $product, $saved, $new_id );
						if ( $error ) {
							return $error;
						}
					}
					return 'updated';
				} );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( 'updated' !== $result ) {
					$stats['errors']++;
					return false;
				}
			}

			$stats['cleared_expiries'] += (int) $had_expiry;
			$stats['updated_customers'] += (int) $identity_changed;
			return true;
		}

		private static function uses_hpos() {
			return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
				&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}

		private static function lock_stored_order_status( $id, $hpos ) {
			global $wpdb;

			return $hpos
				? $wpdb->get_var( $wpdb->prepare(
					"SELECT status FROM {$wpdb->prefix}wc_orders WHERE id = %d AND type = 'shop_order' FOR UPDATE",
					$id
				) )
				: $wpdb->get_var( $wpdb->prepare(
					"SELECT post_status FROM {$wpdb->posts} WHERE ID = %d AND post_type = 'shop_order' FOR UPDATE",
					$id
				) );
		}

		private static function write_eligible_grant( WC_Order $order, $product_id, $download_id, callable $write ) {
			global $wpdb;
			static $supported = [];

			$hpos = self::uses_hpos();
			$order_table = $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts;
			$permissions_table = $wpdb->prefix . 'woocommerce_downloadable_product_permissions';
			if ( ! isset( $supported[ $order_table ] ) ) {
				$engines = $wpdb->get_col( $wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s)',
					$order_table,
					$permissions_table
				) );
				$supported[ $order_table ] = [ 'innodb', 'innodb' ] === array_map( 'strtolower', $engines );
			}
			if ( ! $supported[ $order_table ] ) {
				return 'storage';
			}

			$lock = self::permission_lock_name( $order->get_id(), $product_id, $download_id );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
				return 'error';
			}

			$transaction = false;
			try {
				if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' ) || false === $wpdb->query( 'START TRANSACTION' ) ) {
					return 'error';
				}
				$transaction = true;

				// WooCommerce status changes write this row. Hold the lock until the
				// grant commits so a status change cannot pass between check and write.
				$status = self::lock_stored_order_status( $order->get_id(), $hpos );
				if ( 'wc-' . $order->get_status( 'edit' ) !== $status
					|| ! $order->has_status( self::REPAIR_STATUSES )
					|| ! $order->is_download_permitted() ) {
					return 'ineligible';
				}

				$result = $write();
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				if ( 'error' === $result || false === $wpdb->query( 'COMMIT' ) ) {
					return 'error';
				}
				$transaction = false;
				return $result;
			} finally {
				if ( $transaction ) {
					$wpdb->query( 'ROLLBACK' );
				}
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}

		private static function permission_lock_name( $order_id, $product_id, $file_id ) {
			global $wpdb;
			return 'ginani:' . md5( $wpdb->prefix . '|' . $order_id . '|' . $product_id . '|' . $file_id );
		}

		private static function allow_delivery_change( $state, $message, WC_Order $order, WC_Product $product, $id, array &$stats, $is_current, &$unverified, $check_customer_path ) {
			if ( 'unusable' === $state || ( 'stored_path_unreadable' === $state && ! $check_customer_path ) ) {
				$stats['unusable_files']++;
			} elseif ( 'unverified' === $state ) {
				if ( ! $unverified ) {
					$stats['unverified_files']++;
				}
				$unverified = true;
				if ( $is_current ) {
					return true;
				}
			} else {
				return true;
			}

			self::report_blocked_grant( $order, $product, $id, $message, $stats );
			return false;
		}

		private static function check_customer_file( WC_Order $order, WC_Product $product, WC_Customer_Download $permission, $id ) {
			try {
				$file_path = apply_filters(
					'woocommerce_download_product_filepath',
					$product->get_file_download_path( $id ),
					$permission->get_user_email(),
					$order,
					$product,
					$permission
				);

			} catch ( Throwable $e ) {
				return [ 'unverified', __( 'WooCommerce could not resolve the file for this permission during repair. Test the customer link.', 'ginani-wc-download-permission-repair' ) ];
			}

			if ( ! is_string( $file_path ) || '' === trim( $file_path ) ) {
				return [ 'unusable', __( 'The customer link resolves to an empty file path.', 'ginani-wc-download-permission-repair' ) ];
			}

			$parsed = WC_Download_Handler::parse_file_path( $file_path );
			if ( $parsed['remote_file'] ) {
				return [ 'unverified', __( 'The customer link resolves to an external file. Test delivery through WooCommerce.', 'ginani-wc-download-permission-repair' ) ];
			}

			$path = $parsed['file_path'];
			if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, '://' ) || ! is_file( $path ) || ! is_readable( $path ) ) {
				return [ 'unusable', __( 'The file resolved for this customer link is missing or unreadable on the server.', 'ginani-wc-download-permission-repair' ) ];
			}

			$handle = @fopen( $path, 'rb' );
			if ( ! $handle ) {
				return [ 'unusable', __( 'The file resolved for this customer link could not be opened.', 'ginani-wc-download-permission-repair' ) ];
			}
			$first_byte = fread( $handle, 1 );
			fclose( $handle );
			if ( false === $first_byte || '' === $first_byte ) {
				return [ 'unusable', __( 'The file resolved for this customer link is empty or could not be read.', 'ginani-wc-download-permission-repair' ) ];
			}

			$method = apply_filters( 'woocommerce_file_download_method', get_option( 'woocommerce_file_download_method', 'force' ), $product->get_id(), $file_path );
			if ( 'force' !== $method ) {
				return [ 'unverified', __( 'The local file is readable, but the configured WooCommerce delivery method needs a customer-link test.', 'ginani-wc-download-permission-repair' ) ];
			}
			return [ 'usable', '' ];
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
			return $path && is_file( $path ) && is_readable( $path ) ? 'usable' : 'stored_path_unreadable';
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
				$label = $stored[ $id ]['name'] ?? $id;
				if ( 'unusable' === $state ) {
					$issues[] = sprintf( __( 'Product #%1$d, file %2$s: missing, disabled, unreadable, or outside an approved download directory.', 'ginani-wc-download-permission-repair' ), $product->get_id(), $label );
				} elseif ( 'stored_path_unreadable' === $state ) {
					$issues[] = sprintf( __( 'Product #%1$d, file %2$s: the configured local path is missing or unreadable. A single-order check can verify the path WooCommerce resolves for the customer.', 'ginani-wc-download-permission-repair' ), $product->get_id(), $label );
				}
			}

			return $checks;
		}

		private static function set_permission_recipient( WC_Customer_Download $permission, WC_Order $order, $download_id ) {
			$permission->set_download_id( $download_id );
			$permission->set_user_id( $order->get_customer_id() );
			$permission->set_order_key( $order->get_order_key() );
			$permission->set_user_email( $order->get_billing_email() );
		}

		private static function build_download_permission( WC_Order $order, WC_Product $product, $download_id, $quantity ) {
			$permission = new WC_Customer_Download();
			self::set_permission_recipient( $permission, $order, $download_id );
			$permission->set_product_id( $product->get_id() );
			$permission->set_order_id( $order->get_id() );

			$limit = (int) $product->get_download_limit();
			$permission->set_downloads_remaining( $limit < 0 ? '' : $limit * $quantity );
			$permission->set_access_granted( time() );
			return $permission;
		}

		private static function saved_grant_delivery_error( WC_Order $order, WC_Product $product, WC_Customer_Download $permission, $id ) {
			[ $state, $message ] = self::check_customer_file( $order, $product, $permission, $id );
			return 'usable' === $state ? null : new WP_Error( $state, $message );
		}

		private static function create_download_permission( WC_Order $order, WC_Product $product, WC_Customer_Download $permission, $check_customer_path ) {
			$product_id = $permission->get_product_id();
			$download_id = $permission->get_download_id();
			try {
				return self::write_eligible_grant( $order, $product_id, $download_id, static function () use ( $order, $product, $product_id, $download_id, $permission, $check_customer_path ) {
					$existing = WC_Data_Store::load( 'customer-download' )->get_downloads(
						[
							'order_id'    => $order->get_id(),
							'product_id'  => $product_id,
							'download_id' => $download_id,
							'limit'       => 1,
							'return'      => 'ids',
						]
					);
					if ( $existing ) {
						return 'existing';
					}

					if ( ! $permission->save() ) {
						return 'error';
					}
					if ( $check_customer_path ) {
						$error = self::saved_grant_delivery_error( $order, $product, $permission, $download_id );
						if ( $error ) {
							return $error;
						}
					}
					return 'created';
				} );
			} catch ( Exception $e ) {
				wc_get_logger()->error(
					sprintf( 'Order %d, product %d: %s', $order->get_id(), $product_id, $e->getMessage() ),
					[ 'source' => self::LOG_SOURCE ]
				);
				return 'error';
			}
		}
	}

	Ginani_WC_Download_Permission_Repair::init();
}
