<?php
namespace Nettnaer\Language;
defined('ABSPATH')||exit;
require_once __DIR__.'/job-attention.php';

function ux_account_url(){
    $url=customer_account_url();
    $parts=is_string($url)?wp_parse_url($url):false;
    return is_array($parts)&&($parts['scheme']??'')==='https'&&!empty($parts['host'])&&!isset($parts['user'])&&!isset($parts['pass'])?$url:'';
}
function ux_connection_state($enabled,$has_token,$fingerprint,$health,$now=null){
    $now??=time();
    if(!$has_token)return 'missing';
    if(!$enabled)return 'disabled';
    if(!is_array($health)||!hash_equals($fingerprint,(string)($health['fingerprint']??'')))return 'unchecked';
    if(($health['checked_at']??0)<$now-900)return 'stale';
    return !empty($health['ok'])?'verified':'error';
}
function ux_job_counts(array $jobs,$now=null){
    $now??=time();$out=['queued'=>0,'quota'=>0,'attention'=>0,'completed'=>0];
    foreach($jobs as $job){if(!is_array($job)||($job['transport']??'')!=='gateway')continue;
        if(($job['status']??'')==='queued'){$out[!empty($job['quota_retry_at'])&&$job['quota_retry_at']>$now?'quota':'queued']++;}
        elseif(($job['status']??'')==='paused')$out['attention']++;
        elseif(($job['status']??'')==='completed')$out['completed']++;
    }return $out;
}
add_action('admin_enqueue_scripts',function($hook){
    if($hook!=='toplevel_page_nettla-language')return;
    wp_enqueue_style('nettla-setup-status',plugins_url('../assets/setup-status.css',__FILE__),[],VERSION);
    wp_enqueue_script('nettla-language-search',plugins_url('../assets/language-search.js',__FILE__),[],VERSION,true);
});
add_action('admin_post_nettla_refresh_status',function(){
    if(!current_user_can('manage_options')){wp_die('Forbidden','',['response'=>403]);}
    check_admin_referer('nettla_refresh_status');validate_post_checks();
    if(get_option('nettla_service_enabled')&&service_token()!==''){
        $rate_key='nettla_status_check_'.substr(service_fingerprint(),0,24);
        if(!get_transient($rate_key)){
            set_transient($rate_key,1,30);
            $fingerprint=service_fingerprint();$result=service_languages();
            update_option('nettla_connection_health',['fingerprint'=>$fingerprint,'checked_at'=>time(),'ok'=>!is_wp_error($result)],false);
            if(!is_wp_error($result)){
                $quota=service_request('quota');
                update_option('nettla_quota_health',['fingerprint'=>$fingerprint,'checked_at'=>time(),'ok'=>!is_wp_error($quota)],false);
                if(!is_wp_error($quota)){set_transient('nettla_quota_'.substr($fingerprint,0,24),$quota,900);if(($quota['available']??0)>0)resume_quota_waiters();}
                else{delete_transient('nettla_quota_'.substr($fingerprint,0,24));}
            }else{
                delete_transient('nettla_quota_'.substr($fingerprint,0,24));
                update_option('nettla_quota_health',['fingerprint'=>$fingerprint,'checked_at'=>time(),'ok'=>false],false);
            }
        }
    }
    wp_safe_redirect(admin_url_for());exit;
});
function setup_status_ui(){
    if(!current_user_can('manage_options'))return;
    global $wpdb;
    $enabled=(bool)get_option('nettla_service_enabled');$token=service_token()!=='';$fp=service_fingerprint();$health=get_option('nettla_connection_health');
    $state=ux_connection_state($enabled,$token,$fp,$health);
    $labels=[
        'missing'=>__('Not connected','nettnaer-language'),
        'disabled'=>__('Translation service disabled','nettnaer-language'),
        'unchecked'=>__('Saved connection – not checked','nettnaer-language'),
        'stale'=>__('Connection needs a new check','nettnaer-language'),
        'verified'=>__('Connection verified','nettnaer-language'),
        'error'=>__('Connection needs attention','nettnaer-language')
    ];
    $langs=array_diff(array_keys(languages()),[source_language()]);$account=ux_account_url();
    $pattern=$wpdb->esc_like('nettla_job_').'%';
    $total=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE option_name LIKE %s",$wpdb->options,$pattern));
    $job_rows=$wpdb->get_col($wpdb->prepare("SELECT option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 200",$wpdb->options,$pattern));
    $job_details=array_map('maybe_unserialize',$job_rows);$jobs=ux_job_counts($job_details);
    $drafts=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE active=1 AND status='draft' AND translated<>''",segment_table()));
    echo '<section class="nnl-overview" aria-labelledby="nnl-overview-title"><div class="nnl-overview-heading"><div><span class="nnl-eyebrow">NETTNÆR LANGUAGE</span><h2 id="nnl-overview-title">'.esc_html(__('Your translation overview','nettnaer-language')).'</h2><p>'.esc_html(__('Connect once. Choose languages. Stay in control.','nettnaer-language')).'</p></div>';
    if($account)echo '<a class="button" href="'.esc_url($account).'" target="_blank" rel="noopener noreferrer">'.esc_html(__('My NettNær account ↗','nettnaer-language')).'</a>';
    echo '</div>';service_links_ui();echo '<div class="nnl-status-grid"><div class="nnl-status-card"><h3>'.esc_html(__('Connection','nettnaer-language')).'</h3><strong class="nnl-state-'.esc_attr($state).'">'.esc_html($labels[$state]).'</strong>';
    if(is_array($health)&&hash_equals($fp,(string)($health['fingerprint']??''))&&!empty($health['checked_at']))echo '<p>'.esc_html(__('Last checked: ','nettnaer-language').wp_date('d.m.Y H:i',(int)$health['checked_at'])).'</p>';
    if($enabled&&$token){echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('nettla_refresh_status');echo '<input type="hidden" name="action" value="nettla_refresh_status"><button class="button" type="submit">'.esc_html(__('Check status','nettnaer-language')).'</button></form>';}
    else echo '<p><a href="#nnl-connect" data-nnl-open="nnl-connect">'.esc_html(__('Set up connection','nettnaer-language')).'</a></p>';
    echo '</div><div class="nnl-status-card"><h3>'.esc_html(__('Languages','nettnaer-language')).'</h3><strong>'.esc_html(count($langs).' '.__('target languages','nettnaer-language')).'</strong><p>'.esc_html(__('Source language: ','nettnaer-language').(languages()[source_language()]??source_language())).'</p><a href="#nnl-languages" data-nnl-open="nnl-languages">'.esc_html(__('Choose languages','nettnaer-language')).'</a></div>';
    echo '<div class="nnl-status-card"><h3>'.esc_html(__('Automatic translation','nettnaer-language')).'</h3><strong>'.esc_html(autopilot_enabled()?__('Enabled','nettnaer-language'):__('Disabled','nettnaer-language')).'</strong><p>'.esc_html(get_option('nettla_auto_publish')?__('New machine translations publish automatically.','nettnaer-language'):__('Review drafts before publication.','nettnaer-language')).'</p><a href="#nnl-automation" data-nnl-open="nnl-automation">'.esc_html(__('Change settings','nettnaer-language')).'</a></div></div>';
    echo '<div class="nnl-work-status"><h3>'.esc_html(__('Translation work','nettnaer-language')).'</h3><p>'.esc_html(sprintf(
/* translators: In order: queued job count, jobs waiting for allowance, jobs needing attention. */
__('%1$d queued · %2$d waiting for allowance · %3$d need attention','nettnaer-language'),$jobs['queued'],$jobs['quota'],$jobs['attention'])).'</p><p>'.esc_html(sprintf(
/* translators: %d: saved draft text segment count. */
__('%d saved draft text segments are waiting for review.','nettnaer-language'),$drafts)).'</p>';
    ux_attention_ui($job_details);
    if($total>200)echo '<p>'.esc_html(__('Job overview covers the 200 newest jobs.','nettnaer-language')).'</p>';
    if(get_option('nettla_auto_error'))echo '<p role="status">'.esc_html(get_option('nettla_auto_error')).'</p>';
    echo '</div><div class="nnl-quota-overview"><h3>'.esc_html(__('Subscription usage','nettnaer-language')).'</h3>';
    $q=get_transient('nettla_quota_'.substr($fp,0,24));$qh=get_option('nettla_quota_health');
    if($enabled&&$token&&is_array($q)&&!empty($q['metered'])&&isset($q['used'],$q['reserved'],$q['limit'],$q['available'])){
        /* translators: %s: total characters available. */
        $total_available = __('%s characters available in total', 'nettnaer-language');
        echo '<p><strong>'.esc_html(sprintf($total_available,number_format_i18n($q['available']))).'</strong></p><p>'.esc_html(sprintf(
/* translators: %1$s: included allowance; %2$s: used; %3$s: reserved; %4$s: included characters still available. */
__('Included allowance: %1$s · %2$s used · %3$s reserved · %4$s available.','nettnaer-language'),number_format_i18n($q['limit']),number_format_i18n($q['used']),number_format_i18n($q['reserved']),number_format_i18n($q['included_available']??$q['available']))).'</p>';
        if(isset($q['extra_balance'],$q['extra_reserved'],$q['extra_available'])){
            echo '<p><strong>'.esc_html(__('Purchased extra characters: ','nettnaer-language').number_format_i18n(max(0,(int)$q['extra_balance']))).'</strong><br>'.esc_html(sprintf(
/* translators: In order: available extra characters, reserved extra characters. */
__('%1$s available · %2$s being processed. Unused extra characters do not expire.','nettnaer-language'),number_format_i18n($q['extra_available']),number_format_i18n($q['extra_reserved']))).'</p>';
            if($account)echo '<p><a class="button button-primary" target="_blank" rel="noopener noreferrer" href="'.esc_url(preg_replace('/#.*$/','',$account).'#nnl-extra-credits').'">'.esc_html(__('Buy extra characters','nettnaer-language')).'</a></p>';
        }
        if(!empty($q['ends']))echo '<p>'.esc_html(__('Period ends: ','nettnaer-language').wp_date('d.m.Y',(int)$q['ends'])).'</p>';
        if(($q['percent']??0)>=80)echo '<p role="status">'.esc_html(__('At least 80% of the included allowance is used or reserved.','nettnaer-language')).'</p>';
    }elseif($enabled&&$token&&is_array($q)&&isset($q['metered'])&&!$q['metered'])echo '<p>'.esc_html(__('This connection does not use a metered subscription allowance.','nettnaer-language')).'</p>';
    else echo '<p>'.esc_html(__('Usage is not available here yet. Use Check status to retrieve it. Payment and cancellation details are shown in your NettNær account.','nettnaer-language')).'</p>';
    if(is_array($qh)&&hash_equals($fp,(string)($qh['fingerprint']??''))&&empty($qh['ok']))echo '<p role="status">'.esc_html(__('Could not retrieve usage. The saved connection has not been changed.','nettnaer-language')).'</p>';
    echo '</div><details class="nnl-start-guide"'.(!$token?' open':'').'><summary>'.esc_html(__('Get started – four steps','nettnaer-language')).'</summary><ol>';
    echo '<li><strong>'.esc_html(__('Create an account and choose a subscription','nettnaer-language')).'</strong><p>'.esc_html(__('Use your NettNær account to manage payment and get a connection code.','nettnaer-language')).'</p></li>';
    echo '<li><a href="#nnl-connect" data-nnl-open="nnl-connect">'.esc_html(__('Connect this website','nettnaer-language')).'</a><p>'.esc_html($token?__('A connection is already saved. You do not need a new code for an ordinary update.','nettnaer-language'):__('Paste the connection code and confirm the data transfer.','nettnaer-language')).'</p></li>';
    echo '<li><a href="#nnl-languages" data-nnl-open="nnl-languages">'.esc_html(__('Choose your target languages','nettnaer-language')).'</a><p>'.esc_html(__('Search using a local name, English name or language code.','nettnaer-language')).'</p></li>';
    echo '<li><a href="#nnl-automation" data-nnl-open="nnl-automation">'.esc_html(__('Choose translation and publication settings','nettnaer-language')).'</a><p>'.esc_html(__('Automatic translation and automatic publication are separate choices.','nettnaer-language')).'</p></li></ol></details></section>';
}

function ux_safe_link($url){
    $parts=is_string($url)?wp_parse_url($url):false;
    return is_array($parts)&&($parts['scheme']??'')==='https'&&!empty($parts['host'])&&!isset($parts['user'])&&!isset($parts['pass'])?$url:'';
}
function service_links_ui(){
    $links=get_option('nettla_service_links',[]);
    echo '<nav class="nnl-service-links" aria-label="'.esc_attr__('NettNær resources','nettnaer-language').'">';
    foreach(['product'=>__('About NettNær Language','nettnaer-language'),'pricing'=>__('Plans and prices','nettnaer-language'),'support'=>__('Help centre','nettnaer-language')] as $key=>$label){
        $url=ux_safe_link(is_array($links)?($links[$key]??''):'');
        if($url)echo '<a href="'.esc_url($url).'" target="_blank" rel="noopener noreferrer">'.esc_html($label).'<span class="screen-reader-text"> '.esc_html__('(opens in a new tab)','nettnaer-language').'</span></a>';
    }
    echo '<a href="#nnl-help" data-nnl-open="nnl-help">'.esc_html__('Quick help','nettnaer-language').'</a></nav>';
}
function help_ui(){
    if(!current_user_can('edit_others_posts'))return;
    $items=[
      [__('What uses my allowance?','nettnaer-language'),__('New machine translations use characters. Translating the same source into three languages counts separately for each language. Viewing saved translations and manual editing do not use characters.','nettnaer-language')],
      [__('Can I correct the wording?','nettnaer-language'),__('Yes. Open a page and target language below. Saved manual corrections are protected from later automatic translations. Check the publication message before saving changes to published text.','nettnaer-language')],
      [__('Why is a text still in the source language?','nettnaer-language'),__('It may be new, changed or awaiting approval. Check the page and language, the automatic publication setting and the job message. Forms and technical content are excluded.','nettnaer-language')],
      [__('Where do I change my card or cancel?','nettnaer-language'),__('Open My NettNær account, then Manage subscription and payment. Disconnecting the WordPress plugin does not cancel the subscription.','nettnaer-language')],
      [__('Do I need a new code after an update?','nettnaer-language'),__('No. A normal update keeps your connection and translations. Use Check status to verify the saved connection.','nettnaer-language')]
    ];
    echo '<details id="nnl-help" class="nnl-help"><summary>'.esc_html(__('Help and common questions','nettnaer-language')).'</summary>';
    foreach($items as [$question,$answer])echo '<details><summary>'.esc_html($question).'</summary><p>'.esc_html($answer).'</p></details>';
    echo '</details>';
}

function resume_quota_waiters(){
    if(!current_user_can('manage_options')||!get_option('nettla_service_enabled'))return;
    global $wpdb;$fp=service_fingerprint();
    $rows=$wpdb->get_results($wpdb->prepare("SELECT option_name,option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 200",$wpdb->options,$wpdb->esc_like('nettla_job_').'%'));
    foreach($rows as $row){$job=maybe_unserialize($row->option_value);
        if(!is_array($job)||($job['transport']??'')!=='gateway'||($job['status']??'')!=='queued'||empty($job['quota_retry_at'])||!hash_equals($fp,(string)($job['fingerprint']??'')))continue;
        $job['quota_retry_at']=0;update_option($row->option_name,$job,false);wp_clear_scheduled_hook('nettla_run_job',[$row->option_name]);schedule_job($row->option_name,$job,3);
    }
}
