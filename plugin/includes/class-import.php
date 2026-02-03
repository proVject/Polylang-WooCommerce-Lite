<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class Import
{
    private static bool $is_importing = false;

    public static function init(): void
    {
        add_filter('woocommerce_csv_product_import_mapping_options', [__CLASS__, 'register_mapping_options']);
        add_filter('woocommerce_csv_product_import_mapping_default_columns', [__CLASS__, 'register_default_columns']);
        add_action('woocommerce_product_importer_before_import', [__CLASS__, 'log_before_import']);
        add_action('woocommerce_product_importer_after_import', [__CLASS__, 'log_after_import']);
        add_filter('woocommerce_product_importer_parsed_data', [__CLASS__, 'capture_language_from_csv'], 10, 2);
        add_action('woocommerce_product_import_inserted_product_object', [__CLASS__, 'assign_language_to_product'], 10, 2);
        add_filter('wc_product_has_unique_sku', [__CLASS__, 'allow_duplicate_sku_during_import'], 10, 3);
        add_filter('woocommerce_product_csv_importer_update_existing', [__CLASS__, 'force_create_products'], 10, 2);
        add_filter('woocommerce_product_importer_update_existing', [__CLASS__, 'force_create_products'], 10, 2);
        add_action('init', [__CLASS__, 'register_shutdown_logger']);
    }

    public static function register_mapping_options(array $options): array
    {
        $options['language'] = __('Language', PWL_TEXT_DOMAIN);
        return $options;
    }

    public static function register_default_columns(array $columns): array
    {
        $columns['language'] = 'language';
        return $columns;
    }

    public static function capture_language_from_csv(array $data, $importer): array
    {
        $raw = '';
        if (isset($data['language']) && is_string($data['language'])) {
            $raw = $data['language'];
        }

        $data['_pwl_language'] = Utils::normalize_language($raw);
        $data['_pwl_language_raw'] = $raw;
        if (isset($data['language'])) {
            unset($data['language']);
        }
        Utils::log(sprintf('[PWL Import] Parsed row | csv_language=%s | mapped=%s', (string) $raw, (string) $data['_pwl_language']));
        return $data;
    }

    public static function log_before_import($importer): void
    {
        self::$is_importing = true;
        Utils::log('[PWL Import] Import started');
    }

    public static function log_after_import($importer): void
    {
        Utils::log('[PWL Import] Import finished');
        self::$is_importing = false;
    }

    public static function assign_language_to_product($product, array $data, $importer = null): void
    {
        if (!Utils::is_polylang_active()) {
            return;
        }

        if (!is_object($product) || !method_exists($product, 'get_id')) {
            return;
        }

        $product_id = (int) $product->get_id();
        if ($product_id <= 0) {
            return;
        }

        $lang = '';
        if (isset($data['_pwl_language']) && is_string($data['_pwl_language'])) {
            $lang = $data['_pwl_language'];
        }

        $languages = Utils::get_languages();
        if ($lang === '' || !in_array($lang, $languages, true)) {
            $lang = Utils::get_admin_language();
        }

        if ($lang === '' || (!empty($languages) && !in_array($lang, $languages, true))) {
            $lang = Utils::get_default_language();
        }

        if ($lang === '' || (!empty($languages) && !in_array($lang, $languages, true))) {
            self::log_import('No valid language resolved', $product_id, $data);
            return;
        }

        pll_set_post_language($product_id, $lang);
        self::log_import('Assigned language: ' . $lang, $product_id, $data);

        self::maybe_link_by_sku($product, $lang);
    }

    private static function log_import(string $message, int $product_id, array $data): void
    {
        $raw = isset($data['_pwl_language_raw']) ? (string) $data['_pwl_language_raw'] : '';
        $mapped = isset($data['_pwl_language']) ? (string) $data['_pwl_language'] : '';
        $line = sprintf('[PWL Import] %s | product_id=%d | csv_language=%s | mapped=%s', $message, $product_id, $raw, $mapped);
        Utils::log($line);
    }

    public static function allow_duplicate_sku_during_import(bool $has_unique_sku, $product_id, $sku): bool
    {
        if (!self::$is_importing) {
            return $has_unique_sku;
        }

        $sku = is_string($sku) ? trim($sku) : '';
        if ($sku === '') {
            return $has_unique_sku;
        }

        return false;
    }

    public static function force_create_products($update_existing, $importer = null)
    {
        if (!self::$is_importing) {
            return $update_existing;
        }

        return false;
    }

    public static function register_shutdown_logger(): void
    {
        register_shutdown_function(static function () {
            $error = error_get_last();
            if (!$error || !is_array($error)) {
                return;
            }

            $fatal_types = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
            if (!in_array($error['type'] ?? 0, $fatal_types, true)) {
                return;
            }

            $message = sprintf(
                '[PWL Import] Fatal error: %s in %s:%d',
                $error['message'] ?? 'unknown',
                $error['file'] ?? 'unknown',
                (int) ($error['line'] ?? 0)
            );
            Utils::log($message);
        });
    }

    private static function maybe_link_by_sku($product, string $current_lang): void
    {
        if (!is_object($product) || !method_exists($product, 'get_id') || !method_exists($product, 'get_sku')) {
            return;
        }

        $product_id = (int) $product->get_id();
        $sku = trim((string) $product->get_sku());
        if ($sku === '') {
            Utils::log(sprintf('[PWL Import] No SKU, skip linking | product_id=%d', $product_id));
            return;
        }

        $matches = wc_get_products([
            'limit' => -1,
            'return' => 'ids',
            'sku' => $sku,
            'status' => ['publish', 'draft', 'pending', 'private'],
        ]);

        if (!is_array($matches)) {
            $matches = [];
        }

        $matches = array_values(array_filter(array_map('intval', $matches), static function ($id) use ($product_id) {
            return $id > 0 && $id !== $product_id;
        }));

        if (count($matches) === 0) {
            Utils::log(sprintf('[PWL Import] No other products with same SKU, skip linking | product_id=%d | sku=%s', $product_id, $sku));
            return;
        }

        $default_lang = Utils::get_default_language();
        $target_id = 0;

        if ($default_lang !== '') {
            foreach ($matches as $candidate_id) {
                $candidate_lang = pll_get_post_language($candidate_id, 'slug');
                if ($candidate_lang === $default_lang) {
                    $target_id = (int) $candidate_id;
                    break;
                }
            }
        }

        if ($target_id === 0) {
            $target_id = (int) $matches[0];
        }

        if ($target_id <= 0) {
            return;
        }

        $target_lang = pll_get_post_language($target_id, 'slug');
        if (!is_string($target_lang) || $target_lang === '') {
            if ($default_lang !== '') {
                pll_set_post_language($target_id, $default_lang);
                $target_lang = $default_lang;
            }
        }

        if ($target_lang === '' || $target_lang === $current_lang) {
            Utils::log(sprintf('[PWL Import] Target language missing or same as current, skip linking | product_id=%d | target_id=%d', $product_id, $target_id));
            return;
        }

        $translations = pll_get_post_translations($target_id);
        if (!is_array($translations)) {
            $translations = [];
        }
        $translations[$target_lang] = $target_id;
        $translations[$current_lang] = $product_id;

        pll_save_post_translations($translations);
        Utils::log(sprintf('[PWL Import] Linked by SKU | product_id=%d | target_id=%d | sku=%s', $product_id, $target_id, $sku));
    }
}
