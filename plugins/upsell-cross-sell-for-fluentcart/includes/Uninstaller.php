<?php

namespace UpfluentUps;

defined('ABSPATH') || exit;

/**
 * Removes everything the plugin stored. Run by register_uninstall_hook() when
 * the plugin is deleted from the Plugins screen. FluentCart may not be loaded
 * here, and neither is the offer post type.
 *
 * Removes:
 *   1. The fcu_analytics custom table
 *   2. All fcu_offer posts and their postmeta
 *   3. Any leftover transients
 *   4. The plugin's options
 *
 * FluentCart order bumps created by the former Checkout placement are left
 * in FluentCart.
 */
class Uninstaller
{
    public static function run(): void
    {
        global $wpdb;

        // The 1.x plugin (folder fluentcart-upsell) uses the same offers and
        // analytics table. While that copy is installed, deleting this one
        // removes nothing (its own uninstall has the mirror guard).
        if (defined('WP_PLUGIN_DIR') && file_exists(WP_PLUGIN_DIR . '/fluentcart-upsell/fluentcart-upsell.php')) {
            return;
        }

        // 1. Drop the analytics table (the plugin's own; uninstall is where it goes).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own table.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'fcu_analytics'));

        // 2. Delete every fcu_offer post, whatever its status, with its meta.
        //    The post type is not registered here, so it is read by type.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall, runs once.
        $post_ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'fcu_offer'));
        foreach ($post_ids as $post_id) {
            wp_delete_post((int) $post_id, true);
        }

        // 3. Clean up transients (rate-limit keys + loader/offer caches + update
        //    cache). The offers cache is deleted through the API, so a
        //    persistent object cache drops it too; the others by name (where an
        //    object cache holds them they expire within hours).
        delete_transient('fcu_published_offers');
        foreach (['fcu_imp_', 'fcu_rel_', 'fcu_upg_', 'fcu_published_offers', 'fcu_gh_latest_release'] as $prefix) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall; transients with a prefix have no API.
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                '_transient_' . $wpdb->esc_like($prefix) . '%',
                '_transient_timeout_' . $wpdb->esc_like($prefix) . '%'
            ));
        }

        // 4. Delete the stored data version, and the settings saved by the
        //    removed update checker (access token + branch).
        delete_option('fcu_db_version');
        delete_option('fcu_gh_token');
        delete_option('fcu_gh_branch');
    }
}
