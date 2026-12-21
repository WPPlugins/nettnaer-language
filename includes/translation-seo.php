<?php
namespace Nettnaer\Language;
defined('ABSPATH') || exit;

/** An editor approves the exact public source and translation dictionary they reviewed. */
function translation_seo_fingerprint($post, $language) {
    if (!public_post($post) || $post->post_type !== 'post' || $language === source_language()
        || !valid_language($language) || !isset(languages()[$language])) {
        return '';
    }

    $dictionary = segment_dictionary($post->ID, $language);
    if (!$dictionary) {
        return '';
    }

    ksort($dictionary, SORT_STRING);
    return hash('sha256', serialize([source_hash($post), $post->post_excerpt, $language, $dictionary]));
}

function translation_seo_variants($post) {
    $reviewed = get_post_meta($post->ID, '_nettla_seo_reviewed', true);
    if (!public_post($post) || $post->post_type !== 'post' || !valid_language(source_language())) {
        return [];
    }

    $url = get_permalink($post);
    if (!$url) {
        return [];
    }

    $variants = [];
    $required = automatic_seo_requirements($post);
    foreach (array_keys(languages()) as $language) {
        if ($language === source_language() || !valid_language($language)) {
            continue;
        }
        $approved_hash = is_array($reviewed) ? ($reviewed[$language] ?? '') : '';
        $manual = is_string($approved_hash) && $approved_hash !== ''
            && hash_equals($approved_hash, translation_seo_fingerprint($post, $language));
        if ($manual || automatic_seo_complete($post, $language, $required)) {
            $variants[$language] = add_query_arg('nnlang', $language, $url);
        }
    }
    return $variants ? [source_language() => $url] + $variants : [];
}

function translation_seo_current_post() {
    if (is_admin() || !is_singular('post') || is_preview() || is_feed() || is_embed()
        || is_trackback() || (int) get_query_var('page') > 1 || (int) get_query_var('cpage') > 0
        || !(int) get_option('blog_public')) {
        return null;
    }
    $post = get_queried_object();
    return public_post($post) ? $post : null;
}

function translation_seo_has_language_parameter() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only control of search metadata.
    return isset($_GET['nnlang']);
}

function translation_seo_noindex() {
    if (!translation_seo_has_language_parameter()) {
        return false;
    }
    $post = translation_seo_current_post();
    $language = requested_language();
    return !$post || !$language || !isset(translation_seo_variants($post)[$language]);
}

add_filter('wp_robots', function ($robots) {
    if (translation_seo_noindex()) {
        $robots['noindex'] = true;
        unset($robots['index']);
    }
    return $robots;
});

// WordPress reconstructs old-slug destinations from the current permalink.
add_filter('old_slug_redirect_url', function ($url) {
    $language = requested_language();
    return $url && $language !== '' ? add_query_arg('nnlang', $language, $url) : $url;
});

add_filter('get_canonical_url', function ($url, $post) {
    $current = translation_seo_current_post();
    if (!$current || $current->ID !== $post->ID || !translation_seo_has_language_parameter()) {
        return $url;
    }
    return translation_seo_variants($current)[requested_language()] ?? $url;
}, 10, 2);

add_action('wp_head', function () {
    $post = translation_seo_current_post();
    if (!$post) {
        return;
    }
    $variants = translation_seo_variants($post);
    if (!$variants || (translation_seo_has_language_parameter() && !isset($variants[requested_language()]))) {
        return;
    }
    foreach ($variants as $language => $url) {
        echo '<link rel="alternate" hreflang="' . esc_attr($language) . '" href="' . esc_url($url) . '" />' . "\n";
    }
});

add_action('add_meta_boxes_post', function ($post) {
    if (current_user_can('manage_options') && public_post($post)) {
        add_meta_box('nettla_translation_seo', __('NettNær Language – Search indexing', 'nettnaer-language'),
            __NAMESPACE__ . '\\render_translation_seo_box', 'post', 'side');
    }
});

function render_translation_seo_box($post) {
    wp_nonce_field('nettla_translation_seo_' . $post->ID, 'nettla_seo_nonce');
    $reviewed = (array) get_post_meta($post->ID, '_nettla_seo_reviewed', true);
    echo '<p>' . esc_html__('Open and review the complete public translation before allowing search indexing. Text changes require a new review.', 'nettnaer-language') . '</p>';
    foreach (languages() as $language => $label) {
        $fingerprint = translation_seo_fingerprint($post, $language);
        if ($fingerprint === '') {
            continue;
        }
        $url = add_query_arg('nnlang', $language, get_permalink($post));
        echo '<p><label><input type="checkbox" name="nettla_seo_reviewed[' . esc_attr($language) . ']" value="' . esc_attr($fingerprint) . '" '
            . checked($reviewed[$language] ?? '', $fingerprint, false) . '> ' . esc_html($label)
            . '</label> <a href="' . esc_url($url) . '">' . esc_html__('Review translation', 'nettnaer-language') . '</a></p>';
    }
}

add_action('save_post_post', function ($post_id, $post) {
    if (!current_user_can('manage_options') || !current_user_can('edit_post', $post_id)
        || !public_post($post) || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)
        || !wp_verify_nonce(sanitize_text_field(post_scalar('nettla_seo_nonce', 64)), 'nettla_translation_seo_' . $post_id)) {
        return;
    }

    $reviewed = [];
    foreach (post_text_array('nettla_seo_reviewed') as $language => $submitted) {
        $fingerprint = translation_seo_fingerprint($post, $language);
        if ($fingerprint !== '' && hash_equals($fingerprint, $submitted)) {
            $reviewed[$language] = $fingerprint;
        }
    }

    if ($reviewed) {
        update_post_meta($post_id, '_nettla_seo_reviewed', $reviewed);
    } else {
        delete_post_meta($post_id, '_nettla_seo_reviewed');
    }
}, 10, 2);
