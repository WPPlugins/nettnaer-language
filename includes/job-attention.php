<?php
namespace Nettnaer\Language;
defined('ABSPATH')||exit;

/** No request payloads, tokens or raw provider responses belong in this overview. */
function ux_attention_jobs(array $jobs){
    return array_values(array_filter($jobs,static fn($j)=>is_array($j)&&($j['transport']??'')==='gateway'&&($j['status']??'')==='paused'));
}
function ux_job_explanation(array $job){
    $code=$job['diagnostic_code']??'';
    $map=[
        'gateway_uncertain'=>__('The service could not confirm the result. NettNær must check the job before a retry to avoid duplicate processing.','nettnaer-language'),
        'gateway_expired'=>__('The service result has expired. Open the translation editor and check which texts are still missing.','nettnaer-language'),
        'gateway_completed'=>__('The result is ready on the service, but has not been saved here. Open the job to continue receiving it.','nettnaer-language'),
        'gateway_queued'=>__('The service still has this job in its queue. Open the job to continue checking its status.','nettnaer-language'),
        'gateway_running'=>__('The service is still processing this job. Open the job to continue checking its status.','nettnaer-language'),
        'gateway_retry'=>__('The service is waiting before a new attempt. Open the job to continue checking its status.','nettnaer-language'),
        'connection_changed'=>__('The connection has changed since this job started. Check the connection before continuing.','nettnaer-language'),
        'check_failed'=>__('Could not retrieve the service status. Check the connection and subscription, then try the status check again.','nettnaer-language'),
    ];
    if(isset($map[$code]))return $map[$code];
    $message=(string)($job['message']??'');
    foreach([
        [['too long','for lang'],__('A text is too long. Split the text or translate it manually.','nettnaer-language')],
        [['Permissions, language','Rettigheter, språk'],__('Permissions, language or connection settings have changed. Check these settings before continuing.','nettnaer-language')],
        [['language pair','språkparet'],__('This language pair is not available. Check the source and target language.','nettnaer-language')],
        [['Could not save','Kunne ikke lagre'],__('The translations could not be saved. Contact NettNær.','nettnaer-language')],
    ] as [$needles,$labels])foreach($needles as $needle)if(stripos($message,$needle)!==false)return $labels;
    if(!empty($job['automatic'])&&!autopilot_enabled()&&$message==='')return __('Automatic translation is disabled. Enable it if this job should continue.','nettnaer-language');
    return __('The exact cause is not recorded locally. Use Check details to retrieve the current service status, or contact NettNær.','nettnaer-language');
}
function ux_attention_ui(array $jobs){
    $jobs=ux_attention_jobs($jobs);if(!$jobs)return;
    echo '<h4>'.esc_html(__('Jobs that need attention','nettnaer-language')).'</h4><div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
    foreach([__('Page','nettnaer-language'),__('Target language','nettnaer-language'),__('Cause and next step','nettnaer-language'),__('Actions','nettnaer-language')] as $label)echo '<th scope="col">'.esc_html($label).'</th>';
    echo '</tr></thead><tbody>';
    foreach($jobs as $job){
        $id=absint($job['post_id']??0);$lang=sanitize_key($job['language']??'');$post=get_post($id);
        $can=$post&&current_user_can('edit_post',$id);
        $title=$post?get_the_title($post):__('Page no longer available','nettnaer-language');
        if(!$title)$title=__('Untitled page','nettnaer-language');
        $url=admin_url_for(['post_id'=>$id,'language'=>$lang]);
        echo '<tr><td>'.esc_html($title).' <small>(#'.esc_html($id).')</small></td><td>'.esc_html((languages()[$lang]??$lang).' ('.$lang.')').'</td><td>'.esc_html(ux_job_explanation($job));
        if(!empty($job['diagnostic_checked_at']))echo '<br><small>'.esc_html(__('Checked: ','nettnaer-language').wp_date('d.m.Y H:i',(int)$job['diagnostic_checked_at'])).'</small>';
        echo '</td><td>';
        if($can){echo '<a class="button" href="'.esc_url($url).'">'.esc_html(__('Open translation','nettnaer-language')).'</a>';
            echo '<form style="margin-top:6px" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('nettla_job_details_'.$id.'_'.$lang);
            echo '<input type="hidden" name="action" value="nettla_job_details"><input type="hidden" name="post_id" value="'.esc_attr($id).'"><input type="hidden" name="language" value="'.esc_attr($lang).'"><button class="button" type="submit">'.esc_html(__('Check details','nettnaer-language')).'</button></form>';
        }else echo esc_html(__('The page is missing or you do not have access.','nettnaer-language'));
        echo '</td></tr>';
    }
    echo '</tbody></table></div><p>'.esc_html(__('Check details only retrieves status. It does not start another translation.','nettnaer-language')).'</p>';
}
function ux_check_job_details($id,$lang){
    if(!current_user_can('manage_options')||!current_user_can('edit_post',$id))return false;
    $key=job_key($id,$lang);$job=get_option($key);
    if(!is_array($job)||($job['transport']??'')!=='gateway'||($job['status']??'')!=='paused'||(int)($job['post_id']??0)!==$id||($job['language']??'')!==$lang)return false;
    if(($job['diagnostic_checked_at']??0)>time()-30)return false;
    $outbound=$job['outbound']['id']??'';$code='unknown';
    if(!hash_equals((string)($job['fingerprint']??''),service_fingerprint()))$code='connection_changed';
    elseif(is_string($outbound)&&preg_match('/^[a-f0-9]{32}$/D',$outbound)){
        $result=service_request('result',['id'=>$outbound]);
        if(is_wp_error($result))$code='check_failed';
        elseif(($result['id']??'')===$outbound&&in_array($result['status']??'', ['uncertain','expired','completed','queued','running','retry'],true))$code='gateway_'.$result['status'];
    }
    // The worker may have changed the job while the network request was in progress.
    $current=get_option($key);
    if(!is_array($current)||($current['status']??'')!=='paused'||($current['outbound']['id']??'')!==$outbound||($current['started']??null)!==($job['started']??null))return false;
    $current['diagnostic_code']=$code;$current['diagnostic_checked_at']=time();update_option($key,$current,false);return true;
}
add_action('admin_post_nettla_job_details',function(){
    if(!current_user_can('manage_options'))wp_die('Forbidden','',['response'=>403]);
    $id=absint($_POST['post_id']??0);$lang=isset($_POST['language'])&&is_string($_POST['language'])?sanitize_key(wp_unslash($_POST['language'])):'';
    check_admin_referer('nettla_job_details_'.$id.'_'.$lang);validate_post_checks();
    ux_check_job_details($id,$lang);wp_safe_redirect(admin_url_for());exit;
});
