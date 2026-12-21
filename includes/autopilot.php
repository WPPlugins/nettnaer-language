<?php
namespace Nettnaer\Language;
defined('ABSPATH')||exit;
function autopilot_enabled(){return (bool)get_option('nettla_autopilot_enabled',false);}
function autopilot_schedule(){if(!get_option('nettla_service_enabled')){return;}if(autopilot_enabled()&&!wp_next_scheduled('nettla_autopilot_tick')){wp_schedule_event(time()+5,'nettla_minute','nettla_autopilot_tick');}if(autopilot_enabled()&&!wp_next_scheduled('nettla_autopilot_refresh')){wp_schedule_event(time()+DAY_IN_SECONDS,'daily','nettla_autopilot_refresh');}}
add_action('init',__NAMESPACE__.'\\autopilot_schedule');
function autopilot_queue($id){if(autopilot_enabled()&&public_post(get_post($id))){update_option('nettla_auto_page_'.absint($id),wp_generate_uuid4(),false);autopilot_schedule();}}
add_action('save_post',function($id,$post){if(!wp_is_post_revision($id)&&in_array($post->post_type,array('post','page'),true)){autopilot_queue($id);}},20,2);
function autopilot_queue_home() {
    if (autopilot_enabled() && dynamic_home_enabled()) {
        update_option('nettla_auto_page_0', wp_generate_uuid4(), false);
        autopilot_schedule();
    }
}
add_action('update_option_blogdescription', __NAMESPACE__ . '\\autopilot_queue_home');
add_action('update_option_blogname', __NAMESPACE__ . '\\autopilot_queue_home');
function autopilot_backfill(){autopilot_queue_home();if(autopilot_enabled()){update_option('nettla_auto_cursor',0,false);autopilot_schedule();}}
add_action('updated_option',function($name){if(in_array($name,array('nettla_languages','nettla_source'),true)){autopilot_backfill();}},10,1);
// Shared menus/templates can change without saving a page. Schedule a complete refresh.
add_action('save_post_wp_navigation',__NAMESPACE__.'\\autopilot_backfill');
add_action('save_post_wp_template',__NAMESPACE__.'\\autopilot_backfill');
add_action('save_post_wp_template_part',__NAMESPACE__.'\\autopilot_backfill');
add_action('nettla_autopilot_tick',__NAMESPACE__.'\\autopilot_tick');
function autopilot_tick(){
    global $wpdb;if(!autopilot_enabled()||!get_option('nettla_service_enabled')){return;}
    $owner=(int)get_option('nettla_auto_owner');if(!user_can($owner,'manage_options')){update_option('nettla_auto_error',__('The automatic translation owner needs administrator access.','nettnaer-language'),false);return;}
    $lease=array('token'=>wp_generate_uuid4(),'expires'=>time()+120);
    if(!add_option('nettla_auto_lock',$lease,'',false)){$old=get_option('nettla_auto_lock');if(is_array($old)&&($old['expires']??0)<time()){$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name=%s AND option_value=%s",$wpdb->options,'nettla_auto_lock',maybe_serialize($old)));wp_cache_delete('nettla_auto_lock','options');}return;}
    $user=get_current_user_id();$section_mode=ignore_section_selection(true);wp_set_current_user($owner);
    try{
        // Visit a bounded catalogue batch; new drafts/private pages are never sent.
        $cursor=get_option('nettla_auto_cursor',false);
        if($cursor!==false){$posts=get_posts(array('post_type'=>array('post','page'),'post_status'=>'publish','posts_per_page'=>100,'offset'=>(int)$cursor,'orderby'=>'ID','order'=>'ASC','fields'=>'ids'));
            foreach($posts as $id){if(public_post(get_post($id))){add_option('nettla_auto_page_'.$id,wp_generate_uuid4(),'',false);}}
            if(count($posts)<100){delete_option('nettla_auto_cursor');}else{update_option('nettla_auto_cursor',(int)$cursor+100,false);}
        }
        $entries = autopilot_next_pages();
        foreach ($entries as $entry) {
            autopilot_process_page($entry);
        }
    }finally{wp_set_current_user($user);ignore_section_selection($section_mode);$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name=%s AND option_value=%s",$wpdb->options,'nettla_auto_lock',maybe_serialize($lease)));wp_cache_delete('nettla_auto_lock','options');}
}
/** Give recently queued content a turn alongside a rotating pass through the backlog. */
function autopilot_next_pages() {
    global $wpdb;
    $pattern = $wpdb->esc_like('nettla_auto_page_') . '%';
    $recent = $wpdb->get_row($wpdb->prepare(
        'SELECT option_id, option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 1',
        $wpdb->options, $pattern
    ));
    if (!$recent) {
        return [];
    }

    $cursor = (int) get_option('nettla_auto_queue_cursor', 0);
    $next = $wpdb->get_row($wpdb->prepare(
        'SELECT option_id, option_name, option_value FROM %i WHERE option_name LIKE %s AND option_id > %d AND option_id < %d ORDER BY option_id LIMIT 1',
        $wpdb->options, $pattern, $cursor, $recent->option_id
    ));
    if (!$next && $cursor > 0) {
        $next = $wpdb->get_row($wpdb->prepare(
            'SELECT option_id, option_name, option_value FROM %i WHERE option_name LIKE %s AND option_id < %d ORDER BY option_id LIMIT 1',
            $wpdb->options, $pattern, $recent->option_id
        ));
    }
    update_option('nettla_auto_queue_cursor', $next ? (int) $next->option_id : 0, false);
    return $next ? [$recent, $next] : [$recent];
}

function autopilot_process_page($entry) {
    global $wpdb;
    $id = (int) substr($entry->option_name, strlen('nettla_auto_page_'));
    $home = $id === 0;
    $post = $home ? null : get_post($id);
    if ($home ? home_content_editor($id) : public_post($post) && allowed_editor($post)) {
        $waiting = false;
        $html = null;
        foreach (array_keys(languages()) as $lang) {
            if ($lang === source_language()) {
                continue;
            }
            $scan_key = '_nettla_auto_scan_' . $lang;
            $checkpoint = $home ? get_option('nettla_home_scan_' . $lang) : get_post_meta($id, $scan_key, true);
            if ($checkpoint !== $entry->option_value) {
                if ($html === null) {
                    $html = autopilot_source_html($post);
                    if ($html === null) {
                        return;
                    }
                }
                $result = scan_html($id, $lang, $html);
                if (is_wp_error($result)) {
                    update_option('nettla_auto_error', $result->get_error_message(), false);
                    $waiting = true;
                    continue;
                }
                if ($home) {
                    update_option('nettla_home_scan_' . $lang, $entry->option_value, false);
                } else {
                    update_post_meta($id, $scan_key, $entry->option_value);
                }
            }

            $key = job_key($id, $lang);
            $job = get_option($key);
            if (($job['status'] ?? '') === 'paused') {
                update_option('nettla_auto_error', __('A translation job needs attention. Other pages will continue.', 'nettnaer-language'), false);
                continue;
            }
            if (($job['status'] ?? '') === 'queued') {
                // The job's own event manages polling, retry deadlines and request IDs.
                if (!wp_next_scheduled('nettla_run_job', [$key])) {
                    wp_schedule_single_event(max(time() + 3, (int) ($job['quota_retry_at'] ?? 0)), 'nettla_run_job', [$key]);
                }
                $waiting = true;
                continue;
            }
            if (pending_segments($id, $lang)) {
                $result = create_job($id, $lang, true, true);
                if (is_wp_error($result)) {
                    update_option('nettla_auto_error', $result->get_error_message(), false);
                }
                $waiting = true;
            }
        }
        if ($waiting) {
            return;
        }
        update_option('nettla_auto_last_run', time(), false);
    }

    // Remove only the revision we processed. Concurrent edits stay queued.
    $wpdb->delete($wpdb->options, ['option_name' => $entry->option_name, 'option_value' => $entry->option_value]);
    wp_cache_delete($entry->option_name, 'options');
}

function autopilot_source_html($post) {
    $response = wp_safe_remote_get(
        add_query_arg('nettla_source_scan', time(), $post ? get_permalink($post) : home_url('/')),
        [
            'timeout' => 20,
            'redirection' => 0,
            'limit_response_size' => 2097153,
            'headers' => ['Cache-Control' => 'no-cache'],
        ]
    );
    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
        $html = wp_remote_retrieve_body($response);
        if (strlen($html) <= 2097152 && str_contains(strtolower($html), '<html')) {
            return $html;
        }
    }
    update_option('nettla_auto_error', __('Automatic page scan failed; it will retry.', 'nettnaer-language'), false);
    return null;
}

function autopilot_settings_ui(){
    if(!current_user_can('manage_options')){return;}
    echo '<details id="nnl-automation" open style="margin:1rem 0"><summary>'.esc_html__('Automatic translation and publication','nettnaer-language').'</summary><p>'.esc_html__('New public pages and changed texts are translated to your selected languages in the background. Manual translations and existing approvals are preserved. Translation usage is billed under your subscription.','nettnaer-language').'</p>';
    auto_form('autopilot');echo '<p><label><input type="checkbox" name="enabled" '.checked(autopilot_enabled(),true,false).'> '.esc_html__('Automatically translate public pages','nettnaer-language').'</label></p><p><label><input type="checkbox" name="publish" '.checked((bool)get_option('nettla_auto_publish'),true,false).'> '.esc_html__('I trust automatic translations. Publish new machine translations directly.','nettnaer-language').'</label></p>';
    submit_button(__('Save automatic translation settings','nettnaer-language'),'primary');echo '</form>';
    if(get_option('nettla_auto_error')){echo '<p role="status">'.esc_html(get_option('nettla_auto_error')).'</p>';}
    echo '</details>';
}
function customer_languages_ui(){
    language_order_ui();
    if(!current_user_can('manage_options'))return;
    $caps=get_option('nettla_service_languages',array());$chosen=languages();
    uksort($caps,function($a,$b)use($chosen){return (int)isset($chosen[$b])<=>(int)isset($chosen[$a]) ?: strcasecmp($a,$b);});
    echo '<details id="nnl-languages" open><summary>'.esc_html(__('Choose website languages','nettnaer-language')).'</summary><p>'.esc_html(__('Choose the languages visitors can use. Existing translations are kept when a language is removed.','nettnaer-language')).'</p>';
    auto_form('customer_languages');
    echo '<div class="nnl-language-filters"><label for="nnl-language-search">'.esc_html(__('Search languages','nettnaer-language')).'<input type="search" id="nnl-language-search" autocomplete="off" placeholder="'.esc_attr(__('Name or language code','nettnaer-language')).'"></label><label><input type="checkbox" id="nnl-selected-only"> '.esc_html(__('Show selected only','nettnaer-language')).'</label><span id="nnl-language-count" role="status" aria-live="polite"></span></div><div id="nnl-language-choices">';
    foreach($caps as $code=>$cap){
        if(empty($cap['target'])||$code===source_language()||($code==='no'&&source_language()==='nb'))continue;
        $label=language_display_label($code,$chosen[$code]??($cap['name']??$code));
        echo '<label data-nnl-code="'.esc_attr($code).'"><input type="checkbox" name="codes[]" value="'.esc_attr($code).'" '.checked(isset($chosen[$code]),true,false).'> <span>'.esc_html($label).' ('.esc_html($code).')</span><input type="hidden" name="labels['.esc_attr($code).']" value="'.esc_attr($label).'"></label>';
    }
    echo '</div><p id="nnl-language-empty" hidden>'.esc_html(__('No languages match. Try a different name or turn off the selected filter. If the list is empty, check your connection above.','nettnaer-language')).'</p>';
    submit_button(__('Save selected languages','nettnaer-language'),'primary');echo '</form></details>';
}

add_action('nettla_autopilot_refresh',__NAMESPACE__.'\\autopilot_backfill');
