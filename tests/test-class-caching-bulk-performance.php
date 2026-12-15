<?php
/**
 * Tests that bulk deletes, cleanups, repeated flushes, relation inserts and the admin status check use a bounded
 * number of queries.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\Caching\Caching;

/**
 * @covers \WP_Rest_Cache_Plugin\Includes\Caching\Caching
 */
class Test_Caching_Bulk_Performance extends Caching_Test_Case {

	/** @var string[] */
	private $queries = [];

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

	private function seed_caches( $number, $overrides = [] ) {
		$ids = [];
		for ( $i = 0; $i < $number; $i++ ) {
			$key   = md5( "bulk-{$i}-" . wp_generate_uuid4() );
			$id    = $this->insert_cache( array_merge( [ 'cache_key' => $key ], $overrides ) );
			$ids[] = $id;
			$this->insert_relation( $id, $i, 'post' );
			set_transient( Caching::get_instance()->transient_key( $key ), [ 'data' => [] ], HOUR_IN_SECONDS );
		}

		return $ids;
	}

	private function count_rows( $table ) {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}{$table}`" );
	}

	public function test_clear_caches_with_force_deletes_everything_in_a_few_queries() {
		$this->seed_caches( 50 );
		$this->capture_queries();

		$this->assertTrue( Caching::get_instance()->clear_caches( true ) );

		$this->assertLessThan( 10, count( $this->queries ) );
		$this->assertSame( 0, $this->count_rows( 'wrc_caches' ) );
		$this->assertSame( 0, $this->count_rows( 'wrc_relations' ) );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wp\\_rest\\_cache\\_%'" ) );
	}

	public function test_clear_caches_without_force_keeps_the_rows_as_flushed_and_cleaned() {
		$ids = $this->seed_caches( 3 );

		Caching::get_instance()->clear_caches( false );

		foreach ( $ids as $id ) {
			$this->assertExpired( $id );
			$this->assertSame( '1', $this->column_value( $id, 'cleaned' ) );
		}
		$this->assertSame( 0, $this->count_rows( 'wrc_relations' ) );
	}

	public function test_clear_caches_returns_false_without_caches() {
		$this->assertFalse( Caching::get_instance()->clear_caches( true ) );
	}

	public function test_cleanup_handles_a_batch_in_a_few_queries() {
		$deleted = $this->seed_caches(
			30,
			[
				'expiration' => date_i18n( 'Y-m-d H:i:s', 1 ),
				'deleted'    => 1,
			]
		);
		$flushed = $this->seed_caches( 20, [ 'expiration' => date_i18n( 'Y-m-d H:i:s', 1 ) ] );
		$this->capture_queries();

		Caching::get_instance()->cleanup_deleted_caches();

		$this->assertLessThan( 12, count( $this->queries ) );
		$this->assertNull( $this->column_value( $deleted[0], 'cache_id' ) );
		$this->assertSame( '1', $this->column_value( $flushed[0], 'cleaned' ) );
		$this->assertSame( 0, $this->count_rows( 'wrc_relations' ) );
	}

	public function test_flushing_an_already_flushed_cache_writes_nothing() {
		$ids = $this->seed_caches( 1 );

		$this->assertSame( 1, Caching::get_instance()->delete_related_caches( 0, 'post' ) );
		$this->assertSame( 0, Caching::get_instance()->delete_related_caches( 0, 'post' ) );
		$this->assertExpired( $ids[0] );
	}

	public function test_deleting_an_already_flushed_cache_still_marks_it_deleted() {
		$ids = $this->seed_caches( 1 );
		Caching::get_instance()->delete_related_caches( 0, 'post' );

		Caching::get_instance()->delete_related_caches( 0, 'post', false, true );

		$this->assertSame( '1', $this->column_value( $ids[0], 'deleted' ) );
	}

	public function test_object_type_flush_of_already_flushed_caches_writes_nothing() {
		$this->insert_cache( [ 'object_type' => 'post', 'is_single' => 0 ] );

		$this->assertSame( 1, Caching::get_instance()->delete_object_type_caches( 'post' ) );
		$this->assertSame( 0, Caching::get_instance()->delete_object_type_caches( 'post' ) );
		$this->assertSame( 1, Caching::get_instance()->delete_object_type_caches( 'post', true ), 'Deleting still marks the flushed cache as deleted' );
	}

	public function test_term_ancestors_are_found_level_by_level() {
		$grandparent = self::factory()->category->create();
		$parent      = self::factory()->category->create( [ 'parent' => $grandparent ] );
		$child       = self::factory()->category->create( [ 'parent' => $parent ] );
		self::factory()->category->create( [ 'parent' => $grandparent ] );

		$ancestors = $this->invoke_private( Caching::get_instance(), 'get_all_term_ancestors', [ [ $child ], 'category' ] );

		sort( $ancestors );
		$expected = [ $grandparent, $parent ];
		sort( $expected );
		$this->assertSame( $expected, $ancestors );
	}

	public function test_relations_of_a_cache_are_inserted_in_one_query_and_each_fires_the_action() {
		$posts = [];
		for ( $i = 1; $i <= 20; $i++ ) {
			$posts[] = [
				'id'   => $i,
				'type' => 'post',
				'slug' => "post-{$i}",
			];
		}
		$fired = 0;
		add_action(
			'wp_rest_cache/insert_cache_relation',
			function () use ( &$fired ) {
				++$fired;
			}
		);
		$this->capture_queries();

		Caching::get_instance()->set_cache( 'relations-key', [ 'data' => $posts, 'headers' => [] ], 'endpoint', '/wp-json/wp/v2/posts' );

		global $wpdb;
		$inserts = preg_grep( "/INTO `{$wpdb->prefix}wrc_relations`/", $this->queries );
		$this->assertCount( 1, $inserts );
		$this->assertSame( 20, $fired );
		$this->assertSame( 20, $this->count_rows( 'wrc_relations' ) );
	}

	public function test_admin_list_marks_a_cache_with_an_expired_transient_as_inactive() {
		$active  = $this->insert_cache( [ 'cache_key' => 'active-key' ] );
		$expired = $this->insert_cache( [ 'cache_key' => 'expired-key' ] );
		set_transient( Caching::get_instance()->transient_key( 'active-key' ), [ 'data' => [] ], HOUR_IN_SECONDS );
		set_transient( Caching::get_instance()->transient_key( 'expired-key' ), [ 'data' => [] ], HOUR_IN_SECONDS );
		update_option( '_transient_timeout_' . Caching::get_instance()->transient_key( 'expired-key' ), time() - 10 );

		$rows = Caching::get_instance()->get_api_data( 'endpoint', 10, 1 );

		$status = [];
		foreach ( $rows as $row ) {
			$status[ (int) $row['cache_id'] ] = $row['is_active'];
		}
		$this->assertTrue( $status[ $active ] );
		$this->assertFalse( $status[ $expired ] );
	}
}
