<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @link: https://www.acato.nl
 * @since 2018.1
 *
 * @package WP_Rest_Cache_Plugin
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove the problem log of the current site: its table and its scheduled cleanup.
 *
 * @return void
 */
function wp_rest_cache_uninstall_log() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( $wpdb->prefix . 'wrc_log' ) . '`' );
	wp_unschedule_hook( 'wp_rest_cache_cleanup_log' );
}

$wp_rest_cache_log_options = [ 'wp_rest_cache_log_enabled', 'wp_rest_cache_log_retention', 'wp_rest_cache_log_cleanup_frequency' ];

if ( is_multisite() ) {
	foreach ( get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) as $wp_rest_cache_site_id ) {
		switch_to_blog( (int) $wp_rest_cache_site_id );
		wp_rest_cache_uninstall_log();
		restore_current_blog();
	}
	foreach ( $wp_rest_cache_log_options as $wp_rest_cache_option ) {
		delete_site_option( $wp_rest_cache_option );
	}
} else {
	wp_rest_cache_uninstall_log();
	foreach ( $wp_rest_cache_log_options as $wp_rest_cache_option ) {
		delete_option( $wp_rest_cache_option );
	}
}
