# Polylang WooCommerce Lite

MVP plugin to add Polylang language behavior to WooCommerce Products, similar to Pages/Posts.

**Features**
- Products list language filter works (All/DE/EN/etc).
- CSV import supports an optional `language` column.
- Auto-link translations by SKU after import (all available languages by default).
- Sync selected fields across translations on product update.
- Product edit meta box to change language and link translations.
- Products list “Languages” column.
- CSV export includes `language` column.

**Requirements**
- WordPress 6.0+
- WooCommerce 8+
- Polylang
- PHP 8.1+

**Repository Structure**
- `plugin/` plugin source
- `dev/` Docker dev environment
- `dev/logs/` WP debug log output

**Development (Docker)**
1. From repo root, run:
```sh
docker compose -f dev/docker-compose.yml up
```
2. Open `http://localhost:8080` and complete WordPress setup.
3. Install and activate WooCommerce and Polylang.
4. Activate **Polylang WooCommerce Lite**.

**Debug Logs**
- WP debug log file is mounted to `dev/logs/pwl-debug.log`.

**Import Language Column**
Use WooCommerce Products > Import and map an optional `language` column.
- Accepted: `de`, `en`, `de_DE`, `en_US` (normalized to `de`/`en`).
- If empty, uses current Polylang admin language.
- If not available, uses default Polylang language.

**Recommended Import Workflow (Auto-Link by SKU)**
1. Import each language CSV with `language=xx` and **Update existing** unchecked.
2. The plugin links translations by matching SKU after each import.

Rules:
- Linking only happens when there is exactly one DE and one EN product for a SKU.
- If duplicates exist in the same language, linking is skipped for that SKU.
- If one language is missing, linking is skipped for that SKU.
- Admin notice after import shows counts and first 5 SKUs for missing/duplicate cases.

**Export Language Column**
WooCommerce Product Export includes a `language` column that outputs Polylang language slug.

**Sync Behavior (On Product Update)**
When one product is updated, linked translations are synced for specific fields:

Identity & продаж:
- `_sku`
- `_regular_price`, `_sale_price`, `_price`
- `_manage_stock`, `_stock`, `_stock_status`, `_backorders`, `_low_stock_amount`

Delivery/логістика:
- `_weight`, `_length`, `_width`, `_height`
- `product_shipping_class` term
- `_tax_status`, `_tax_class`

Visibility/стан:
- Catalog visibility is synced by default
- Featured and Status are optional

Enable optional sync:
```php
add_filter('pwl_sync_catalog_visibility', '__return_true');
add_filter('pwl_sync_featured', '__return_true');
add_filter('pwl_sync_status', '__return_true');
```

**Link Languages**
Default link languages are all active Polylang languages. You can restrict:
```php
add_filter('pwl_link_languages', function () {
    return ['en', 'uk'];
});
```

**Notes**
- Each product always has exactly one language.
- Variations are ignored by import/linking.

**License**
GPL-2.0-or-later
