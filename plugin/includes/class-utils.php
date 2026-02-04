<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class Utils
{
    public const LANGUAGE_TAXONOMY = 'language';
    public const LOG_FILENAME = 'pwl-debug.log';

    public static function is_polylang_active(): bool
    {
        return function_exists('pll_languages_list') && function_exists('pll_default_language');
    }

    public static function is_woocommerce_active(): bool
    {
        return class_exists('WooCommerce') || function_exists('WC');
    }

    public static function get_default_language(): string
    {
        if (!self::is_polylang_active()) {
            return '';
        }

        $lang = pll_default_language('slug');
        return is_string($lang) ? $lang : '';
    }

    public static function get_admin_language(): string
    {
        if (!self::is_polylang_active()) {
            return '';
        }

        $lang = '';
        if (function_exists('pll_current_language')) {
            $lang = pll_current_language('admin');
            if (!is_string($lang) || $lang === '') {
                $lang = pll_current_language('slug');
            }
        }

        return is_string($lang) ? $lang : '';
    }

    public static function normalize_language(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $value = str_replace('-', '_', $value);
        $parts = explode('_', $value);
        $slug = strtolower($parts[0] ?? '');

        $aliases = [
            'ua' => 'uk',
        ];
        if (isset($aliases[$slug])) {
            $slug = $aliases[$slug];
        }

        $languages = self::get_languages();
        if (!empty($languages) && in_array($slug, $languages, true)) {
            return $slug;
        }

        return $slug;
    }

    public static function get_languages(): array
    {
        if (!self::is_polylang_active()) {
            return [];
        }

        $langs = pll_languages_list(['fields' => 'slug']);
        return is_array($langs) ? $langs : [];
    }

    public static function get_language_label(string $slug): string
    {
        if (!self::is_polylang_active() || !function_exists('pll_get_language')) {
            return $slug;
        }

        $lang = pll_get_language($slug);
        if (is_object($lang) && !empty($lang->name)) {
            return (string) $lang->name;
        }

        return $slug;
    }

    public static function get_requested_language(): string
    {
        $candidates = [
            $_GET['lang'] ?? '',
            $_GET['pll_post_language'] ?? '',
            $_GET['post_lang_choice'] ?? '',
        ];

        foreach ($candidates as $candidate) {
            $candidate = is_string($candidate) ? $candidate : '';
            if ($candidate === '' || $candidate === 'all') {
                continue;
            }

            return self::normalize_language($candidate);
        }

        return '';
    }

    public static function get_products_for_language(string $lang, int $limit = 200): array
    {
        if ($lang === '' || !taxonomy_exists(self::LANGUAGE_TAXONOMY)) {
            return [];
        }

        $args = [
            'post_type' => 'product',
            'post_status' => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => $limit,
            'orderby' => 'title',
            'order' => 'ASC',
            'suppress_filters' => true,
            'tax_query' => [
                [
                    'taxonomy' => self::LANGUAGE_TAXONOMY,
                    'field' => 'slug',
                    'terms' => [$lang],
                    'include_children' => false,
                ],
            ],
        ];

        return get_posts($args);
    }

    public static function log(string $message): void
    {
        $message = trim($message);
        if ($message === '') {
            return;
        }

        $timestamp = gmdate('Y-m-d H:i:s');
        $line = sprintf('[%s] %s', $timestamp, $message);

        $dir = defined('WP_CONTENT_DIR') ? trailingslashit(WP_CONTENT_DIR) . 'pwl-logs/' : '';
        if ($dir !== '' && wp_mkdir_p($dir)) {
            $path = $dir . self::LOG_FILENAME;
            @file_put_contents($path, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
            return;
        }

        error_log($line);
    }
}
