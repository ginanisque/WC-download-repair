# WC-download-repair

Use **Tools → Repair WC Downloads** in WordPress to restore or sync access to WooCommerce downloadable products.

## Order status

Download repair and bulk sync consider **Processing** and **Completed** orders. Eligibility follows the order status and WooCommerce's download rules. A Processing order can only be repaired if WooCommerce allows downloads for it. Refunded quantities are excluded when calculating new download allowances. Live repair locks and rechecks the order's current status before writing permissions, using transactional order and permission storage.

## Restore older downloads without expiry

Permissions created or updated by this repair have no expiry date. WooCommerce still uses its own expiry settings for grants it creates. To restore older orders, run **Repair WC Downloads** with **Dry run only** selected first. The log shows missing permissions and expiry dates that would be cleared. Run the repair with dry run off to apply both changes. Configured download limits and previously used downloads still apply.

If the log flags a completed order with no billing email, add the customer's verified billing email to the order before running repair again. The product or variation must still have a usable downloadable file.

## Update a downloadable file

On the purchased product or variation, choose the upload control on the existing file row and save the product. WooCommerce keeps that row's download ID, so existing permissions and links continue to apply to the replacement file. Keep the intended files on the product and give each distinct file a unique **Download name**.

If a save replaces a file row with a different ID, the plugin records the change when the same unique download name appears once before and once after that save. It can use that record to move existing permissions to the replacement.

## Sync older orders in bulk

1. Enter the affected product or variation ID and select **Sync older orders with the current product files**. Optionally limit the run by order dates, which use the WordPress site timezone.
2. Leave **Dry run only** selected. Review the products with verified local files, projected order-file access, and any historical permissions requiring review.
3. Clear **Dry run only** and run it again. Check the usable order-file grants separately from the list of verified local files. Test a customer link on the live store.

A recorded replacement keeps the permission's remaining count and download history, and clears any expiry date. If the download ID changed, customers can use the updated link in **My account → Downloads**. When the plugin cannot establish which old file a new row replaces, it retains the history and flags the grant for review. This includes replacements made before the plugin recorded file changes and cases where a customer has separate grants for both IDs.

Two rows still saved on a product are two current downloads. Remove an obsolete row from the product only after confirming which file the customer should retain. A blocked or exhausted current grant stays subject to its original limits. Remote and shortcode-based files need a customer-link test. The repair can update an existing grant for these files, but holds new grants and file-ID changes for review.

## Diagnose a single order

Enter the internal **Order ID** from the WooCommerce edit screen URL in **Repair Settings**. Leave Product ID blank to check all purchased products, and start with **Dry run only**. The log identifies unchecked items such as a missing original variation, a refunded item, a product without downloadable files, or an order without download access. This mode works on one order and ignores the bulk date range.

A single-order run reports the stored file path and checks the file WooCommerce resolves for the customer. A readable replacement can pass even when the original local path is missing. Dry-run results are provisional. Live repair rechecks new and moved grants after saving them and rolls back the write if the resolved file is unusable or unverified. The check opens local files without requesting customer links or consuming downloads. Bulk checks use configured file and permission data without confirming customer delivery.

## Review historical grants

Run a dry run, then open **Review historical download grants** on the repair page. The table groups grants by product and old file ID, shows a sample order, and lists usable current files. WooCommerce permissions do not store the original filename. Select and confirm a current file only when you know it replaces the old file for that product. Confirmation records the mapping without altering any customer grant. Run bulk sync to carry the grant over with its original remaining count and history.

The **Review missing billing emails** section on the same page handles missing emails separately.

## Auto-map single-file replacements

When a product's file was replaced before the plugin recorded the change, every older order holds a grant for a retired file ID and the repair holds new grants back for review. If the product has **exactly one** usable download file, the replacement is unambiguous, so **Single-file auto-map** can resolve it without confirming each product by hand.

Tick that box, run a dry run, then run live. A retired grant is mapped to the single current file, the mapping is saved on the product (so later runs treat it as a normal recorded replacement), and the grant is carried over with its remaining count and download history. Products with more than one configured file are never auto-mapped, and an order holding more than one retired grant for the same product stays in the review list rather than picking one.

## Manage missing billing emails

Repair skips any order without a valid billing email, because a download permission must be tied to one. **Review missing billing emails** scans eligible Processing and Completed orders and shows each one with an editable **Billing email** field.

The scanner pre-fills a suggestion when it can tie the order to an account by linked customer, or for guest orders by full name plus phone or billing address. You can accept that, or type the verified address yourself — every row is editable, including orders the matcher could not resolve at all, which previously offered no action.

Select the rows to fix and apply them together. Each save re-checks under a lock that the order is still Processing or Completed, still permits downloads, and still has no valid billing email, so a stale browser tab cannot overwrite an address that has since been set. Invalid addresses are rejected. Run the download repair again afterwards.

## Repair missing permissions

For products whose file IDs are already correct, ordinary repair can add missing grants using the current product limit and the purchased quantity remaining after item refunds. Use dry run first. Repair clears expiry dates and corrects permission details using the order’s current billing email, customer ID, and order key. It preserves the grant's download counts and history. Missing permissions have no date limit. If another file ID already has a grant for the order and product, enable bulk sync to carry over a recorded replacement. The tool reports ambiguous grants, exhausted limits, and file delivery issues by order and product.
