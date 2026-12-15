<?php
/**
 * Tests for the cost of a cache hit: one query that checks and counts the hit without a persistent object cache, hits
 * counted in the object cache and written in batches with one, autoloaded options and no table check outside the
 * admin.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\API\Endpoint_Api;
use WP_Rest_Cache_Plugin\Includes\Caching\Caching;
use WP_Rest_Cache_Plugin\Includes\Caching\Hit_Counter;

/**
 * @covers \WP_Rest_Cache_Plugin\Includes\Caching\Caching::get_cache
 * @covers \WP_Rest_Cache_Plugin\Includes\Caching\Hit_Counter
 */
class Test_Cache_Hit_Path extends Caching_Test_Case {

	/** @var string[] Queries captured by the query filter. */
	private $queries = [];

	public function tear_down() {
		wp_clear_scheduled_hook( Hit_Counter::CRON_HOOK );
		delete_option( Hit_Counter::WRITTEN_OPTION );
		parent::tear_down();
	}

	private function capture_queries() {
		$this->queries = [];
		add_filter(
			'query',
			function ( $query ) {
				$this->queries[] = $query;
				return $query;
			}
		);
	}

	private function queries_on_caches_table() {
		global $wpdb;
		return array_values(
			array_filter(
				$this->queries,
				function ( $query ) use ( $wpdb ) {
					return false !== strpos( $query, "{$wpdb->prefix}wrc_caches" );
				}
			)
		);
	}

	private function seed( $cache_key, $expiration = self::FAR_FUTURE ) {
		$cache_id = $this->insert_cache(
			[
				'cache_key'  => $cache_key,
				'expiration' => $expiration,
			]
		);
		set_transient( Caching::get_instance()->transient_key( $cache_key ), [ 'data' => [ 'id' => 1 ] ], HOUR_IN_SECONDS );

		return $cache_id;
	}

	public function test_a_hit_without_object_cache_uses_one_query_on_the_caches_table() {
		$cache_id = $this->seed( 'hit-key' );
		$this->capture_queries();

		$cache = Caching::get_instance()->get_cache( 'hit-key' );

		$this->assertSame( [ 'data' => [ 'id' => 1 ] ], $cache );
		$this->assertCount( 1, $this->queries_on_caches_table() );
		$this->assertStringStartsWith( 'UPDATE', ltrim( $this->queries_on_caches_table()[0] ) );
		$this->assertSame( '1', $this->column_value( $cache_id, 'cache_hits' ) );
	}

	public function test_a_flushed_cache_is_no_hit_and_not_counted() {
		$cache_id = $this->seed( 'flushed-key', date_i18n( 'Y-m-d H:i:s', 1 ) );

		$this->assertFalse( Caching::get_instance()->get_cache( 'flushed-key' ) );
		$this->assertSame( '0', $this->column_value( $cache_id, 'cache_hits' ) );
	}

	public function test_a_transient_without_a_row_is_no_hit() {
		set_transient( Caching::get_instance()->transient_key( 'orphan-key' ), [ 'data' => [] ], HOUR_IN_SECONDS );

		$this->assertFalse( Caching::get_instance()->get_cache( 'orphan-key' ) );
	}

	public function test_without_hit_recording_a_flushed_cache_is_still_no_hit() {
		update_option( 'wp_rest_cache_hit_recording', 0 );
		$this->seed( 'flushed-key', date_i18n( 'Y-m-d H:i:s', 1 ) );

		$this->assertFalse( Caching::get_instance()->get_cache( 'flushed-key' ) );
	}

	public function test_with_object_cache_a_hit_is_counted_there_without_a_write() {
		add_filter( 'wp_rest_cache/count_hits_in_object_cache', '__return_true' );
		$cache_id = $this->seed( 'oc-key' );
		$this->capture_queries();

		$this->assertNotFalse( Caching::get_instance()->get_cache( 'oc-key' ) );
		$this->assertNotFalse( Caching::get_instance()->get_cache( 'oc-key' ) );

		foreach ( $this->queries_on_caches_table() as $query ) {
			$this->assertStringStartsWith( 'SELECT', ltrim( $query ) );
		}
		$this->assertSame( '0', $this->column_value( $cache_id, 'cache_hits' ) );

		$period = (int) floor( time() / Hit_Counter::BUCKET_SECONDS );
		$this->assertSame( 2, (int) wp_cache_get( "hits:{$period}:oc-key", Hit_Counter::GROUP ) );
		$this->assertSame( 1, (int) wp_cache_get( "length:{$period}", Hit_Counter::GROUP ) );
		$this->assertSame( 'oc-key', wp_cache_get( "key:{$period}:1", Hit_Counter::GROUP ) );
		$this->assertNotFalse( wp_next_scheduled( Hit_Counter::CRON_HOOK ) );
	}

	public function test_write_adds_the_counted_hits_of_finished_periods_to_the_table() {
		$first  = $this->insert_cache( [ 'cache_key' => 'first', 'cache_hits' => 10 ] );
		$second = $this->insert_cache( [ 'cache_key' => 'second' ] );
		$period = (int) floor( time() / Hit_Counter::BUCKET_SECONDS ) - 1;
		wp_cache_set( "length:{$period}", 2, Hit_Counter::GROUP );
		wp_cache_set( "key:{$period}:1", 'first', Hit_Counter::GROUP );
		wp_cache_set( "key:{$period}:2", 'second', Hit_Counter::GROUP );
		wp_cache_set( "hits:{$period}:first", 5, Hit_Counter::GROUP );
		wp_cache_set( "hits:{$period}:second", 3, Hit_Counter::GROUP );

		Hit_Counter::get_instance()->write();

		$this->assertSame( '15', $this->column_value( $first, 'cache_hits' ) );
		$this->assertSame( '3', $this->column_value( $second, 'cache_hits' ) );
		$this->assertFalse( wp_cache_get( "hits:{$period}:first", Hit_Counter::GROUP ) );
		$this->assertFalse( wp_cache_get( "length:{$period}", Hit_Counter::GROUP ) );

		// A second run doesn't write the same period again.
		wp_cache_set( "length:{$period}", 1, Hit_Counter::GROUP );
		wp_cache_set( "key:{$period}:1", 'first', Hit_Counter::GROUP );
		wp_cache_set( "hits:{$period}:first", 5, Hit_Counter::GROUP );
		Hit_Counter::get_instance()->write();
		$this->assertSame( '15', $this->column_value( $first, 'cache_hits' ) );
	}

	public function test_options_read_for_every_request_are_switched_to_autoload_once() {
		global $wpdb;
		update_option( 'wp_rest_cache_allowed_endpoints', [ 'wp/v2' => [ 'posts' ] ], false );
		update_option( 'wp_rest_cache_rest_prefix', 'wp-json', false );
		delete_option( 'wp_rest_cache_autoload_options_version' );
		delete_option( 'wp_rest_cache_global_cacheable_request_headers' );

		( new Endpoint_Api() )->save_options();

		$autoload = $wpdb->get_col(
			"SELECT autoload FROM {$wpdb->options} WHERE option_name IN ( 'wp_rest_cache_allowed_endpoints', 'wp_rest_cache_rest_prefix', 'wp_rest_cache_global_cacheable_request_headers' )"
		);
		$this->assertCount( 3, $autoload );
		foreach ( $autoload as $value ) {
			$this->assertContains( $value, wp_autoload_values_to_autoload() );
		}
	}

	public function test_the_tables_are_not_checked_on_the_front_end() {
		update_option( 'wp_rest_cache_database_version', Caching::DB_VERSION );
		$this->capture_queries();

		Caching::get_instance()->update_database_structure();

		$this->assertSame( [], preg_grep( '/^\s*SHOW TABLES/i', $this->queries ) );
	}

	public function test_the_tables_are_checked_on_admin_pages() {
		update_option( 'wp_rest_cache_database_version', Caching::DB_VERSION );
		set_current_screen( 'dashboard' );
		$this->capture_queries();

		Caching::get_instance()->update_database_structure();

		set_current_screen( 'front' );
		$this->assertNotEmpty( preg_grep( '/^\s*SHOW TABLES/i', $this->queries ) );
	}
}
