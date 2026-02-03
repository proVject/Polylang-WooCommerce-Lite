# Polylang WooCommerce Lite

MVP plugin to add Polylang language behavior to WooCommerce Products, similar to Pages/Posts.

## Features
- Products list language filter works (All/DE/EN/etc).
- CSV import supports an optional `language` column.
- Product edit meta box to change language and link translations.
- Products list “Languages” column.

## Requirements
- WordPress 6.0+
- WooCommerce 8+
- Polylang
- PHP 8.1+

## Development (Docker)
1. From repo root, run:
   ```sh
   docker compose -f dev/docker-compose.yml up
   ```
2. Open `http://localhost:8080` and complete WordPress setup.
3. Install and activate WooCommerce and Polylang.
4. Activate **Polylang WooCommerce Lite**.

## Import language column
Use WooCommerce Products > Import and map an optional `language` column. Accepted values: `de`, `en`, `de_DE`, `en_US`. If empty, the current Polylang admin language is used. If not available, the default Polylang language is used.

## Notes
- No automatic SKU-based linking in MVP.
- Each product always has exactly one language.

## License
GPL-2.0-or-later
