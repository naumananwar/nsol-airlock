<?php
/**
 * Removes Airlock data when the plugin is deleted.
 *
 * Content changes Airlock applied stay on the site; only Airlock's own records go.
 *
 * @package Airlock
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

require_once ABSPATH . 'wp-admin/includes/user.php';

// Delete only users Airlock created: login prefix + marker meta, never by raw id.
$airlock_users = get_users(
	array(
		'meta_key'   => '_airlock_agent', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		'fields'     => array( 'ID', 'user_login' ),
	)
);
foreach ( $airlock_users as $airlock_user ) {
	if ( (int) $airlock_user->ID > 0 && str_starts_with( $airlock_user->user_login, 'airlock-agent-' ) ) {
		wp_delete_user( (int) $airlock_user->ID );
	}
}

foreach ( array( 'agents', 'changesets', 'items', 'audit' ) as $airlock_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'airlock_' . $airlock_table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
}

delete_option( 'airlock_settings' );
delete_option( 'airlock_secret' );
delete_option( 'airlock_db_version' );
delete_post_meta_by_key( '_airlock_changeset' );
remove_role( 'airlock_agent' );
wp_clear_scheduled_hook( 'airlock_daily' );
