<?php
namespace Nettnaer\Language;
defined('ABSPATH') || exit;

function customer_account_url() {
    return defined('NETTLA_CUSTOMER_ACCOUNT_URL') ? NETTLA_CUSTOMER_ACCOUNT_URL : (defined('NNL_CUSTOMER_ACCOUNT_URL') ? NNL_CUSTOMER_ACCOUNT_URL : 'https://konto.xn--nettnr-tua.no/');
}
function service_document_url($document) {
    if(!in_array($document,['terms.html','privacy.html','databehandleravtale.md'],true))return '';
    $language=preg_match('/^(nb|nn|no)(_|-|$)/',determine_locale())?'nb':'en';
    return add_query_arg(['action'=>'nnl_legal_document','document'=>$document,'view'=>'1','nnlang'=>$language], 'https://konto.xn--nettnr-tua.no/wp-admin/admin-post.php');
}
function privacy_links_ui() {
    echo '<p class="nnl-privacy-links">';
    $links=['terms.html'=>__('Service terms','nettnaer-language'),'privacy.html'=>__('Service privacy notice','nettnaer-language'),'databehandleravtale.md'=>__('Data processing agreement','nettnaer-language')];
    foreach($links as $document=>$label)echo '<a href="'.esc_url(service_document_url($document)).'" target="_blank" rel="noopener noreferrer">'.esc_html($label).'</a> · ';
    echo esc_html__('A paid subscription is required for new machine translations. Saved translations and manual editing remain available without an active subscription.','nettnaer-language').'</p>';
}
function privacy_policy_content() {
    if(!function_exists('wp_add_privacy_policy_content'))return;
    $paragraphs=[
        __('This website uses NettNær Language. When the website administrator connects and enables the service, selected public text, page titles, source and target languages, request/job identifiers and the website address are sent to NettNær for translation. NettNær uses the translation provider described in its service privacy notice. Publicly displayed names, comments, menus and footer text can be included. Images, complete HTML documents and visitor login cookies are not sent to the translation service by this plugin.','nettnaer-language'),
        __('Original text, translations, editor user IDs, edit times and job state are stored in this website’s WordPress database. The customer connection token is encrypted and bound to its configured HTTPS service address. Provider keys stay on the service. Existing translations are retained during updates, deactivation and subscription cancellation. Administrators can export translations and explicitly delete unused text copies, job data or all local translation data. Permanent deletion of a page removes its local translation data; trashing a page does not. Completed and cancelled local job records are removed after seven days by scheduled cleanup; paused and unfinished jobs need administrator review. Backups follow this website’s separate retention policy.','nettnaer-language'),
        __('Optional language-usage memory is off by default. If a visitor chooses it, language counts are stored only in that browser for up to 30 days to sort the language list. The counts are not sent to NettNær. Uncheck the choice or clear site data to delete them; expiry is applied on the next visit. This plugin does not add analytics or language cookies.','nettnaer-language'),
        __('Contact this website’s owner about text or personal data on this website. Local deletion does not delete service-side records, cancel a subscription or revoke a copied token. Contact NettNær through your account for those actions.','nettnaer-language'),
    ];
    $html='';foreach($paragraphs as $text)$html.='<p>'.esc_html($text).'</p>';
    $html.='<p><a href="'.esc_url(service_document_url('privacy.html')).'">'.esc_html__('NettNær service privacy notice','nettnaer-language').'</a></p>';
    wp_add_privacy_policy_content('NettNær Language',$html);
}
add_action('admin_init',__NAMESPACE__.'\privacy_policy_content');

/** Terminal jobs no longer need source payloads or repeatable work. */
function save_job($key,array $job) {
    if(in_array($job['status']??'', ['completed','cancelled'],true)){
        $job['finished_at']=$job['finished_at']??time();$job['outbound']=null;$job['pending']=[];
    }else{unset($job['finished_at']);}
    return update_option($key,$job,false);
}
function privacy_job_names($post_id=null) {
    global $wpdb;
    $prefix=$post_id===null?'nettla_job_':'nettla_job_'.absint($post_id).'_';
    return $wpdb->get_col($wpdb->prepare("SELECT option_name FROM %i WHERE option_name LIKE %s",$wpdb->options,$wpdb->esc_like($prefix).'%'));
}
function delete_local_job($key) {
    if(!is_string($key)||!preg_match('/^nettla_job_[0-9]+_[a-z0-9_-]+$/D',$key))return;
    wp_clear_scheduled_hook('nettla_run_job',[$key]);delete_option($key);return get_option($key,null)===null;
}
/** Match autopilot's lock order to avoid wiping data beneath an active worker/scan. */
function privacy_lock() {
    $auto=worker_lock('nettla_auto_lock');if(!$auto)return false;
    $worker=worker_lock();if(!$worker){worker_unlock($auto,'nettla_auto_lock');return false;}
    return [$auto,$worker];
}
function privacy_unlock($locks) {worker_unlock($locks[1]);worker_unlock($locks[0],'nettla_auto_lock');}
function privacy_cleanup() {
    $locks=privacy_lock();if(!$locks)return;
    try{
        foreach(privacy_job_names() as $key){
            $job=get_option($key);if(!is_array($job)||!in_array($job['status']??'', ['completed','cancelled'],true))continue;
            // Old jobs get a fresh grace period, not an inferred completion date.
            if(empty($job['finished_at'])){save_job($key,$job);continue;}
            if((int)$job['finished_at']<=time()-7*DAY_IN_SECONDS)delete_local_job($key);
        }
    }finally{privacy_unlock($locks);}
}
add_action('nettla_privacy_cleanup',__NAMESPACE__.'\privacy_cleanup');
function privacy_activate() {update_option('nettla_restore_jobs',1,false);}
register_activation_hook(dirname(__DIR__).'/nettnaer-language.php',__NAMESPACE__.'\\privacy_activate');
add_action('init',function(){
    if(!wp_next_scheduled('nettla_privacy_cleanup'))wp_schedule_event(time()+DAY_IN_SECONDS,'daily','nettla_privacy_cleanup');
    if(get_option('nettla_restore_jobs')){
        foreach(privacy_job_names() as $key){$job=get_option($key);if(is_array($job)&&($job['status']??'')==='queued')schedule_job($key,$job,max(3,(int)($job['quota_retry_at']??0)-time()));}
        delete_option('nettla_restore_jobs');
    }
});
function delete_post_translation_data($post_id) {
    global $wpdb;$post_id=absint($post_id);if(!$post_id||get_post($post_id))return;
    $locks=privacy_lock();
    if(!$locks){if(!wp_next_scheduled('nettla_delete_post_data',[$post_id]))wp_schedule_single_event(time()+60,'nettla_delete_post_data',[$post_id]);return;}
    try{
        $ok=$wpdb->delete(segment_table(),['post_id'=>$post_id]);$legacy=$wpdb->delete(table(),['post_id'=>$post_id]);
        if($ok===false||$legacy===false){if(!wp_next_scheduled('nettla_delete_post_data',[$post_id]))wp_schedule_single_event(time()+60,'nettla_delete_post_data',[$post_id]);return;}
        foreach(privacy_job_names($post_id) as $key)delete_local_job($key);
        delete_option('nettla_auto_page_'.$post_id);
    }finally{privacy_unlock($locks);}
}
add_action('after_delete_post',__NAMESPACE__.'\delete_post_translation_data');
add_action('nettla_delete_post_data',__NAMESPACE__.'\delete_post_translation_data');
function erase_deleted_editor($user_id) {
    global $wpdb;$user_id=absint($user_id);if(!$user_id)return;
    $wpdb->update(segment_table(),['updated_by'=>0],['updated_by'=>$user_id]);
    $wpdb->update(table(),['updated_by'=>0],['updated_by'=>$user_id]);
}
add_action('deleted_user',__NAMESPACE__.'\erase_deleted_editor');

/** Destructive operations are local, explicitly confirmed and never call the service. */
function privacy_erase_local($scope,$confirmation,$acknowledged) {
    global $wpdb;
    if(!current_user_can('manage_options'))return new \WP_Error('forbidden',__('Access denied.','nettnaer-language'));
    if(!is_string($scope)||!in_array($scope,['unused','jobs','all'],true)||$confirmation!=='DELETE'||$acknowledged!==true)return new \WP_Error('confirmation',__('Choose what to delete, acknowledge the consequences and type DELETE.','nettnaer-language'));
    $locks=privacy_lock();if(!$locks)return new \WP_Error('busy',__('Translation work is running. Wait a moment and try again.','nettnaer-language'));
    try{
        if($scope==='unused'){
            if($wpdb->query($wpdb->prepare('DELETE FROM %i WHERE active=0',segment_table()))===false)return new \WP_Error('database',__('Deletion failed. Try again or contact support.','nettnaer-language'));
        }else{
            // Stop generation before discarding request IDs: never silently retry paid work.
            disconnect_service();update_option('nettla_auto_publish',0,false);
            foreach(privacy_job_names() as $key){if(!delete_local_job($key))return new \WP_Error('database',__('Deletion was not completed. The service has been disconnected. Try again or contact support.','nettnaer-language'));}
            $queued=$wpdb->get_col($wpdb->prepare("SELECT option_name FROM %i WHERE option_name LIKE %s",$wpdb->options,$wpdb->esc_like('nettla_auto_page_').'%'));
            foreach($queued as $name)delete_option($name);
            foreach(['nettla_auto_cursor','nettla_auto_queue_cursor','nettla_auto_error','nettla_auto_last_run','nettla_auto_owner','nettla_connection_health','nettla_quota_health'] as $name)delete_option($name);
            if($scope==='all'){
                $segments=$wpdb->query($wpdb->prepare('DELETE FROM %i',segment_table()));$legacy=$wpdb->query($wpdb->prepare('DELETE FROM %i',table()));
                if($segments===false||$legacy===false)return new \WP_Error('database',__('Deletion was not completed. The service has been disconnected. Try again or contact support.','nettnaer-language'));
                $keys=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM %i WHERE meta_key=%s OR meta_key LIKE %s",$wpdb->postmeta,'_nettla_section_groups',$wpdb->esc_like('_nettla_auto_scan_').'%'));
                foreach($keys as $key)delete_post_meta_by_key($key);
            }
        }
        return true;
    }finally{privacy_unlock($locks);}
}
add_action('admin_post_nettla_erase_local',function(){
    if(!current_user_can('manage_options'))wp_die('Forbidden','',['response'=>403]);
    check_admin_referer('nettla_erase_local');validate_post_checks();
    $read=static fn($k)=>sanitize_text_field(post_scalar($k,100));
    $result=privacy_erase_local($read('scope'),$read('confirmation'),isset($_POST['acknowledged']));
    set_transient('nettla_privacy_result_'.get_current_user_id(),is_wp_error($result)?$result->get_error_message():__('The selected local data has been deleted.','nettnaer-language'),60);
    wp_safe_redirect(admin_url_for());exit;
});
function privacy_settings_ui() {
    if(!current_user_can('manage_options'))return;
    $message=get_transient('nettla_privacy_result_'.get_current_user_id());
    echo '<details id="nnl-local-data"'.(is_string($message)&&$message!==''?' open':'').'><summary>'.esc_html__('Privacy and local data','nettnaer-language').'</summary>';
    if(is_string($message)&&$message!==''){echo '<p role="status">'.esc_html($message).'</p>';delete_transient('nettla_privacy_result_'.get_current_user_id());}
    privacy_links_ui();
    echo '<p>'.esc_html__('Updates and deactivation keep translations. Completed/cancelled job records expire after seven days when WordPress cron runs. Unfinished jobs are retained for safe follow-up. Permanent page deletion removes its translations; moving to trash keeps them.','nettnaer-language').'</p>';
    echo '<p>'.esc_html__('Export translations first if you may need them. Deletion cannot be undone here. Deleting job data or all translation data disconnects this website and disables automatic translation/publication. Reconnecting and translating missing texts later can use paid characters again. Already accepted server jobs can finish. Billing, central service records, backups and visitors’ browser storage are not deleted by this action.','nettnaer-language').'</p>';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('nettla_erase_local');editor_field('action','nettla_erase_local');
    echo '<p><label>'.esc_html__('Delete','nettnaer-language').' <select name="scope"><option value="unused">'.esc_html__('Unused text copies only (keep active translations)','nettnaer-language').'</option><option value="jobs">'.esc_html__('All local job data (keep translations; disconnect)','nettnaer-language').'</option><option value="all">'.esc_html__('All local translations and job data (disconnect)','nettnaer-language').'</option></select></label></p>';
    echo '<p><label><input type="checkbox" name="acknowledged" required> '.esc_html__('I understand the selected data will be permanently deleted locally.','nettnaer-language').'</label></p><p><label>'.esc_html__('Type DELETE to confirm','nettnaer-language').' <input name="confirmation" autocomplete="off" required pattern="DELETE"></label></p>';
    submit_button(__('Delete selected local data','nettnaer-language'),'delete');echo '</form></details>';
}
function privacy_deactivate() {
    wp_clear_scheduled_hook('nettla_privacy_cleanup');wp_clear_scheduled_hook('nettla_autopilot_tick');wp_clear_scheduled_hook('nettla_autopilot_refresh');
    foreach(privacy_job_names() as $key)wp_clear_scheduled_hook('nettla_run_job',[$key]);
}
register_deactivation_hook(dirname(__DIR__).'/nettnaer-language.php',__NAMESPACE__.'\privacy_deactivate');
