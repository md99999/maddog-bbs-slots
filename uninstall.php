<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * The scheduled job is always removed. The game's tables and options are removed only if
 * "Delete all data" is ticked under Maddog BBS Slots -> Settings; otherwise they are kept so the
 * game can be reinstalled with its players, scores and Hall of Fame intact.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

wp_clear_scheduled_hook('mdbbs_daily_maintenance');
wp_clear_scheduled_hook('wpbbs_daily_maintenance'); // its name before the rename to Maddog BBS Slots
delete_transient('mdbbs_git_reachable');

$mdbbs_settings = get_option('mdbbs_settings', []);
if (!is_array($mdbbs_settings) || empty($mdbbs_settings['delete_data_on_uninstall'])) return;

global $wpdb;
foreach (['players', 'state', 'jackpots', 'records', 'monthly', 'news', 'admin_log'] as $mdbbs_table) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- installing, migrating or removing the plugin's own tables.
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'mdbbs_' . $mdbbs_table));
}
foreach (['mdbbs_settings', 'mdbbs_db_version', 'mdbbs_page_ids', 'mdbbs_nav_post_id', 'mdbbs_last_daily', 'mdbbs_daily_log', 'mdbbs_migrated_from_wpbbs', 'mdbbs_migration_lock', 'mdbbs_migration_error'] as $mdbbs_option) {
    delete_option($mdbbs_option);
}
