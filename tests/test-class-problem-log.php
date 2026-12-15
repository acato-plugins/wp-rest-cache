<?php
/**
 * Tests for the problem log: the typed helpers, storage, throttling, masking, the row cap and the cleanup.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

/**
 * Tests for the Problem_Log class.
 */
class Test_Problem_Log extends Caching_Test_Case {

	/**
	 * The log.
	 *
	 * @var Problem_Log
	 */
	private $log;

	/**
	 * Start every test with an empty log that is off, and forget what this "request" wrote.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;

		$this->log = Problem_Log::get_instance();
		$wpdb->query( 'DELETE FROM `' . Problem_Log::get_table_name() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Problem_Log::ENABLED_OPTION );
		delete_option( Problem_Log::RETENTION_OPTION );
		delete_option( Problem_Log::FREQUENCY_OPTION );
		wp_unschedule_hook( Problem_Log::CRON_HOOK );
		$this->new_request();
	}

	/**
	 * Restore the object cache switch.
	 */
	public function tear_down() {
		wp_using_ext_object_cache( false );
		wp_cache_flush();
		parent::tear_down();
	}

	/**
	 * Simulate a new request: the log forgets which problems it wrote.
	 */
	private function new_request() {
		$this->set_private_property( $this->log, 'written', [] );
	}

	/**
	 * Get all rows of the log.
	 *
	 * @return array<int,object> The rows.
	 */
	private function rows() {
		global $wpdb;

		return $wpdb->get_results( 'SELECT * FROM `' . Problem_Log::get_table_name() . '` ORDER BY `log_id`' ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Insert a row seen a number of days ago.
	 *
	 * @param string $location The location.
	 * @param int    $days_ago Days since it was last seen.
	 */
	private function insert_row_seen( $location, $days_ago ) {
		global $wpdb;

		$seen = gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS );
		$wpdb->insert( // phpcs:ignore WordPress.DB
			Problem_Log::get_table_name(),
			[
				'signature'  => md5( $location ),
				'source'     => Problem_Log::SOURCE_FILTER,
				'location'   => $location,
				'expected'   => 'int',
				'received'   => 'string',
				'first_seen' => $seen,
				'last_seen'  => $seen,
			]
		);
	}

	public function test_the_log_is_off_by_default_and_nothing_is_written_while_off() {
		$this->assertFalse( $this->log->is_enabled() );

		$value = $this->log->expect_int( '3600', 0, Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout' );

		$this->assertSame( 3600, $value, 'The value is cast also while the log is off' );
		$this->assertSame( [], $this->rows() );
	}

	public function test_a_problem_is_written_once_on_and_cast() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );

		$value = $this->log->expect_int( '3600', 0, Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout', 'my_plugin_timeout()' );

		$this->assertSame( 3600, $value );
		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'filter', $rows[0]->source );
		$this->assertSame( 'wp_rest_cache/timeout', $rows[0]->location );
		$this->assertSame( 'int', $rows[0]->expected );
		$this->assertSame( 'string', $rows[0]->received );
		$this->assertSame( '3600', $rows[0]->sample );
		$this->assertSame( 'Cast to int.', $rows[0]->message );
		$this->assertSame( 'my_plugin_timeout()', $rows[0]->caller );
		$this->assertSame( '1', $rows[0]->count );
	}

	public function test_a_problem_is_counted_once_per_request_and_again_in_the_next() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );

		$this->log->expect_int( '1', 0, Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout' );
		$this->log->expect_int( '2', 0, Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout' );
		$this->assertSame( '1', $this->rows()[0]->count );

		$this->new_request();
		$this->log->expect_int( '3', 0, Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout' );

		$rows = $this->rows();
		$this->assertCount( 1, $rows, 'Another value of the same type is the same problem' );
		$this->assertSame( '2', $rows[0]->count );
		$this->assertSame( '3', $rows[0]->sample, 'The last sample is kept' );
	}

	public function test_correct_values_cost_no_query() {
		global $wpdb;
		update_option( Problem_Log::ENABLED_OPTION, '1' );
		$queries = $wpdb->num_queries;

		$this->log->expect_int( 1, 0, Problem_Log::SOURCE_FILTER, 'a' );
		$this->log->expect_bool( true, false, Problem_Log::SOURCE_FILTER, 'b' );
		$this->log->expect_string( 'x', '', Problem_Log::SOURCE_FILTER, 'c' );
		$this->log->expect_array( [], [], Problem_Log::SOURCE_FILTER, 'd' );

		$this->assertSame( $queries, $wpdb->num_queries );
		$this->assertSame( [], $this->rows() );
	}

	public function test_helpers_cast_what_they_can_and_use_the_default_otherwise() {
		$source = Problem_Log::SOURCE_SETTING;

		$this->assertSame( 12, $this->log->expect_int( ' 12 ', 5, $source, 'a' ) );
		$this->assertSame( 1, $this->log->expect_int( true, 5, $source, 'a' ) );
		$this->assertSame( 3, $this->log->expect_int( 3.9, 5, $source, 'a' ) );
		$this->assertSame( 5, $this->log->expect_int( 'abc', 5, $source, 'a' ) );
		$this->assertSame( 5, $this->log->expect_int( [ 1 ], 5, $source, 'a' ) );

		$this->assertTrue( $this->log->expect_bool( '1', false, $source, 'b' ) );
		$this->assertTrue( $this->log->expect_bool( 'yes', false, $source, 'b' ) );
		$this->assertFalse( $this->log->expect_bool( 0, true, $source, 'b' ) );
		$this->assertFalse( $this->log->expect_bool( '', true, $source, 'b' ) );
		$this->assertTrue( $this->log->expect_bool( 'maybe', true, $source, 'b' ) );
		$this->assertFalse( $this->log->expect_bool( [], false, $source, 'b' ) );

		$this->assertSame( '12', $this->log->expect_string( 12, '', $source, 'c' ) );
		$this->assertSame( '1', $this->log->expect_string( true, '', $source, 'c' ) );
		$this->assertSame( 'fallback', $this->log->expect_string( [ 'x' ], 'fallback', $source, 'c' ) );
		$this->assertSame( 'fallback', $this->log->expect_string( null, 'fallback', $source, 'c' ) );

		$this->assertSame( [ 'a' ], $this->log->expect_array( 'x', [ 'a' ], $source, 'd' ) );
	}

	public function test_an_uncastable_value_is_logged_as_default_used() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );

		$this->log->expect_int( [ 1, 2 ], 10, Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout' );

		$row = $this->rows()[0];
		$this->assertSame( 'array', $row->received );
		$this->assertSame( '[1,2]', $row->sample );
		$this->assertSame( 'The default value was used.', $row->message );
	}

	public function test_credentials_are_masked_in_the_sample() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );

		$this->log->expect_string( [ 'Authorization' => 'Bearer secret-token' ], '', Problem_Log::SOURCE_FILTER, 'wp_rest_cache/cache_headers' );
		$this->log->expect_array( 'Basic dXNlcjpwYXNz', [], Problem_Log::SOURCE_FILTER, 'wp_rest_cache/cache_header' );

		$rows = $this->rows();
		$this->assertStringNotContainsString( 'secret-token', $rows[0]->sample );
		$this->assertStringContainsString( 'Bearer ********', $rows[0]->sample );
		$this->assertSame( 'Basic ********', $rows[1]->sample );
	}

	public function test_long_values_are_shortened_to_their_column() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );

		$this->log->record( Problem_Log::SOURCE_DATABASE, str_repeat( 'q', 400 ), 'success', str_repeat( 'v', 400 ), str_repeat( 'm', 400 ) );

		$row = $this->rows()[0];
		$this->assertSame( 191, mb_strlen( $row->location ) );
		$this->assertSame( Problem_Log::PREVIEW_LENGTH, mb_strlen( $row->sample ) );
		$this->assertSame( 255, mb_strlen( $row->message ) );
	}

	public function test_the_number_of_distinct_problems_is_capped() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );
		for ( $i = 1; $i <= Problem_Log::MAX_ROWS; $i++ ) {
			$this->insert_row_seen( "old-{$i}", 2 );
		}

		$this->log->record( Problem_Log::SOURCE_FILTER, 'new', 'int', 'x' );

		$this->assertSame( Problem_Log::MAX_ROWS, $this->log->count_entries() );
		$locations = wp_list_pluck( $this->rows(), 'location' );
		$this->assertContains( 'new', $locations );
		$this->assertNotContains( 'old-1', $locations, 'The problem seen longest ago is dropped' );
	}

	public function test_a_failing_write_does_not_break_the_request() {
		global $wpdb;
		update_option( Problem_Log::ENABLED_OPTION, '1' );
		$table = Problem_Log::get_table_name();
		$break = function ( $query ) use ( $table ) {
			return str_replace( "`{$table}`", "`{$table}_missing`", $query );
		};
		add_filter( 'query', $break );

		$value = $this->log->expect_int( '42', 0, Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout' );

		remove_filter( 'query', $break );
		$this->assertSame( 42, $value );
		$this->assertNotSame( '', $wpdb->last_error, 'The write failed' );
		$this->assertSame( [], $this->rows() );
		$this->assertFalse( $this->get_private_property( $this->log, 'writing' ) );
	}

	public function test_writes_are_throttled_per_minute_with_a_persistent_object_cache() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );
		wp_using_ext_object_cache( true );

		$this->log->record( Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout', 'int', 'x' );
		$this->new_request();
		$this->log->record( Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout', 'int', 'y' );
		$this->new_request();
		$this->log->record( Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout', 'int', 'z' );

		$this->assertSame( '1', $this->rows()[0]->count, 'Throttled occurrences are not written yet' );

		// The minute has passed.
		$signature = $this->rows()[0]->signature;
		wp_cache_delete( "throttle:{$signature}", Problem_Log::CACHE_GROUP );
		$this->new_request();
		$this->log->record( Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout', 'int', 'w' );

		$this->assertSame( '4', $this->rows()[0]->count, 'The throttled occurrences are added with the next write' );
	}

	public function test_the_cleanup_removes_entries_older_than_the_retention() {
		$this->insert_row_seen( 'old', 31 );
		$this->insert_row_seen( 'recent', 29 );

		$this->log->cleanup( 'daily' );

		$this->assertSame( [ 'recent' ], wp_list_pluck( $this->rows(), 'location' ) );
		$this->assertNotFalse( wp_next_scheduled( Problem_Log::CRON_HOOK, [ 'daily' ] ), 'The next run is scheduled' );
	}

	public function test_the_cleanup_uses_the_retention_setting() {
		update_option( Problem_Log::RETENTION_OPTION, 5 );
		$this->insert_row_seen( 'old', 6 );
		$this->insert_row_seen( 'recent', 4 );

		$this->log->cleanup();

		$this->assertSame( [ 'recent' ], wp_list_pluck( $this->rows(), 'location' ) );
	}

	public function test_settings_are_sanitized() {
		$this->assertSame( 30, Problem_Log::sanitize_retention( 'abc' ) );
		$this->assertSame( 1, Problem_Log::sanitize_retention( 0 ) );
		$this->assertSame( 365, Problem_Log::sanitize_retention( '1000' ) );
		$this->assertSame( 'daily', Problem_Log::sanitize_frequency( 'hourly' ) );
		$this->assertSame( 'weekly', Problem_Log::sanitize_frequency( 'weekly' ) );
	}

	public function test_the_next_cleanup_is_around_three_in_the_night_site_time() {
		update_option( 'timezone_string', 'Europe/Amsterdam' );
		$timezone = wp_timezone();
		// Wednesday 2026-12-16 10:00 in Amsterdam.
		$now = ( new DateTimeImmutable( '2026-12-16 10:00:00', $timezone ) )->getTimestamp();

		$daily   = ( new DateTimeImmutable( '@' . Problem_Log::get_next_cleanup_time( 'daily', $now ) ) )->setTimezone( $timezone );
		$weekly  = ( new DateTimeImmutable( '@' . Problem_Log::get_next_cleanup_time( 'weekly', $now ) ) )->setTimezone( $timezone );
		$monthly = ( new DateTimeImmutable( '@' . Problem_Log::get_next_cleanup_time( 'monthly', $now ) ) )->setTimezone( $timezone );

		$this->assertSame( '2026-12-17 03:00', $daily->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2026-12-20 03:00', $weekly->format( 'Y-m-d H:i' ), 'The next Sunday' );
		$this->assertSame( '2027-01-01 03:00', $monthly->format( 'Y-m-d H:i' ) );

		// Before 03:00 the same day still counts.
		$early = ( new DateTimeImmutable( '2026-12-01 01:00:00', $timezone ) )->getTimestamp();
		$this->assertSame( '2026-12-01 03:00', ( new DateTimeImmutable( '@' . Problem_Log::get_next_cleanup_time( 'monthly', $early ) ) )->setTimezone( $timezone )->format( 'Y-m-d H:i' ) );
	}

	public function test_changing_the_frequency_reschedules_the_cleanup() {
		$this->log->schedule_cleanup();
		$this->assertNotFalse( wp_next_scheduled( Problem_Log::CRON_HOOK, [ 'daily' ] ) );

		// The settings page saves the option; Log_Admin reschedules on update_option_*.
		update_option( Problem_Log::FREQUENCY_OPTION, 'weekly' );

		$this->assertFalse( wp_next_scheduled( Problem_Log::CRON_HOOK, [ 'daily' ] ) );
		$next = wp_next_scheduled( Problem_Log::CRON_HOOK, [ 'weekly' ] );
		$this->assertNotFalse( $next );
		$this->assertSame( '0', wp_date( 'w', $next ), 'On a Sunday' );
		$this->assertSame( '03:00', wp_date( 'H:i', $next ) );
	}

	public function test_scheduling_without_a_change_keeps_the_event() {
		$this->log->schedule_cleanup();
		$first = wp_next_scheduled( Problem_Log::CRON_HOOK, [ 'daily' ] );

		$this->log->schedule_cleanup();

		$this->assertSame( $first, wp_next_scheduled( Problem_Log::CRON_HOOK, [ 'daily' ] ) );
	}

	public function test_a_new_problem_schedules_the_cleanup() {
		update_option( Problem_Log::ENABLED_OPTION, '1' );

		$this->log->record( Problem_Log::SOURCE_FILTER, 'wp_rest_cache/timeout', 'int', 'x' );

		$this->assertNotFalse( wp_next_scheduled( Problem_Log::CRON_HOOK, [ 'daily' ] ) );
	}

	public function test_the_cleanup_runs_on_its_cron_hook() {
		$this->assertNotFalse( has_action( Problem_Log::CRON_HOOK, [ $this->log, 'cleanup' ] ) );
	}

	public function test_clear_removes_all_entries() {
		$this->insert_row_seen( 'a', 1 );
		$this->insert_row_seen( 'b', 40 );

		$this->log->clear();

		$this->assertSame( 0, $this->log->count_entries() );
	}

	public function test_count_entries_counts_recent_entries() {
		$this->insert_row_seen( 'a', 1 );
		$this->insert_row_seen( 'b', 8 );

		$this->assertSame( 2, $this->log->count_entries() );
		$this->assertSame( 1, $this->log->count_entries( 7 ) );
	}

	public function test_deactivation_unschedules_the_cleanup() {
		$this->log->schedule_cleanup();

		\WP_Rest_Cache_Plugin\Includes\Deactivator::deactivate();

		$this->assertFalse( wp_next_scheduled( Problem_Log::CRON_HOOK, [ 'daily' ] ) );
	}
}
