<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class Export
{
    public static function init(): void
    {
        add_filter('woocommerce_product_export_column_names', [__CLASS__, 'register_export_column']);
        add_filter('woocommerce_product_export_product_default_columns', [__CLASS__, 'register_export_column']);
        add_filter('woocommerce_product_export_product_column_language', [__CLASS__, 'export_language_column'], 10, 2);
    }

    public static function register_export_column(array $columns): array
    {
        $columns['language'] = __('Language', PWL_TEXT_DOMAIN);
        return $columns;
    }

    public static function export_language_column($value, $product)
    {
        if (!Utils::is_polylang_active()) {
            return '';
        }

        if (!is_object($product) || !method_exists($product, 'get_id')) {
            return '';
        }

        $product_id = (int) $product->get_id();
        if ($product_id <= 0) {
            return '';
        }

        $lang = pll_get_post_language($product_id, 'slug');
        return is_string($lang) ? $lang : '';
    }
}
