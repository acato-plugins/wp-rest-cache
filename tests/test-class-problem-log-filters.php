<?php
/**
 * The typed filter helpers of the problem log, and the plugin's filters that use them.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Admin\Admin;
use WP_Rest_Cache_Plugin\Includes\API\Endpoint_Api;
use WP_Rest_Cache_Plugin\Includes\Caching\Caching;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

/**
 * A callback class for describe_filter_callback().
 */
class Test_Problem_Log_Filters_Callbacks {

	/**
	 * A static callback.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string
	 */
	public static function to_string( $value ) {
		return '3600';
	}

	/**
	 * A method callback.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string
	 */
	public function method( $value ) {
		return '3600';
	}

	/**
	 * An invokable callback.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string
	 */
	public function __invoke( $value ) {
		return '3600';
	}
}

/**
 * A function callback for describe_filter_callback().
 *
 * @param mixed $value The value.
 *
 * @return string
 */
function wprc_test_filter_callback( $value ) {
	return '3600';
}

class Test_Problem_Log_Filters extends Caching_Test_Case {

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

	// ---------- the helpers ----------

	public function test_a_value_of_the_right_type_is_not_logged() {
		add_filter( 'wp_rest_cache/test_int', fn() => 7 );

		$this->assertSame( 7, $this->log->filter_int( 'wp_rest_cache/test_int', 1 ) );
		$this->assertSame( [], $this->rows() );
	}

	public function test_a_wrong_value_is_cast_and_logged_with_the_filter_and_callback() {
		add_filter( 'wp_rest_cache/test_int', 'wprc_test_filter_callback' );

		$this->assertSame( 3600, $this->log->filter_int( 'wp_rest_cache/test_int', 1 ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( Problem_Log::SOURCE_FILTER, $rows[0]->source );
		$this->assertSame( 'wp_rest_cache/test_int', $rows[0]->location );
		$this->assertSame( 'int', $rows[0]->expected );
		$this->assertSame( 'string', $rows[0]->received );
		$this->assertSame( 'wprc_test_filter_callback()', $rows[0]->caller );
		$this->assertSame( Problem_Log::RESULT_CAST, $rows[0]->message );
	}

	public function test_a_value_that_cannot_be_cast_is_replaced_by_the_unfiltered_value() {
		add_filter( 'wp_rest_cache/test_int', fn() => [ 5 ] );
		add_filter( 'wp_rest_cache/test_array', fn() => 'GET' );
		add_filter( 'wp_rest_cache/test_string', fn() => new stdClass() );

		$this->assertSame( 1, $this->log->filter_int( 'wp_rest_cache/test_int', 1 ) );
		$this->assertSame( [ 'GET' ], $this->log->filter_array( 'wp_rest_cache/test_array', [ 'GET' ] ) );
		$this->assertSame( 'administrator', $this->log->filter_string( 'wp_rest_cache/test_string', 'administrator' ) );
		$this->assertSame( [ Problem_Log::RESULT_DEFAULT ], array_unique( wp_list_pluck( $this->rows(), 'message' ) ) );
	}

	public function test_a_generator_is_not_an_array() {
		add_filter(
			'wp_rest_cache/test_array',
			fn() => ( function () {
				yield 'X-Total' => '7';
			} )()
		);

		$this->assertSame( [ 'a' => 'b' ], $this->log->filter_array( 'wp_rest_cache/test_array', [ 'a' => 'b' ] ) );
		$this->assertSame( 'Generator', $this->rows()[0]->received );
	}

	/**
	 * A boolean keeps the effect a loose check gives it, also when the default is true.
	 *
	 * @dataProvider provide_booleans
	 *
	 * @param mixed $returned What the callback returns.
	 * @param bool  $fallback The unfiltered value.
	 * @param bool  $expected The result.
	 */
	public function test_a_boolean_is_cast_to_its_truthiness( $returned, $fallback, $expected ) {
		add_filter( 'wp_rest_cache/test_bool', fn() => $returned );

		$this->assertSame( $expected, $this->log->filter_bool( 'wp_rest_cache/test_bool', $fallback ) );
		$this->assertSame( Problem_Log::RESULT_CAST, $this->rows()[0]->message );
	}

	/**
	 * Values a callback returns instead of a boolean.
	 *
	 * @return array<string,array{mixed,bool,bool}>
	 */
	public function provide_booleans() {
		return [
			'null, default true'     => [ null, true, false ],
			'0, default true'        => [ 0, true, false ],
			'1, default false'       => [ 1, false, true ],
			"'false', default false" => [ 'false', false, true ],
			"'', default true"       => [ '', true, false ],
			'array, default false'   => [ [ 'x' ], false, true ],
		];
	}

	public function test_a_value_no_callback_changed_is_not_blamed_on_the_filter() {
		add_filter( 'wp_rest_cache/test_int', fn( $value ) => $value );

		$this->assertSame( '5', $this->log->filter_int( 'wp_rest_cache/test_int', '5' ) );
		$this->assertSame( [], $this->rows(), 'A stored setting of the wrong type is not a problem of the filter' );
	}

	public function test_the_value_is_cast_but_not_logged_while_the_log_is_off() {
		update_option( Problem_Log::ENABLED_OPTION, '0' );
		add_filter( 'wp_rest_cache/test_int', 'wprc_test_filter_callback' );

		$this->assertSame( 3600, $this->log->filter_int( 'wp_rest_cache/test_int', 1 ) );
		$this->assertSame( [], $this->rows() );
	}

	public function test_further_arguments_reach_the_callbacks() {
		$received = null;
		add_filter(
			'wp_rest_cache/test_string',
			function ( $value, $uri, $headers ) use ( &$received ) {
				$received = [ $uri, $headers ];
				return $value;
			},
			10,
			3
		);

		$this->log->filter_string( 'wp_rest_cache/test_string', 'key', '/wp-json/wp/v2/posts', [ 'a' => 'b' ] );

		$this->assertSame( [ '/wp-json/wp/v2/posts', [ 'a' => 'b' ] ], $received );
	}

	// ---------- describe_filter_callback() ----------

	/**
	 * Every callback shape is described.
	 *
	 * @dataProvider provide_callbacks
	 *
	 * @param callable $callback The callback.
	 * @param string   $expected The description.
	 */
	public function test_the_callback_is_described( $callback, $expected ) {
		add_filter( 'wp_rest_cache/test_describe', $callback );

		$this->assertSame( $expected, Problem_Log::describe_filter_callback( 'wp_rest_cache/test_describe' ) );
	}

	/**
	 * Callback shapes.
	 *
	 * @return array<string,array{mixed,string}>
	 */
	public function provide_callbacks() {
		return [
			'function'        => [ 'wprc_test_filter_callback', 'wprc_test_filter_callback()' ],
			'static string'   => [ 'Test_Problem_Log_Filters_Callbacks::to_string', 'Test_Problem_Log_Filters_Callbacks::to_string()' ],
			'static array'    => [ [ 'Test_Problem_Log_Filters_Callbacks', 'to_string' ], 'Test_Problem_Log_Filters_Callbacks::to_string()' ],
			'object method'   => [ [ new Test_Problem_Log_Filters_Callbacks(), 'method' ], 'Test_Problem_Log_Filters_Callbacks::method()' ],
			'invokable class' => [ new Test_Problem_Log_Filters_Callbacks(), 'Test_Problem_Log_Filters_Callbacks::__invoke()' ],
		];
	}

	public function test_a_closure_is_described_with_its_file_and_line() {
		$line = __LINE__ + 1;
		add_filter( 'wp_rest_cache/test_describe', fn() => '3600' );

		$this->assertSame(
			sprintf( 'Closure (%s:%d)', basename( __FILE__ ), $line ),
			Problem_Log::describe_filter_callback( 'wp_rest_cache/test_describe' )
		);
	}

	public function test_the_last_callback_at_the_highest_priority_is_described() {
		add_filter( 'wp_rest_cache/test_describe', 'wprc_test_filter_callback', 20 );
		add_filter( 'wp_rest_cache/test_describe', 'Test_Problem_Log_Filters_Callbacks::to_string', 5 );

		$this->assertSame( 'wprc_test_filter_callback()', Problem_Log::describe_filter_callback( 'wp_rest_cache/test_describe' ) );
	}

	public function test_a_filter_without_callbacks_has_no_description() {
		$this->assertSame( '', Problem_Log::describe_filter_callback( 'wp_rest_cache/test_nothing' ) );
	}

	// ---------- the plugin's filters ----------

	public function test_a_string_timeout_is_used_as_an_integer() {
		add_filter( 'wp_rest_cache/timeout', fn() => '3600' );

		$this->assertSame( 3600, Caching::get_instance()->get_timeout( false, [ 'uri' => '/wp-json/wp/v2/posts' ] ) );
		$this->assertSame( 'wp_rest_cache/timeout', $this->rows()[0]->location );
	}

	public function test_a_capability_that_is_not_a_string_falls_back_to_administrator() {
		add_filter( 'wp_rest_cache/settings_capability', fn() => [ 'editor' ] );

		$this->assertSame( 'administrator', Admin::get_settings_capability() );
		$this->assertSame( 'wp_rest_cache/settings_capability', $this->rows()[0]->location );
	}

	public function test_skip_caching_with_a_truthy_string_skips() {
		$api = new Endpoint_Api();
		$this->set_private_property( $api, 'request', new WP_REST_Request() );
		add_filter( 'wp_rest_cache/skip_caching', fn() => 'yes' );

		$this->assertTrue( $api->skip_caching( false ) );
		$this->assertSame( 'wp_rest_cache/skip_caching', $this->rows()[0]->location );
	}

	/**
	 * A cache key filter that returns something else than a string falls back to the unfiltered key, in the lookup and
	 * again before saving, so both use the same key and the response is cached.
	 */
	public function test_a_cache_key_that_is_not_a_string_is_the_same_on_lookup_and_save() {
		update_option( 'wp_rest_cache_allowed_endpoints', [ 'wp/v2' => [ 'posts' ] ] );
		$_SERVER['REQUEST_URI']    = '/wp-json/wp/v2/posts';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		add_filter( 'wp_rest_cache/cache_key', fn() => [ 'not', 'a', 'key' ] );

		$api = new Endpoint_Api();
		$this->invoke_private( $api, 'build_cache_key', [] );
		$key = $this->get_private_property( $api, 'cache_key' );
		$this->set_private_property( $api, 'request', new WP_REST_Request() );
		$this->set_private_property( $api, 'request_body', '' );

		$this->assertIsString( $key );
		$this->assertTrue( $this->invoke_private( $api, 'cache_key_is_consistent', [] ) );
	}
}
