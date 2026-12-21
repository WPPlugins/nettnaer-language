<?php
/**
 * Plugin Name: NettNær Language
 * Description: Reviewed text translations inside the original website, preserving images and layout. Connects to the paid NettNær translation service.
 * Version: 0.8.35
 * Requires at least: 7.1
 * Requires PHP: 8.1
 * Author: NettNær
 * Author URI: https://xn--nettnr-tua.no/
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * License: GPL-2.0-or-later
 * Text Domain: nettnaer-language
 * Domain Path: /languages
 */
namespace Nettnaer\Language;
defined('ABSPATH') || exit;

const VERSION = '0.8.35';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/upgrade-prefix.php';

add_filter('cron_schedules',function($s){$s['nettla_minute']=array('interval'=>60,'display'=>'NettNær');return $s;});
if (!upgrade_plugin_prefix()) {
    add_action('admin_notices', static function () {
        if (current_user_can('manage_options')) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('NettNær Language is waiting to finish its database upgrade. It will retry on the next request.', 'nettnaer-language') . '</p></div>';
        }
    });
    return;
}

function install() {
    create_table();
    update_option('nettla_schema', VERSION, false);
}
register_activation_hook(__FILE__, __NAMESPACE__ . '\\install');
add_action('plugins_loaded', function () {
    if (get_option('nettla_schema') !== VERSION) { install(); }
});
function languages() {
    $items=get_option('nettla_languages', array('nb' => 'Norsk', 'en' => 'English', 'pl' => 'Polski'));
    foreach($items as $code=>&$label){$label=language_display_label($code,$label);}unset($label);return $items;
}
function source_language() { return get_option('nettla_source', 'nb'); }
function valid_language($code) {
    return is_string($code) && (bool) preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,3}$/D', $code);
}
function source_hash($post) {
    return hash('sha256', source_language() . "\0" . $post->post_title . "\0" . $post->post_content);
}
function row($id, $language) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE post_id=%d AND language=%s',table(), $id, $language));
}
function public_post($post) {
    return $post && in_array($post->post_type, array('page', 'post'), true)
        && $post->post_status === 'publish' && $post->post_password === '';
}
function usable($post, $translation) {
    return public_post($post) && $translation && $translation->status === 'approved'
        && trim($translation->content) !== '' && hash_equals(source_hash($post), $translation->source_hash);
}
function current_translation() {
    if (is_admin() || !is_singular(array('page','post')) || is_preview() || is_feed()) { return null; }
    $lang = requested_language();
    $post = get_queried_object();
    if (!public_post($post) || !isset(languages()[$lang]) || $lang === source_language()) { return null; }
    return segment_dictionary($post->ID, $lang) ? (object) array('post_id'=>$post->ID,'language'=>$lang) : null;
}
add_action('template_redirect', function () {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page/language navigation or status display; this does not authorize or perform a mutation.
    if (isset($_GET['nnlang'])) {
        // Query-language variants must not be served from a shared full-page cache.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- This exact shared constant is the cache-plugin contract preventing language variants from entering a full-page cache.
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        nocache_headers();
    }
});
add_filter('language_attributes', function ($attributes) {
    $translation = current_translation();
    $listing = dynamic_home_request() || dynamic_category_request();
    if (!$listing && (!is_singular(array('page', 'post')) || !public_post(get_queried_object()))) { return $attributes; }
    $code = $listing || dynamic_home_enabled() ? (requested_language() ?: source_language()) : ($translation ? $translation->language : source_language());
    $rtl = in_array(explode('-', $code)[0], array('ar','fa','he','ur','ps','dv'), true);
    return 'lang="' . esc_attr($code) . '" dir="' . ($rtl ? 'rtl' : 'ltr') . '"';
});
/** Only the structural markup used by the language switcher is allowed. */
function switcher_allowed_html(){
    return ['nav'=>['class'=>true,'data-nnl-sort'=>true,'aria-label'=>true],'details'=>[],'summary'=>[],'div'=>['class'=>true],'a'=>['href'=>true,'hreflang'=>true,'lang'=>true,'aria-current'=>true]];
}
function switcher() {
    $home = dynamic_home_request();
    $category = dynamic_category_request();
    if (!$home && !$category && (!is_singular(array('page','post')) || !public_post(get_queried_object()))) { return ''; }
    $post = get_queried_object();
    $links = array();
    $selected = current_translation();
    $selected = ($home || $category) ? (requested_language() ?: source_language()) : ($selected ? $selected->language : (dynamic_home_enabled() ? (requested_language() ?: source_language()) : source_language()));
    foreach (ordered_languages() as $code => $label) {
        if (!$home && !$category && !dynamic_home_enabled() && $code !== source_language() && $code !== requested_language() && !segment_dictionary($post->ID, $code)) { continue; }
        $url = $home ? (is_paged() ? get_pagenum_link() : home_url('/')) : ($category ? (is_paged() ? get_pagenum_link() : get_term_link($post)) : get_permalink($post));
        if (is_wp_error($url)) { continue; }
        $url = remove_query_arg('nnlang', $url);
        if ($code !== source_language()) { $url = add_query_arg('nnlang', $code, $url); }
        $links[] = '<a href="' . esc_url($url) . '" hreflang="' . esc_attr($code) . '" lang="' . esc_attr($code)
            . '"' . ($code === $selected ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
    }
    $html = count($links) > 1 ? '<nav class="nnl-switcher" data-nnl-sort="' . esc_attr(get_option('nettla_language_sort','alphabetical')) . '" aria-label="' . esc_attr__('Languages', 'nettnaer-language') . '"><details><summary>🌐 ' . esc_html(languages()[$selected] ?? $selected) . ' ▾</summary><div class="nnl-language-list">' . implode('', $links) . '</div></details></nav>' : '';
    return wp_kses($html,switcher_allowed_html());
}
add_shortcode('nettnaer_languages', __NAMESPACE__ . '\\switcher');
add_filter('the_content', function ($content) {
    if (switcher_position() === 'bottom' && in_the_loop() && is_main_query()) { $content .= switcher(); }
    return $content;
}, 30);
add_action('wp_body_open', function () { if (switcher_position() === 'top' || ((dynamic_home_request() || dynamic_category_request()) && switcher_position() === 'bottom')) { echo wp_kses(switcher(),switcher_allowed_html()); } });
add_action('wp_enqueue_scripts', function () {
    wp_register_style('nettla-language', false, array(), VERSION); wp_enqueue_style('nettla-language');
    wp_add_inline_style('nettla-language', '.nnl-switcher{display:flex;flex-wrap:wrap;gap:.6em;align-items:center;justify-content:flex-end;max-width:1200px;margin:0 auto;padding:.65rem 1.5rem;font-size:.95rem}.nnl-switcher details{position:relative}.nnl-switcher summary{cursor:pointer;list-style:none;padding:.5em .8em;border:1px solid currentColor;border-radius:4px}.nnl-switcher .nnl-language-list{position:absolute;inset-inline-end:0;top:100%;z-index:99999;min-width:13rem;max-width:calc(100vw - 3rem);max-height:60vh;overflow:auto;background:#fff;color:#1a1836;box-shadow:0 4px 18px #0003;border:1px solid #ddd;padding:.4rem}.nnl-switcher .nnl-language-list a,.nnl-switcher .nnl-language-list a:visited{color:#123746;background:#fff;display:block;padding:.6em .8em;text-decoration:none}.nnl-switcher .nnl-language-list a:hover,.nnl-switcher .nnl-language-list a:focus{color:#123746;background:#e7f2f2}.nnl-switcher a[aria-current=page]{font-weight:700}.nnl-switcher a:focus-visible{outline:2px solid currentColor;outline-offset:4px}');
});
function allowed_editor($post) {
    return $post && current_user_can('edit_others_posts') && current_user_can('edit_post', $post->ID);
}
/** Save only against the exact source reviewed by the editor. No network requests. */
function save_translation($id, $language, $title, $content, $approved, $expected_hash) {
    global $wpdb;
    $post = get_post($id);
    if (!allowed_editor($post)) { return new \WP_Error('forbidden', __('You cannot edit this translation.', 'nettnaer-language')); }
    if (!public_post($post) || !isset(languages()[$language]) || $language === source_language()) {
        return new \WP_Error('invalid', __('Choose a public page and an enabled target language.', 'nettnaer-language'));
    }
    if (!hash_equals(source_hash($post), (string) $expected_hash)) {
        return new \WP_Error('source_changed', __('The original changed. Reload and review it before saving.', 'nettnaer-language'));
    }
    $existing = row($id, $language);
    if ($existing && $existing->locked) { return new \WP_Error('locked', __('Unlock this translation before editing.', 'nettnaer-language')); }
    $content = wp_kses_post($content);
    $title = sanitize_text_field($title);
    if ($approved && (trim(wp_strip_all_tags($content)) === '' || $title === '')) {
        return new \WP_Error('empty', __('A title and translated content are required for approval.', 'nettnaer-language'));
    }
    $data = array('post_id' => $id, 'language' => $language, 'source_hash' => source_hash($post), 'title' => $title,
        'content' => $content, 'status' => $approved ? 'approved' : 'draft', 'locked' => $approved ? 1 : 0,
        'updated_by' => get_current_user_id(), 'updated_at' => current_time('mysql', true));
    // Conditional update prevents a concurrent approval from being overwritten.
    if ($existing) {
        $result = $wpdb->update(table(), $data, array('id' => $existing->id, 'locked' => 0));
        if ($result === 0 && row($id, $language)->locked) { return new \WP_Error('locked', __('Another editor locked this translation.', 'nettnaer-language')); }
    } else { $result = $wpdb->insert(table(), $data); }
    return false === $result ? new \WP_Error('database', __('The translation could not be saved.', 'nettnaer-language')) : true;
}
function unlock_translation($post_id, $language) {
    global $wpdb;
    if (!allowed_editor(get_post($post_id))) { return new \WP_Error('forbidden', 'Forbidden'); }
    // Unlocking withdraws approval; editing never changes a live approved translation silently.
    return $wpdb->update(table(), array('locked' => 0, 'status' => 'draft'), array('post_id' => $post_id, 'language' => $language));
}
add_action('admin_menu', function () {
    add_menu_page(__('NettNær Language', 'nettnaer-language'), __('Languages', 'nettnaer-language'), 'edit_others_posts', 'nettla-language', __NAMESPACE__ . '\\segments_admin_page', 'dashicons-translation');
});
function admin_url_for($args = array()) { return add_query_arg($args, admin_url('admin.php?page=nettla-language')); }
function editor_field($name, $value) { echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">'; }
add_action('admin_post_nettla_action', function () {
    if (!current_user_can('edit_others_posts')) { wp_die(esc_html__('Access denied.', 'nettnaer-language'), '', array('response' => 403)); }
    check_admin_referer('nettla_action');validate_post_checks();
    $action = sanitize_key(wp_unslash($_POST['nettla_task'] ?? ''));
    $id = absint($_POST['post_id'] ?? 0);
    $lang = sanitize_text_field(wp_unslash($_POST['language'] ?? ''));
    $result = true;
    if ($action === 'save') {
        $result = save_translation($id, $lang, sanitize_text_field(post_scalar('translated_title')), wp_kses_post(post_scalar('translated_content',1000000)), isset($_POST['approve']), sanitize_text_field(wp_unslash($_POST['source_hash'] ?? '')));
    } elseif ($action === 'unlock') { $result = unlock_translation($id, $lang); }
    elseif ($action === 'settings' && current_user_can('manage_options')) {
        $parsed = array();
        foreach (explode("\n", sanitize_textarea_field(post_scalar('languages'))) as $line) {
            $pair = array_map('trim', explode('|', $line, 2));
            if (count($pair) !== 2 || !valid_language($pair[0]) || $pair[1] === '' || strlen($pair[1]) > 100) { continue; }
            $parsed[$pair[0]] = sanitize_text_field($pair[1]);
        }
        $source = sanitize_text_field(wp_unslash($_POST['source'] ?? ''));
        if (!isset($parsed[$source])) { $result = new \WP_Error('settings', __('The source language must be in the language list.', 'nettnaer-language')); }
        else {
            update_option('nettla_languages', $parsed, false); update_option('nettla_source', $source, false);
            update_option('nettla_auto_switcher', isset($_POST['auto_switcher']) ? 1 : 0, false);
        }
    } elseif ($action === 'export' && current_user_can('manage_options')) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT post_id,language,source_hash,title,content,status,locked,updated_at FROM %i ORDER BY id',table()), ARRAY_A);
        nocache_headers(); header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="nettnaer-language-export.json"');
        echo wp_json_encode(array('version' => VERSION, 'source' => source_language(), 'languages' => languages(), 'translations' => $rows, 'segments' => $wpdb->get_results($wpdb->prepare('SELECT post_id,language,source_hash,kind,original,translated,status,locked,revision,active,updated_at FROM %i ORDER BY id',segment_table()), ARRAY_A)), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE); exit;
    } else { $result = new \WP_Error('invalid', __('Unknown action.', 'nettnaer-language')); }
    if (is_wp_error($result)) { set_transient('nettla_error_' . get_current_user_id(), $result->get_error_message(), 60); }
    wp_safe_redirect(admin_url_for(array('post_id' => $id, 'language' => $lang, 'saved' => is_wp_error($result) ? 0 : 1))); exit;
});
function form_start($task) {
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    wp_nonce_field('nettla_action'); editor_field('action', 'nettla_action'); editor_field('nettla_task', $task);
}

require_once __DIR__ . '/includes/segments.php';

require_once __DIR__ . '/includes/automation.php';

require_once __DIR__ . '/includes/autopilot.php';
require_once __DIR__ . '/includes/language-order.php';

require_once __DIR__ . '/includes/onboarding.php';

require_once __DIR__ . '/includes/setup-status.php';

require_once __DIR__ . '/includes/privacy.php';

require_once __DIR__ . '/includes/request-data.php';

add_action('init',function(){
    load_plugin_textdomain('nettnaer-language',false,dirname(plugin_basename(__FILE__)).'/languages');
},0);

require_once __DIR__ . '/includes/dictionary-cache.php';

require_once __DIR__ . '/includes/dynamic-home.php';
require_once __DIR__ . '/includes/translation-seo.php';
require_once __DIR__ . '/includes/automatic-seo.php';
require_once __DIR__ . '/includes/seo-compatibility.php';
