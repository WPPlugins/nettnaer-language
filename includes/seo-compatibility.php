<?php
namespace Nettnaer\Language;

defined('ABSPATH') || exit;

/** Let the SEO plugin remain the sole producer of canonical and robots tags. */
function seo_plugin_canonical($url) {
    if (!$url || !translation_seo_has_language_parameter()) {
        return $url;
    }
    $post = translation_seo_current_post();
    if (!$post || $url !== get_permalink($post)) {
        return $url;
    }
    return translation_seo_variants($post)[requested_language()] ?? $url;
}

function seo_plugin_robots($robots) {
    if (translation_seo_noindex()) {
        $robots['index'] = 'noindex';
    }
    return $robots;
}

/** Attach translated locations only to original article entries accepted by the provider. */
function seo_plugin_sitemap_entry($entry, $type, $post) {
    if ($type !== 'post' || empty($post->ID) || !$entry || !(int) get_option('blog_public')) {
        return $entry;
    }
    $post = get_post((int) $post->ID);
    if (!$post) {
        return $entry;
    }
    $variants = translation_seo_variants($post);
    $source = source_language();
    if (isset($variants[$source]) && ($entry['loc'] ?? '') === $variants[$source]) {
        unset($variants[$source]);
        $entry['nettla_translations'] = $variants;
    }
    return $entry;
}

function seo_plugin_sitemap_xml($xml, $entry) {
    foreach ($entry['nettla_translations'] ?? [] as $url) {
        $xml .= '<url><loc>' . esc_xml($url) . '</loc></url>' . "\n";
    }
    return $xml;
}

/** Re-evaluate the approval on each XML request because translation edits do not save the source post. */
function seo_plugin_sitemap_cache($enabled) {
    return count(languages()) > 1 ? false : $enabled;
}

add_filter('wpseo_canonical', __NAMESPACE__ . '\\seo_plugin_canonical', PHP_INT_MAX);
add_filter('wpseo_robots_array', __NAMESPACE__ . '\\seo_plugin_robots', PHP_INT_MAX);
add_filter('wpseo_sitemap_entry', __NAMESPACE__ . '\\seo_plugin_sitemap_entry', PHP_INT_MAX, 3);
add_filter('wpseo_sitemap_url', __NAMESPACE__ . '\\seo_plugin_sitemap_xml', PHP_INT_MAX, 2);
add_filter('wpseo_enable_xml_sitemap_transient_caching', __NAMESPACE__ . '\\seo_plugin_sitemap_cache', PHP_INT_MAX);

add_filter('rank_math/frontend/canonical', __NAMESPACE__ . '\\seo_plugin_canonical', PHP_INT_MAX);
add_filter('rank_math/frontend/robots', __NAMESPACE__ . '\\seo_plugin_robots', PHP_INT_MAX);
add_filter('rank_math/sitemap/entry', __NAMESPACE__ . '\\seo_plugin_sitemap_entry', PHP_INT_MAX, 3);
add_filter('rank_math/sitemap/url', __NAMESPACE__ . '\\seo_plugin_sitemap_xml', PHP_INT_MAX, 2);
add_filter('rank_math/sitemap/enable_caching', __NAMESPACE__ . '\\seo_plugin_sitemap_cache', PHP_INT_MAX);
