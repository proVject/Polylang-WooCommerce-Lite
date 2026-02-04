<?php
/**
 * Plugin Name: Polylang WooCommerce Lite
 * Plugin URI: https://example.com/polylang-woocommerce-lite
 * Description: Adds Polylang language behavior to WooCommerce Products, including admin filtering, import language assignment, and translation UI.
 * Version: 0.1.0
 * Author: Open Source
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: polylang-woocommerce-lite
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * WC requires at least: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

define('PWL_VERSION', '0.1.0');
define('PWL_PLUGIN_FILE', __FILE__);
define('PWL_PLUGIN_DIR', plugin_dir_path(__FILE__));

define('PWL_TEXT_DOMAIN', 'polylang-woocommerce-lite');

require_once PWL_PLUGIN_DIR . 'includes/class-utils.php';
require_once PWL_PLUGIN_DIR . 'includes/class-bootstrap.php';
require_once PWL_PLUGIN_DIR . 'includes/class-admin.php';
require_once PWL_PLUGIN_DIR . 'includes/class-import.php';
require_once PWL_PLUGIN_DIR . 'includes/class-export.php';
require_once PWL_PLUGIN_DIR . 'includes/class-sync.php';
require_once PWL_PLUGIN_DIR . 'includes/class-metabox.php';
require_once PWL_PLUGIN_DIR . 'includes/class-list-columns.php';

add_action('plugins_loaded', static function () {
    \PWL\Bootstrap::init();
});
