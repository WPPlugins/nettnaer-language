<?php
namespace Nettnaer\Language;
defined('ABSPATH') || exit;

function worker_lock($name='nettla_worker_lock') {
    global $wpdb;$value=array('token'=>wp_generate_uuid4(),'expires'=>time()+90);
    if(add_option($name,$value,'',false)){return $value;}$old=get_option($name);
    if(is_array($old)&&($old['expires']??0)<time()){
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name=%s AND option_value=%s",$wpdb->options,$name,maybe_serialize($old)));wp_cache_delete($name,'options');
        if(add_option($name,$value,'',false)){return $value;}
    }return false;
}
function worker_unlock($value,$name='nettla_worker_lock'){global $wpdb;$wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name=%s AND option_value=%s",$wpdb->options,$name,maybe_serialize($value)));wp_cache_delete($name,'options');}

/** The old workers use these same leases, so their in-flight writes finish before we move data. */
function upgrade_plugin_prefix() {
    if (get_option('nettla_prefix_schema') === '1') {
        return true;
    }

    $migration = worker_lock('nettla_prefix_lock');
    if (!$migration) {
        return false;
    }
    try {
        if (get_option('nettla_prefix_schema') === '1') {
            return true;
        }
        $auto = worker_lock('nnl_auto_lock');
        if (!$auto) {
            return false;
        }
        try {
            $worker = worker_lock('nnl_worker_lock');
            if (!$worker) {
                return false;
            }
            try {
                if (!move_prefix_tables() || !move_prefix_options() || !move_prefix_post_meta() || !move_prefix_cron()) {
                    return false;
                }
                // Also restore queued jobs whose old scheduled event was missing.
                update_option('nettla_restore_jobs', 1, false);
                return update_option('nettla_prefix_schema', '1', false);
            } finally {
                worker_unlock($worker, 'nnl_worker_lock');
            }
        } finally {
            worker_unlock($auto, 'nnl_auto_lock');
        }
    } finally {
        worker_unlock($migration, 'nettla_prefix_lock');
    }
}

function move_prefix_tables() {
    global $wpdb;
    $tables = $wpdb->get_col('SHOW TABLES');
    if ($wpdb->last_error) {
        return false;
    }
    foreach (['translations', 'segments'] as $suffix) {
        $from = $wpdb->prefix . 'nnl_' . $suffix;
        $to = $wpdb->prefix . 'nettla_' . $suffix;
        if (!in_array($from, $tables, true)) {
            continue;
        }
        // WordPress's SQLite adapter may leave ALTER TABLE RENAME as a no-op.
        if (!in_array($to, $tables, true)) {
            $renamed = $wpdb->query($wpdb->prepare('ALTER TABLE %i RENAME TO %i', $from, $to));
            if ($renamed !== false && !in_array($from, $wpdb->get_col('SHOW TABLES'), true) && !$wpdb->last_error) {
                continue;
            }
        }
        if ('segments' === $suffix) {
            create_segment_table();
        } else {
            create_table();
        }
        $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $from));
        $target_columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $to));
        if (!$columns || array_diff($columns, $target_columns)) {
            return false;
        }
        $identifiers = implode(', ', array_map(static fn($column) => $wpdb->prepare('%i', $column), $columns));
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Each interpolated column identifier was already escaped with %i.
        $copied = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i ($identifiers) SELECT $identifiers FROM %i",
            $to,
            $from
        ));
        if ($copied === false) {
            return false;
        }

        // Compare complete rows before dropping the old table. Retries can reuse copied rows.
        $matches = implode(' AND ', array_map(
            static fn($column) => $wpdb->prepare('old_rows.%i = new_rows.%i', $column, $column),
            $columns
        ));
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The comparison is built only from literals and identifiers escaped with %i.
        $missing = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i AS old_rows LEFT JOIN %i AS new_rows ON $matches WHERE new_rows.id IS NULL",
            $from,
            $to
        ));
        if ((string) $missing !== '0' || false === $wpdb->query($wpdb->prepare('DROP TABLE %i', $from))) {
            return false;
        }
    }
    return true;
}

function move_prefix_options() {
    global $wpdb;
    $settings = [
        'schema', 'segment_schema', 'position', 'languages', 'source', 'auto_switcher',
        'auto_cursor', 'auto_error', 'auto_last_run', 'auto_owner', 'auto_publish',
        'autopilot_enabled', 'language_pins', 'language_ranks', 'language_sort',
        'connection_health', 'quota_health', 'service_enabled', 'service_endpoint',
        'service_languages', 'service_links', 'service_secret', 'restore_jobs',
        'deepl_secret', 'deepl_languages',
    ];
    $names = $wpdb->get_col($wpdb->prepare(
        'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_id',
        $wpdb->options,
        $wpdb->esc_like('nnl_') . '%'
    ));
    if ($wpdb->last_error) {
        return false;
    }
    foreach ($names as $name) {
        $suffix = substr($name, 4);
        if (!in_array($suffix, $settings, true) && !preg_match('/^(?:job_[0-9]+_[a-z0-9_-]+|auto_page_[0-9]+)$/D', $suffix)) {
            continue;
        }
        $value = get_option($name, null);
        $new_name = 'nettla_' . $suffix;
        // If a previous attempt copied the value, finish removing its old copy.
        if (!add_option($new_name, $value, '', false) && get_option($new_name, null) !== $value) {
            return false;
        }
        if (!delete_option($name) && get_option($name, null) !== null) {
            return false;
        }
    }
    return true;
}

function move_prefix_post_meta() {
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
        'SELECT meta_id, post_id, meta_key FROM %i WHERE meta_key = %s OR meta_key LIKE %s',
        $wpdb->postmeta,
        '_nnl_section_groups',
        $wpdb->esc_like('_nnl_auto_scan_') . '%'
    ));
    if ($wpdb->last_error) {
        return false;
    }
    foreach ($rows as $row) {
        $updated = $wpdb->update(
            $wpdb->postmeta,
            ['meta_key' => '_nettla_' . substr($row->meta_key, 5)],
            ['meta_id' => (int) $row->meta_id, 'meta_key' => $row->meta_key],
            ['%s'],
            ['%d', '%s']
        );
        if ($updated === false) {
            return false;
        }
        wp_cache_delete((int) $row->post_id, 'post_meta');
    }
    return true;
}

function move_prefix_cron() {
    $hooks = ['nnl_run_job', 'nnl_delete_post_data', 'nnl_privacy_cleanup', 'nnl_autopilot_tick', 'nnl_autopilot_refresh'];
    foreach ((array) get_option('cron', []) as $timestamp => $events) {
        if (!is_numeric($timestamp) || !is_array($events)) {
            continue;
        }
        foreach (array_intersect_key($events, array_flip($hooks)) as $hook => $scheduled) {
            $new_hook = 'nettla_' . substr($hook, 4);
            foreach ($scheduled as $event) {
                $args = $event['args'];
                $new_args = $args;
                if ($hook === 'nnl_run_job' && isset($args[0]) && is_string($args[0]) && str_starts_with($args[0], 'nnl_job_')) {
                    $new_args[0] = 'nettla_' . substr($args[0], 4);
                }
                if (!wp_get_scheduled_event($new_hook, $new_args, (int) $timestamp)) {
                    $schedule = $event['schedule'] === 'nnl_minute' ? 'nettla_minute' : $event['schedule'];
                    $ok = $schedule
                        ? wp_schedule_event((int) $timestamp, $schedule, $new_hook, $new_args)
                        : wp_schedule_single_event((int) $timestamp, $new_hook, $new_args);
                    if (!$ok) {
                        return false;
                    }
                }
                if (!wp_unschedule_event((int) $timestamp, $hook, $args)) {
                    return false;
                }
            }
        }
    }
    return true;
}
