<?php
namespace PWL;

if (!defined('ABSPATH')) {
    exit;
}

final class Metabox
{
    private const NONCE_ACTION = 'pwl_product_language_metabox';
    private const NONCE_NAME = 'pwl_product_language_nonce';

    public static function init(): void
    {
        add_action('add_meta_boxes', [__CLASS__, 'register_metabox']);
        add_action('add_meta_boxes', [__CLASS__, 'remove_polylang_metabox'], 99);
        add_action('save_post_product', [__CLASS__, 'save_metabox'], 10, 2);
    }

    public static function register_metabox(): void
    {
        add_meta_box(
            'pwl_product_language',
            esc_html__('Product Language (Polylang)', PWL_TEXT_DOMAIN),
            [__CLASS__, 'render_metabox'],
            'product',
            'side',
            'high'
        );
    }

    public static function remove_polylang_metabox(): void
    {
        if (!Utils::is_polylang_active()) {
            return;
        }

        // Polylang default languages box (prevents empty autocomplete for products).
        remove_meta_box('ml_box', 'product', 'side');
    }

    public static function render_metabox(\WP_Post $post): void
    {
        if (!Utils::is_polylang_active()) {
            echo esc_html__('Polylang is not active.', PWL_TEXT_DOMAIN);
            return;
        }

        wp_nonce_field(self::NONCE_ACTION, self::NONCE_NAME);

        $languages = Utils::get_languages();
        if (empty($languages)) {
            echo esc_html__('No Polylang languages found.', PWL_TEXT_DOMAIN);
            return;
        }
        $current_lang = pll_get_post_language($post->ID, 'slug');
        $translations = pll_get_post_translations($post->ID);

        if (!is_array($translations)) {
            $translations = [];
        }

        echo '<p><label for="pwl_product_language_select">' . esc_html__('Language', PWL_TEXT_DOMAIN) . '</label></p>';
        echo '<select id="pwl_product_language_select" name="pwl_product_language" class="widefat">';
        foreach ($languages as $lang) {
            $label = Utils::get_language_label($lang);
            printf(
                '<option value="%1$s" %2$s>%3$s</option>',
                esc_attr($lang),
                selected($current_lang, $lang, false),
                esc_html($label)
            );
        }
        echo '</select>';
        echo '<p style="margin-top:6px;opacity:.7;">' . esc_html__('If this list is empty, Polylang languages are not configured.', PWL_TEXT_DOMAIN) . '</p>';

        echo '<hr />';
        echo '<p><strong>' . esc_html__('Translations', PWL_TEXT_DOMAIN) . '</strong></p>';
        echo '<p><label for="pwl_translation_filter">' . esc_html__('Filter translations (name or SKU)', PWL_TEXT_DOMAIN) . '</label></p>';
        echo '<input type="text" id="pwl_translation_filter" class="widefat" placeholder="' . esc_attr__('Type to filter...', PWL_TEXT_DOMAIN) . '" />';

        foreach ($languages as $lang) {
            $label = Utils::get_language_label($lang);
            $selected = isset($translations[$lang]) ? (int) $translations[$lang] : 0;
            $is_current = ($lang === $current_lang);

            echo '<p>' . esc_html($label) . '</p>';
            echo '<select name="pwl_translation[' . esc_attr($lang) . ']" class="widefat pwl-translation-select" data-lang="' . esc_attr($lang) . '" ' . disabled($is_current, true, false) . '>';
            echo '<option value="0">' . esc_html__('— None —', PWL_TEXT_DOMAIN) . '</option>';

            $products = Utils::get_products_for_language($lang);
            foreach ($products as $product) {
                $title = get_the_title($product->ID);
                $sku = '';
                if (function_exists('wc_get_product')) {
                    $wc_product = wc_get_product($product->ID);
                    if ($wc_product) {
                        $sku = (string) $wc_product->get_sku();
                    }
                }
                $label_text = $title;
                if ($sku !== '') {
                    $label_text .= ' (' . $sku . ')';
                }
                printf(
                    '<option value="%1$d" %2$s data-title="%4$s" data-sku="%5$s">%3$s</option>',
                    (int) $product->ID,
                    selected($selected, (int) $product->ID, false),
                    esc_html($label_text),
                    esc_attr(mb_strtolower($title)),
                    esc_attr(mb_strtolower($sku))
                );
            }

            echo '</select>';
        }

        echo '<input type="hidden" name="pwl_unlink" id="pwl_unlink" value="0" />';
        echo '<p><button type="button" class="button" id="pwl_unlink_btn">' . esc_html__('Unlink translations', PWL_TEXT_DOMAIN) . '</button></p>';
        echo '<script>';
        echo 'document.getElementById("pwl_unlink_btn").addEventListener("click",function(){document.getElementById("pwl_unlink").value="1";});';
        echo 'var pwlFilter=document.getElementById("pwl_translation_filter");';
        echo 'if(pwlFilter){pwlFilter.addEventListener("input",function(){var q=pwlFilter.value.toLowerCase();document.querySelectorAll(".pwl-translation-select option").forEach(function(opt){if(opt.value==="0"){return;}var t=(opt.dataset.title||"");var s=(opt.dataset.sku||"");opt.hidden= q && (t.indexOf(q)===-1 && s.indexOf(q)===-1);});});}';
        echo '</script>';
    }

    public static function save_metabox(int $post_id, \WP_Post $post): void
    {
        if (!isset($_POST[self::NONCE_NAME]) || !wp_verify_nonce($_POST[self::NONCE_NAME], self::NONCE_ACTION)) {
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (!current_user_can('manage_woocommerce') && !current_user_can('edit_post', $post_id)) {
            return;
        }

        if (!Utils::is_polylang_active()) {
            return;
        }

        $new_lang = isset($_POST['pwl_product_language']) ? sanitize_text_field((string) $_POST['pwl_product_language']) : '';
        $new_lang = Utils::normalize_language($new_lang);

        if ($new_lang !== '') {
            pll_set_post_language($post_id, $new_lang);
        }

        $unlink = isset($_POST['pwl_unlink']) && (string) $_POST['pwl_unlink'] === '1';
        if ($unlink) {
            $lang = pll_get_post_language($post_id, 'slug');
            if (is_string($lang) && $lang !== '') {
                pll_save_post_translations([$lang => $post_id]);
            }
            return;
        }

        if (!isset($_POST['pwl_translation']) || !is_array($_POST['pwl_translation'])) {
            return;
        }

        $translations = [];
        $current_lang = pll_get_post_language($post_id, 'slug');
        if (is_string($current_lang) && $current_lang !== '') {
            $translations[$current_lang] = $post_id;
        }

        foreach ($_POST['pwl_translation'] as $lang => $product_id) {
            $lang = Utils::normalize_language((string) $lang);
            $product_id = (int) $product_id;

            if ($lang === '' || $product_id <= 0) {
                continue;
            }

            $translations[$lang] = $product_id;
        }

        if (count($translations) > 1) {
            pll_save_post_translations($translations);
        }
    }
}
