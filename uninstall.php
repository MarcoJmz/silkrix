<?php
/**
 * Removes every table, option and transient the plugin created.
 *
 * Post content and revisions are never touched.
 *
 * @package Silkrix
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

wp_clear_scheduled_hook( 'silkrix_scheduled_scan' );
wp_clear_scheduled_hook( 'silkrix_scan_step' );
wp_clear_scheduled_hook( 'silkrix_cleanup_history' );

foreach ( array( 'links', 'instances', 'actions' ) as $silkrix_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping the plugin's own tables on uninstall.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'silkrix_' . $silkrix_table ) );
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing the plugin's own options and transients.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( 'silkrix_' ) . '%',
		$wpdb->esc_like( '_transient_silkrix_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_silkrix_' ) . '%'
	)
);

wp_cache_flush();
