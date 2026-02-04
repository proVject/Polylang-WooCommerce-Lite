<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class Import
{
    private static bool $is_importing = false;
    private static bool $import_completed = false;
    private static string $current_row_lang = '';
    private static array $row_lang_by_sku = [];
    private static array $sku_lang_cache = [];
    private static array $sku_ids_cache = [];
    private static array $imported_rows = [];
    private static array $skip_by_sku = [];
    private static array $import_registry = [];
    private static array $link_stats = [];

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
        add_action('admin_notices', [__CLASS__, 'render_import_notice']);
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
            if (!isset(self::$import_registry[$sku])) {
                self::$import_registry[$sku] = [];
            }
        }

        Utils::log(sprintf('[PWL Import] Parsed row | csv_language=%s | mapped=%s', (string) $raw, (string) $data['_pwl_language']));
        return $data;
    }

    public static function log_before_import($importer): void
    {
        self::$is_importing = true;
        self::$import_completed = false;
        self::$import_registry = [];
        self::$link_stats = [
            'linked' => 0,
            'missing' => 0,
            'duplicate' => 0,
            'missing_skus' => [],
            'duplicate_skus' => [],
        ];
        Utils::log('[PWL Import] Import started');
    }

    public static function log_after_import($importer): void
    {
        self::$import_completed = true;
        self::process_imported_rows();
        self::store_link_notice();
        Utils::log('[PWL Import] Import finished');
        self::$is_importing = false;
        self::$row_lang_by_sku = [];
        self::$sku_lang_cache = [];
        self::$sku_ids_cache = [];
        self::$imported_rows = [];
        self::$skip_by_sku = [];
        self::$import_registry = [];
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

        $registry_sku = $sku;
        if ($original_sku !== '') {
            $registry_sku = $original_sku;
        }

        if ($registry_sku !== '') {
            if (!isset(self::$import_registry[$registry_sku])) {
                self::$import_registry[$registry_sku] = [];
            }
            self::$import_registry[$registry_sku][] = $product_id;

            self::$imported_rows[] = [
                'product_id' => $product_id,
                'sku' => $registry_sku,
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

        register_shutdown_function(static function () {
            if (self::$is_importing && !self::$import_completed) {
                self::process_imported_rows();
                self::store_link_notice();
                self::$is_importing = false;
                self::$import_completed = true;
            }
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
        if (!Utils::is_polylang_active()) {
            Utils::log('[PWL Import] Polylang inactive, skip linking');
            return;
        }

        if (empty(self::$import_registry)) {
            Utils::log('[PWL Import] No imported SKUs to process');
            return;
        }

        Utils::log(sprintf('[PWL Import] Linking pass start | sku_count=%d', count(self::$import_registry)));

        // Clear SKU cache to avoid stale results from earlier lookup during import.
        self::$sku_ids_cache = [];

        $link_langs = self::get_link_languages();
        if (count($link_langs) < 2) {
            Utils::log('[PWL Import] Link languages not available, skip linking');
            return;
        }

        foreach (array_keys(self::$import_registry) as $sku) {
            $ids = self::get_product_ids_by_sku($sku);
            if (empty($ids)) {
                Utils::log(sprintf('[PWL Import] Link skipped (no products by SKU) | sku=%s', $sku));
                continue;
            }

            $by_lang = [];
            foreach ($ids as $id) {
                $lang = pll_get_post_language((int) $id, 'slug');
                if (!is_string($lang) || $lang === '') {
                    Utils::log(sprintf('[PWL Import] Link inspect (no language) | sku=%s | product_id=%d', $sku, (int) $id));
                    continue;
                }
                if (in_array($lang, $link_langs, true)) {
                    $by_lang[$lang][] = (int) $id;
                }
            }

            if (empty($by_lang)) {
                Utils::log(sprintf('[PWL Import] Link skipped (no matching languages) | sku=%s', $sku));
                continue;
            }

            $lang_summary = [];
            foreach ($by_lang as $lang => $lang_ids) {
                $lang_summary[] = $lang . ':' . count($lang_ids);
            }
            Utils::log(sprintf('[PWL Import] Link inspect | sku=%s | langs=%s', $sku, implode(',', $lang_summary)));

            $missing = false;
            $duplicates = false;
            foreach ($by_lang as $lang => $lang_ids) {
                if (count($lang_ids) > 1) {
                    $duplicates = true;
                }
            }

            if ($duplicates) {
                self::$link_stats['duplicate']++;
                self::$link_stats['duplicate_skus'][] = $sku;
                Utils::log(sprintf('[PWL Import] Link skipped (duplicate SKU per language) | sku=%s', $sku));
                continue;
            }

            if (count($by_lang) < 2) {
                $missing = true;
            }

            if ($missing) {
                self::$link_stats['missing']++;
                self::$link_stats['missing_skus'][] = $sku;
                Utils::log(sprintf('[PWL Import] Link skipped (missing language) | sku=%s', $sku));
                continue;
            }

            $translations = [];
            foreach ($by_lang as $lang => $lang_ids) {
                $id = (int) $lang_ids[0];
                if ($id > 0) {
                    $translations[$lang] = $id;
                }
            }

            if (count($translations) < 2) {
                self::$link_stats['missing']++;
                self::$link_stats['missing_skus'][] = $sku;
                Utils::log(sprintf('[PWL Import] Link skipped (missing language) | sku=%s', $sku));
                continue;
            }

            $first_id = reset($translations);
            $current = pll_get_post_translations((int) $first_id);
            $already_linked = true;
            if (!is_array($current)) {
                $already_linked = false;
            } else {
                foreach ($translations as $lang => $id) {
                    if (!isset($current[$lang]) || (int) $current[$lang] !== (int) $id) {
                        $already_linked = false;
                        break;
                    }
                }
            }

            if ($already_linked) {
                Utils::log(sprintf('[PWL Import] Already linked | sku=%s', $sku));
                continue;
            }

            pll_save_post_translations($translations);
            self::$link_stats['linked']++;
            Utils::log(sprintf('[PWL Import] Linked translations | sku=%s | languages=%s', $sku, implode(',', array_keys($translations))));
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
            AND p.post_type = 'product'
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

    public static function is_importing(): bool
    {
        return self::$is_importing;
    }

    private static function get_link_languages(): array
    {
        $available = Utils::get_languages();
        $link_langs = apply_filters('pwl_link_languages', $available);
        if (!is_array($link_langs) || empty($link_langs)) {
            $link_langs = $available;
        }
        $link_langs = array_values(array_unique(array_filter($link_langs, 'is_string')));
        $filtered = array_values(array_intersect($link_langs, $available));
        if (count($filtered) < 2) {
            return [];
        }
        return $filtered;
    }

    private static function store_link_notice(): void
    {
        if (empty(self::$link_stats)) {
            return;
        }

        $notice = [
            'linked' => self::$link_stats['linked'] ?? 0,
            'missing' => self::$link_stats['missing'] ?? 0,
            'duplicate' => self::$link_stats['duplicate'] ?? 0,
            'missing_skus' => self::$link_stats['missing_skus'] ?? [],
            'duplicate_skus' => self::$link_stats['duplicate_skus'] ?? [],
        ];

        set_transient('pwl_import_link_notice', $notice, 2 * MINUTE_IN_SECONDS);
        self::$link_stats = [];
    }

    public static function render_import_notice(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $notice = get_transient('pwl_import_link_notice');
        if (!$notice || !is_array($notice)) {
            return;
        }
        delete_transient('pwl_import_link_notice');

        $linked = (int) ($notice['linked'] ?? 0);
        $missing = (int) ($notice['missing'] ?? 0);
        $duplicate = (int) ($notice['duplicate'] ?? 0);
        $missing_skus = array_slice((array) ($notice['missing_skus'] ?? []), 0, 5);
        $duplicate_skus = array_slice((array) ($notice['duplicate_skus'] ?? []), 0, 5);

        echo '<div class="notice notice-info"><p>';
        echo esc_html(sprintf(__('Polylang Woo Lite: Linked SKUs: %d. Missing languages: %d. Duplicates: %d.', PWL_TEXT_DOMAIN), $linked, $missing, $duplicate));
        if (!empty($missing_skus)) {
            echo '<br>' . esc_html__('Missing languages (first 5):', PWL_TEXT_DOMAIN) . ' ' . esc_html(implode(', ', $missing_skus));
        }
        if (!empty($duplicate_skus)) {
            echo '<br>' . esc_html__('Duplicates (first 5):', PWL_TEXT_DOMAIN) . ' ' . esc_html(implode(', ', $duplicate_skus));
        }
        echo '</p></div>';
    }

}
