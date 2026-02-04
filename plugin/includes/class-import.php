<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class Import
{
    private static bool $is_importing = false;
    private static string $current_row_lang = '';
    private static array $row_lang_by_sku = [];
    private static array $sku_lang_cache = [];
    private static array $sku_ids_cache = [];
    private static array $imported_rows = [];
    private static array $skip_by_sku = [];

    public static function init(): void
    {
        add_filter('woocommerce_csv_product_import_mapping_options', [__CLASS__, 'register_mapping_options']);
        add_filter('woocommerce_csv_product_import_mapping_default_columns', [__CLASS__, 'register_default_columns']);
        add_action('woocommerce_product_importer_before_import', [__CLASS__, 'log_before_import']);
        add_action('woocommerce_product_importer_after_import', [__CLASS__, 'log_after_import']);
        add_action('woocommerce_product_import_before_import', [__CLASS__, 'set_current_row_context']);
        add_filter('wp', [__CLASS__, 'disable_sku_filters_outside_ajax']);
        add_filter('woocommerce_product_importer_parsed_data', [__CLASS__, 'capture_language_from_csv'], 10, 2);
        add_action('woocommerce_product_import_inserted_product_object', [__CLASS__, 'assign_language_to_product'], 10, 3);
        // Import logic is handled in parsed data + inserted hooks.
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
        if (!self::$is_importing) {
            self::$is_importing = true;
        }

        $raw = '';
        if (isset($data['language']) && is_string($data['language'])) {
            $raw = $data['language'];
        }

        $data['_pwl_language'] = Utils::normalize_language($raw);
        $data['_pwl_language_raw'] = $raw;

        if (isset($data['language'])) {
            unset($data['language']);
        }
        if ($data['_pwl_language'] === '') {
            $fallback = Utils::get_admin_language();
            if ($fallback === '') {
                $fallback = Utils::get_default_language();
            }
            $data['_pwl_language'] = $fallback;
        }
        self::$current_row_lang = $data['_pwl_language'];

        $sku = '';
        if (isset($data['sku']) && is_string($data['sku'])) {
            $sku = trim($data['sku']);
        } elseif (isset($data['SKU']) && is_string($data['SKU'])) {
            $sku = trim($data['SKU']);
        }
        $update_existing = self::is_update_existing($importer);
        if ($sku !== '') {
            $existing_id = self::find_existing_id_by_sku_and_language($sku, $data['_pwl_language']);
            Utils::log(sprintf('[PWL Import] SKU check | sku=%s | lang=%s | existing_id=%d | update_existing=%s', $sku, $data['_pwl_language'], $existing_id, $update_existing ? 'yes' : 'no'));

            if (!$update_existing && $existing_id > 0) {
                $data['_pwl_skip'] = true;
                Utils::log(sprintf('[PWL Import] Marked to skip (duplicate SKU+language) | sku=%s | lang=%s', $sku, $data['_pwl_language']));
            } elseif ($update_existing && $existing_id > 0) {
                $data['id'] = $existing_id;
                $data['existing_id'] = $existing_id;
                $data['update'] = true;
                Utils::log(sprintf('[PWL Import] Update existing forced | sku=%s | lang=%s | product_id=%d', $sku, $data['_pwl_language'], $existing_id));
            } else {
                // Create new: use a unique temp SKU so importer won't match existing products.
                $data['_pwl_original_sku'] = $sku;
                $data['sku'] = $sku . '__pwl__' . $data['_pwl_language'] . '__' . wp_generate_uuid4();
                unset($data['SKU']);
                Utils::log(sprintf('[PWL Import] Create new (temp SKU) | sku=%s | lang=%s', $sku, $data['_pwl_language']));
            }

            self::$row_lang_by_sku[$sku] = $data['_pwl_language'];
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
        self::process_imported_rows();
        Utils::log('[PWL Import] Import finished');
        self::$is_importing = false;
        self::$row_lang_by_sku = [];
        self::$sku_lang_cache = [];
        self::$sku_ids_cache = [];
        self::$imported_rows = [];
        self::$skip_by_sku = [];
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
        $sku = '';
        if (method_exists($product, 'get_sku')) {
            $sku = trim((string) $product->get_sku());
        }

        $update_existing = self::is_update_existing($importer);
        Utils::log(sprintf('[PWL Import] Update existing = %s | product_id=%d | sku=%s', $update_existing ? 'yes' : 'no', $product_id, $sku));

        if (!empty($data['_pwl_skip'])) {
            wp_trash_post($product_id);
            Utils::log(sprintf('[PWL Import] Skipped product (duplicate SKU+language) | product_id=%d | sku=%s | lang=%s', $product_id, $sku, $lang));
            return;
        }

        $original_sku = '';
        if (isset($data['_pwl_original_sku']) && is_string($data['_pwl_original_sku'])) {
            $original_sku = trim($data['_pwl_original_sku']);
        }
        if ($original_sku === '' && $sku !== '' && str_contains($sku, '__pwl__')) {
            $parts = explode('__pwl__', $sku, 2);
            $candidate = trim($parts[0] ?? '');
            if ($candidate !== '') {
                $original_sku = $candidate;
            }
        }
        if ($original_sku !== '') {
            Utils::log(sprintf('[PWL Import] Restoring SKU (attempt) | product_id=%d | sku=%s', $product_id, $original_sku));
            $restored = false;
            if (method_exists($product, 'set_sku')) {
                try {
                    $product->set_sku($original_sku);
                    $product->save();
                    $restored = ($product->get_sku() === $original_sku);
                } catch (\Throwable $e) {
                    Utils::log(sprintf('[PWL Import] SKU restore failed via API | product_id=%d | error=%s', $product_id, $e->getMessage()));
                }
            }

            if (!$restored) {
                update_post_meta($product_id, '_sku', $original_sku);
                if (function_exists('wc_update_product_lookup_tables')) {
                    wc_update_product_lookup_tables($product_id);
                }
                $restored = true;
                Utils::log(sprintf('[PWL Import] SKU restored via meta | product_id=%d | sku=%s', $product_id, $original_sku));
            }

            if ($restored) {
                $sku = $original_sku;
                Utils::log(sprintf('[PWL Import] Restored original SKU | product_id=%d | sku=%s', $product_id, $original_sku));
            }
        }

        if ($sku !== '') {
            self::$imported_rows[] = [
                'product_id' => $product_id,
                'sku' => $sku,
                'lang' => $lang,
                'update_existing' => $update_existing,
            ];
        }
    }

    private static function log_import(string $message, int $product_id, array $data): void
    {
        $raw = isset($data['_pwl_language_raw']) ? (string) $data['_pwl_language_raw'] : '';
        $mapped = isset($data['_pwl_language']) ? (string) $data['_pwl_language'] : '';
        $line = sprintf('[PWL Import] %s | product_id=%d | csv_language=%s | mapped=%s', $message, $product_id, $raw, $mapped);
        Utils::log($line);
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

    public static function disable_sku_filters_outside_ajax(): void
    {
        if (wp_doing_ajax()) {
            return;
        }

        // No SKU filters to remove in the safe import path.
    }

    private static function process_imported_rows(): void
    {
        if (empty(self::$imported_rows)) {
            Utils::log('[PWL Import] No imported rows to process');
            return;
        }
        Utils::log(sprintf('[PWL Import] Post-process started | rows=%d', count(self::$imported_rows)));

        foreach (self::$imported_rows as $index => $row) {
            $sku = $row['sku'] ?? '';
            $product_id = (int) ($row['product_id'] ?? 0);
            if ($product_id > 0 && is_string($sku) && str_contains($sku, '__pwl__')) {
                $parts = explode('__pwl__', $sku, 2);
                $original = trim($parts[0] ?? '');
                if ($original !== '') {
                    update_post_meta($product_id, '_sku', $original);
                    if (function_exists('wc_update_product_lookup_tables')) {
                        wc_update_product_lookup_tables($product_id);
                    }
                    self::$imported_rows[$index]['sku'] = $original;
                    Utils::log(sprintf('[PWL Import] Restored SKU in post-process | product_id=%d | sku=%s', $product_id, $original));
                }
            }
        }

        $grouped = [];
        foreach (self::$imported_rows as $row) {
            $sku = $row['sku'];
            $grouped[$sku][] = $row;
        }

        foreach ($grouped as $sku => $rows) {
            $all_ids = self::get_product_ids_by_sku($sku);
            if (empty($all_ids)) {
                Utils::log(sprintf('[PWL Import] No products found by SKU in post-process | sku=%s', $sku));
                continue;
            }

            $by_lang = [];
            foreach ($all_ids as $id) {
                $lang = pll_get_post_language((int) $id, 'slug');
                if (is_string($lang) && $lang !== '') {
                    $by_lang[$lang][] = (int) $id;
                }
            }

            // Deduplicate within same language when update_existing = false
            foreach ($rows as $row) {
                if ($row['update_existing']) {
                    continue;
                }
                $lang = $row['lang'];
                if (!isset($by_lang[$lang]) || count($by_lang[$lang]) <= 1) {
                    continue;
                }
                $imported_id = (int) $row['product_id'];
                $keep_id = $by_lang[$lang][0];
                if ($keep_id !== $imported_id) {
                    wp_trash_post($imported_id);
                    Utils::log(sprintf('[PWL Import] Duplicate SKU+language, trashed imported | product_id=%d | sku=%s | lang=%s', $imported_id, $sku, $lang));
                }
            }

            // Link translations by SKU
            $default_lang = Utils::get_default_language();
            $target_id = 0;
            if ($default_lang !== '' && isset($by_lang[$default_lang])) {
                $target_id = (int) $by_lang[$default_lang][0];
            }
            if ($target_id === 0) {
                $first_lang = array_key_first($by_lang);
                if ($first_lang !== null) {
                    $target_id = (int) $by_lang[$first_lang][0];
                }
            }
            if ($target_id <= 0) {
                continue;
            }

            $translations = pll_get_post_translations($target_id);
            if (!is_array($translations)) {
                $translations = [];
            }

            foreach ($by_lang as $lang => $ids) {
                $translations[$lang] = (int) $ids[0];
            }

            pll_save_post_translations($translations);
            Utils::log(sprintf('[PWL Import] Linked translations by SKU | sku=%s | target_id=%d', $sku, $target_id));
        }
    }


    private static function is_update_existing($importer): bool
    {
        if (is_object($importer) && method_exists($importer, 'get_update_existing')) {
            return (bool) $importer->get_update_existing();
        }

        if (isset($_REQUEST['update_existing'])) {
            $value = sanitize_text_field((string) $_REQUEST['update_existing']);
            return $value === '1' || $value === 'yes' || $value === 'true';
        }

        return false;
    }

    public static function set_current_row_context(array $parsed_data): void
    {
        $lang = '';
        if (isset($parsed_data['_pwl_language']) && is_string($parsed_data['_pwl_language'])) {
            $lang = $parsed_data['_pwl_language'];
        } elseif (isset($parsed_data['language']) && is_string($parsed_data['language'])) {
            $lang = $parsed_data['language'];
        }

        $lang = Utils::normalize_language($lang);
        if ($lang === '') {
            $lang = Utils::get_admin_language();
        }
        if ($lang === '') {
            $lang = Utils::get_default_language();
        }

        self::$current_row_lang = $lang;
    }

    public static function filter_unique_sku_by_language(bool $has_unique_sku, $product_id, $sku): bool
    {
        if (!self::$is_importing) {
            return $has_unique_sku;
        }

        if (!Utils::is_polylang_active() || !taxonomy_exists(Utils::LANGUAGE_TAXONOMY)) {
            return $has_unique_sku;
        }

        $sku = is_string($sku) ? trim($sku) : '';
        if ($sku === '') {
            return $has_unique_sku;
        }

        $lang = self::$current_row_lang;
        if ($lang === '') {
            return $has_unique_sku;
        }

        $ids = self::get_product_ids_by_sku($sku);

        if (!is_array($ids) || empty($ids)) {
            return true;
        }

        $current_id = (int) $product_id;
        foreach ($ids as $candidate_id) {
            $candidate_id = (int) $candidate_id;
            if ($candidate_id <= 0 || $candidate_id === $current_id) {
                continue;
            }
            $candidate_lang = pll_get_post_language($candidate_id, 'slug');
            if ($candidate_lang === $lang) {
                return false;
            }
        }

        return true;
    }

    private static function get_product_ids_by_sku(string $sku): array
    {
        global $wpdb;

        $sku = trim($sku);
        if ($sku === '') {
            return [];
        }

        if (array_key_exists($sku, self::$sku_ids_cache)) {
            return self::$sku_ids_cache[$sku];
        }

        $query = $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} AS p
            INNER JOIN {$wpdb->postmeta} AS m ON p.ID = m.post_id
            WHERE m.meta_key = '_sku' AND m.meta_value = %s
            AND p.post_type IN ('product','product_variation')
            AND p.post_status != 'trash'",
            $sku
        );

        $ids = $wpdb->get_col($query);
        $ids = is_array($ids) ? array_map('intval', $ids) : [];
        self::$sku_ids_cache[$sku] = $ids;
        return $ids;
    }

    private static function find_existing_id_by_sku_and_language(string $sku, string $lang): int
    {
        if ($sku === '' || $lang === '') {
            return 0;
        }

        $ids = self::get_product_ids_by_sku($sku);
        if (empty($ids)) {
            return 0;
        }

        foreach ($ids as $id) {
            $candidate_lang = pll_get_post_language((int) $id, 'slug');
            if ($candidate_lang === $lang) {
                return (int) $id;
            }
        }

        return 0;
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
        if (isset($translations[$current_lang]) && (int) $translations[$current_lang] !== $product_id) {
            Utils::log(sprintf('[PWL Import] Translation for language already exists, skip linking | product_id=%d | target_id=%d | lang=%s', $product_id, $target_id, $current_lang));
            return;
        }
        $translations[$target_lang] = $target_id;
        $translations[$current_lang] = $product_id;

        pll_save_post_translations($translations);
        Utils::log(sprintf('[PWL Import] Linked by SKU | product_id=%d | target_id=%d | sku=%s', $product_id, $target_id, $sku));
    }
}
