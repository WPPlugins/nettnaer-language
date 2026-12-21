<?php
namespace Nettnaer\Language;
defined('ABSPATH')||exit;
/** PHP request-only cache: never writes translation text to a persistent cache/backend. */
function dictionary_request_cache($key=null,$value=null,$store=false){
    static $entries=[];
    if($key===null){$entries=[];return null;}
    if($store){$entries[$key]=$value;return $value;}
    return $entries[$key]??null;
}
/** Invalidate on all writes to either translation table, including external wpdb callers. */
add_filter('query',function($sql){
    $statement=preg_replace('~\A(?:\s+|/\*.*?\*/|--[^\r\n]*(?:\r?\n|$)|\#[^\r\n]*(?:\r?\n|$))+~s','',$sql);
    if(preg_match('/^(?:COMMIT|ROLLBACK|BEGIN|START\s+TRANSACTION|SAVEPOINT|RELEASE\s+SAVEPOINT)\b/i',$statement))dictionary_request_cache();
    if(preg_match('/^(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|CREATE|TRUNCATE)\b/i',$statement)
        && (stripos($sql,segment_table())!==false||stripos($sql,table())!==false))dictionary_request_cache();
    return $sql;
});
