<?php
/**
 * Tests for the lock that makes sure only one request at a time runs the database upgrade.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\Caching\Caching;

/**
 * @covers \WP_Rest_Cache_Plugin\Includes\Caching\Caching::update_database_structure
 */
class Test_Caching_Upgrade_Lock extends Caching_Test_Case {

	/**
	 * Remove the lock and restore the current database version, so other tests start from a clean state.
	 */
	public function tear_down() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, [ 'option_name' => Caching::UPGRADE_LOCK_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'wp_rest_cache_database_version', Caching::DB_VERSION, false );
		parent::tear_down();
	}

	/**
	 * An up-to-date database neither takes the lock nor runs an upgrade.
	 */
	public function test_does_nothing_when_the_database_is_up_to_date() {
		update_option( 'wp_rest_cache_database_version', Caching::DB_VERSION, false );
		$cache_id = $this->insert_cache();

		Caching::get_instance()->update_database_structure();

		$this->assertNull( $this->lock_value() );
		$this->assertNotExpired( $cache_id );
	}

	/**
	 * While another request holds a fresh lock, this request skips the upgrade and leaves the lock alone.
	 */
	public function test_skips_the_upgrade_while_another_request_holds_the_lock() {
		update_option( 'wp_rest_cache_database_version', '2026.1.0', false );
		$this->insert_lock( time() );
		$cache_id = $this->insert_cache();

		Caching::get_instance()->update_database_structure();

		$this->assertSame( '2026.1.0', $this->database_version() );
		$this->assertNotExpired( $cache_id, 'The 2026.4.0 upgrade should not have run' );
		$this->assertNotNull( $this->lock_value(), 'The lock of the other request should be left alone' );
	}

	/**
	 * A lock older than the timeout is taken over and the upgrade runs.
	 */
	public function test_takes_over_a_stale_lock() {
		update_option( 'wp_rest_cache_database_version', '2026.1.0', false );
		$this->insert_lock( time() - Caching::UPGRADE_LOCK_TIMEOUT - 1 );

		Caching::get_instance()->update_database_structure();

		$this->assertSame( Caching::DB_VERSION, $this->database_version() );
		$this->assertNull( $this->lock_value() );
	}

	/**
	 * The lock is released once the upgrade has finished.
	 */
	public function test_releases_the_lock_after_the_upgrade() {
		update_option( 'wp_rest_cache_database_version', '2026.1.0', false );

		Caching::get_instance()->update_database_structure();

		$this->assertSame( Caching::DB_VERSION, $this->database_version() );
		$this->assertNull( $this->lock_value() );
	}

	/**
	 * The version is re-read from the database after acquiring the lock, so a stale cached version doesn't rerun upgrades.
	 */
	public function test_does_not_repeat_an_upgrade_another_request_just_finished() {
		global $wpdb;

		// This request read the old version (cached), but another request finished the upgrade in the meantime.
		update_option( 'wp_rest_cache_database_version', '2026.1.0', false );
		$wpdb->update( $wpdb->options, [ 'option_value' => Caching::DB_VERSION ], [ 'option_name' => 'wp_rest_cache_database_version' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '2026.1.0', get_option( 'wp_rest_cache_database_version' ), 'Precondition: the option is cached' );

		$cache_id = $this->insert_cache();

		Caching::get_instance()->update_database_structure();

		$this->assertNotExpired( $cache_id, 'The 2026.4.0 upgrade should not have run twice' );
		$this->assertNull( $this->lock_value() );
		$this->assertFalse( wp_cache_get( 'wp_rest_cache_database_version', 'options' ), 'The stale cached version should be removed' );
	}

	/**
	 * An upgrade that dies half-way through the flush doesn't store the new version and leaves its lock behind, so the
	 * request after the lock has gone stale runs it again and finishes it.
	 */
	public function test_an_upgrade_that_dies_half_way_is_retried() {
		global $wpdb;

		update_option( 'wp_rest_cache_database_version', '2026.4.3', false );
		add_filter( 'wp_rest_cache/flush_chunk_size', fn() => 1 );
		$ids = [ $this->insert_cache(), $this->insert_cache(), $this->insert_cache() ];

		// The request dies at the second flush chunk.
		$chunks = 0;
		$die    = function ( $query ) use ( &$chunks, $wpdb ) {
			if ( 0 === strpos( ltrim( $query ), "UPDATE `{$wpdb->prefix}wrc_caches`" ) && 2 === ++$chunks ) {
				throw new RuntimeException( 'The request died.' );
			}
			return $query;
		};
		add_filter( 'query', $die );
		try {
			Caching::get_instance()->update_database_structure();
			$this->fail( 'The upgrade should have died.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'The request died.', $e->getMessage() );
		}
		remove_filter( 'query', $die );

		$this->assertSame( '2026.4.3', $this->database_version(), 'The version should not be stored before the upgrade finished' );
		$this->assertNotExpired( $ids[2], 'Precondition: the flush stopped half-way' );
		$this->assertNotNull( $this->lock_value(), 'The lock of the request that died should be left behind' );

		$this->age_lock();
		Caching::get_instance()->update_database_structure();

		$this->assertSame( Caching::DB_VERSION, $this->database_version() );
		foreach ( $ids as $id ) {
			$this->assertExpired( $id );
		}
		$this->assertNull( $this->lock_value() );
	}

	/**
	 * Data provider: database versions whose upgrade ends with a flush of all caches, one for each flush.
	 *
	 * @return array<string,array<int,string>>
	 */
	public function provide_versions_with_a_flush() {
		return [
			'the 2026.4.0 flush (from 2026.1.0)' => [ '2026.1.0' ],
			'the 2026.4.3 flush (from 2026.4.0)' => [ '2026.4.0' ],
			'the 2026.4.5 flush (from 2026.4.3)' => [ '2026.4.3' ],
		];
	}

	/**
	 * A flush that fails doesn't store the version and keeps the lock, so the following requests don't run the failing
	 * upgrade again. Once the lock has gone stale, the upgrade is retried.
	 *
	 * @dataProvider provide_versions_with_a_flush
	 *
	 * @param string $version The database version before the upgrade.
	 */
	public function test_a_failing_flush_is_retried_only_after_the_lock_timeout( $version ) {
		global $wpdb;

		update_option( 'wp_rest_cache_database_version', $version, false );
		$cache_id = $this->insert_cache();

		$flushes = 0;
		$fail    = function ( $query ) use ( &$flushes, $wpdb ) {
			if ( 0 === strpos( ltrim( $query ), "UPDATE `{$wpdb->prefix}wrc_caches`" ) ) {
				++$flushes;
				return "SELECT * FROM `{$wpdb->prefix}wrc_no_such_table`";
			}
			return $query;
		};
		add_filter( 'query', $fail );
		$suppress = $wpdb->suppress_errors( true );

		Caching::get_instance()->update_database_structure();

		$this->assertSame( 1, $flushes, 'Precondition: the flush ran and failed' );
		$this->assertSame( $version, $this->database_version(), 'A failed upgrade should not store the version' );
		$lock = $this->lock_value();
		$this->assertNotNull( $lock, 'The lock should be kept after a failure' );

		// The next request leaves the upgrade alone while the lock is fresh.
		Caching::get_instance()->update_database_structure();

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $fail );

		$this->assertSame( 1, $flushes, 'The failing upgrade should not run again before the lock timeout' );
		$this->assertSame( $lock, $this->lock_value() );

		$this->age_lock();
		Caching::get_instance()->update_database_structure();

		$this->assertSame( Caching::DB_VERSION, $this->database_version() );
		$this->assertExpired( $cache_id );
		$this->assertNull( $this->lock_value() );
	}

	/**
	 * A lock with an empty value doesn't block the upgrade forever: it counts as stale and is taken over.
	 */
	public function test_takes_over_a_lock_with_an_empty_value() {
		update_option( 'wp_rest_cache_database_version', '2026.4.5', false );
		$this->insert_lock( '' );

		Caching::get_instance()->update_database_structure();

		$this->assertSame( Caching::DB_VERSION, $this->database_version() );
		$this->assertNull( $this->lock_value() );
	}

	/**
	 * When another request takes over the lock during the upgrade, this request stops, doesn't store the version and
	 * leaves the lock of the other request alone.
	 */
	public function test_stops_when_another_request_takes_over_the_lock() {
		global $wpdb;

		update_option( 'wp_rest_cache_database_version', '2026.4.3', false );
		$cache_id = $this->insert_cache();

		// Another request takes over the lock right before the flush starts.
		add_filter(
			'wp_rest_cache/flush_chunk_size',
			function ( $chunk_size ) use ( $wpdb ) {
				$wpdb->update( $wpdb->options, [ 'option_value' => 'other request' ], [ 'option_name' => Caching::UPGRADE_LOCK_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return $chunk_size;
			}
		);

		Caching::get_instance()->update_database_structure();

		$this->assertSame( '2026.4.3', $this->database_version() );
		$this->assertNotExpired( $cache_id, 'The flush should stop once the lock is lost' );
		$this->assertSame( 'other request', $this->lock_value(), 'The lock of the other request should be left alone' );
	}

	/**
	 * Releasing the lock doesn't delete a lock another request took over.
	 */
	public function test_release_leaves_a_lock_of_another_request_alone() {
		global $wpdb;

		$caching = Caching::get_instance();
		$this->assertTrue( $this->invoke_private( $caching, 'acquire_upgrade_lock', [] ) );
		$wpdb->update( $wpdb->options, [ 'option_value' => 'other request' ], [ 'option_name' => Caching::UPGRADE_LOCK_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->invoke_private( $caching, 'release_upgrade_lock', [] );

		$this->assertSame( 'other request', $this->lock_value() );
	}

	/**
	 * Refreshing the lock keeps it, also within the same second, and fails once another request has taken it over.
	 */
	public function test_refresh_keeps_the_lock_until_another_request_takes_it_over() {
		global $wpdb;

		$caching = Caching::get_instance();
		$this->assertTrue( $this->invoke_private( $caching, 'acquire_upgrade_lock', [] ) );
		$this->assertTrue( $this->invoke_private( $caching, 'refresh_upgrade_lock', [] ) );
		$this->assertTrue( $this->invoke_private( $caching, 'refresh_upgrade_lock', [] ) );

		$wpdb->update( $wpdb->options, [ 'option_value' => 'other request' ], [ 'option_name' => Caching::UPGRADE_LOCK_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertFalse( $this->invoke_private( $caching, 'refresh_upgrade_lock', [] ) );
		$this->assertSame( 'other request', $this->lock_value() );
	}

	/**
	 * The upgrade adds the `stale_caches` index to the caches table.
	 */
	public function test_adds_the_stale_caches_index() {
		global $wpdb;

		update_option( 'wp_rest_cache_database_version', '2026.1.0', false );

		Caching::get_instance()->update_database_structure();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$index = $wpdb->get_results( "SHOW KEYS FROM `{$wpdb->prefix}wrc_caches` WHERE Key_name = 'stale_caches'", ARRAY_A );
		$this->assertSame( [ 'expiration', 'cleaned', 'deleted' ], array_column( $index, 'Column_name' ) );
	}

	/**
	 * Insert the upgrade lock as if another request holds it.
	 *
	 * @param int|string $time The time the lock was taken, or any other lock value.
	 *
	 * @return void
	 */
	private function insert_lock( $time ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->options,
			[
				'option_name'  => Caching::UPGRADE_LOCK_OPTION,
				'option_value' => (string) $time,
				'autoload'     => 'no',
			]
		);
	}

	/**
	 * Make the current lock older than the timeout, as if it was taken long ago.
	 *
	 * @return void
	 */
	private function age_lock() {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->options,
			[ 'option_value' => ( time() - Caching::UPGRADE_LOCK_TIMEOUT - 1 ) . '|aged' ],
			[ 'option_name' => Caching::UPGRADE_LOCK_OPTION ]
		);
	}

	/**
	 * Get the lock value straight from the database.
	 *
	 * @return string|null The time the lock was taken, or null if there is no lock.
	 */
	private function lock_value() {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Caching::UPGRADE_LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Get the database version straight from the database, bypassing the option cache.
	 *
	 * @return string|null The database version.
	 */
	private function database_version() {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'wp_rest_cache_database_version' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
