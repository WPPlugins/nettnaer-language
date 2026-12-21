<?php
namespace Nettnaer\Language;
defined('ABSPATH')||exit;
/** Read only: callers must authorize and verify their action nonce before mutations.
 * Exact tokens, URLs and JSON are validated by their consumer, not transformed here.
 */
function post_scalar($key,$limit=100000){
    // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- This read-only boundary enforces scalar/size limits; each caller verifies its action nonce and then validates or sanitizes the exact value for its purpose.
    $value=isset($_POST[$key])&&is_string($_POST[$key])?wp_unslash($_POST[$key]):'';
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only shape/size rejection, after the caller's nonce check; no state change occurs here.
    if(isset($_POST[$key])&&(!is_string($_POST[$key])||strlen($value)>$limit))wp_die(esc_html__('Invalid form data.','nettnaer-language'),'', ['response'=>400]);
    return $value;
}
/** Only flat string maps/lists are accepted. Keys are subsequently selected by valid language/segment IDs. */
function post_text_array($key,$multiline=false,$limit=1000){
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only parser used after action authorization and nonce verification.
    if(!isset($_POST[$key]))return [];
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Shape check only; action authorization and nonce are checked by the caller.
    if(!is_array($_POST[$key])||count($_POST[$key])>$limit)wp_die(esc_html__('Invalid form data.','nettnaer-language'),'', ['response'=>400]);
    // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact array shape and string elements are checked here; each value is sanitized below, and callers bind keys to authorized language/segment IDs.
    $input=wp_unslash($_POST[$key]);$out=[];
    foreach($input as $name=>$value){if(!is_string($value)||strlen($value)>($multiline?100000:1000))wp_die(esc_html__('Invalid form data.','nettnaer-language'),'', ['response'=>400]); $out[$name]=$multiline?sanitize_textarea_field($value):sanitize_text_field($value);}
    return $out;
}
/** Background jobs must never inherit a visitor's section selector. Returns previous mode. */
function ignore_section_selection($set=null){static $ignore=false;$previous=$ignore;if(is_bool($set))$ignore=$set;return $previous;}
/** Checkboxes are validated as a group before any action mutates settings. */
function validate_post_checks(){
    foreach(['consent','enabled','publish','approve','auto_switcher','trusted','reviewed','acknowledged'] as $key){
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called immediately after the owning action's nonce check; this only validates shape/value.
        if(isset($_POST[$key])&&!in_array(post_scalar($key,5),['1','on'],true))wp_die(esc_html__('Invalid form data.','nettnaer-language'),'', ['response'=>400]);
    }
    foreach(['post_id','segment_id','revision','segment_page'] as $key){
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only numeric shape validation after the owning handler's nonce check.
        if(isset($_POST[$key])&&!preg_match('/^[0-9]{1,20}$/D',post_scalar($key,20)))wp_die(esc_html__('Invalid form data.','nettnaer-language'),'', ['response'=>400]);
    }
}
function valid_review_item($item){
    if(!is_array($item)||!isset($item['id'],$item['revision']))return false;
    foreach(['id','revision'] as $key){if((!is_int($item[$key])&&!is_string($item[$key]))||!preg_match('/^[0-9]{1,20}$/D',(string)$item[$key])||(int)$item[$key]<1)return false;}
    return true;
}
