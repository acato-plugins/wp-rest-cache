<?php
/**
 * Tests for smaller fixes: the cleanup no longer recurses with immediate deletion, the 2019.4.0 upgrade removes every
 * item cache, a timeout of 0 with Memcache never expires, and the admin search handles an ampersand.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\Caching\Caching;

/**
 * @covers \WP_Rest_Cache_Plugin\Includes\Caching\Caching
 */
class Test_Caching_Low_Fixes extends Caching_Test_Case {

	const CRON_HOOK = 'wp_rest_cache_cleanup_deleted_caches';

	public function tear_down() {
		unset( $_GET['s'], $_POST['s'] );
		wp_clear_scheduled_hook( self::CRON_HOOK );
		parent::tear_down();
	}

	private function flushed() {
		return date_i18n( 'Y-m-d H:i:s', 1 );
	}

	public function test_immediate_cleanup_handles_one_batch_and_schedules_the_rest() {
		add_filter( 'wp_rest_cache/delete_caches_immediately', '__return_true' );
		add_filter(
			'wp_rest_cache/max_cleanup_caches',
			function () {
				return 2;
			}
		);
		for ( $i = 0; $i < 5; $i++ ) {
			$this->insert_cache(
				[
					'expiration' => $this->flushed(),
					'deleted'    => 1,
				]
			);
		}
		$runs = 0;
		add_action(
			'wp_rest_cache/deleted_caches',
			function () use ( &$runs ) {
				++$runs;
			}
		);

		$this->invoke_private( Caching::get_instance(), 'schedule_cleanup', [] );

		$this->assertSame( 1, $runs, 'Only one batch runs in the request' );
		$this->assertNotFalse( wp_next_scheduled( self::CRON_HOOK ), 'The rest continues through the cron' );
	}

	public function test_upgrade_2019_4_0_deletes_every_item_cache() {
		for ( $i = 0; $i < 250; $i++ ) {
			$this->insert_cache( [ 'cache_type' => 'item' ] );
		}
		$endpoint = $this->insert_cache( [ 'cache_type' => 'endpoint' ] );

		$this->invoke_private( Caching::get_instance(), 'upgrade_2019_4_0', [] );

		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}wrc_caches` WHERE cache_type = 'item'" ) );
		$this->assertNotNull( $this->column_value( $endpoint, 'cache_id' ) );
	}

	public function test_timeout_of_zero_with_memcache_stays_zero() {
		update_option( 'wp_rest_cache_memcache_used', '1' );
		update_option( 'wp_rest_cache_timeout', 0 );

		$this->assertSame( 0, Caching::get_instance()->get_timeout() );
	}

	public function test_timeout_with_memcache_is_still_absolute() {
		update_option( 'wp_rest_cache_memcache_used', '1' );
		update_option( 'wp_rest_cache_timeout', 1 );
		update_option( 'wp_rest_cache_timeout_interval', 60 );

		$this->assertGreaterThan( time(), Caching::get_instance()->get_timeout() );
	}

	public function test_admin_search_matches_an_ampersand() {
		$this->insert_cache( [ 'request_uri' => '/wp-json/wp/v2/posts?a=1&b=2' ] );
		$this->insert_cache( [ 'request_uri' => '/wp-json/wp/v2/pages' ] );
		$_GET['s'] = 'a=1&b=2';

		$this->assertSame( 1, (int) Caching::get_instance()->get_record_count( 'endpoint' ) );
	}
}
