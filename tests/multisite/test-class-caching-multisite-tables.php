<?php
/**
 * Multisite-only tests: the caching class uses the tables of the site that is switched to, and network-wide
 * actions reach every site.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Admin\Admin;
use WP_Rest_Cache_Plugin\Includes\Caching\Caching;
use WP_Rest_Cache_Plugin\Includes\Deactivator;

/**
 * @covers \WP_Rest_Cache_Plugin\Includes\Caching\Caching
 * @covers \WP_Rest_Cache_Plugin\Includes\Deactivator
 * @group multisite
 */
class Test_Caching_Multisite_Tables extends Caching_Test_Case {

	public function set_up() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite-only test — run via `composer test-multisite`.' );
		}
		parent::set_up();
	}

	/** @var string[] Real tables created by a test, dropped in tear_down. */
	private $created_tables = [];

	public function tear_down() {
		global $wpdb;
		foreach ( $this->created_tables as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		}
		if ( file_exists( WPMU_PLUGIN_DIR . '/wp-rest-cache.php' ) ) {
			unlink( WPMU_PLUGIN_DIR . '/wp-rest-cache.php' );
		}
		parent::tear_down();
	}

	/**
	 * Create a site with the plugin tables.
	 *
	 * @return int The site ID.
	 */
	private function create_site_with_tables() {
		global $wpdb;

		$site_id = self::factory()->blog->create();

		// The test framework creates TEMPORARY tables, which SHOW TABLES (used by tables_exist()) doesn't list. Create
		// real ones, as on a real network.
		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );
		switch_to_blog( $site_id );
		Caching::get_instance()->update_database_structure();
		$this->created_tables[] = $wpdb->prefix . Caching::TABLE_CACHES;
		$this->created_tables[] = $wpdb->prefix . Caching::TABLE_RELATIONS;
		$this->assertTrue( Caching::get_instance()->tables_exist(), 'Precondition: the site has real tables' );
		restore_current_blog();

		return $site_id;
	}

	/**
	 * Insert a cache with a relation into the tables of a site.
	 *
	 * @param int    $site_id     The site ID.
	 * @param int    $object_id   The related object ID.
	 * @param string $object_type The related object type.
	 * @param string $request_uri The request URI.
	 *
	 * @return int The cache ID.
	 */
	private function insert_site_cache( $site_id, $object_id, $object_type, $request_uri = '/wp-json/wp/v2/posts/1' ) {
		switch_to_blog( $site_id );
		$cache_id = $this->insert_cache( [ 'request_uri' => $request_uri ] );
		$this->insert_relation( $cache_id, $object_id, $object_type );
		restore_current_blog();

		return $cache_id;
	}

	private function site_column_value( $site_id, $cache_id, $column ) {
		switch_to_blog( $site_id );
		$value = $this->column_value( $cache_id, $column );
		restore_current_blog();

		return $value;
	}

	public function test_a_flush_after_switch_to_blog_uses_the_tables_of_that_site() {
		$main_site  = get_current_blog_id();
		$other_site = $this->create_site_with_tables();
		$main_cache = $this->insert_site_cache( $main_site, 7, 'post' );
		$site_cache = $this->insert_site_cache( $other_site, 7, 'post' );

		switch_to_blog( $other_site );
		Caching::get_instance()->delete_related_caches( 7, 'post' );
		restore_current_blog();

		$this->assertSame( 1, strtotime( $this->site_column_value( $other_site, $site_cache, 'expiration' ) ), 'The cache of the switched to site should be flushed' );
		$this->assertSame( self::FAR_FUTURE, $this->site_column_value( $main_site, $main_cache, 'expiration' ), 'The cache of the main site should be untouched' );
	}

	public function test_network_wide_wordfence_activation_flushes_the_users_caches_of_every_site() {
		$other_site = $this->create_site_with_tables();
		$site_cache = $this->insert_site_cache( $other_site, 1, 'user', '/wp-json/wp/v2/users/1' );
		// A site without tables (never visited since the plugin was activated) is skipped without database errors.
		self::factory()->blog->create();

		global $wpdb;
		$errors = $wpdb->last_error;
		( new Admin( 'wp-rest-cache', '2026.4.6' ) )->activated_plugin( 'wordfence/wordfence.php', true );

		$this->assertSame( $errors, $wpdb->last_error );
		$this->assertSame( 1, strtotime( $this->site_column_value( $other_site, $site_cache, 'expiration' ) ) );
	}

	public function test_network_deactivation_clears_every_site() {
		$other_site = $this->create_site_with_tables();
		$site_cache = $this->insert_site_cache( $other_site, 7, 'post' );
		switch_to_blog( $other_site );
		wp_schedule_event( time(), 'hourly', 'wp_rest_cache_regenerate_cron' );
		restore_current_blog();

		Deactivator::deactivate( true );

		$this->assertNull( $this->site_column_value( $other_site, $site_cache, 'cache_id' ), 'The caches of the other site should be deleted' );
		switch_to_blog( $other_site );
		$this->assertFalse( wp_next_scheduled( 'wp_rest_cache_regenerate_cron' ) );
		restore_current_blog();
	}

	public function test_network_deactivation_removes_the_mu_plugin_while_still_listed_as_network_active() {
		self::factory()->blog->create();
		// During deactivation core still lists the plugin as active for the network.
		update_site_option( 'active_sitewide_plugins', [ 'wp-rest-cache/wp-rest-cache.php' => time() ] );
		if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
			mkdir( WPMU_PLUGIN_DIR, 0777, true );
		}
		file_put_contents( WPMU_PLUGIN_DIR . '/wp-rest-cache.php', "<?php\n" );

		Deactivator::deactivate( true );

		update_site_option( 'active_sitewide_plugins', [] );
		$this->assertFileDoesNotExist( WPMU_PLUGIN_DIR . '/wp-rest-cache.php' );
	}

	public function test_deactivation_on_one_site_keeps_the_mu_plugin_when_network_active() {
		update_site_option( 'active_sitewide_plugins', [ 'wp-rest-cache/wp-rest-cache.php' => time() ] );
		if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
			mkdir( WPMU_PLUGIN_DIR, 0777, true );
		}
		file_put_contents( WPMU_PLUGIN_DIR . '/wp-rest-cache.php', "<?php\n" );

		Deactivator::deactivate( false );

		update_site_option( 'active_sitewide_plugins', [] );
		$this->assertFileExists( WPMU_PLUGIN_DIR . '/wp-rest-cache.php' );
	}
}
