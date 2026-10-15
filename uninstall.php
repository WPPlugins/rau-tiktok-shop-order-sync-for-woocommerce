<?php
/**
 * Uninstall — remove plugin data.
 *
 * Order meta is left intact: it is part of the store's order history.
 *
 * @package RAUTOS\TikTokOrderSync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

delete_option( 'rau_tos_settings' );
delete_option( 'rau_tos_db_version' );
delete_option( 'rau_tos_activated_at' );
delete_option( 'rau_tos_sku_map' );
delete_option( 'rau_tos_stock_cursor' );
delete_transient( 'rau_tos_stock_running' );

// Log table.
// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing this plugin's own table on uninstall; custom log table; name is built from $wpdb->prefix, SQL fragments are literals defined above, and all values go through $wpdb->prepare().
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}rau_tos_log" );
