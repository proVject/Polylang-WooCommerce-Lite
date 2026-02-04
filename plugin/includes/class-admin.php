<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin
{
    public static function init(): void
    {
        add_action('pre_get_posts', [__CLASS__, 'filter_products_by_language']);
        add_action('wp_trash_post', [__CLASS__, 'unlink_translations_on_delete']);
        add_action('before_delete_post', [__CLASS__, 'unlink_translations_on_delete']);
    }

    public static function filter_products_by_language(\WP_Query $query): void
    {
        if (!is_admin() || !$query->is_main_query()) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'edit-product') {
            return;
        }

        if (!Utils::is_polylang_active()) {
            return;
        }

        $lang = Utils::get_requested_language();
        if ($lang === '') {
            return;
        }

        if (!taxonomy_exists(Utils::LANGUAGE_TAXONOMY)) {
            return;
        }

        $tax_query = (array) $query->get('tax_query');
        $tax_query[] = [
            'taxonomy' => Utils::LANGUAGE_TAXONOMY,
            'field' => 'slug',
            'terms' => [$lang],
            'include_children' => false,
        ];

        $query->set('tax_query', $tax_query);
    }

    public static function unlink_translations_on_delete(int $post_id): void
    {
        if (!Utils::is_polylang_active()) {
            return;
        }

        if (get_post_type($post_id) !== 'product') {
            return;
        }

        $lang = pll_get_post_language($post_id, 'slug');
        if (!is_string($lang) || $lang === '') {
            return;
        }

        $translations = pll_get_post_translations($post_id);
        if (!is_array($translations) || empty($translations)) {
            return;
        }

        if (!isset($translations[$lang])) {
            return;
        }

        unset($translations[$lang]);
        $filtered = [];
        foreach ($translations as $t_lang => $t_id) {
            $t_id = (int) $t_id;
            if ($t_id > 0) {
                $filtered[$t_lang] = $t_id;
            }
        }

        if (empty($filtered)) {
            return;
        }

        pll_save_post_translations($filtered);
    }
}
