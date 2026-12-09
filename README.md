# WC-download-repair

Use **Tools → Repair WC Downloads** in WordPress to restore access to WooCommerce downloadable products.

## Repair missing permissions

1. Optionally enter a product ID and order date range. Leave **Dry run only** selected and run the repair.
2. Review unusable files, blocked orders, expired permissions, and missing permissions in the log. WooCommerce must allow downloads for the order before the plugin can grant access.
3. Clear **Dry run only** and run again. The plugin leaves existing permissions intact. It uses the current product limit and purchased quantity for new permissions. It skips missing permissions past the expiry calculated from the original order dates, unless you explicitly choose to restore missing permissions without an expiry.

Local files are checked for readability and WooCommerce approval. Test external and shortcode-based downloads through a customer link to verify delivery.

## Replace a file and keep existing links

1. Enter the exact downloadable product or variation ID. Select **Replace an existing download file**, then **Load existing files**.
2. Select the original file row and choose or upload the replacement, or paste its URL. The replacement must be a readable file in this site's uploads directory and pass WooCommerce's download validation. Where WooCommerce enforces approved directories, use a dedicated directory listed under **WooCommerce → Settings → Products → Approved download directories**.
3. Run a dry run to confirm the old and new URLs. Clear **Dry run only** and run again to apply the replacement. Test an existing customer link.

The replacement applies to every customer entitled to the selected file, regardless of order date. It keeps the original download ID, permissions, remaining download counts, and expiry dates. If the original row has already been deleted, run permission repair on the new row so customers can access it via their updated download links.
