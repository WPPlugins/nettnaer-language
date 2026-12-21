<?php
namespace Nettnaer\Language;
defined('ABSPATH') || exit;
function segment_install() {
    global $wpdb;
    create_segment_table();
    // Retire technical metadata collected by earlier pilots, without deleting history.
    $wpdb->query($wpdb->prepare('UPDATE %i SET active=0 WHERE kind LIKE %s OR kind LIKE %s OR kind LIKE %s',segment_table(),$wpdb->esc_like('attr:LINK:').'%', $wpdb->esc_like('attr:META:').'%', $wpdb->esc_like('attr:BASE:').'%'));
    // Stop storing provider credentials on customer installations. Existing translations are retained.
    delete_option('nettla_deepl_secret');delete_option('nettla_deepl_languages');
    update_option('nettla_segment_schema', VERSION, false);
    add_option('nettla_position', 'top', '', false);
}
add_action('plugins_loaded', function () { if (get_option('nettla_segment_schema') !== VERSION) { segment_install(); } });
register_activation_hook(dirname(__DIR__) . '/nettnaer-language.php', __NAMESPACE__ . '\\segment_install');
function switcher_position() {
    $position = get_option('nettla_position', get_option('nettla_auto_switcher', 1) ? 'top' : 'manual');
    return in_array($position, array('top','bottom','manual'), true) ? $position : 'top';
}
function segment_hash($kind, $text) { return hash('sha256', source_language() . "\0" . $kind . "\0" . trim($text)); }
function segment_dictionary($post_id, $language) {
    global $wpdb;
    $cache_key=hash('sha256',segment_table().'|'.absint($post_id).'|'.$language.'|'.source_language());
    $cached=dictionary_request_cache($cache_key);if($cached!==null)return $cached;
    $rows = $wpdb->get_results($wpdb->prepare("SELECT source_hash,translated,kind,original FROM %i WHERE post_id=%d AND language=%s AND active=1 AND status='approved' AND translated<>''",segment_table(), $post_id, $language));
    $out = array(); foreach ($rows as $row) { if (hash_equals(segment_hash($row->kind,$row->original),$row->source_hash)) { $out[$row->source_hash] = $row->translated; } } return dictionary_request_cache($cache_key,$out,true);
}
/** Token updates preserve tags, classes, attributes, media and scripts byte-for-byte. */
function walk_document($html, $dictionary = array(), &$found = null, $target = '', $home_only = false, $shared = null, $skip_image_credits = false) {
    if (!class_exists('WP_HTML_Tag_Processor') || !method_exists('WP_HTML_Tag_Processor','set_modifiable_text')) { return $html; }
    $p = new \WP_HTML_Tag_Processor($html);
    $stack = array();$section_index=0;
    $voids = array('AREA','BASE','BR','COL','EMBED','HR','IMG','INPUT','LINK','META','PARAM','SOURCE','TRACK','WBR');
    $atomic = array('SCRIPT','STYLE','TEXTAREA','TITLE','IFRAME','XMP','NOEMBED','NOFRAMES');
    $excluded = array('LINK','META','BASE','SCRIPT','STYLE','TEXTAREA','IFRAME','NOSCRIPT','PRE','CODE','SVG','MATH','FORM','SELECT','INPUT');
    $handle = function ($kind, $text) use ($dictionary, $shared, &$found, &$stack) {
        if (!is_string($text) || trim($text) === '' || !preg_match('/\p{L}/u', $text)) { return null; }
        $hash = segment_hash($kind, $text);
        if (is_array($found) && !(is_array($shared) && str_starts_with($kind, 'home:'))) {
            $group=$stack ? ($stack[count($stack)-1]['section']??'page') : 'page';
            $sections=$found[$hash]['sections']??array();$sections[$group]=true;
            $found[$hash] = array('kind'=>$kind,'original'=>trim($text),'sections'=>$sections);
        }
        $text_dictionary = is_array($shared) && str_starts_with($kind, 'home:') ? $shared : $dictionary;
        if (!isset($text_dictionary[$hash]) || $text_dictionary[$hash] === '') { return null; }
        preg_match('/^(\s*)(.*?)(\s*)$/us', $text, $parts);
        return ($parts[1] ?? '') . $text_dictionary[$hash] . ($parts[3] ?? '');
    };
    while ($p->next_token()) {
        $token = $p->get_token_type();
        if ($token === '#tag') {
            $tag = $p->get_tag();
            if ($p->is_tag_closer()) {
                for ($i=count($stack)-1;$i>=0;$i--) {
                    if ($stack[$i]['tag'] === $tag) { $stack=array_slice($stack,0,$i);break; }
                }
                continue;
            }
            $parent_skip = $stack ? $stack[count($stack)-1]['skip'] : false;
            $classes = ' ' . (string) $p->get_attribute('class') . ' ';
            $in_head = in_array('HEAD', array_column($stack, 'tag'), true);
            $comment_form = $tag === 'FORM'
                ? $p->get_attribute('id') === 'commentform'
                : ($stack ? !empty($stack[count($stack)-1]['comment_form']) : false);
            $comment_form_root = $tag === 'FORM' && $comment_form;
            $skip = $parent_skip || ($in_head && !in_array($tag,array('HEAD','TITLE'),true)) || (in_array($tag,$excluded,true) && !$comment_form_root) || $p->get_attribute('translate') === 'no'
                || $p->get_attribute('data-nnl-ignore') !== null || $p->get_attribute('id') === 'wpadminbar'
                || str_contains($classes,' notranslate ') || str_contains($classes,' nnl-switcher ');
            $parent = $stack ? $stack[count($stack)-1] : array();
            $image_credit = ($parent['image_credit'] ?? false) || str_contains($classes, ' nn-image-credit ');
            $skip = $skip || ($skip_image_credits && $image_credit);
            if ($image_credit && $tag === 'A') {
                $license_url = $p->get_attribute('href');
                $skip = $skip || in_array('license', preg_split('/\s+/', strtolower((string) $p->get_attribute('rel'))), true)
                    || (is_string($license_url) && preg_match('~^https?://(?:www\.)?creativecommons\.org/(?:licenses|publicdomain)/~i', $license_url));
            }
            $category = ($parent['category'] ?? false) || preg_match('/ (?:wp-block-post-terms|wp-block-categories(?:-list)?|cat-item|nn-category|nn-category-menu) /', $classes);
            $menu = ($parent['menu'] ?? false) || $tag === 'NAV' || preg_match('/ (?:wp-block-navigation|menu-item) /', $classes);
            $card = ($parent['card'] ?? false) || preg_match('/ (?:wp-block-post-title|wp-block-post-featured-image|wp-block-post-excerpt|wp-block-post|nn-card) /', $classes);
            $article_link_context = ($parent['article_link'] ?? false) || preg_match('/ (?:wp-block-post-title|wp-block-post-featured-image|wp-block-post-excerpt__more-link) /', $classes);
            if (($home_only || is_array($shared)) && $tag === 'A' && ($menu || $category) && home_category_link($p->get_attribute('href'))) {
                $category = true;
            }
            $fixed = ($parent['fixed'] ?? false) || preg_match('/ (?:nn-edition|nn-site-tagline|wp-block-site-tagline|nn-section-description) /', $classes);
            $heading = ($parent['heading'] ?? false) || (bool) preg_match('/^H[1-6]$/D', $tag);
            $skip = $skip || (bool) preg_match('/ (?:nn-ad[\w-]*|nnads[\w-]*|nnna[\w-]*|nnl-switcher) /', $classes)
                || $p->get_attribute('aria-label') === 'Annonse'
                || ($comment_form && str_contains($classes, ' logged-in-as '));
            if ($skip && !$parent_skip && !$home_only && $comment_form && $tag === 'INPUT'
                && $p->get_attribute('type') === 'submit' && $p->get_attribute('name') === 'submit'
                && $p->get_attribute('translate') !== 'no' && $p->get_attribute('data-nnl-ignore') === null
                && !str_contains($classes, ' notranslate ')) {
                $replacement = $handle('attr:INPUT:value', $p->get_attribute('value'));
                if ($replacement !== null) {
                    $p->set_attribute('value', $replacement);
                }
            }
            if (!$skip && !$home_only) {
                foreach (array('alt','title','aria-label') as $attribute) {
                    $value=$p->get_attribute($attribute);
                    $replacement=$handle('attr:' . $tag . ':' . $attribute,$value);
                    if ($replacement !== null) { $p->set_attribute($attribute,$replacement); }
                }
                if ($tag === 'TITLE') {
                    $value=$handle('text:TITLE',$p->get_modifiable_text());
                    if ($value !== null) { $p->set_modifiable_text($value); }
                }
                // Preserve language when the original menu links to an anchor on this same page.
                if ($tag === 'A' && $target !== '' && is_singular()) {
                    $href=$p->get_attribute('href');
                    if (is_string($href) && str_contains($href,'#') && !str_starts_with($href,'#')) {
                        $base=explode('#',$href,2)[0];
                        if (untrailingslashit($base) === untrailingslashit(get_permalink(get_queried_object_id()))) {
                            $p->set_attribute('href',add_query_arg('nnlang',$target,$href));
                        }
                    }
                }
            }
            if (!$skip && $tag === 'A' && $target !== '' && dynamic_home_enabled() && $p->get_attribute('download') === null) {
                $href = $p->get_attribute('href');
                $article_link = (($home_only || dynamic_category_request()) && $article_link_context) || home_category_link($href);
                $link = home_language_link($href, $target, $article_link);
                if ($link !== $href) { $p->set_attribute('href', $link); }
            }
            if (!in_array($tag,$voids,true) && !in_array($tag,$atomic,true) && !$p->has_self_closing_flag()) {
                $section=$stack ? ($stack[count($stack)-1]['section']??'page') : 'page';
                if(in_array($tag,array('HEADER','FOOTER','SECTION'),true)){$section=strtolower($tag).':'.((string)$p->get_attribute('id') ?: (string)++$section_index);}
                $anchor=$p->get_attribute('id');if(is_string($anchor)&&$anchor!==''&&in_array($tag,array('DIV','MAIN'),true)&&!$skip){$section='anchor:'.$anchor;}
                $stack[]=array('tag'=>$tag,'skip'=>$skip,'image_credit'=>$image_credit,'section'=>$section,'category'=>$category,'menu'=>$menu,'card'=>$card,'article_link'=>$article_link_context,'heading'=>$heading,'fixed'=>$fixed,'comment_form'=>$comment_form);
            }
        } elseif ($token === '#text') {
            $parent=$stack ? $stack[count($stack)-1] : array('tag'=>'BODY','skip'=>false);
            if (!$parent['skip'] && !in_array($parent['tag'],array('HEAD','HTML'),true)) {
                $kind = 'text:' . $parent['tag'];
                if ($home_only || is_array($shared)) {
                    if (!empty($parent['category'])) { $kind = 'home:category'; }
                    elseif (!empty($parent['menu']) && empty($parent['card'])) { $kind = 'home:menu'; }
                    elseif (!empty($parent['fixed']) && empty($parent['card'])) { $kind = 'home:fixed'; }
                    elseif ($home_only && !empty($parent['heading']) && empty($parent['card'])) { $kind = 'home:heading'; }
                    elseif ($home_only) { continue; }
                }
                $text = $p->get_modifiable_text();
                // The caption and the photographer credit can share a single text token.
                // Only the caption is eligible for translation in that case.
                if (!empty($parent['image_credit']) && preg_match('/^(.*?)(\bFoto av\h+[^·]+.*)$/isu', $text, $credit)) {
                    $caption = $handle($kind, $credit[1]);
                    if ($caption !== null) {
                        $p->set_modifiable_text($caption . $credit[2]);
                    }
                    continue;
                }
                $replacement = $handle($kind, $text);
                if ($replacement !== null) { $p->set_modifiable_text($replacement); }
            }
        }
    }
    return $p->get_updated_html();
}
function translate_document($html) {
    $current=current_translation();
    $language = requested_language();
    if ($language === '' || !str_contains(strtolower($html),'<html')) { return $html; }
    if (dynamic_home_request()) {
        return walk_document($html, segment_dictionary(0, $language), $unused, $language, true);
    }
    if (dynamic_category_request()) {
        // Archives use the shared menu and category strings and the article card filters.
        return walk_document($html, array(), $unused, $language, false, segment_dictionary(0, $language));
    }
    $dictionary = $current ? segment_dictionary($current->post_id, $language) : array();
    return walk_document($html, $dictionary, $unused, $language, false, dynamic_home_enabled() ? segment_dictionary(0, $language) : null);
}
add_action('template_redirect', function () {
    if (requested_language() !== '' && !is_embed() && (dynamic_home_request() || dynamic_category_request() || current_translation()
        || (dynamic_home_enabled() && is_singular(array('page','post')) && !is_preview() && !is_feed() && public_post(get_queried_object())))) {
        add_filter('wp_template_enhancement_output_buffer', __NAMESPACE__ . '\\translate_document');
    }
}, 20);
function scan_html($post_id,$language,$html) {
    global $wpdb;
    if ($post_id === 0 ? !home_content_editor($post_id) : (!allowed_editor(get_post($post_id)) || !public_post(get_post($post_id)))) { return new \WP_Error('forbidden','Forbidden'); }
    if (!isset(languages()[$language]) || $language === source_language()) { return new \WP_Error('language','Invalid target language.'); }
    $lease=worker_lock();if(!$lease)return new \WP_Error('busy',__('Translation work is running. Wait a moment and try again.','nettnaer-language'));
    try{
    $found=array(); walk_document($html, array(), $found, '', $post_id === 0, $post_id !== 0 && dynamic_home_enabled() ? array() : null);
    if ($post_id !== 0) {
        $post = get_post($post_id);
        $excerpt = trim(html_entity_decode(wp_strip_all_tags($post->post_excerpt), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($post->post_type === 'post' && $excerpt !== '' && !in_array($excerpt, array_column($found, 'original'), true)) {
            $found[segment_hash('card:excerpt', $excerpt)] = array('kind'=>'card:excerpt','original'=>$excerpt,'sections'=>array('page'=>true));
        }
    }
    if (!$found) { return new \WP_Error('scan',__('No page texts found. Existing translations were kept.', 'nettnaer-language')); }
    // Keep removed text for review/history; never use it after a successful rescan.
    $wpdb->update(segment_table(),array('active'=>0),array('post_id'=>$post_id,'language'=>$language));
    foreach ($found as $hash=>$segment) {
        $existing=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE post_id=%d AND language=%s AND source_hash=%s',segment_table(),$post_id,$language,$hash));
        if ($existing) { $wpdb->update(segment_table(),array('active'=>1),array('id'=>$existing)); }
        else {
            $ok=$wpdb->insert(segment_table(),array('post_id'=>$post_id,'language'=>$language,'source_hash'=>$hash,'kind'=>$segment['kind'],'original'=>$segment['original'],
                'translated'=>'','status'=>'draft','locked'=>0,'revision'=>1,'active'=>1,'updated_by'=>get_current_user_id(),'updated_at'=>current_time('mysql',true)));
            if ($ok === false) { return new \WP_Error('database',__('Reading page texts could not be completed. Please retry.', 'nettnaer-language')); }
        }
    }
    $groups=array();foreach($found as $hash=>$entry){foreach(array_keys($entry['sections']??array('page'=>true)) as $group){$groups[$group]['hashes'][]=$hash;if(!isset($groups[$group]['label'])){$groups[$group]['label']=$group;}if(in_array($entry['kind'],array('text:H1','text:H2'),true)){$groups[$group]['label']=$entry['original'];}}}
    if ($post_id !== 0) { update_post_meta($post_id,'_nettla_section_groups',$groups); }
    return count($found);
    }finally{worker_unlock($lease);}
}
function scan_page($post_id,$language) {
    $post=get_post($post_id);
    if ($post_id === 0 ? !home_content_editor($post_id) : (!public_post($post) || !allowed_editor($post))) { return new \WP_Error('forbidden','Forbidden'); }
    // Anonymous request to this site's own public permalink. Never forward login cookies.
    $url=add_query_arg('nettla_source_scan',time(),$post_id === 0 ? home_url('/') : get_permalink($post));
    $response=wp_safe_remote_get($url,array('timeout'=>20,'redirection'=>0,'limit_response_size'=>2097153,'headers'=>array('Cache-Control'=>'no-cache')));
    if (is_wp_error($response)) { return new \WP_Error('scan',__('The server could not read its own public page. Check loopback access.', 'nettnaer-language')); }
    $body=wp_remote_retrieve_body($response);
    if (wp_remote_retrieve_response_code($response)!==200 || strlen($body)>2097152 || !str_contains(strtolower($body),'<html')) {
        return new \WP_Error('scan',__('Could not read a complete public HTML page. Existing translations were kept.', 'nettnaer-language'));
    }
    return scan_html($post_id,$language,$body);
}
function save_segment($id,$text,$approve,$revision,$expected_hash) {
    global $wpdb;
    $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',segment_table(),$id));
    if (!$row || (!home_content_editor((int)$row->post_id) && ((int)$row->post_id === 0 || !allowed_editor(get_post($row->post_id))))) { return new \WP_Error('forbidden','Forbidden'); }
    if ($row->locked) { return new \WP_Error('locked',__('Unlock this text before editing.', 'nettnaer-language')); }
    if (!$row->active || !hash_equals($row->source_hash,(string)$expected_hash) || $row->source_hash !== segment_hash($row->kind,$row->original)) {
        return new \WP_Error('stale',__('This source text changed. Read the page texts again.', 'nettnaer-language'));
    }
    if (!is_string($text) || strlen($text)>100000) { return new \WP_Error('invalid','Invalid text.'); }
    // Text only. No translator-supplied HTML can alter the page structure.
    $text=sanitize_textarea_field($text);
    if ($approve && trim($text)==='') { return new \WP_Error('empty',__('Enter translated text before approval.', 'nettnaer-language')); }
    $ok=$wpdb->update(segment_table(),array('translated'=>$text,'status'=>$approve?'approved':'draft','locked'=>$approve?1:0,'revision'=>$revision+1,'updated_by'=>get_current_user_id(),'updated_at'=>current_time('mysql',true)),array('id'=>$id,'revision'=>$revision,'locked'=>0,'active'=>1));
    return $ok===1 ? true : new \WP_Error('conflict',__('Another editor changed this text. Reload before saving.', 'nettnaer-language'));
}
function unlock_segment($id,$revision) {
    global $wpdb;$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',segment_table(),$id));
    if (!$row || (!home_content_editor((int)$row->post_id) && ((int)$row->post_id === 0 || !allowed_editor(get_post($row->post_id))))) { return new \WP_Error('forbidden','Forbidden'); }
    return $wpdb->update(segment_table(),array('locked'=>0,'status'=>'draft','revision'=>$revision+1),array('id'=>$id,'revision'=>$revision))===1 ? true : new \WP_Error('conflict',__('Another editor changed this text. Reload before saving.', 'nettnaer-language'));
}
add_action('admin_post_nettla_segments', function () {
    if (!current_user_can('edit_others_posts')) { wp_die('Forbidden','',array('response'=>403)); }
    check_admin_referer('nettla_segments');validate_post_checks();
    $task=sanitize_key(wp_unslash($_POST['task'] ?? ''));
    $id=absint($_POST['post_id'] ?? 0);$language=sanitize_text_field(wp_unslash($_POST['language'] ?? ''));
    $result=true;
    if ($task==='scan') { $result=scan_page($id,$language); }
    elseif ($task==='save') { $result=save_segment(absint($_POST['segment_id'] ?? 0),sanitize_textarea_field(post_scalar('translation')),isset($_POST['approve']),absint($_POST['revision'] ?? 0),sanitize_text_field(wp_unslash($_POST['source_hash'] ?? ''))); }
    elseif ($task==='unlock') { $result=unlock_segment(absint($_POST['segment_id'] ?? 0),absint($_POST['revision'] ?? 0)); }
    elseif ($task==='position' && current_user_can('manage_options')) {
        $position=sanitize_key(wp_unslash($_POST['position'] ?? ''));
        if (in_array($position,array('top','bottom','manual'),true)) { update_option('nettla_position',$position,false); }
    } else { $result=new \WP_Error('invalid','Invalid action.'); }
    if (is_wp_error($result)) { set_transient('nettla_error_'.get_current_user_id(),$result->get_error_message(),60); }
    wp_safe_redirect(admin_url_for(array('post_id'=>$id,'language'=>$language,'saved'=>is_wp_error($result)?0:1,'section'=>selected_section(),'segment_page'=>max(1,absint($_POST['segment_page'] ?? 1)))));exit;
});
function segment_form($task,$post_id,$language,$page=1) {
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('nettla_segments');
    foreach (array('action'=>'nettla_segments','task'=>$task,'post_id'=>$post_id,'language'=>$language,'segment_page'=>$page,'section'=>selected_section()) as $key=>$value) { editor_field($key,$value); }
}
function segments_admin_page() {
    if (!current_user_can('edit_others_posts')) { return; }
    global $wpdb;
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page/language navigation or status display; this does not authorize or perform a mutation.
    $id=isset($_GET['post_id']) ? absint($_GET['post_id']) : -1;$language=isset($_GET['language']) && is_string($_GET['language'])?sanitize_text_field(wp_unslash($_GET['language'])):'';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page/language navigation or status display; this does not authorize or perform a mutation.
    $page=max(1,absint($_GET['segment_page'] ?? 1));$error=get_transient('nettla_error_'.get_current_user_id());delete_transient('nettla_error_'.get_current_user_id());
    echo '<div class="wrap nnl-admin"><h1>NettNær Language '.esc_html(VERSION).'</h1><p>'.esc_html__('Translate text inside the original website. Images, sections, buttons and layout are kept. Untranslated text remains in the original language.', 'nettnaer-language').'</p>';
    if ($error) { echo '<div class="notice notice-error"><p>'.esc_html($error).'</p></div>'; }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page/language navigation or status display; this does not authorize or perform a mutation.
    elseif (isset($_GET['saved'])) { echo '<div class="notice notice-success"><p>'.esc_html__('Saved.', 'nettnaer-language').'</p></div>'; }
    setup_status_ui();privacy_settings_ui();
    onboarding_ui();customer_languages_ui();autopilot_settings_ui();automatic_seo_settings_ui();
    if (current_user_can('manage_options')) {
        echo '<details class="nnl-advanced"><summary>'.esc_html(__('Advanced settings and export','nettnaer-language')).'</summary><p>'.esc_html(__('For manual setup and backups. Your saved connection is kept during updates.','nettnaer-language')).'</p>';
        form_start('settings');echo '<p><label>'.esc_html__('Source language code','nettnaer-language').' <input name="source" value="'.esc_attr(source_language()).'" required></label></p><label>'.esc_html__('One language per line: code|Name','nettnaer-language').'<br><textarea name="languages" rows="5" cols="45">';
        foreach(languages() as $code=>$label){echo esc_textarea($code.'|'.$label."\n");}echo '</textarea></label>';submit_button(__('Save language settings','nettnaer-language'));echo '</form>';
        segment_form('position',$id,$language);echo '<label>'.esc_html__('Language switcher position','nettnaer-language').' <select name="position">';
        foreach(array('top'=>__('Top of page','nettnaer-language'),'bottom'=>__('Below content','nettnaer-language'),'manual'=>__('Shortcode only','nettnaer-language')) as $code=>$label){echo '<option value="'.esc_attr($code).'" '.selected(switcher_position(),$code,false).'>'.esc_html($label).'</option>';}
        echo '</select></label>';submit_button(__('Save placement','nettnaer-language'),'secondary');echo '</form>';
        form_start('export');submit_button(__('Export all translations (JSON)','nettnaer-language'),'secondary');echo '</form>';automation_settings_ui();echo '</details>';
    }
    help_ui();
    echo '<h2 id="nnl-content-heading">'.esc_html__('Choose content','nettnaer-language').'</h2><form class="nnl-content-picker" method="get">';editor_field('page','nettla-language');
    echo '<label>'.esc_html__('Page or post','nettnaer-language').' <select name="post_id">';
    if (dynamic_home_enabled()) { echo '<option value="0" '.selected($id,0,false).'>'.esc_html__('Dynamic homepage (latest posts)','nettnaer-language').'</option>'; }
    foreach(get_posts(array('post_type'=>array('page','post'),'post_status'=>'publish','posts_per_page'=>200,'orderby'=>'title','order'=>'ASC')) as $item){if(public_post($item)&&allowed_editor($item)){echo '<option value="'.absint($item->ID).'" '.selected($id,$item->ID,false).'>'.esc_html($item->post_title).'</option>';}}
    echo '</select></label> <label>'.esc_html__('Target language','nettnaer-language').' <select name="language">';foreach(languages() as $code=>$label){if($code!==source_language()){echo '<option value="'.esc_attr($code).'" '.selected($language,$code,false).'>'.esc_html($label).'</option>';}}echo '</select></label> ';submit_button(__('Open translation','nettnaer-language'),'secondary','',false);echo '</form>';
    $home = home_content_editor($id);
    $post = $id > 0 ? get_post($id) : null;
    if(($home || (public_post($post)&&allowed_editor($post)))&&isset(languages()[$language])&&$language!==source_language()){
        $title = $home ? __('Dynamic homepage (latest posts)','nettnaer-language') : $post->post_title;
        echo '<h2>'.esc_html($title.' → '.languages()[$language]).'</h2>';
        $instructions = $home
            ? __('Read and approve the fixed homepage texts here. Edit article titles and excerpts in each article’s translation.','nettnaer-language')
            : __('Read the current public page, then translate and approve individual texts. New or changed text stays in the original language until reviewed. Automatic translation uses the configured provider only after you start a job.','nettnaer-language');
        echo '<p>'.esc_html($instructions).'</p>';
        if(!$home && row($id,$language)){echo '<p>'.esc_html__('The old whole-page translation is retained as legacy data but no longer replaces your website.','nettnaer-language').'</p>';}
        segment_form('scan',$id,$language);submit_button(__('Read page texts','nettnaer-language'),'secondary');echo '</form>';
        automation_job_ui($id,$language);
        if (!$home) { section_selector($id,$language); }
        $section_hashes=$home ? null : selected_section_hashes($id);$filter_section=$section_hashes===null?0:($section_hashes?1:2);$section_hashes=$section_hashes?:[''];
        $total=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE post_id=%d AND language=%s AND active=1 AND (%d=0 OR (%d=1 AND source_hash IN ('.implode(',',array_fill(0,count($section_hashes),'%s')).')))',array_merge([segment_table(),$id,$language,$filter_section,$filter_section],$section_hashes)));
        $approved=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE post_id=%d AND language=%s AND active=1 AND status='approved' AND (%d=0 OR (%d=1 AND source_hash IN (".implode(',',array_fill(0,count($section_hashes),'%s')).')))',array_merge([segment_table(),$id,$language,$filter_section,$filter_section],$section_hashes)));
        echo '<p>'.esc_html(sprintf(
/* translators: %1$d: approved text count; %2$d: total text count. */
__('%1$d of %2$d texts approved.','nettnaer-language'),$approved,$total)).'</p>';
        if($home || $approved){echo '<p><a class="button" href="'.esc_url(add_query_arg('nnlang',$language,$home ? home_url('/') : get_permalink($post))).'" target="_blank" rel="noopener">'.esc_html__('View language version','nettnaer-language').'</a></p>';}
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE post_id=%d AND language=%s AND active=1 AND (%d=0 OR (%d=1 AND source_hash IN ('.implode(',',array_fill(0,count($section_hashes),'%s')).'))) ORDER BY id LIMIT %d OFFSET %d',array_merge([segment_table(),$id,$language,$filter_section,$filter_section],$section_hashes,[review_page_size(),($page-1)*review_page_size()])));
        if (!$home) { automation_approve_all_ui($id,$language); }
        segment_navigation($id,$language,$page,$total);
        $section_editor=!$home && section_editor_ui($rows,$id,$language,$page);
        foreach($section_editor?array():$rows as $r){
            echo '<div class="card" style="max-width:100%;margin:1rem 0"><p><strong>'.esc_html($r->original).'</strong></p><p>'.esc_html($r->status).'</p>';
            segment_form($r->locked?'unlock':'save',$id,$language,$page);editor_field('segment_id',$r->id);editor_field('revision',$r->revision);editor_field('source_hash',$r->source_hash);
            echo '<label>'.esc_html__('Translation','nettnaer-language').'<textarea class="large-text" rows="3" name="translation" '.disabled($r->locked,1,false).'>'.esc_textarea($r->translated).'</textarea></label>';
            if(!$r->locked){echo '<p><label><input type="checkbox" name="approve"> '.esc_html__('Approve and lock this text','nettnaer-language').'</label></p>';}
            submit_button($r->locked?__('Unlock for editing','nettnaer-language'):__('Save translation','nettnaer-language'),'secondary');echo '</form></div>';
        }
        if (!$home) { automation_approve_page_ui($rows,$id,$language,$page); }
        segment_navigation($id,$language,$page,$total);
    }
    echo '<p><code>[nettnaer_languages]</code> — '.esc_html__('Use a Shortcode block for a custom switcher position.','nettnaer-language').'</p></div>';
}

function segment_navigation($id,$lang,$page,$total){
    $pages=max(1,(int)ceil($total/review_page_size()));
    echo '<nav aria-label="'.esc_attr__('Translation pages','nettnaer-language').'" style="position:sticky;top:32px;z-index:10;background:#fff;padding:12px;border:1px solid #c3c4c7;display:flex;align-items:center;gap:12px;flex-wrap:wrap">';
    if($page>1){echo '<a class="button" href="'.esc_url(admin_url_for(array('post_id'=>$id,'language'=>$lang,'segment_page'=>$page-1,'section'=>selected_section()))).'">'.esc_html__('Previous','nettnaer-language').'</a>';}
    echo '<form method="get" style="display:flex;align-items:center;gap:8px">';editor_field('page','nettla-language');editor_field('post_id',$id);editor_field('language',$lang);editor_field('section',selected_section());
    echo '<label>'.esc_html__('Page','nettnaer-language').' <input type="number" name="segment_page" min="1" max="'.absint($pages).'" value="'.absint($page).'" style="width:80px"></label><span>/ '.absint($pages).'</span>';submit_button(__('Go','nettnaer-language'),'secondary','',false);echo '</form>';
    if($page<$pages){echo '<a class="button" href="'.esc_url(admin_url_for(array('post_id'=>$id,'language'=>$lang,'segment_page'=>$page+1,'section'=>selected_section()))).'">'.esc_html__('Next','nettnaer-language').'</a>';}
    echo '</nav>';
}

function selected_section(){
    if(ignore_section_selection())return '';
    // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Read-only selection; mutations are authorized and nonce-checked by the admin-post handler. Public display/GET navigation creates no state change.
    $section=sanitize_text_field(wp_unslash($_POST['section']??$_GET['section']??''));
    return strlen($section)<=500?$section:'';
}
/** null means all sections; an empty array means an unknown/empty selection. No SQL is returned. */
function selected_section_hashes($id){
    $section=selected_section();if($section==='')return null;
    $groups=get_post_meta($id,'_nettla_section_groups',true);
    $hashes=is_array($groups)?($groups[$section]['hashes']??[]):[];
    if(!is_array($hashes))return [];
    return array_values(array_unique(array_filter($hashes,static fn($hash)=>is_string($hash)&&preg_match('/^[a-f0-9]{64}$/D',$hash))));
}
function section_selector($id,$lang){
    $groups=get_post_meta($id,'_nettla_section_groups',true);if(!is_array($groups)||!$groups){echo '<p>'.esc_html__('Read page texts to detect sections.','nettnaer-language').'</p>';return;}
    echo '<form method="get" style="margin:1rem 0">';editor_field('page','nettla-language');editor_field('post_id',$id);editor_field('language',$lang);
    echo '<label>'.esc_html__('Section','nettnaer-language').' <select name="section"><option value="">'.esc_html__('All sections','nettnaer-language').'</option>';
    foreach($groups as $key=>$group){echo '<option value="'.esc_attr($key).'" '.selected(selected_section(),$key,false).'>'.esc_html($group['label']).'</option>';}
    echo '</select></label> ';submit_button(__('Choose section','nettnaer-language'),'secondary','',false);echo '</form>';
}

function review_page_size(){return selected_section()!==''?100:20;}
