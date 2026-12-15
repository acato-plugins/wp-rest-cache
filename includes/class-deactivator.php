<?php
/**
 * Fired during plugin deactivation
 *
 * @link: https://www.acato.nl
 * @since 2018.1
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Includes
 */

namespace WP_Rest_Cache_Plugin\Includes;

use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

/**
 * Fired during plugin deactivation.
 *
 * This class defines all code necessary to run during the plugin's deactivation.
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Includes
 * @author:    Richard Korthuis - Acato <richardkorthuis@acato.nl>
 */
class Deactivator {

	/**
	 * The cron hooks the plugin schedules on each site.
	 *
	 * @var string[]
	 */
	const CRON_HOOKS = [
		'wp_rest_cache_purge_stale_caches',
		'wp_rest_cache_regenerate_cron',
		'wp_rest_cache_cleanup_deleted_caches',
	];

	/**
	 * Deactivate the plugin. Clear cache and delete Must-Use plugin.
	 *
	 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
	 *
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				[
					'fields' => 'ids',
					'number' => 0,
				]
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::deactivate_site();
				restore_current_blog();
			}
		} else {
			self::deactivate_site();
		}

		if ( file_exists( WPMU_PLUGIN_DIR . '/wp-rest-cache.php' ) && ! self::is_active_on_another_site( $network_wide ) ) {
			wp_delete_file( WPMU_PLUGIN_DIR . '/wp-rest-cache.php' );
		}
	}

	/**
	 * Clear the caches and scheduled events of the current site.
	 *
	 * @return void
	 */
	private static function deactivate_site() {
		$caching = Caching\Caching::get_instance();
		// A site of a network may never have been visited since the plugin was activated, then it has no tables.
		if ( ! is_multisite() || $caching->tables_exist() ) {
			$caching->clear_caches( true );
		}
		Caching\Credential_Skips::get_instance()->reset();
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		// Scheduled with the cleanup frequency as its argument, which wp_clear_scheduled_hook() would need.
		wp_unschedule_hook( Problem_Log::CRON_HOOK );
	}

	/**
	 * Check whether the plugin stays active on another site of the network, which still needs the Must-Use plugin.
	 *
	 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
	 *
	 * @return bool True if the plugin is active on another site.
	 */
	private static function is_active_on_another_site( $network_wide ) {
		if ( ! is_multisite() ) {
			return false;
		}

		// The default location, or wherever this copy is actually installed (for example a folder with another name).
		$basenames = array_unique( [ 'wp-rest-cache/wp-rest-cache.php', plugin_basename( dirname( __DIR__ ) . '/wp-rest-cache.php' ) ] );

		$current_blog_id = get_current_blog_id();
		$site_ids        = get_sites(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		);
		foreach ( $site_ids as $site_id ) {
			if ( $current_blog_id === (int) $site_id ) {
				continue;
			}
			switch_to_blog( (int) $site_id );
			// Only the site's own active plugins: while the plugin is deactivated for the network, it is still listed
			// as active for the network.
			$active = (bool) array_intersect( $basenames, (array) get_option( 'active_plugins', [] ) );
			restore_current_blog();
			if ( $active ) {
				return true;
			}
		}

		// Deactivated on one site only: it may still be active for the network.
		return ! $network_wide && (bool) array_filter( $basenames, 'is_plugin_active_for_network' );
	}
}
