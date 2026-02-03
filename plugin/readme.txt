=== Polylang WooCommerce Lite ===
Contributors: open-source
Tags: polylang, woocommerce, multilingual, products
Requires at least: 6.0
Tested up to: 6.5
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds Polylang language behavior to WooCommerce Products: admin filtering, import language assignment, and translation UI.

== Description ==
Polylang WooCommerce Lite makes WooCommerce Products behave like Pages/Posts in Polylang. It enables proper admin filtering by language, assigns languages during CSV import, and provides a simple translation UI on the product edit screen.

Key features:
* Language filtering works on Products list.
* CSV import supports optional `language` column.
* Product edit meta box for language and translation linking.
* Product list column for language status.

== Installation ==
1. Install and activate WooCommerce and Polylang.
2. Upload this plugin to your `/wp-content/plugins/` directory or install it via the WordPress admin.
3. Activate the plugin.

== Usage ==
* Products > All Products: use the Polylang language switcher to filter products.
* Products > Import: add a `language` column (e.g., `en`, `de`, `en_US`, `de_DE`).
* Edit a product: use the “Product Language (Polylang)” meta box to set language and link translations.

== Frequently Asked Questions ==
= Does it auto-link products by SKU during import? =
No. This is intentionally not part of the MVP.

== Changelog ==
= 0.1.0 =
* Initial release.

== Upgrade Notice ==
= 0.1.0 =
Initial release.
