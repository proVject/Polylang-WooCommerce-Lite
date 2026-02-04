<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class Bootstrap
{
    public static function init(): void
    {
        add_action('init', [__CLASS__, 'load_textdomain']);
        add_filter('pll_get_post_types', [__CLASS__, 'register_translatable_post_types'], 10, 2);

        if (is_admin()) {
            add_action('admin_notices', [__CLASS__, 'admin_notices']);
        }

        if (!Utils::is_polylang_active() || !Utils::is_woocommerce_active()) {
            return;
        }

        Sync::init();

        if (is_admin()) {
            Admin::init();
            Import::init();
            Export::init();
            Metabox::init();
            List_Columns::init();
        } else {
            add_filter('woocommerce_related_products', [__CLASS__, 'filter_related_products'], 10, 3);
        }
    }

    public static function load_textdomain(): void
    {
        load_plugin_textdomain(
            PWL_TEXT_DOMAIN,
            false,
            dirname(plugin_basename(PWL_PLUGIN_FILE)) . '/languages'
        );
    }

    public static function register_translatable_post_types(array $post_types, bool $is_settings): array
    {
        $post_types['product'] = 'product';
        return $post_types;
    }

    public static function admin_notices(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (!Utils::is_polylang_active()) {
            echo '<div class="notice notice-error"><p>';
            echo esc_html__('Polylang WooCommerce Lite requires Polylang to be installed and active.', PWL_TEXT_DOMAIN);
            echo '</p></div>';
        }

        if (!Utils::is_woocommerce_active()) {
            echo '<div class="notice notice-error"><p>';
            echo esc_html__('Polylang WooCommerce Lite requires WooCommerce to be installed and active.', PWL_TEXT_DOMAIN);
            echo '</p></div>';
        }
    }

    public static function filter_related_products(array $related_ids, int $product_id, array $args): array
    {
        if (!Utils::is_polylang_active()) {
            return $related_ids;
        }

        $lang = pll_get_post_language($product_id, 'slug');
        if (!is_string($lang) || $lang === '') {
            return $related_ids;
        }

        $filtered = [];
        foreach ($related_ids as $related_id) {
            $related_lang = pll_get_post_language((int) $related_id, 'slug');
            if ($related_lang === $lang) {
                $filtered[] = (int) $related_id;
            }
        }

        return array_values($filtered);
    }
}
