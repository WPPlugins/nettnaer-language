<?php
namespace Nettnaer\Language;
defined('ABSPATH') || exit;

function table() { global $wpdb; return $wpdb->prefix . 'nettla_translations'; }
function create_table() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . table() . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        post_id bigint(20) unsigned NOT NULL,
        language varchar(35) NOT NULL,
        source_hash char(64) NOT NULL,
        title text NOT NULL,
        content longtext NOT NULL,
        status varchar(12) NOT NULL DEFAULT 'draft',
        locked tinyint(1) NOT NULL DEFAULT 0,
        updated_by bigint(20) unsigned NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY post_language (post_id,language)
    ) " . $wpdb->get_charset_collate() . ';');
}

function segment_table() { global $wpdb; return $wpdb->prefix . 'nettla_segments'; }
function create_segment_table() {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE ' . segment_table() . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        post_id bigint(20) unsigned NOT NULL,
        language varchar(35) NOT NULL,
        source_hash char(64) NOT NULL,
        kind varchar(64) NOT NULL,
        original longtext NOT NULL,
        translated longtext NOT NULL,
        status varchar(12) NOT NULL DEFAULT 'draft',
        locked tinyint(1) NOT NULL DEFAULT 0,
        revision bigint(20) unsigned NOT NULL DEFAULT 1,
        active tinyint(1) NOT NULL DEFAULT 1,
        updated_by bigint(20) unsigned NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY source_language (post_id,language,source_hash)
    ) " . $wpdb->get_charset_collate() . ';');
}

