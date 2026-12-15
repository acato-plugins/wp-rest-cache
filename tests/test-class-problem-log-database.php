<?php
/**
 * Database errors of the plugin's own queries in the problem log.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\Caching\Caching;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

class Test_Problem_Log_Database extends Caching_Test_Case {

	/**
	 * The log.
	 *
	 * @var Problem_Log
	 */
	private $log;

	public function set_up() {
		parent::set_up();
		global $wpdb;

		$this->log = Problem_Log::get_instance();
		$wpdb->query( 'DELETE FROM `' . Problem_Log::get_table_name() . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Test cleanup.
		update_option( Problem_Log::ENABLED_OPTION, '1' );
		$this->set_private_property( $this->log, 'written', [] );
		$this->set_private_property( $this->log, 'watching', false );
		$this->set_private_property( $this->log, 'pending_query', null );
		remove_filter( 'query', [ $this->log, 'check_previous_query' ], PHP_INT_MAX );
	}

	public function tear_down() {
		global $wpdb;

		remove_filter( 'query', [ $this->log, 'check_previous_query' ], PHP_INT_MAX );
		remove_action( 'shutdown', [ $this->log, 'check_last_query' ], 0 );
		$this->set_private_property( $this->log, 'watching', false );
		$wpdb->suppress_errors( false );
		parent::tear_down();
	}

	/**
	 * The entries in the log.
	 *
	 * @return array<object>
	 */
	private function rows() {
		global $wpdb;

		return $wpdb->get_results( 'SELECT * FROM `' . Problem_Log::get_table_name() . '` ORDER BY `log_id`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Test assertion.
	}

	/**
	 * Turn the plugin's next count query into an insert of a cache row that already exists, like the duplicate PRIMARY
	 * KEY error of the 2026.1.0 upgrade.
	 *
	 * @return int The id of the existing cache row.
	 */
	private function make_the_next_count_a_duplicate_insert() {
		global $wpdb;

		$cache_id = $this->insert_cache();
		$caches   = $wpdb->prefix . 'wrc_caches';
		add_filter(
			'query',
			function ( $query ) use ( $caches, $cache_id ) {
				if ( 0 === strpos( ltrim( $query ), 'SELECT COUNT' ) && false !== strpos( $query, $caches ) ) {
					return "INSERT INTO `{$caches}` (`cache_id`, `cache_key`) VALUES ({$cache_id}, 'duplicate')";
				}
				return $query;
			}
		);
		$wpdb->suppress_errors( true );

		return $cache_id;
	}

	public function test_watching_costs_no_query() {
		global $wpdb;

		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->log->watch_database();

		$this->assertSame( $before, $wpdb->num_queries, 'The switch is only read when a query failed' );
	}

	public function test_a_failing_query_is_not_logged_while_the_log_is_off() {
		update_option( Problem_Log::ENABLED_OPTION, '0' );
		$this->log->watch_database();
		$this->make_the_next_count_a_duplicate_insert();

		Caching::get_instance()->get_record_count( 'endpoint' );
		$this->log->check_last_query();

		$this->assertSame( [], $this->rows() );
	}

	public function test_a_failing_query_of_the_plugin_is_logged_with_its_method_and_query() {
		$this->log->watch_database();
		$cache_id = $this->make_the_next_count_a_duplicate_insert();

		Caching::get_instance()->get_record_count( 'endpoint' );
		$this->log->check_last_query();

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( Problem_Log::SOURCE_DATABASE, $rows[0]->source );
		$this->assertSame( 'Caching::get_record_count()', $rows[0]->location );
		$this->assertStringContainsString( "Duplicate entry '{$cache_id}' for key", $rows[0]->message );
		$this->assertStringContainsString( 'INSERT INTO', $rows[0]->sample );
		$this->assertStringNotContainsString( "\n", $rows[0]->sample, 'On one line' );
	}

	public function test_the_next_query_checks_the_previous_one() {
		global $wpdb;

		$this->log->watch_database();
		$this->make_the_next_count_a_duplicate_insert();

		Caching::get_instance()->get_record_count( 'endpoint' );
		$wpdb->get_var( 'SELECT 1' );

		$this->assertCount( 1, $this->rows() );
	}

	public function test_a_successful_query_is_not_logged() {
		$this->log->watch_database();
		$this->insert_cache();

		Caching::get_instance()->get_record_count( 'endpoint' );
		$this->log->check_last_query();

		$this->assertSame( [], $this->rows() );
	}

	public function test_a_failing_query_of_other_code_is_not_logged() {
		global $wpdb;

		$this->log->watch_database();
		$wpdb->suppress_errors( true );

		$wpdb->query( "SELECT * FROM `{$wpdb->prefix}no_such_table`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test query.
		$this->log->check_last_query();

		$this->assertSame( [], $this->rows() );
	}

	public function test_the_callers_wpdb_state_is_kept_when_an_error_is_logged() {
		global $wpdb;

		$this->log->watch_database();
		$this->make_the_next_count_a_duplicate_insert();

		Caching::get_instance()->get_record_count( 'endpoint' );
		$error = $wpdb->last_error;
		$query = $wpdb->last_query;
		$this->log->check_last_query();

		$this->assertSame( $error, $wpdb->last_error );
		$this->assertSame( $query, $wpdb->last_query );
		$this->assertCount( 1, $this->rows() );
	}

	public function test_the_watch_starts_with_the_plugin() {
		$this->log->watch_database();

		$this->assertSame( PHP_INT_MAX, has_filter( 'query', [ $this->log, 'check_previous_query' ] ) );
		$this->assertSame( 0, has_action( 'shutdown', [ $this->log, 'check_last_query' ] ) );
	}
}
