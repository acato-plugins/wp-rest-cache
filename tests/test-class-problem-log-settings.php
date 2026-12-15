<?php
/**
 * The setting readers of the problem log: stored options and WP_REST_CACHE_* constants.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\Caching\Caching;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

class Test_Problem_Log_Settings extends Caching_Test_Case {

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

	// ---------- options ----------

	/**
	 * What the settings page and the plugin store is read without an entry.
	 *
	 * @dataProvider provide_stored_values
	 *
	 * @param string $type     int or bool.
	 * @param mixed  $stored   The stored option value.
	 * @param mixed  $expected The setting.
	 */
	public function test_the_stored_form_of_an_option_is_not_a_problem( $type, $stored, $expected ) {
		update_option( 'wp_rest_cache_test', $stored );

		$this->assertSame( $expected, $this->log->{'setting_' . $type}( 'wp_rest_cache_test', 'int' === $type ? 5 : false ) );
		$this->assertSame( [], $this->rows() );
	}

	/**
	 * Stored option values.
	 *
	 * @return array<string,array{string,mixed,mixed}>
	 */
	public function provide_stored_values() {
		return [
			'int'                   => [ 'int', 12, 12 ],
			'numeric string'        => [ 'int', '12', 12 ],
			'numeric string spaces' => [ 'int', ' 12 ', 12 ],
			"checkbox '1'"          => [ 'bool', '1', true ],
			"checkbox ''"           => [ 'bool', '', false ],
			"'0'"                   => [ 'bool', '0', false ],
			'1'                     => [ 'bool', 1, true ],
			'0'                     => [ 'bool', 0, false ],
			'true'                  => [ 'bool', true, true ],
		];
	}

	public function test_a_missing_option_uses_the_default_without_an_entry() {
		delete_option( 'wp_rest_cache_test' );

		$this->assertSame( 5, $this->log->setting_int( 'wp_rest_cache_test', 5 ) );
		$this->assertSame( [ 'GET' ], $this->log->setting_array( 'wp_rest_cache_test', [ 'GET' ] ) );
		$this->assertSame( [], $this->rows() );
	}

	public function test_an_option_that_is_not_a_number_uses_the_default_and_is_logged() {
		update_option( 'wp_rest_cache_timeout', 'one year' );

		$this->assertSame( 1, Caching::get_instance()->get_timeout( false ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( Problem_Log::SOURCE_SETTING, $rows[0]->source );
		$this->assertSame( 'wp_rest_cache_timeout', $rows[0]->location );
		$this->assertSame( 'int', $rows[0]->expected );
		$this->assertSame( Problem_Log::RESULT_DEFAULT, $rows[0]->message );
	}

	public function test_an_endpoint_list_that_is_not_an_array_uses_the_default_and_is_logged() {
		update_option( 'wp_rest_cache_allowed_request_methods', 'GET' );

		$this->assertSame( [ 'GET' ], $this->log->setting_array( 'wp_rest_cache_allowed_request_methods', [ 'GET' ] ) );
		$this->assertSame( 'wp_rest_cache_allowed_request_methods', $this->rows()[0]->location );
	}

	public function test_an_unknown_regenerate_schedule_falls_back_to_twice_daily() {
		update_option( 'wp_rest_cache_regenerate_interval', 'every_fortnight' );

		$this->assertSame( 'twicedaily', Caching::get_instance()->get_regenerate_interval() );
		$this->assertSame( 'wp_rest_cache_regenerate_interval', $this->rows()[0]->location );
		$this->assertSame( 'schedule', $this->rows()[0]->expected );
	}

	public function test_a_known_regenerate_schedule_is_used() {
		update_option( 'wp_rest_cache_regenerate_interval', 'hourly' );

		$this->assertSame( 'hourly', Caching::get_instance()->get_regenerate_interval() );
		$this->assertSame( [], $this->rows() );
	}

	// ---------- constants ----------

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_string_constant_is_cast_and_logged_once() {
		define( 'WP_REST_CACHE_TIMEOUT_INTERVAL', '3600' );
		update_option( 'wp_rest_cache_timeout_interval', 60 );

		$this->assertSame( 3600, Caching::get_instance()->get_timeout_interval() );
		$this->assertSame( 3600, Caching::get_instance()->get_timeout_interval() );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'WP_REST_CACHE_TIMEOUT_INTERVAL', $rows[0]->location );
		$this->assertSame( '1', (string) $rows[0]->count, 'Once per request' );
		$this->assertSame( Problem_Log::RESULT_CAST, $rows[0]->message );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_constant_of_1_counts_as_true() {
		define( 'WP_REST_CACHE_MEMCACHE_USED', 1 );

		$this->assertTrue( Caching::get_instance()->get_memcache_used() );
		$this->assertSame( 'WP_REST_CACHE_MEMCACHE_USED', $this->rows()[0]->location );
	}
}
