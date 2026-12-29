<?php
/**
 * Uninstall handler for Simple Multi Redirects.
 *
 * Cleans up the custom redirects table, plugin options, and cached transients
 * when the plugin is deleted from the WordPress admin.
 *
 * @package Simple_Multi_Redirects
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$smr_table_name = $wpdb->prefix . 'smr_redirects';
$wpdb->query( "DROP TABLE IF EXISTS {$smr_table_name}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange

delete_option( 'smr_db_version' );
delete_transient( 'smr_active_redirects' );
