<?php
/**
 * Tests for the 2026.x database upgrade paths: from 2026.3.1 (database version 2026.1.0), from 2026.4.0 - 2026.4.2
 * (database version 2026.4.0), from 2026.4.3 - 2026.4.4 (database version 2026.4.3), from 2026.4.5 (database version
 * 2026.4.5) and a fresh install.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\Caching\Caching;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

/**
 * @covers \WP_Rest_Cache_Plugin\Includes\Caching\Caching::update_database_structure
 */
class Test_Caching_Upgrade_2026 extends WP_UnitTestCase {

	const FAR_FUTURE = '2099-01-01 00:00:00';

	/**
	 * The caches table name.
	 *
	 * @var string
	 */
	private $caches_table;

	/**
	 * The relations table name.
	 *
	 * @var string
	 */
	private $relations_table;

	/**
	 * Re-create the plugin tables exactly as 2026.3.1 up to and including 2026.4.5 created them.
	 */
	public function set_up() {
		parent::set_up();

		// The WP test framework turns CREATE TABLE into CREATE TEMPORARY TABLE, which RENAME TABLE (used to rebuild the
		// relations table) can't handle. Upgrades create and swap real tables, so test them on real tables.
		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );

		global $wpdb;
		$this->caches_table    = "{$wpdb->prefix}wrc_caches";
		$this->relations_table = "{$wpdb->prefix}wrc_relations";

		$this->drop_tables();
		// The versions tested here had no problem log table yet.
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Problem_Log::get_table_name() . '`' ); // phpcs:ignore WordPress.DB

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			"CREATE TABLE `{$this->caches_table}` (
				`cache_id` BIGINT(20) NOT NULL AUTO_INCREMENT,
				`cache_key` VARCHAR(181) NOT NULL,
				`cache_type` VARCHAR(10) NOT NULL,
				`request_uri` LONGTEXT NOT NULL,
				`request_headers` LONGTEXT NOT NULL,
				`request_method` VARCHAR(10) NOT NULL,
				`object_type` VARCHAR(50) NOT NULL,
				`cache_hits` BIGINT(20) NOT NULL,
				`is_single` TINYINT(1) NOT NULL,
				`expiration` DATETIME NOT NULL,
				`deleted` TINYINT(1) DEFAULT 0,
				`cleaned` TINYINT(1) DEFAULT 0,
				PRIMARY KEY (`cache_id`),
				UNIQUE INDEX `cache_key` (`cache_key`),
				KEY `cache_type` (`cache_type`),
				KEY `non_single_caches` (`cache_type`, `object_type`, `is_single`)
			)"
		);

		$wpdb->query(
			"CREATE TABLE `{$this->relations_table}` (
				`cache_id` BIGINT(20) NOT NULL,
				`object_id` VARCHAR(100) NOT NULL,
				`object_type` VARCHAR(50) NOT NULL,
				PRIMARY KEY (`cache_id`, `object_id`, `object_type`),
				KEY `cache_id` (`cache_id`),
				KEY `object` (`object_id`, `object_type`)
			)"
		);
		// phpcs:enable

		// A lock left behind by an earlier upgrade (see Caching_Test_Case::clean_plugin_tables()) would block this one.
		$wpdb->delete( $wpdb->options, [ 'option_name' => Caching::UPGRADE_LOCK_OPTION ] );
		$wpdb->delete( $wpdb->options, [ 'option_name' => Caching::SECURITY_FLUSH_OPTION ] );
		wp_cache_delete( Caching::SECURITY_FLUSH_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * The DDL in set_up breaks the WP_UnitTestCase transaction wrapper, so clear out the rows explicitly and leave the
	 * database version current for the next test.
	 */
	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DELETE FROM `{$this->relations_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM `{$this->caches_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->options, [ 'option_name' => Caching::UPGRADE_LOCK_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->options, [ 'option_name' => Caching::SECURITY_FLUSH_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( Caching::SECURITY_FLUSH_OPTION, 'options' );
		update_option( 'wp_rest_cache_database_version', Caching::DB_VERSION, false );
		// Leave the log table for the next tests, also when the upgrade under test failed.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Problem_Log::get_table_sql( Problem_Log::get_table_name() ) );
		parent::tear_down();
	}

	/**
	 * Data provider: the database versions to upgrade from, and whether that upgrade flushes all caches (the security
	 * upgrades of 2026.4.0, 2026.4.3 and 2026.4.5 do).
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	public function provide_upgrade_versions() {
		return [
			'2026.3.1 (database version 2026.1.0)'            => [ '2026.1.0', true ],
			'2026.4.0 - 2026.4.2 (database version 2026.4.0)' => [ '2026.4.0', true ],
			'2026.4.3 - 2026.4.4 (database version 2026.4.3)' => [ '2026.4.3', true ],
			'2026.4.5 (database version 2026.4.5)'            => [ '2026.4.5', false ],
		];
	}

	/**
	 * Upgrading keeps all keys and data, adds the `stale_caches` index without database errors, and only flushes all
	 * caches when a security upgrade since that version requires it.
	 *
	 * @dataProvider provide_upgrade_versions
	 *
	 * @param string $version       The database version before the upgrade.
	 * @param bool   $expects_flush Whether the upgrade should flush all caches.
	 */
	public function test_upgrade( $version, $expects_flush ) {
		update_option( 'wp_rest_cache_database_version', $version, false );
		$cache_id = $this->seed_cache_with_relation();

		$errors = $this->count_database_errors();
		Caching::get_instance()->update_database_structure();

		$this->assertSame( $errors, $this->count_database_errors(), 'The upgrade should not cause database errors' );
		$this->assertSame( Caching::DB_VERSION, get_option( 'wp_rest_cache_database_version' ) );
		$this->assert_current_schema();

		if ( $expects_flush ) {
			$this->assertSame( 1, strtotime( $this->column_value( $cache_id, 'expiration' ) ), 'The cache should be flushed' );
			$this->assertSame( '1', $this->column_value( $cache_id, 'deleted' ), 'The cache should be marked as deleted' );
		} else {
			$this->assertSame( self::FAR_FUTURE, $this->column_value( $cache_id, 'expiration' ), 'The cache should not be flushed' );
			$this->assertSame( '0', $this->column_value( $cache_id, 'deleted' ) );
		}
	}

	/**
	 * A fresh install creates both tables with all their keys.
	 */
	public function test_fresh_install_creates_the_tables() {
		$this->drop_tables();
		delete_option( 'wp_rest_cache_database_version' );

		$errors = $this->count_database_errors();
		Caching::get_instance()->update_database_structure();

		$this->assertSame( $errors, $this->count_database_errors(), 'The install should not cause database errors' );
		$this->assertSame( Caching::DB_VERSION, get_option( 'wp_rest_cache_database_version' ) );
		$this->assert_current_schema();
	}

	/**
	 * Data provider: the database versions a site without a relations PRIMARY KEY can upgrade from.
	 *
	 * @return array<string,array<int,string>>
	 */
	public function provide_versions_without_relations_primary_key() {
		return [
			'2026.3.1 (database version 2026.1.0)'            => [ '2026.1.0' ],
			'2026.4.0 - 2026.4.2 (database version 2026.4.0)' => [ '2026.4.0' ],
			'2026.4.3 - 2026.4.4 (database version 2026.4.3)' => [ '2026.4.3' ],
			'2026.4.5 (database version 2026.4.5)'            => [ '2026.4.5' ],
		];
	}

	/**
	 * A relations table without its PRIMARY KEY and with duplicate relations (left behind by the unlocked 2026.1.0
	 * upgrade) is rebuilt: the PRIMARY KEY is back, every relation is kept once, and there are no database errors.
	 *
	 * @dataProvider provide_versions_without_relations_primary_key
	 *
	 * @param string $version The database version before the upgrade.
	 */
	public function test_upgrade_rebuilds_relations_without_primary_key( $version ) {
		global $wpdb;

		$this->recreate_relations_without_primary_key();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "INSERT INTO `{$this->relations_table}` VALUES (6041, '499', 'nav_menu_item'), (6041, '499', 'nav_menu_item'), (6041, '499', 'nav_menu_item'), (6041, '12', 'post'), (6042, '499', 'nav_menu_item')" );
		// phpcs:enable
		update_option( 'wp_rest_cache_database_version', $version, false );

		$errors = $this->count_database_errors();
		Caching::get_instance()->update_database_structure();

		$this->assertSame( $errors, $this->count_database_errors(), 'The upgrade should not cause database errors' );
		$this->assert_current_schema();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT cache_id, object_id, object_type FROM `{$this->relations_table}` ORDER BY cache_id, object_id", ARRAY_A );
		$left = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->relations_table . '_' ) . '%' ) );
		// phpcs:enable

		$this->assertSame(
			[
				[ 'cache_id' => '6041', 'object_id' => '12', 'object_type' => 'post' ],
				[ 'cache_id' => '6041', 'object_id' => '499', 'object_type' => 'nav_menu_item' ],
				[ 'cache_id' => '6042', 'object_id' => '499', 'object_type' => 'nav_menu_item' ],
			],
			$rows
		);
		$this->assertSame( [], $left, 'No temporary tables should be left behind' );
	}

	/**
	 * After the rebuild, inserting an existing relation again replaces it instead of adding a duplicate.
	 */
	public function test_relations_are_not_duplicated_after_the_rebuild() {
		global $wpdb;

		$this->recreate_relations_without_primary_key();
		update_option( 'wp_rest_cache_database_version', '2026.4.0', false );
		Caching::get_instance()->update_database_structure();

		Caching::get_instance()->insert_cache_relation( 6041, '499', 'nav_menu_item' );
		Caching::get_instance()->insert_cache_relation( 6041, '499', 'nav_menu_item' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM `{$this->relations_table}`" ) );
	}

	/**
	 * A relation written to the old table between the copy and the swap of the rebuild is kept.
	 */
	public function test_relations_written_during_the_rebuild_are_kept() {
		global $wpdb;

		$this->recreate_relations_without_primary_key();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "INSERT INTO `{$this->relations_table}` VALUES (6041, '12', 'post'), (6041, '12', 'post')" );
		update_option( 'wp_rest_cache_database_version', '2026.4.5', false );

		// Right before the swap, another request writes a relation to the old table.
		$relations_table = $this->relations_table;
		$write_relation  = function ( $query ) use ( $wpdb, $relations_table, &$write_relation ) {
			if ( 0 === strpos( $query, "RENAME TABLE `{$relations_table}`" ) ) {
				remove_filter( 'query', $write_relation );
				$wpdb->query( "INSERT INTO `{$relations_table}` VALUES (6042, '13', 'post')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			}
			return $query;
		};
		add_filter( 'query', $write_relation );

		Caching::get_instance()->update_database_structure();
		remove_filter( 'query', $write_relation );

		$this->assert_current_schema();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT cache_id, object_id, object_type FROM `{$this->relations_table}` ORDER BY cache_id", ARRAY_A );
		$this->assertSame(
			[
				[ 'cache_id' => '6041', 'object_id' => '12', 'object_type' => 'post' ],
				[ 'cache_id' => '6042', 'object_id' => '13', 'object_type' => 'post' ],
			],
			$rows
		);
	}

	/**
	 * A rebuild that fails, rather than dies, doesn't store the version and keeps the lock, so it is retried later
	 * instead of on every request, and leaves no temporary tables behind.
	 */
	public function test_a_failing_rebuild_does_not_store_the_version() {
		global $wpdb;

		$this->recreate_relations_without_primary_key();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "INSERT INTO `{$this->relations_table}` VALUES (6041, '12', 'post'), (6041, '12', 'post')" );
		update_option( 'wp_rest_cache_database_version', '2026.4.5', false );

		$rebuild_table = $this->relations_table . '_rebuild';
		$fail          = function ( $query ) use ( $rebuild_table, $wpdb ) {
			if ( 0 === strpos( ltrim( $query ), "CREATE TABLE `{$rebuild_table}`" ) ) {
				return "SELECT * FROM `{$wpdb->prefix}wrc_no_such_table`";
			}
			return $query;
		};
		add_filter( 'query', $fail );
		$suppress = $wpdb->suppress_errors( true );

		Caching::get_instance()->update_database_structure();

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $fail );

		$this->assertSame( '2026.4.5', $this->option_value( 'wp_rest_cache_database_version' ), 'A failed rebuild should not store the version' );
		$this->assertSame( [], $this->index_columns( $this->relations_table, 'PRIMARY' ) );
		$this->assertNotNull( $this->option_value( Caching::UPGRADE_LOCK_OPTION ), 'The lock should be kept after a failure' );
		$this->assertSame( [], $this->leftover_tables() );
	}

	/**
	 * When the relations rebuild fails, old caches that may hold responses meant for one visitor are still flushed,
	 * instead of being served until the upgrade finally succeeds.
	 */
	public function test_a_failing_rebuild_still_flushes_caches_of_a_version_before_the_security_flush() {
		global $wpdb;

		$this->recreate_relations_without_primary_key();
		$cache_id = $this->seed_cache_with_relation();
		update_option( 'wp_rest_cache_database_version', '2026.4.3', false );

		$rebuild_table = $this->relations_table . '_rebuild';
		$fail          = function ( $query ) use ( $rebuild_table, $wpdb ) {
			if ( 0 === strpos( ltrim( $query ), "CREATE TABLE `{$rebuild_table}`" ) ) {
				return "SELECT * FROM `{$wpdb->prefix}wrc_no_such_table`";
			}
			return $query;
		};
		add_filter( 'query', $fail );
		// The duplicates make dbDelta() fail to add the PRIMARY KEY as well.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "INSERT INTO `{$this->relations_table}` VALUES (6041, '12', 'post'), (6041, '12', 'post')" );
		$suppress = $wpdb->suppress_errors( true );

		Caching::get_instance()->update_database_structure();

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $fail );

		$this->assertSame( '2026.4.3', $this->option_value( 'wp_rest_cache_database_version' ), 'The upgrade itself failed' );
		$this->assertSame( 1, strtotime( $this->column_value( $cache_id, 'expiration' ) ), 'The cache should be flushed anyway' );
		$this->assertSame( Caching::SECURITY_FLUSH_VERSION, $this->option_value( Caching::SECURITY_FLUSH_OPTION ) );
	}

	/**
	 * A retried upgrade doesn't flush all caches again once the security flush has run.
	 */
	public function test_the_security_flush_runs_only_once() {
		update_option( Caching::SECURITY_FLUSH_OPTION, Caching::SECURITY_FLUSH_VERSION, false );
		update_option( 'wp_rest_cache_database_version', '2026.4.3', false );
		$cache_id = $this->seed_cache_with_relation();

		Caching::get_instance()->update_database_structure();

		$this->assertSame( Caching::DB_VERSION, get_option( 'wp_rest_cache_database_version' ) );
		$this->assertSame( self::FAR_FUTURE, $this->column_value( $cache_id, 'expiration' ), 'The cache should not be flushed again' );
	}

	/**
	 * A rebuild doesn't swap the tables once another request has taken over the upgrade during the copy.
	 */
	public function test_the_rebuild_stops_when_the_lock_is_lost_during_the_copy() {
		global $wpdb;

		$this->recreate_relations_without_primary_key();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "INSERT INTO `{$this->relations_table}` VALUES (6041, '12', 'post')" );
		update_option( 'wp_rest_cache_database_version', '2026.4.5', false );

		$rebuild_table = $this->relations_table . '_rebuild';
		$take_over     = function ( $query ) use ( $rebuild_table, $wpdb, &$take_over ) {
			if ( 0 === strpos( ltrim( $query ), "INSERT IGNORE INTO `{$rebuild_table}`" ) ) {
				remove_filter( 'query', $take_over );
				$wpdb->update( $wpdb->options, [ 'option_value' => 'other request' ], [ 'option_name' => Caching::UPGRADE_LOCK_OPTION ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return $query;
		};
		add_filter( 'query', $take_over );

		Caching::get_instance()->update_database_structure();
		remove_filter( 'query', $take_over );

		$this->assertSame( '2026.4.5', $this->option_value( 'wp_rest_cache_database_version' ) );
		$this->assertSame( [], $this->index_columns( $this->relations_table, 'PRIMARY' ), 'The tables should not be swapped' );
		$this->assertSame( 'other request', $this->option_value( Caching::UPGRADE_LOCK_OPTION ) );
		$this->assertSame( [], $this->leftover_tables() );
	}

	/**
	 * An old relations table left behind by a rebuild that was stopped after the swap is merged and dropped.
	 */
	public function test_an_old_table_left_behind_by_a_stopped_rebuild_is_merged_and_dropped() {
		global $wpdb;

		$old_table = $this->relations_table . '_old';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "INSERT INTO `{$this->relations_table}` VALUES (6041, '12', 'post')" );
		$wpdb->query( "CREATE TABLE `{$old_table}` ( `cache_id` BIGINT(20) NOT NULL, `object_id` VARCHAR(100) NOT NULL, `object_type` VARCHAR(50) NOT NULL )" );
		$wpdb->query( "INSERT INTO `{$old_table}` VALUES (6041, '12', 'post'), (6041, '12', 'post'), (6042, '13', 'post')" );
		// phpcs:enable
		update_option( 'wp_rest_cache_database_version', '2026.4.5', false );

		Caching::get_instance()->update_database_structure();

		$this->assertSame( Caching::DB_VERSION, get_option( 'wp_rest_cache_database_version' ) );
		$this->assert_current_schema();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( "SELECT cache_id, object_id, object_type FROM `{$this->relations_table}` ORDER BY cache_id", ARRAY_A );
		$this->assertSame(
			[
				[ 'cache_id' => '6041', 'object_id' => '12', 'object_type' => 'post' ],
				[ 'cache_id' => '6042', 'object_id' => '13', 'object_type' => 'post' ],
			],
			$rows
		);
		$this->assertSame( [], $this->leftover_tables() );
	}

	/**
	 * Get the temporary tables of a relations rebuild that still exist.
	 *
	 * @return array<int,string> The table names.
	 */
	private function leftover_tables() {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->relations_table . '_' ) . '%' ) );
	}

	/**
	 * Get an option value straight from the database, bypassing the option cache.
	 *
	 * @param string $name The option name.
	 *
	 * @return string|null The option value, or null if the option doesn't exist.
	 */
	private function option_value( $name ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Replace the relations table with one without a PRIMARY KEY, as left behind by a failed 2026.1.0 upgrade.
	 *
	 * @return void
	 */
	private function recreate_relations_without_primary_key() {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DROP TABLE IF EXISTS `{$this->relations_table}`" );
		$wpdb->query(
			"CREATE TABLE `{$this->relations_table}` (
				`cache_id` BIGINT(20) NOT NULL,
				`object_id` VARCHAR(100) NOT NULL,
				`object_type` VARCHAR(50) NOT NULL,
				KEY `cache_id` (`cache_id`),
				KEY `object` (`object_id`, `object_type`)
			)"
		);
		// phpcs:enable
	}

	public function test_an_admin_page_load_creates_a_missing_log_table_on_the_current_version() {
		global $wpdb;
		// Bring the tables to the current schema, then remove only the log table: a site that already ran an earlier
		// build of 2026.4.6, without the log table.
		update_option( 'wp_rest_cache_database_version', '2026.4.5', false );
		Caching::get_instance()->update_database_structure();
		$log_table = Problem_Log::get_table_name();
		$wpdb->query( "DROP TABLE `{$log_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Test setup.
		$cache_id = $this->seed_cache_with_relation();
		$query    = $wpdb->prepare( 'SHOW TABLES LIKE %s', $log_table );

		// The front end doesn't check the tables.
		Caching::get_instance()->update_database_structure();
		$this->assertNull( $wpdb->get_var( $query ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.

		set_current_screen( 'dashboard' );
		try {
			Caching::get_instance()->update_database_structure();
		} finally {
			set_current_screen( 'front' );
		}

		$this->assertSame( $log_table, $wpdb->get_var( $query ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared above.
		$this->assertSame( [ 'signature' ], $this->index_columns( $log_table, 'signature' ) );
		$this->assertSame( Caching::DB_VERSION, get_option( 'wp_rest_cache_database_version' ) );
		$deleted = $wpdb->get_var( $wpdb->prepare( "SELECT `deleted` FROM `{$this->caches_table}` WHERE `cache_id` = %d", $cache_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- Test assertion.
		$this->assertSame( '0', $deleted, 'Only the log table is added: caches are not flushed again' );
	}

	/**
	 * Assert that both tables have all keys of the current schema.
	 *
	 * @return void
	 */
	private function assert_current_schema() {
		$this->assertSame( [ 'cache_id' ], $this->index_columns( $this->caches_table, 'PRIMARY' ) );
		$this->assertSame( [ 'cache_key' ], $this->index_columns( $this->caches_table, 'cache_key' ) );
		$this->assertSame( [ 'cache_type' ], $this->index_columns( $this->caches_table, 'cache_type' ) );
		$this->assertSame( [ 'cache_type', 'object_type', 'is_single' ], $this->index_columns( $this->caches_table, 'non_single_caches' ) );
		$this->assertSame( [ 'expiration', 'cleaned', 'deleted' ], $this->index_columns( $this->caches_table, 'stale_caches' ) );
		$this->assertSame( [ 'cache_type', 'deleted' ], $this->index_columns( $this->caches_table, 'cache_list' ) );
		$this->assertSame( [ 'request_uri' ], $this->index_columns( $this->caches_table, 'request_uri' ) );

		$this->assertSame( [ 'cache_id', 'object_id', 'object_type' ], $this->index_columns( $this->relations_table, 'PRIMARY' ) );
		$this->assertSame( [ 'cache_id' ], $this->index_columns( $this->relations_table, 'cache_id' ) );
		$this->assertSame( [ 'object_id', 'object_type' ], $this->index_columns( $this->relations_table, 'object' ) );

		$this->assertSame( [ 'signature' ], $this->index_columns( Problem_Log::get_table_name(), 'signature' ) );
		$this->assertSame( [ 'last_seen' ], $this->index_columns( Problem_Log::get_table_name(), 'last_seen' ) );
	}

	/**
	 * Insert a valid cache with one relation, and check that both survive the upgrade.
	 *
	 * @return int The ID of the inserted cache.
	 */
	private function seed_cache_with_relation() {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->caches_table,
			[
				'cache_key'       => md5( 'upgrade-2026' ),
				'cache_type'      => 'endpoint',
				'request_uri'     => '/wp-json/wp/v2/posts',
				'request_headers' => '',
				'request_method'  => 'GET',
				'object_type'     => 'post',
				'cache_hits'      => 5,
				'is_single'       => 0,
				'expiration'      => self::FAR_FUTURE,
			]
		);
		$cache_id = (int) $wpdb->insert_id;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->relations_table,
			[
				'cache_id'    => $cache_id,
				'object_id'   => '42',
				'object_type' => 'post',
			]
		);

		return $cache_id;
	}

	/**
	 * Get a column value of a cache row.
	 *
	 * @param int    $cache_id The ID of the cache.
	 * @param string $column   The column name.
	 *
	 * @return string|null The column value.
	 */
	private function column_value( $cache_id, $column ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( $wpdb->prepare( "SELECT `{$column}` FROM `{$this->caches_table}` WHERE cache_id = %d", $cache_id ) );
	}

	/**
	 * Get the columns of an index, in index order.
	 *
	 * @param string $table    The table name.
	 * @param string $key_name The index name.
	 *
	 * @return array<int,string> The column names.
	 */
	private function index_columns( $table, $key_name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SHOW KEYS FROM `{$table}` WHERE Key_name = %s", $key_name ), ARRAY_A );
		usort( $rows, fn( $a, $b ) => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'] );
		return array_column( $rows, 'Column_name' );
	}

	/**
	 * Count the database errors wpdb has recorded so far.
	 *
	 * dbDelta() runs `DESCRIBE` on a table that doesn't exist yet to find out it has to create it, so those errors are
	 * expected on a fresh install and not counted.
	 *
	 * @return int The number of database errors.
	 */
	private function count_database_errors() {
		global $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- wpdb's global.
		$errors = is_array( $EZSQL_ERROR ) ? $EZSQL_ERROR : []; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

		return count(
			array_filter(
				$errors,
				fn( $error ) => 0 !== strpos( ltrim( $error['query'] ), 'DESCRIBE ' )
			)
		);
	}

	/**
	 * Drop both plugin tables.
	 *
	 * @return void
	 */
	private function drop_tables() {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS `{$this->relations_table}`, `{$this->relations_table}_rebuild`, `{$this->relations_table}_old`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DROP TABLE IF EXISTS `{$this->caches_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}
}
