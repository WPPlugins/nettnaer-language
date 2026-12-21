<?php
namespace Nettnaer\Language;
defined('ABSPATH') || exit;

function dynamic_home_enabled() {
    return get_option('show_on_front') === 'posts';
}

function dynamic_home_request() {
    return !is_admin() && dynamic_home_enabled() && is_home() && is_front_page()
        && !is_feed() && !is_preview() && !is_embed();
}

function dynamic_category_request() {
    return !is_admin() && dynamic_home_enabled() && is_category()
        && !is_feed() && !is_preview() && !is_embed();
}

function requested_language() {
    // Read-only frontend navigation.
    $value = $_GET['nnlang'] ?? '';
    $code = is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
    return isset(languages()[$code]) && $code !== source_language() ? $code : '';
}

function home_content_editor($id) {
    return $id === 0 && dynamic_home_enabled() && current_user_can('edit_others_posts');
}

/** Translate only titles/excerpts belonging to the current public article. */
function card_text($text, $post, $language, $kind) {
    if ($language === '' || !public_post($post) || $post->post_type !== 'post' || trim($text) === '') {
        return $text;
    }
    $dictionary = segment_dictionary($post->ID, $language);
    $plain = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $kinds = $kind === 'title'
        ? ['text:H1', 'text:TITLE', 'text:A', 'text:H2', 'text:H3']
        : ['card:excerpt', 'text:P', 'text:DIV', 'text:SPAN'];
    foreach ($kinds as $segment_kind) {
        $translated = $dictionary[segment_hash($segment_kind, $plain)] ?? '';
        if ($translated !== '') {
            return esc_html($translated);
        }
    }
    if ($kind === 'title' && trim($plain) === trim($post->post_title)) {
        $legacy = row($post->ID, $language);
        if (usable($post, $legacy) && trim($legacy->title) !== '') {
            return esc_html($legacy->title);
        }
    }
    return $text;
}

add_filter('the_title', function ($title, $id) {
    return (dynamic_home_request() || dynamic_category_request()) && $id ? card_text($title, get_post($id), requested_language(), 'title') : $title;
}, 99, 2);
add_filter('get_the_excerpt', function ($excerpt, $post) {
    return (dynamic_home_request() || dynamic_category_request()) ? card_text($excerpt, $post, requested_language(), 'excerpt') : $excerpt;
}, 99, 2);

/** Preserve language on article and home links without changing canonical URLs. */
function home_language_link($href, $language, $article_link) {
    if (!is_string($href) || $href === '' || str_starts_with($href, '#')) {
        return $href;
    }
    $home = home_url('/');
    if (str_starts_with($href, '?')) {
        $absolute = $home . $href;
    } elseif (str_starts_with($href, '/') && !str_starts_with($href, '//')) {
        $site = wp_parse_url($home);
        $absolute = $site['scheme'] . '://' . $site['host'] . (isset($site['port']) ? ':' . $site['port'] : '') . $href;
    } else {
        $absolute = $href;
    }
    $parts = wp_parse_url($absolute);
    $site = wp_parse_url($home);
    if (!$parts || !isset($parts['host'], $parts['scheme']) || isset($parts['user'])
        || strcasecmp($parts['host'], $site['host']) !== 0 || $parts['scheme'] !== $site['scheme']
        || ($parts['port'] ?? null) !== ($site['port'] ?? null)) {
        return $href;
    }
    $is_home = untrailingslashit($parts['path'] ?? '/') === untrailingslashit($site['path'] ?? '/')
        && empty($parts['query']);
    if (!$is_home && !$article_link) {
        return $href;
    }
    return add_query_arg('nnlang', $language, $href);
}

/** Use the same text entry for a category link wherever the theme displays it. */
function home_category_link($url) {
    if (!is_string($url) || $url === '') { return false; }
    static $links = null;
    if ($links === null) {
        $links = array();
        $terms = get_categories(array('hide_empty' => false));
        foreach ($terms as $term) {
            $link = get_term_link($term);
            if (!is_wp_error($link)) {
                $links[untrailingslashit($link)] = true;
                $parts = wp_parse_url($link);
                $path = $parts['path'] ?? '/';
                $links[untrailingslashit($path) . (isset($parts['query']) ? '?' . $parts['query'] : '')] = true;
                if (isset($parts['query']) && untrailingslashit($path) === untrailingslashit(wp_parse_url(home_url('/'), PHP_URL_PATH) ?? '/')) {
                    $links['?' . $parts['query']] = true;
                }
            }
        }
    }
    return isset($links[untrailingslashit($url)]);
}
