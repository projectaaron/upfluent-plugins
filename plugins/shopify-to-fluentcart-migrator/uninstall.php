<?php
/**
 * Removes the migrator's own data. Imported FluentCart products are left alone.
 */
defined('WP_UNINSTALL_PLUGIN') || exit;

function s2fc_uninstall_site() {
    global $wpdb;

    // Per-user sessions and image transients.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $names = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 's2fc\\_session\\_%' OR option_name LIKE 's2fc\\_flash\\_%'");
    foreach ((array) $names as $name) {
        delete_option($name);
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $transients = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_s2fc\\_%'");
    foreach ((array) $transients as $name) {
        delete_transient(substr($name, strlen('_transient_')));
    }

    $upload = wp_upload_dir();
    $dir    = trailingslashit($upload['basedir']) . 's2fc-migrator';
    if (is_dir($dir)) {
        // PHP itself writes the uploads folder, so the direct driver is the
        // right one whatever FS_METHOD is set to.
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        (new WP_Filesystem_Direct(null))->delete($dir, true);
    }
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $s2fc_site_id) {
        switch_to_blog($s2fc_site_id);
        s2fc_uninstall_site();
        restore_current_blog();
    }
} else {
    s2fc_uninstall_site();
}
