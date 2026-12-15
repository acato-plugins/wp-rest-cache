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

// The plugin isn't loaded during uninstall: load its classes, so the names below come from one place.
require_once __DIR__ . '/includes/class-autoloader.php';
spl_autoload_register( [ '\WP_Rest_Cache_Plugin\Includes\Autoloader', 'autoload' ] );

// Remove the problem log: its table and scheduled cleanup on every site, and its settings.
if ( is_multisite() ) {
	foreach ( get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	) as $wp_rest_cache_site_id ) {
		switch_to_blog( (int) $wp_rest_cache_site_id );
		\WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log::uninstall_site();
		restore_current_blog();
	}
} else {
	\WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log::uninstall_site();
}
\WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log::uninstall_settings();
