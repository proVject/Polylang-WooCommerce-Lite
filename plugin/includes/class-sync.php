<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class Sync
{
    private static bool $is_syncing = false;

    public static function init(): void
    {
        add_action('woocommerce_update_product', [__CLASS__, 'sync_translations'], 20, 1);
    }

    public static function sync_translations(int $product_id): void
    {
        if (self::$is_syncing) {
            return;
        }

        if (!Utils::is_polylang_active()) {
            return;
        }

        if (Import::is_importing()) {
            return;
        }

        if (wp_is_post_revision($product_id) || wp_is_post_autosave($product_id)) {
            return;
        }

        $product = wc_get_product($product_id);
        if (!$product || (method_exists($product, 'is_type') && $product->is_type('variation'))) {
            return;
        }

        $translations = pll_get_post_translations($product_id);
        if (!is_array($translations) || count($translations) < 2) {
            return;
        }

        self::$is_syncing = true;

        $meta_keys = [
            '_sku',
            '_regular_price',
            '_sale_price',
            '_price',
            '_manage_stock',
            '_stock',
            '_stock_status',
            '_backorders',
            '_low_stock_amount',
            '_weight',
            '_length',
            '_width',
            '_height',
            '_tax_status',
            '_tax_class',
        ];

        $meta_values = [];
        foreach ($meta_keys as $key) {
            $meta_values[$key] = get_post_meta($product_id, $key, true);
        }

        $shipping_terms = wp_get_object_terms($product_id, 'product_shipping_class', ['fields' => 'ids']);
        if (!is_array($shipping_terms)) {
            $shipping_terms = [];
        }

        $sync_visibility = (bool) apply_filters('pwl_sync_catalog_visibility', true, $product_id);
        $sync_featured = (bool) apply_filters('pwl_sync_featured', false, $product_id);
        $sync_status = (bool) apply_filters('pwl_sync_status', false, $product_id);

        foreach ($translations as $lang => $translated_id) {
            $translated_id = (int) $translated_id;
            if ($translated_id <= 0 || $translated_id === $product_id) {
                continue;
            }

            foreach ($meta_values as $key => $value) {
                update_post_meta($translated_id, $key, $value);
            }

            if (!empty($shipping_terms)) {
                wp_set_object_terms($translated_id, $shipping_terms, 'product_shipping_class', false);
            } else {
                wp_set_object_terms($translated_id, [], 'product_shipping_class', false);
            }

            if ($sync_status) {
                $status = get_post_status($product_id);
                if (is_string($status) && $status !== '') {
                    wp_update_post([
                        'ID' => $translated_id,
                        'post_status' => $status,
                    ]);
                }
            }

            $target_product = wc_get_product($translated_id);
            if ($target_product) {
                if ($sync_visibility) {
                    $target_product->set_catalog_visibility($product->get_catalog_visibility());
                }
                if ($sync_featured) {
                    $target_product->set_featured($product->get_featured());
                }
                if ($sync_visibility || $sync_featured) {
                    $target_product->save();
                }
            }

            if (function_exists('wc_update_product_lookup_tables')) {
                wc_update_product_lookup_tables($translated_id);
            }
        }

        self::$is_syncing = false;
    }
}
