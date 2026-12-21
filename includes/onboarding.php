<?php
namespace Nettnaer\Language;
defined('ABSPATH')||exit;
function onboarding_site(){return rtrim(home_url('/'),'/');}
add_action('rest_api_init',function(){register_rest_route('nettnaer-language/v1','/ownership/(?P<proof>[a-f0-9]{64})',[
    'methods'=>'GET','permission_callback'=>'__return_true','callback'=>function($r){
        $proof=$r['proof'];$record=get_transient('nettla_ownership_'.hash('sha256',$proof));
        if(!$record||!user_can((int)$record['user'],'manage_options')){return new \WP_Error('not_found','Not found',['status'=>404]);}
        $site=onboarding_site();$response=new \WP_REST_Response(['site'=>$site,'proof'=>hash('sha256',$proof.':'.$site)]);$response->header('Cache-Control','no-store');return $response;
    },
]);});
function onboarding_connect($code,$endpoint,$consent){
    if(!current_user_can('manage_options')||!$consent){return new \WP_Error('forbidden',__('Approve this connection as an administrator.', 'nettnaer-language'));}
    $endpoint=sanitize_service_endpoint($endpoint);
    if(!is_string($code)||!preg_match('/^[a-f0-9]{64}$/D',$code)||$endpoint===''||!is_ssl()){return new \WP_Error('invalid',__('Check the connection code and secure service address.', 'nettnaer-language'));}
    $pending=get_transient('nettla_activation_'.get_current_user_id());$hash=hash('sha256',$code);
    $proof=is_array($pending)&&hash_equals($pending['code_hash'],$hash)?$pending['proof']:bin2hex(random_bytes(32));
    set_transient('nettla_activation_'.get_current_user_id(),['code_hash'=>$hash,'proof'=>$proof],600);
    set_transient('nettla_ownership_'.hash('sha256',$proof),['user'=>get_current_user_id()],600);
    $body=wp_json_encode(['code'=>$code,'site'=>onboarding_site(),'proof'=>$proof,'proof_url'=>rest_url('nettnaer-language/v1/ownership/'.$proof)]);
    $response=wp_safe_remote_post($endpoint,['timeout'=>30,'redirection'=>0,'limit_response_size'=>8192,'headers'=>['Content-Type'=>'application/json','X-NNL-Action'=>'activate'],'body'=>$body]);
    if(is_wp_error($response)){return new \WP_Error('activation',__('The connection could not be completed. Try the same code again.', 'nettnaer-language'));}
    $r=json_decode(wp_remote_retrieve_body($response),true);
    if(wp_remote_retrieve_response_code($response)!==200||!is_array($r)||($r['site']??'')!==onboarding_site()||sanitize_service_endpoint($r['endpoint']??'')===''||strtolower((string)wp_parse_url($r['endpoint'],PHP_URL_HOST))!==strtolower((string)wp_parse_url($endpoint,PHP_URL_HOST))){
        $errors=['site_verification_failed'=>__('The service could not verify this website. Check that it is publicly accessible over HTTPS.', 'nettnaer-language'),'billing_site_limit'=>__('This subscription has reached its website limit.', 'nettnaer-language'),'billing_payment_required'=>__('The subscription is not paid or active.', 'nettnaer-language'),'activation_invalid'=>__('The code has expired or has already been used. Get a new code from your account.', 'nettnaer-language')];
        return new \WP_Error('activation',$errors[$r['error']??'']??__('The connection could not be completed. Try the same code again.', 'nettnaer-language'));
    }
    $stored=store_service_token($r['token']??'',$r['endpoint']);if(is_wp_error($stored)){return $stored;}
    update_option('nettla_service_endpoint',$r['endpoint'],false);update_option('nettla_service_enabled',1,false);delete_option('nettla_service_languages');
    delete_transient('nettla_activation_'.get_current_user_id());delete_transient('nettla_ownership_'.hash('sha256',$proof));return true;
}
add_action('admin_post_nettla_connect_subscription',function(){
    if(!current_user_can('manage_options')){wp_die('Forbidden','',['response'=>403]);}check_admin_referer('nettla_connect_subscription');validate_post_checks();
    $r=onboarding_connect(trim(post_scalar('code',128)),sanitize_service_endpoint(post_scalar('endpoint',1200)),isset($_POST['consent']));
    set_transient('nettla_connection_result_'.get_current_user_id(),is_wp_error($r)?$r->get_error_message():__('The website is connected to your subscription. The key has been saved.', 'nettnaer-language'),60);
    wp_safe_redirect(admin_url_for());exit;
});
function onboarding_ui(){
    if(!current_user_can('manage_options')){return;}$message=get_transient('nettla_connection_result_'.get_current_user_id());
    if($message){echo '<p role="status">'.esc_html($message).'</p>';delete_transient('nettla_connection_result_'.get_current_user_id());}
    $account_url=customer_account_url();
    $account_parts=is_string($account_url)?wp_parse_url($account_url):false;
    $account_valid=is_array($account_parts)&&($account_parts['scheme']??'')==='https'&&!empty($account_parts['host'])&&!isset($account_parts['user'])&&!isset($account_parts['pass']);
    echo '<details id="nnl-connect"><summary>'.esc_html__('Connect subscription','nettnaer-language').'</summary>';
    if($account_valid){
        echo '<p><a class="button button-primary" href="'.esc_url($account_url).'" target="_blank" rel="noopener noreferrer">'.esc_html__('Open my NettNær account','nettnaer-language').' <span aria-hidden="true">↗</span></a></p><p>'.esc_html__('Get a connection code from your account and paste it below. Your account opens in a new tab. The key is saved automatically after website verification.','nettnaer-language').'</p>';
    }else{echo '<p>'.esc_html__('Get a connection code from your NettNær account. The key is saved automatically after website verification.','nettnaer-language').'</p>';}
    privacy_links_ui();
    $override = defined('NETTLA_ONBOARDING_URL') ? NETTLA_ONBOARDING_URL : (defined('NNL_ONBOARDING_URL') ? NNL_ONBOARDING_URL : null);
    $endpoint=is_string($override)?$override:'https://konto.xn--nettnr-tua.no/nnl-service/onboarding.php';
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('nettla_connect_subscription');
    editor_field('action','nettla_connect_subscription');
    echo '<p><label>'.esc_html__('Service address','nettnaer-language').' <input type="url" name="endpoint" required value="'.esc_attr($endpoint).'"></label></p>';
    echo '<p><label>'.esc_html__('Connection code','nettnaer-language').' <input type="password" autocomplete="off" name="code" required size="45"></label></p>';
    echo '<p><label><input type="checkbox" name="consent" required> '.esc_html__('I want to connect this website to my subscription and enable translation through NettNær. Public page text may be sent to the service and its translation providers.','nettnaer-language').'</label></p>';
    echo '<button class="button button-primary" type="submit">'.esc_html__('Connect subscription','nettnaer-language').'</button></form></details>';
}
