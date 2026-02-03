<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class List_Columns
{
    public static function init(): void
    {
        add_filter('manage_edit-product_columns', [__CLASS__, 'add_columns']);
        add_action('manage_product_posts_custom_column', [__CLASS__, 'render_column'], 10, 2);
    }

    public static function add_columns(array $columns): array
    {
        $columns['pwl_languages'] = esc_html__('Languages', PWL_TEXT_DOMAIN);
        return $columns;
    }

    public static function render_column(string $column, int $post_id): void
    {
        if ($column !== 'pwl_languages') {
            return;
        }

        if (!Utils::is_polylang_active()) {
            echo esc_html__('Polylang inactive', PWL_TEXT_DOMAIN);
            return;
        }

        $languages = Utils::get_languages();
        $translations = pll_get_post_translations($post_id);
        if (!is_array($translations)) {
            $translations = [];
        }

        $items = [];
        foreach ($languages as $lang) {
            $label = strtoupper($lang);
            if (isset($translations[$lang]) && (int) $translations[$lang] > 0) {
                $edit_link = get_edit_post_link((int) $translations[$lang]);
                if ($edit_link) {
                    $items[] = sprintf('<a href="%1$s">%2$s</a>', esc_url($edit_link), esc_html($label));
                } else {
                    $items[] = esc_html($label);
                }
            } else {
                $create_link = add_query_arg(
                    [
                        'post_type' => 'product',
                        'lang' => $lang,
                    ],
                    admin_url('post-new.php')
                );
                $items[] = sprintf('<a href="%1$s">+%2$s</a>', esc_url($create_link), esc_html($label));
            }
        }

        echo wp_kses_post(implode(' | ', $items));
    }
}
