<?php
namespace Nettnaer\Language;
defined('ABSPATH') || exit;
/** Customer tokens identify one NettNær subscription; provider secrets are never installed here. */
/** Canonical full HTTPS address, including path. A credential never follows an address change. */
function sanitize_service_endpoint($url) {
    if (!is_string($url)) {
        return '';
    }
    $url = trim($url);
    // Reject rewrites so a submitted path cannot become a different destination.
    return esc_url_raw($url, array('https')) === $url && valid_service_endpoint($url) ? $url : '';
}
function canonical_service_endpoint($url) {
    if(!valid_service_endpoint($url)){return '';}
    $parts=wp_parse_url($url);
    return 'https://'.strtolower($parts['host']).($parts['path']??'/');
}
function service_token($endpoint=null) {
    $endpoint=canonical_service_endpoint($endpoint??service_endpoint());
    $v=get_option('nettla_service_secret','');$d=is_string($v)?json_decode($v,true):null;
    if($endpoint===''||!is_array($d)||($d['endpoint']??'')!==$endpoint||!isset($d['iv'],$d['tag'],$d['data'])||!function_exists('openssl_decrypt')){return '';}
    $raw=[];foreach(array('iv','tag','data') as $k){if(!is_string($d[$k]))return '';$raw[$k]=base64_decode($d[$k],true);if($raw[$k]===false){return '';}}
    if(strlen($raw['iv'])!==12||strlen($raw['tag'])!==16){return '';}
    $p=openssl_decrypt($raw['data'],'aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,$raw['iv'],$raw['tag'],$endpoint);
    return is_string($p)&&preg_match('/^[A-Za-z0-9_-]{32,256}$/D',$p)?$p:'';
}
function store_service_token($token,$endpoint=null) {
    if(!is_string($token)||!preg_match('/^[A-Za-z0-9_-]{32,256}$/D',$token)){return new \WP_Error('token',__('Invalid NettNær connection token.','nettnaer-language'));}
    $endpoint=canonical_service_endpoint($endpoint??service_endpoint());
    if($endpoint===''){return new \WP_Error('endpoint',__('Enter the HTTPS service address supplied by NettNær.','nettnaer-language'));}
    if(!function_exists('openssl_encrypt')){return new \WP_Error('crypto',__('OpenSSL is required to store the connection token.','nettnaer-language'));}
    $iv=random_bytes(12);$tag='';$data=openssl_encrypt($token,'aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,$iv,$tag,$endpoint);
    if($data===false){return new \WP_Error('crypto',__('Could not store the connection token.','nettnaer-language'));}
    $envelope=wp_json_encode(array('endpoint'=>$endpoint,'iv'=>base64_encode($iv),'tag'=>base64_encode($tag),'data'=>base64_encode($data)));
    update_option('nettla_service_secret',$envelope,false);
    return get_option('nettla_service_secret')===$envelope?true:new \WP_Error('storage',__('Could not store the connection token.','nettnaer-language'));
}
/** Upgrade only an unbound legacy envelope, against the already configured address. No HTTP. */
function migrate_service_binding() {
    $raw=get_option('nettla_service_secret','');$d=is_string($raw)?json_decode($raw,true):null;
    if(!is_array($d)||array_key_exists('endpoint',$d)||!function_exists('openssl_decrypt')||!valid_service_endpoint(service_endpoint()))return;
    $parts=[];foreach(['iv','tag','data'] as $k){if(!isset($d[$k])||!is_string($d[$k]))return;$parts[$k]=base64_decode($d[$k],true);if($parts[$k]===false)return;}
    if(strlen($parts['iv'])!==12||strlen($parts['tag'])!==16)return;
    $plain=openssl_decrypt($parts['data'],'aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,$parts['iv'],$parts['tag']);
    if(is_string($plain))store_service_token($plain,service_endpoint());
}
add_action('plugins_loaded',__NAMESPACE__.'\\migrate_service_binding',20);
/** Save a connection without carrying an existing key to a different URL. */
function save_service_connection($endpoint,$token,$enabled) {
    if(!current_user_can('manage_options'))return new \WP_Error('forbidden','Forbidden');
    $endpoint=sanitize_service_endpoint($endpoint);
    if($endpoint===''||!is_string($token))return new \WP_Error('endpoint',__('Enter the HTTPS service address supplied by NettNær.','nettnaer-language'));
    $changed=canonical_service_endpoint($endpoint)!==canonical_service_endpoint(service_endpoint());
    if($token===''&&($changed||($enabled&&service_token()==='')))return new \WP_Error('new_token',__('A new service address requires a new connection code or a new token. The saved connection has not been changed.','nettnaer-language'));
    if($token!==''){$stored=store_service_token($token,$endpoint);if(is_wp_error($stored))return $stored;}
    update_option('nettla_service_endpoint',$endpoint,false);update_option('nettla_service_enabled',$enabled?1:0,false);delete_option('nettla_service_languages');return true;
}
function service_endpoint() {return get_option('nettla_service_endpoint','');}
function valid_service_endpoint($url) {
    if(!is_string($url)||strlen($url)>1000){return false;}$p=wp_parse_url($url);
    return is_array($p)&&($p['scheme']??'')==='https'&&!empty($p['host'])&&!isset($p['user'])&&!isset($p['pass'])&&!isset($p['query'])&&!isset($p['fragment'])&&(!isset($p['port'])||$p['port']===443)&&wp_http_validate_url($url);
}
function service_fingerprint(){return hash('sha256',service_endpoint().'|'.service_token());}
/** Disconnect locally without deleting translations or cancelling the subscription. */
function disconnect_service() {
    update_option('nettla_service_enabled',0,false);
    update_option('nettla_autopilot_enabled',0,false);
    delete_option('nettla_service_secret');
    delete_option('nettla_service_languages');
    wp_clear_scheduled_hook('nettla_autopilot_tick');
    wp_clear_scheduled_hook('nettla_autopilot_refresh');
}
function service_request($operation,$body=array()) {
    if(!get_option('nettla_service_enabled')){return new \WP_Error('consent',__('Enable the NettNær service before contacting it.','nettnaer-language'));}
    if(!valid_service_endpoint(service_endpoint())||service_token()===''){return new \WP_Error('connection',__('Configure the NettNær connection first.','nettnaer-language'));}
    $request=array_merge($body,array('operation'=>$operation,'site'=>untrailingslashit(home_url())));
    $endpoint=service_endpoint();$token=service_token($endpoint);
    if($token==='')return new \WP_Error('connection',__('Reconnect this website before using a changed service address.','nettnaer-language'));
    $response=wp_safe_remote_post($endpoint,array('timeout'=>15,'redirection'=>0,'limit_response_size'=>1048576,'headers'=>array('Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json'),'body'=>wp_json_encode($request)));
    if(is_wp_error($response)){return new \WP_Error('retry',__('Waiting for NettNær. The job will retry safely in the background.','nettnaer-language'));}
    $code=wp_remote_retrieve_response_code($response);
    if($code===402){$out=json_decode(wp_remote_retrieve_body($response),true);if(in_array($out['error']??'',array('subscription_quota_exceeded','subscription_quota_period_missing'),true)){return new \WP_Error('quota',__('Translation allowance is unavailable or insufficient. Existing translations remain visible. New translations retry automatically.','nettnaer-language'));}}
    if(in_array($code,array(429,500,502,503,504),true)){return new \WP_Error('retry',__('Waiting for NettNær. The job will retry safely in the background.','nettnaer-language'));}
    if($code!==200){
        $message=$code===422?__('This language pair is not currently available. Contact NettNær.','nettnaer-language'):__('The NettNær connection or subscription needs attention. Contact NettNær.','nettnaer-language');
        return new \WP_Error('connection',$message);
    }
    $out=json_decode(wp_remote_retrieve_body($response),true);return is_array($out)?$out:new \WP_Error('retry',__('Waiting for NettNær. The job will retry safely in the background.','nettnaer-language'));
}
function service_languages() {
    $r=service_request('capabilities');if(is_wp_error($r)){return $r;}
    if(empty($r['languages'])||!is_array($r['languages'])){return new \WP_Error('languages',__('No service languages available yet. Contact NettNær.','nettnaer-language'));}
    update_option('nettla_service_languages',$r['languages'],false);return $r;
}
function character_count($text){return preg_match_all('/./us',$text,$unused);}
function job_key($id,$lang){return 'nettla_job_'.absint($id).'_'.sanitize_key($lang);}
function pending_segments($id,$lang) {
    global $wpdb;
    $hashes=selected_section_hashes($id);$filter_section=$hashes===null?0:($hashes?1:2);$hashes=$hashes?:[''];
    return $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM %i WHERE post_id=%d AND language=%s AND active=1 AND locked=0 AND translated='' AND kind NOT LIKE %s AND kind NOT LIKE %s AND kind NOT LIKE %s AND (%d=0 OR (%d=1 AND source_hash IN (".implode(',',array_fill(0,count($hashes),'%s')).'))) ORDER BY id',
        array_merge([segment_table(),$id,$lang,$wpdb->esc_like('attr:LINK:').'%', $wpdb->esc_like('attr:META:').'%', $wpdb->esc_like('attr:BASE:').'%',$filter_section,$filter_section],$hashes)
    ));
}
function create_job($id,$lang,$consent,$automatic=false) {
    $post = $id === 0 ? null : get_post($id);
    $editable = $id === 0 ? home_content_editor($id) : public_post($post) && allowed_editor($post);
    if(!current_user_can('manage_options')||!$editable){return new \WP_Error('forbidden','Forbidden');}
    if(!$consent||!get_option('nettla_service_enabled')){return new \WP_Error('consent',__('Enable and confirm the NettNær translation service first.','nettnaer-language'));}
    if(!valid_service_endpoint(service_endpoint())||service_token()===''){return new \WP_Error('connection',__('Configure the NettNær connection first.','nettnaer-language'));}
    if(!isset(languages()[$lang])||$lang===source_language()){return new \WP_Error('language','Invalid target.');}
    $lease=worker_lock();if(!$lease){return new \WP_Error('busy',__('Another translation operation is running. Try again shortly.','nettnaer-language'));}
    try{
        $key=job_key($id,$lang);$old=get_option($key);
        if($old&&($old['transport']??'')==='gateway'&&in_array($old['status'],array('queued','paused'),true)){return new \WP_Error('job',__('Resume or cancel the existing job first.','nettnaer-language'));}
        $ids=array();$chars=0;foreach(pending_segments($id,$lang) as $r){if(hash_equals(segment_hash($r->kind,$r->original),$r->source_hash)){$ids[]=(int)$r->id;$chars+=character_count($r->original);}}
        if(!$ids){return new \WP_Error('empty',__('No missing texts to translate. Existing drafts and approvals are kept.','nettnaer-language'));}
        $job=array('automatic'=>$automatic,'auto_publish'=>$automatic&&(bool)get_option('nettla_auto_publish'),'transport'=>'gateway','post_id'=>$id,'language'=>$lang,'source_language'=>source_language(),'owner'=>get_current_user_id(),'pending'=>$ids,'total'=>count($ids),'done'=>0,'characters'=>$chars,'status'=>'queued','message'=>'','started'=>time(),'fingerprint'=>service_fingerprint(),'outbound'=>null);
        save_job($key,$job);wp_schedule_single_event(time()+3,'nettla_run_job',array($key));return true;
    }finally{worker_unlock($lease);}
}
function schedule_job($key,$job,$delay=30){save_job($key,$job);if(!wp_next_scheduled('nettla_run_job',array($key))){wp_schedule_single_event(time()+$delay,'nettla_run_job',array($key));}}
function run_job($key) {
    global $wpdb;$lease=worker_lock();if(!$lease){if(!wp_next_scheduled('nettla_run_job',array($key))){wp_schedule_single_event(time()+120,'nettla_run_job',array($key));}return;}
    try{
        $job=get_option($key);if(!$job||$job['status']!=='queued'){return;}
        if(!empty($job['quota_retry_at'])&&$job['quota_retry_at']>time()){return;}
        unset($job['quota_retry_at']);
        if(($job['transport']??'')!=='gateway'){$job['status']='paused';$job['message']=__('Legacy direct-provider job stopped. Start a new NettNær job.','nettnaer-language');save_job($key,$job);return;}
        if(!empty($job['automatic'])&&!autopilot_enabled()){$job['status']='paused';save_job($key,$job);return;}
        $home = (int)$job['post_id'] === 0;
        $post = $home ? null : get_post($job['post_id']);
        $editable = $home
            ? dynamic_home_enabled() && user_can($job['owner'],'edit_others_posts')
            : public_post($post) && user_can($job['owner'],'edit_post',$job['post_id']);
        if(!$editable||!user_can($job['owner'],'manage_options')||source_language()!==$job['source_language']||!get_option('nettla_service_enabled')||!isset(languages()[$job['language']])||!hash_equals($job['fingerprint'],service_fingerprint())){
            $job['status']='paused';$job['message']=__('Permissions, language or connection settings changed.','nettnaer-language');save_job($key,$job);return;
        }
        if(empty($job['outbound'])){
            $batch=array();$texts=array();$chars=0;
            foreach($job['pending'] as $id){
                $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',segment_table(),$id));
                if(!$r||!$r->active||$r->locked||$r->translated!==''||$r->post_id!=$job['post_id']||$r->language!==$job['language']||!hash_equals(segment_hash($r->kind,$r->original),$r->source_hash)){$job['pending']=array_values(array_diff($job['pending'],array($id)));$job['done']++;continue;}
                $length=character_count($r->original);
                if(strlen($r->original)>10000||$length>6000){$job['status']='paused';$job['message']=__('A text is too long. Split or translate it manually.','nettnaer-language');save_job($key,$job);return;}
                if($batch&&($chars+$length>6000||count($batch)>=20)){break;}$batch[]=array('id'=>(int)$r->id,'revision'=>(int)$r->revision,'hash'=>$r->source_hash);$texts[]=$r->original;$chars+=$length;
            }
            if(!$batch){$job['status']='completed';save_job($key,$job);return;}
            preg_match('/^.{0,500}/us',wp_strip_all_tags($home ? get_bloginfo('name') : $post->post_title),$context);
            $job['outbound']=array('request_id'=>wp_generate_uuid4(),'source'=>$job['source_language'],'target'=>$job['language'],'texts'=>$texts,'context'=>$context[0]??'','rows'=>$batch,'id'=>null);
            // Persist the idempotency key BEFORE attempting the HTTP submission.
            save_job($key,$job);
        }
        $outbound=$job['outbound'];
        if(empty($outbound['id'])){
            $body=$outbound;unset($body['rows'],$body['id']);$result=service_request('submit',$body);
        }else{$result=service_request('result',array('id'=>$outbound['id']));}
        if(is_wp_error($result)){
            $job['message']=$result->get_error_message();if($result->get_error_code()==='quota'){$job['quota_retry_at']=time()+3600;wp_clear_scheduled_hook('nettla_run_job',array($key));schedule_job($key,$job,3600);}elseif($result->get_error_code()==='retry'){schedule_job($key,$job,60);}else{$job['status']='paused';save_job($key,$job);}return;
        }
        if(empty($result['id'])||!is_string($result['id'])||!preg_match('/^[a-f0-9]{32}$/D',$result['id'])){$job['message']=__('Waiting for NettNær. The job will retry safely in the background.','nettnaer-language');schedule_job($key,$job,60);return;}
        $job['outbound']['id']=$result['id'];$status=$result['status']??'';
        if(in_array($status,array('queued','running','retry'),true)){$job['message']='';schedule_job($key,$job,30);return;}
        if($status!=='completed'){$job['status']='paused';$job['message']=__('NettNær is checking this job. Existing translations are unaffected.','nettnaer-language');save_job($key,$job);return;}
        $texts=$result['translations']??null;
        if(!is_array($texts)||count($texts)!==count($outbound['rows'])){$job['status']='paused';$job['message']=__('NettNær is checking this job. Existing translations are unaffected.','nettnaer-language');save_job($key,$job);return;}
        foreach($texts as $text){if(!is_string($text)||trim($text)===''||strlen($text)>100000){$job['status']='paused';$job['message']=__('NettNær is checking this job. Existing translations are unaffected.','nettnaer-language');save_job($key,$job);return;}}
        foreach($outbound['rows'] as $i=>$snapshot){
            $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',segment_table(),$snapshot['id']));
            if($r&&$r->post_id==$job['post_id']&&$r->language===$job['language']&&hash_equals($r->source_hash,$snapshot['hash'])&&hash_equals(segment_hash($r->kind,$r->original),$snapshot['hash'])){
                $ok=$wpdb->update(segment_table(),array('translated'=>sanitize_textarea_field($texts[$i]),'status'=>(!empty($job['auto_publish'])&&get_option('nettla_auto_publish')?'approved':'draft'),'locked'=>(!empty($job['auto_publish'])&&get_option('nettla_auto_publish')?1:0),'revision'=>$snapshot['revision']+1,'updated_by'=>$job['owner'],'updated_at'=>current_time('mysql',true)),array('id'=>$r->id,'revision'=>$snapshot['revision'],'locked'=>0,'active'=>1,'translated'=>''));
                if($ok===false){$job['status']='paused';$job['message']=__('Could not save these drafts. Contact NettNær.','nettnaer-language');save_job($key,$job);return;}
            }
            $job['pending']=array_values(array_diff($job['pending'],array($snapshot['id'])));$job['done']++;
        }
        $job['outbound']=null;$job['message']='';$job['status']=$job['pending']?'queued':'completed';
        if($job['pending']){schedule_job($key,$job,3);}else{save_job($key,$job);}
    }finally{worker_unlock($lease);}
}
add_action('nettla_run_job',__NAMESPACE__.'\\run_job');
function auto_form($task,$id=0,$lang=''){
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('nettla_automation');foreach(array('action'=>'nettla_automation','task'=>$task,'post_id'=>$id,'language'=>$lang,'section'=>selected_section()) as $k=>$v){editor_field($k,$v);}
}
add_action('admin_post_nettla_automation',function(){
    if(!current_user_can('manage_options')){wp_die('Forbidden','',array('response'=>403));}check_admin_referer('nettla_automation');validate_post_checks();
    $task=sanitize_key(wp_unslash($_POST['task']??''));$id=absint($_POST['post_id']??0);$lang=sanitize_text_field(wp_unslash($_POST['language']??''));$result=true;
    if($task==='autopilot'){
        update_option('nettla_auto_owner',get_current_user_id(),false);update_option('nettla_auto_publish',isset($_POST['publish'])?1:0,false);update_option('nettla_autopilot_enabled',isset($_POST['enabled'])?1:0,false);
        if(autopilot_enabled()){autopilot_backfill();}else{wp_clear_scheduled_hook('nettla_autopilot_tick');wp_clear_scheduled_hook('nettla_autopilot_refresh');}
    }elseif($task==='customer_languages'){
        $caps=get_option('nettla_service_languages',array());$codes=post_text_array('codes',false,500);$labels=post_text_array('labels',false,500);
        if(!is_array($codes)||!is_array($labels)){$result=new \WP_Error('invalid','Invalid languages.');}
        else{$chosen=array(source_language()=>languages()[source_language()]??source_language());foreach($codes as $code){if(is_string($code)&&valid_language($code)&&!empty($caps[$code]['target'])){$label=is_string($labels[$code]??null)?sanitize_text_field($labels[$code]):$code;$chosen[$code]=substr($label,0,100);}}update_option('nettla_languages',$chosen,false);}
    }elseif($task==='disconnect'){disconnect_service();
    }elseif($task==='settings'){
        $endpoint=sanitize_service_endpoint(post_scalar('endpoint',1200));
        $token=trim(post_scalar('token',512));
        $result=save_service_connection($endpoint,$token,isset($_POST['enabled']));
    }elseif($task==='languages'){$result=service_languages();}
    elseif($task==='start'){$result=create_job($id,$lang,isset($_POST['consent']));}
    elseif(in_array($task,array('resume','cancel','run'),true)){
        $key=job_key($id,$lang);$lease=worker_lock();
        if(!$lease){$result=new \WP_Error('busy',__('Another translation operation is running. Try again shortly.','nettnaer-language'));}
        else{try{$job=get_option($key);
            if(!$job||($id === 0 ? !home_content_editor($id) : !allowed_editor(get_post($id)))||($job['transport']??'')!=='gateway'){$result=new \WP_Error('job','Invalid job.');}
            elseif(in_array($job['status']??'',array('cancelled','completed'),true)){$result=new \WP_Error('terminal',__('This job has ended. Start a new translation only if needed.','nettnaer-language'));}
            elseif($task==='cancel'){$job['status']='cancelled';save_job($key,$job);wp_clear_scheduled_hook('nettla_run_job',array($key));}
            elseif($task==='resume'){$job['status']='queued';$job['message']='';schedule_job($key,$job,3);}
        }finally{worker_unlock($lease);}}
        if($task==='run'&&!is_wp_error($result)){run_job($key);}
    }elseif($task==='save_section'){
        $snapshot=get_transient('nettla_section_edit_'.get_current_user_id().'_'.sanitize_key(wp_unslash($_POST['snapshot']??'')));
        if(!is_array($snapshot)||$snapshot['post_id']!==$id||$snapshot['language']!==$lang||$snapshot['section']!==selected_section()||!allowed_editor(get_post($id))){$result=new \WP_Error('stale',__('Reload the page and confirm your choice.','nettnaer-language'));}
        else{$result=save_section_snapshot($id,$lang,$snapshot['items'],post_text_array('section_text',true,100));}
    }elseif($task==='approve_all'){
        $snapshot=get_transient('nettla_approval_'.get_current_user_id().'_'.sanitize_key(wp_unslash($_POST['snapshot']??'')));
        if(!isset($_POST['trusted'])||!is_array($snapshot)||$snapshot['post_id']!==$id||$snapshot['language']!==$lang){$result=new \WP_Error('review',__('Reload the page and confirm your choice.','nettnaer-language'));}
        else{$result=approve_snapshot($id,$lang,$snapshot['items']);if(!is_wp_error($result)){delete_transient('nettla_approval_'.get_current_user_id().'_'.sanitize_key(wp_unslash($_POST['snapshot'])));}}
    }elseif($task==='approve_page'){
        if(!isset($_POST['reviewed'])){$result=new \WP_Error('review',__('Confirm that you reviewed these drafts.','nettnaer-language'));}
        else{global $wpdb;$items=json_decode(post_scalar('items'),true);
            if(!is_array($items)||count($items)>review_page_size()||array_filter($items,static fn($item)=>!valid_review_item($item))){$result=new \WP_Error('invalid','Invalid selection.');}
            else{foreach($items as $item){$r=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',segment_table(),absint($item['id']??0)));
                if(!$r||$r->post_id!=$id||$r->language!==$lang||$r->locked||$r->translated===''){continue;}
                $saved=save_segment($r->id,$r->translated,true,absint($item['revision']??0),$r->source_hash);if(is_wp_error($saved)){$result=$saved;break;}
            }}
        }
    }else{$result=new \WP_Error('action','Invalid action.');}
    if(is_wp_error($result)){set_transient('nettla_error_'.get_current_user_id(),$result->get_error_message(),60);}
    wp_safe_redirect(admin_url_for(array('post_id'=>$id,'language'=>$lang,'saved'=>is_wp_error($result)?0:1,'section'=>selected_section(),'segment_page'=>max(1,absint($_POST['segment_page']??1)))));exit;
});
function service_quota_ui(){
    if(!current_user_can('manage_options')||!get_option('nettla_service_enabled')){return;}
    $cache='nettla_quota_'.substr(service_fingerprint(),0,24);$q=get_transient($cache);
    if(!is_array($q)){return;}
    if(empty($q['metered'])){return;}
    echo '<div class="notice notice-info inline"><h3>'.esc_html__('Translation allowance','nettnaer-language').'</h3>';
    if(!isset($q['limit'])){echo '<p>'.esc_html__('The subscription allowance is not available yet. Check payment and connection status.','nettnaer-language').'</p></div>';return;}
    echo '<p><strong>'.esc_html(sprintf(
/* translators: %s: total available characters, including extra credits. */
__('%s characters available in total','nettnaer-language'),number_format_i18n($q['available']??$q['included_available']??0))).'</strong></p>';
    echo '<p>'.esc_html(sprintf(
/* translators: %1$s: included allowance; %2$s: used; %3$s: reserved; %4$s: included characters still available. */
__('Included allowance: %1$s · %2$s used · %3$s reserved · %4$s available.','nettnaer-language'),number_format_i18n($q['limit']),number_format_i18n($q['used']),number_format_i18n($q['reserved']),number_format_i18n($q['included_available']??$q['available']))).'</p>';
    echo '<p>'.esc_html(sprintf(
/* translators: %s: allowance end date. */
__('Period ends: %s.','nettnaer-language'),wp_date(get_option('date_format'),$q['ends']))).'</p>';
    if(isset($q['extra_available']))echo '<p>'.esc_html(sprintf(
/* translators: %s: available purchased extra characters. */
__('Purchased extra characters available: %s. Unused extra characters do not expire.','nettnaer-language'),number_format_i18n($q['extra_available']))).'</p>';
    if(($q['percent']??0)>=80){echo '<p><strong>'.esc_html__('80% or more of the included allowance is used or reserved. New translations pause when the allowance is insufficient. Existing translations remain visible.','nettnaer-language').'</strong></p>';}
    echo '<p>'.esc_html__('Only new machine translations use the allowance. Each target language counts separately. Viewing saved translations and manual editing do not use characters.','nettnaer-language').'</p></div>';
}
function automation_settings_ui(){
    if(!current_user_can('manage_options')){return;}
    echo '<details style="margin:1rem 0"><summary>'.esc_html__('NettNær subscription and connection','nettnaer-language').'</summary><p>'.esc_html__('NettNær handles translation providers in the background. Only a customer connection token belongs here. Provider API keys stay with NettNær.','nettnaer-language').'</p>';
    service_quota_ui();privacy_links_ui();
    auto_form('settings');
    echo '<p><label>'.esc_html__('Service address (HTTPS)','nettnaer-language').' <input class="regular-text" type="url" name="endpoint" value="'.esc_attr(service_endpoint()).'" required></label></p>';
    echo '<p><label>'.esc_html__('NettNær connection token','nettnaer-language').' <input type="password" autocomplete="new-password" name="token" value=""></label></p>';
    echo '<p>'.esc_html(service_token()!==''?__('Connection token saved. Leave blank to keep it.','nettnaer-language'):__('No connection token saved yet.','nettnaer-language')).'</p>';
    echo '<p><label><input type="checkbox" name="enabled" '.checked(get_option('nettla_service_enabled',0),1,false).'> '.esc_html__('Enable translation via NettNær and the providers described in the service privacy policy.','nettnaer-language').'</label></p>';
    submit_button(__('Save connection','nettnaer-language'),'secondary');echo '</form>';
    echo '<p>'.esc_html__('When enabled, public page text, page titles, source and target languages, and this site address are sent to NettNær. NettNær forwards text to its configured translation providers. Images, login cookies and complete page HTML are not sent. Automatic translation can include newly published pages and later changes.','nettnaer-language').'</p>';
    echo '<p>'.esc_html__('A paid NettNær subscription is required for new machine translations. Disconnecting here stops new requests from this site and removes its saved token; it does not cancel billing or delete local translations. Already submitted server jobs may finish.','nettnaer-language').'</p>';
    auto_form('disconnect');submit_button(__('Disconnect NettNær service','nettnaer-language'),'secondary');echo '</form>';
    auto_form('languages');submit_button(__('Check connection and available languages','nettnaer-language'),'secondary');echo '</form></details>';
}
function automation_job_ui($id,$lang){
    if(!current_user_can('manage_options')){return;}$pending=pending_segments($id,$lang);$chars=0;foreach($pending as $r){$chars+=character_count($r->original);}
    service_quota_ui();
    echo '<div class="card" style="max-width:100%"><h3>'.esc_html__('Translate missing texts','nettnaer-language').'</h3><p>'.esc_html(sprintf(
/* translators: %1$d: missing text count; %2$d: source character count. */
__('%1$d missing texts · %2$d source characters','nettnaer-language'),count($pending),$chars)).'</p>';
    $job=get_option(job_key($id,$lang));$states=array('queued'=>__('Translating','nettnaer-language'),'completed'=>__('Ready for review','nettnaer-language'),'paused'=>__('Needs attention','nettnaer-language'),'cancelled'=>__('Cancelled','nettnaer-language'));
    if($job){echo '<p>'.esc_html(($states[$job['status']]??__('Needs attention','nettnaer-language')).' · '.$job['done'].' / '.$job['total']).'</p><p>'.esc_html($job['message']).'</p>';
        if(($job['transport']??'')==='gateway'){
            if($job['status']==='queued'){auto_form('run',$id,$lang);submit_button(__('Refresh job status','nettnaer-language'),'secondary');echo '</form>';}
            if($job['status']==='paused'){auto_form('resume',$id,$lang);submit_button(__('Resume job','nettnaer-language'),'secondary');echo '</form>';}
            if(in_array($job['status'],array('queued','paused'),true)){auto_form('cancel',$id,$lang);submit_button(__('Stop receiving this job','nettnaer-language'),'secondary');echo '</form>';}
        }
    }
    auto_form('start',$id,$lang);echo '<label><input type="checkbox" name="consent" required> '.esc_html__('Send these public page texts and the page title through NettNær to generate editable translation drafts under our subscription.','nettnaer-language').'</label>';
    submit_button(__('Translate to selected language','nettnaer-language'),'primary','submit',true,((!get_option('nettla_service_enabled')||service_token()===''||!$pending)?array('disabled'=>true):array()));echo '</form></div>';
}
function automation_approve_page_ui($rows,$id,$lang,$page){
    if(!current_user_can('manage_options')){return;}$items=array();foreach($rows as $r){if(!$r->locked&&$r->translated!==''&&$r->status==='draft'){$items[]=array('id'=>(int)$r->id,'revision'=>(int)$r->revision);}}
    if(!$items){return;}auto_form('approve_page',$id,$lang);editor_field('items',wp_json_encode($items));editor_field('segment_page',$page);
    echo '<label><input type="checkbox" name="reviewed" required> '.esc_html__('I reviewed the translated drafts shown on this page.','nettnaer-language').'</label>';submit_button(__('Approve these drafts','nettnaer-language'),'secondary');echo '</form>';
}

function approve_snapshot($id,$lang,$items){
    global $wpdb;
    if(!current_user_can('manage_options')||!allowed_editor(get_post($id))||!public_post(get_post($id))||!isset(languages()[$lang])||$lang===source_language()){return new \WP_Error('forbidden','Forbidden');}
    $count=0;
    foreach($items as $item){
        $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',segment_table(),absint($item['id']??0)));
        if(!$r||(int)$r->post_id!==$id||$r->language!==$lang||!$r->active||$r->locked||$r->status!=='draft'||trim($r->translated)===''||(int)$r->revision!==(int)$item['revision']||!hash_equals($r->source_hash,$item['hash'])){continue;}
        $saved=save_segment($r->id,$r->translated,true,(int)$item['revision'],$item['hash']);
        if(!is_wp_error($saved)){$count++;}
    }
    return $count;
}
function automation_approve_all_ui($id,$lang){
    if(!current_user_can('manage_options')){return;}global $wpdb;
    $hashes=selected_section_hashes($id);$filter_section=$hashes===null?0:($hashes?1:2);$hashes=$hashes?:[''];
    $rows=$wpdb->get_results($wpdb->prepare("SELECT id,revision,source_hash FROM %i WHERE post_id=%d AND language=%s AND active=1 AND locked=0 AND status='draft' AND TRIM(translated)<>'' AND (%d=0 OR (%d=1 AND source_hash IN (".implode(',',array_fill(0,count($hashes),'%s')).')))',array_merge([segment_table(),$id,$lang,$filter_section,$filter_section],$hashes)));
    if(!$rows){return;}$items=array();foreach($rows as $r){$items[]=array('id'=>(int)$r->id,'revision'=>(int)$r->revision,'hash'=>$r->source_hash);}
    $token=wp_generate_uuid4();set_transient('nettla_approval_'.get_current_user_id().'_'.$token,array('post_id'=>$id,'language'=>$lang,'items'=>$items),HOUR_IN_SECONDS);
    echo '<div class="card" style="max-width:100%;border-left:4px solid #2271b1"><h3>'.esc_html__('Finish without reviewing every text','nettnaer-language').'</h3><p>'.esc_html(sprintf(
/* translators: %1$d: draft count; %2$s: source page/section title; %3$s: target language. */
__('%1$d drafts for %2$s → %3$s, across all result pages.','nettnaer-language'),count($rows),get_the_title($id).(selected_section()!==''?' / '.((get_post_meta($id,'_nettla_section_groups',true)[selected_section()]['label']??selected_section())):''),languages()[$lang])).'</p>';
    auto_form('approve_all',$id,$lang);editor_field('snapshot',$token);
    echo '<label><input type="checkbox" name="trusted" required> '.esc_html__('I trust these translations. Approve and publish all completed drafts for this page and language.','nettnaer-language').'</label>';
    submit_button(__('Approve and publish all drafts','nettnaer-language'),'primary');echo '</form><p>'.esc_html__('Existing approvals stay locked. Missing, changed and newly added texts are excluded.','nettnaer-language').'</p></div>';
}

function save_section_snapshot($id,$lang,$items,$texts){
    global $wpdb;if(!current_user_can('manage_options')||!allowed_editor(get_post($id))||!is_array($texts)){return new \WP_Error('forbidden','Forbidden');}
    foreach($items as $item){$key=(int)$item['id'];if(!isset($texts[$key])||!is_string($texts[$key])){continue;}
        $r=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id=%d',segment_table(),$key));
        if(!$r||(int)$r->post_id!==$id||$r->language!==$lang||!$r->active||(int)$r->revision!==(int)$item['revision']||!hash_equals($r->source_hash,$item['hash'])){return new \WP_Error('stale',__('Another editor changed this text. Reload before saving.','nettnaer-language'));}
        $text=sanitize_textarea_field($texts[$key]);if($text===$r->translated){continue;}if(strlen($text)>100000||($r->status==='approved'&&trim($text)==='')){return new \WP_Error('invalid','Invalid text.');}
        if(!hash_equals(segment_hash($r->kind,$r->original),$r->source_hash)){return new \WP_Error('stale','Source changed.');}
        $ok=$wpdb->update(segment_table(),array('translated'=>$text,'revision'=>(int)$r->revision+1,'updated_by'=>get_current_user_id(),'updated_at'=>current_time('mysql',true)),array('id'=>$key,'revision'=>$item['revision'],'source_hash'=>$item['hash'],'active'=>1));
        if($ok!==1){return new \WP_Error('stale',__('Another editor changed this text. Reload before saving.','nettnaer-language'));}
    }return true;
}
function section_editor_ui($rows,$id,$lang,$page){
    if(selected_section()===''||!current_user_can('manage_options')){return false;}$items=array();foreach($rows as $r){$items[]=array('id'=>(int)$r->id,'revision'=>(int)$r->revision,'hash'=>$r->source_hash);}
    $token=wp_generate_uuid4();set_transient('nettla_section_edit_'.get_current_user_id().'_'.$token,array('post_id'=>$id,'language'=>$lang,'section'=>selected_section(),'items'=>$items),HOUR_IN_SECONDS);
    auto_form('save_section',$id,$lang);editor_field('snapshot',$token);editor_field('segment_page',$page);
    echo '<p>'.esc_html__('Edit the section below and save the changes together. Changes to published texts become public when saved.','nettnaer-language').'</p>';
    foreach($rows as $r){echo '<div class="card" style="max-width:100%"><p><strong>'.esc_html($r->original).'</strong></p><label>'.esc_html__('Translation','nettnaer-language').'<textarea class="large-text" rows="2" name="section_text['.absint($r->id).']">'.esc_textarea($r->translated).'</textarea></label></div>';}
    submit_button(__('Save section changes','nettnaer-language'),'primary');echo '</form>';return true;
}
