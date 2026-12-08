<?php
/**
 * Fired when the plugin is uninstalled (deleted) from WordPress.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Remove scheduled cleanup event.
wp_clear_scheduled_hook( 'zcei_daily_cleanup' );

// Remove plugin options.
delete_option( 'zcei_settings' );
delete_option( 'zcei_connection' );
delete_option( 'zcei_db_version' );
delete_option( 'zcei_cache_gen' );

// Remove plugin transients.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_zcei_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_zcei_' ) . '%'
	)
);

// Drop the activity log table.
$zcei_table = $wpdb->prefix . 'zcei_log';
$wpdb->query( "DROP TABLE IF EXISTS {$zcei_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
