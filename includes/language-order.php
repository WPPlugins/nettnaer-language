<?php
namespace Nettnaer\Language;
defined('ABSPATH') || exit;
function language_display_label($code,$label){
    $names=array(
        'cv'=>'Чӑваш чӗлхи (tsjuvasjisk)',
        'fj'=>'Na Vosa Vakaviti (fijiansk)',
        'hsb'=>'hornjoserbšćina (øvresorbisk)',
        'dsb'=>'dolnoserbšćina (nedresorbisk)',
        'mww'=>'Hmong Daw',
        'otq'=>'Hñähñu (querétaro-otomi)',
        'yua'=>'Maaya t’aan (yukatansk maya)',
        'ikt'=>'Inuinnaqtun',
        'iu'=>'ᐃᓄᒃᑎᑐᑦ (inuktitut)',
        'iu-latn'=>'Inuktitut (latinsk skrift)',
        'lzh'=>'文言文 (klassisk kinesisk)',
        'run'=>'Kirundi',
        'ty'=>'Reo Tahiti (tahitisk)',
        'awa'=>'अवधी (awadhi)',
        'ba'=>'Башҡортса (basjkirsk)',
        'bo'=>'བོད་སྐད་ (tibetansk)',
        'brx'=>'बड़ो (bodo)',
        'ce'=>'Нохчийн мотт (tsjetsjensk)',
        'dz'=>'རྫོང་ཁ (dzongkha)',
        'hne'=>'छत्तीसगढ़ी (chhattisgarhi)',
        'kha'=>'Khasi',
        'ks'=>'کٲشُر (kasjmiri)',
        'mag'=>'मगही (magahi)',
        'sat'=>'ᱥᱟᱱᱛᱟᱲᱤ (santali)',
        'tlh-latn'=>'tlhIngan Hol (klingonsk, latin)',
        'tlh-piqd'=>'Klingonsk (pIqaD)',
        'kmr'=>'Kurmancî (nordkurdisk)',
        'ku'=>'کوردی (sentralkurdisk)',
    );
    return $names[$code]??$label;
}
function ordered_languages() {
    $langs=languages(); $mode=get_option('nettla_language_sort','alphabetical');
    $ranks=(array)get_option('nettla_language_ranks',array());
    $pins=(array)get_option('nettla_language_pins',array());
    $collator=class_exists('Collator') ? new \Collator(get_locale()) : null;
    uksort($langs,function($a,$b)use($langs,$mode,$ranks,$pins,$collator){
        $pa=($a===source_language())?0:(in_array($a,$pins,true)?1:2);
        $pb=($b===source_language())?0:(in_array($b,$pins,true)?1:2);
        if($pa!==$pb)return $pa<=>$pb;
        if($mode==='custom'||$pa===1){$d=($ranks[$a]??9999)<=>($ranks[$b]??9999);if($d)return $d;}
        $d=$collator?$collator->compare($langs[$a],$langs[$b]):strnatcasecmp(remove_accents($langs[$a]),remove_accents($langs[$b]));
        return $d?:strcmp($a,$b);
    });return $langs;
}
function language_order_ui(){
    if(!current_user_can('manage_options'))return;
    $mode=get_option('nettla_language_sort','alphabetical');$ranks=(array)get_option('nettla_language_ranks',array());$pins=(array)get_option('nettla_language_pins',array());
    echo '<details style="margin:1rem 0"><summary>'.esc_html__('Language switcher order','nettnaer-language').'</summary><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
    editor_field('action','nettla_language_order');wp_nonce_field('nettla_language_order');
    echo '<p><label>'.esc_html__('Sorting','nettnaer-language').' <select name="sort">';
    foreach(['alphabetical'=>__('Alphabetical','nettnaer-language'),'custom'=>__('Custom','nettnaer-language'),'popular'=>__('Most used in this browser','nettnaer-language')] as $key=>$label)echo '<option value="'.esc_attr($key).'" '.selected($mode,$key,false).'>'.esc_html($label).'</option>';
    echo '</select></label></p><p>'.esc_html__('The source language is shown first. Pin priority languages at the top. Lower numbers appear first in custom sorting and among pinned languages. Usage sorting requires the visitor to choose device storage. Without that choice, the normal order remains. The choice lasts 30 days and can be withdrawn in the switcher.','nettnaer-language').'</p><div style="max-height:280px;overflow:auto"><table class="widefat"><thead><tr>';
    foreach([__('Language','nettnaer-language'),__('Order','nettnaer-language'),__('Pin to top','nettnaer-language')] as $label)echo '<th>'.esc_html($label).'</th>';
    echo '</tr></thead><tbody>';
    foreach(ordered_languages() as $code=>$label){
        if($code===source_language())continue;
        /* translators: %s: language display name. */
        $order_label=sprintf(__('Order %s','nettnaer-language'),$label);
        /* translators: %s: language display name. */
        $pin_label=sprintf(__('Pin %s to top','nettnaer-language'),$label);
        echo '<tr><td>'.esc_html($label).' ('.esc_html($code).')</td><td><input aria-label="'.esc_attr($order_label).'" type="number" min="1" max="9999" name="ranks['.esc_attr($code).']" value="'.esc_attr($ranks[$code]??100).'" style="width:85px"></td><td><input aria-label="'.esc_attr($pin_label).'" type="checkbox" name="pins[]" value="'.esc_attr($code).'" '.checked(in_array($code,$pins,true),true,false).'></td></tr>';
    }
    echo '</tbody></table></div>';submit_button(__('Save language order','nettnaer-language'));echo '</form></details>';
}
add_action('admin_post_nettla_language_order',function(){
    if(!current_user_can('manage_options'))wp_die(esc_html__('Access denied', 'nettnaer-language'));check_admin_referer('nettla_language_order');validate_post_checks();
    $mode=isset($_POST['sort'])&&is_string($_POST['sort'])?sanitize_key($_POST['sort']):'alphabetical';if(!in_array($mode,array('alphabetical','custom','popular'),true))$mode='alphabetical';
    $ranks=array();$pins=array();$posted=post_text_array('ranks',false,500);$pinned=post_text_array('pins',false,500);
    foreach(languages() as $code=>$label){$ranks[$code]=isset($posted[$code])&&is_scalar($posted[$code])?max(1,min(9999,(int)$posted[$code])):100;if(in_array($code,$pinned,true))$pins[]=$code;}
    update_option('nettla_language_sort',$mode,false);update_option('nettla_language_ranks',$ranks,false);update_option('nettla_language_pins',$pins,false);
    wp_safe_redirect(admin_url('admin.php?page=nettla-language&order_saved=1'));exit;
});
add_action('wp_enqueue_scripts',function(){
    $pins=(array)get_option('nettla_language_pins',array());$pins[]=source_language();
    wp_enqueue_script('nettla-language-memory',plugins_url('assets/language-memory.js',dirname(__FILE__)),array(),VERSION,true);
    wp_add_inline_script('nettla-language-memory','window.nnlLanguageMemoryConfig='.wp_json_encode(array(
        'pins'=>array_values($pins),
        'label'=>__('Remember language usage on this device for 30 days (optional). Uncheck to delete.', 'nettnaer-language'),
    )).';','before');
});
