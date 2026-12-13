=== EntropyAnti Supplier Feed Sync ===
Contributors: entropyanti
Tags: woocommerce, stock sync, inventory, csv import, price sync
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Update WooCommerce stock and prices from a supplier CSV or public Google Sheet with Dry-Run Diff Preview and Anomaly Guard.

== Description ==

EntropyAnti Supplier Feed Sync updates existing WooCommerce products and variations by SKU from a supplier CSV URL, a public Google Sheet link, or an uploaded CSV file.

It only touches the stock and price fields you map. Product titles, descriptions, categories, attributes, and images stay untouched.

**What it does:**

* **CSV URL, Google Sheets, or File Upload:** Paste a supplier CSV link, paste a public Google Sheet link (auto-converted to CSV export), or upload a `.csv`, `.tsv`, or `.txt` file up to 10 MB.
* **Column Mapper & Markup Formula:** Map your feed's `SKU` column to WooCommerce Stock Quantity, Stock Status, Regular Price, and Sale Price. Apply an optional markup formula such as `price * 1.4` or `(price + 2) * 1.25` with `.99`, `.95`, or whole-number rounding.
* **Dry-Run Diff Preview:** Every sync computes an exact before/after table before writing anything to your store. You see matched SKUs, pending updates, unchanged SKUs, and unmatched SKUs first.
* **Anomaly Guard:** Automatically blocks the sync if a broken supplier feed would drop too many in-stock SKUs to zero (default 30%), introduce `$0` or negative prices, or slash any SKU price by 50% or more.
* **Batched Apply & Audit Log:** Applies updates in 50-SKU batches using WooCommerce's native CRUD APIs (`wc_get_product_id_by_sku` and `$product->save()`) and logs the last 20 runs.
* **HPOS Native:** Built for WooCommerce 8.0 through 10.9+ with declared High-Performance Order Storage (HPOS) and Cart/Checkout Blocks compatibility.

== Installation ==

1. Upload the `entropyanti-supplier-feed-sync` folder to `/wp-content/plugins/` or install the ZIP file through Plugins > Add New.
2. Activate the plugin in WordPress.
3. Open **WooCommerce > Supplier Feed Sync**.
4. Enter a supplier CSV URL, public Google Sheet link, or upload a CSV file, then click **Fetch & Read Columns**.
5. Map your SKU and target columns, click **Run Dry-Run Diff Preview**, review the diff, and click **Apply Verified Sync**.

== Frequently Asked Questions ==

= Does EntropyAnti Supplier Feed Sync create new products or overwrite descriptions? =
No. It only updates existing WooCommerce products and variations that match a SKU in your feed, and it only modifies the stock and price columns you map.

= How do I connect a Google Sheet? =
Set your Google Sheet sharing to "Anyone with the link can view" and paste the normal spreadsheet URL into the Feed URL box. The plugin automatically converts `/edit` links to Google's CSV export URL.

= What happens if my supplier sends a blank or corrupted CSV? =
Anomaly Guard checks every dry-run before you can apply it. If more than 30% of your currently in-stock SKUs would drop to 0, or if any mapped price evaluates to `$0` or drops by 50% or more, the Apply button stays locked unless you explicitly review and check the override box.

= Is this compatible with WooCommerce HPOS? =
Yes. EntropyAnti Supplier Feed Sync declares HPOS compatibility and uses WooCommerce CRUD methods exclusively without direct SQL queries on `wp_posts` or `wp_postmeta`.

== Screenshots ==

1. Supplier feed connection, column mapper, and Anomaly Guard settings under WooCommerce > Supplier Feed Sync.
2. Dry-Run Diff Preview showing exact before/after stock and price changes before applying.
3. Anomaly Guard warning banner blocking a corrupted feed with mass zero-stock or $0 prices.
4. Audit Log recording the last 20 sync runs.

== Changelog ==

= 1.0.0 =
* Initial release with CSV URL, public Google Sheets, and CSV upload support.
* Added visual column mapper, safe price markup formula evaluator, and rounding modes.
* Added mandatory Dry-Run Diff Preview and Anomaly Guard checks.
* Added chunked batched WooCommerce CRUD sync execution and last-20-runs Audit Log.
