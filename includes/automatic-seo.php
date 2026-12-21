<?php
namespace Nettnaer\Language;

defined('ABSPATH') || exit;

function automatic_seo_settings() {
    return wp_parse_args(get_option('nettla_automatic_seo', []), ['enabled_at' => 0, 'existing' => false]);
}

/** Core's heading renderer adds a class to the stored markup. */
function automatic_seo_can_scan_heading($block, $type) {
    if ($block['blockName'] !== 'core/heading' || $type->render_callback !== 'block_core_heading_render'
        || $block['innerBlocks'] || !empty($block['attrs']['metadata']['bindings'])
        || !preg_match('~^\s*<h([1-6])\b[^>]*>.*</h\1>\s*$~isD', $block['innerHTML'])) {
        return false;
    }

    $found = [];
    walk_document($block['innerHTML'], [], $found, '', false, null, true);
    foreach ($found as $segment) {
        if (str_starts_with($segment['kind'], 'text:')) {
            return true;
        }
    }
    return false;
}

/** Automatic eligibility is derived from the current source and published segments. */
function automatic_seo_requirements($post) {
    $settings = automatic_seo_settings();
    if (!$settings['enabled_at'] || (!$settings['existing']
        && strtotime($post->post_date_gmt . ' UTC') < $settings['enabled_at'])) {
        return [];
    }
    $library = \WP_Block_Type_Registry::get_instance();
    $blocks = parse_blocks($post->post_content);
    while ($blocks) {
        $block = array_pop($blocks);
        if ($block['blockName'] !== null) {
            $type = $library->get_registered($block['blockName']);
            if (!$type || ($type->is_dynamic() && !automatic_seo_can_scan_heading($block, $type))) {
                return [];
            }
        }
        array_push($blocks, ...$block['innerBlocks']);
    }
    if (preg_match('/\[\/?[a-z][\w-]*(?:\s|\/|\])/', $post->post_content)) {
        return [];
    }

    $title = html_entity_decode(wp_strip_all_tags($post->post_title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $body = has_blocks($post) ? $post->post_content : wpautop($post->post_content);
    $found = [];
    walk_document('<div>' . $body . '</div>', [], $found, '', false, null, true);
    $required = [];
    foreach ($found as $hash => $segment) {
        if (str_starts_with($segment['kind'], 'text:')) {
            $required[] = $hash;
        }
    }
    if (!$required || trim($title) === '') {
        return [];
    }
    return array_merge([segment_hash('text:H1', $title)], $required);
}

function automatic_seo_complete($post, $language, $required) {
    if (!$required) {
        return false;
    }

    $dictionary = segment_dictionary($post->ID, $language);
    foreach ($required as $hash) {
        if (trim($dictionary[$hash] ?? '') === '') {
            return false;
        }
    }
    return true;
}

function automatic_seo_settings_ui() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $settings = automatic_seo_settings();
    echo '<h2>' . esc_html__('Search indexing', 'nettnaer-language') . '</h2>';
    echo '<p>' . esc_html__('Automatically include published article translations when all detected title and body text is approved. Articles with dynamic content can still be reviewed individually.', 'nettnaer-language') . '</p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    editor_field('action', 'nettla_automatic_seo');
    wp_nonce_field('nettla_automatic_seo');
    echo '<label><input type="checkbox" name="enable" value="1" ' . checked((bool) $settings['enabled_at'], true, false) . '> '
        . esc_html__('Allow search indexing when a translation is published', 'nettnaer-language') . '</label>';
    submit_button(__('Save search indexing settings', 'nettnaer-language'), 'secondary', 'save_seo');
    if ($settings['enabled_at'] && !$settings['existing']) {
        submit_button(__('Include existing completed translations', 'nettnaer-language'), 'secondary', 'include_existing');
    } elseif ($settings['existing']) {
        echo '<p>' . esc_html__('Existing completed translations are included.', 'nettnaer-language') . '</p>';
    }
    echo '</form>';
}

add_action('admin_post_nettla_automatic_seo', function () {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to change this setting.', 'nettnaer-language'), '', ['response'=>403]);
    }
    check_admin_referer('nettla_automatic_seo');
    $settings = automatic_seo_settings();
    if (isset($_POST['include_existing']) && $settings['enabled_at']) {
        $settings['existing'] = true;
    } elseif (post_scalar('enable', 1) === '1') {
        $settings['enabled_at'] = $settings['enabled_at'] ?: time();
    } else {
        $settings = ['enabled_at'=>0, 'existing'=>false];
    }
    update_option('nettla_automatic_seo', $settings, false);
    wp_safe_redirect(admin_url_for(['saved'=>1]));
    exit;
});

add_filter('wp_sitemaps_max_urls', function ($limit, $object_type) {
    if ($object_type !== 'post') {
        return $limit;
    }
    return min($limit, max(1, intdiv(50000, max(1, count(languages())))));
}, 10, 2);

add_filter('wp_sitemaps_posts_pre_url_list', function ($entries, $post_type, $page) {
    static $collecting = false;
    if ($entries !== null || $collecting || $post_type !== 'post' || !(int) get_option('blog_public')) {
        return $entries;
    }

    $translations = [];
    $collect = static function ($entry, $post, $type) use (&$translations) {
        if ($type === 'post' && public_post($post) && !empty($entry['loc'])) {
            foreach (translation_seo_variants($post) as $language => $url) {
                if ($language !== source_language()) {
                    $translations[$url] = ['loc'=>$url];
                }
            }
        }
        return $entry;
    };

    $collecting = true;
    add_filter('wp_sitemaps_posts_entry', $collect, PHP_INT_MAX, 3);
    try {
        $originals = (new \WP_Sitemaps_Posts())->get_url_list($page, $post_type);
    } finally {
        remove_filter('wp_sitemaps_posts_entry', $collect, PHP_INT_MAX);
        $collecting = false;
    }
    return array_merge($originals, array_values($translations));
}, PHP_INT_MAX, 3);
