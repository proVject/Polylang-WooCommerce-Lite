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
}
