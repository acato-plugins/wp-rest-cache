<?php
/**
 * Arguments of the plugin's public methods in the problem log.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\Caching\Caching;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

class Test_Problem_Log_Arguments extends Caching_Test_Case {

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

	/**
	 * IDs WordPress passes are accepted without an entry, also as numeric strings.
	 *
	 * @dataProvider provide_valid_ids
	 *
	 * @param mixed $value    The argument.
	 * @param int   $expected The ID.
	 */
	public function test_an_id_from_wordpress_is_not_a_problem( $value, $expected ) {
		$this->assertSame( $expected, $this->log->argument_id( $value, Caching::class . '::deleted_user', 'user_id' ) );
		$this->assertSame( [], $this->rows() );
	}

	/**
	 * Valid IDs.
	 *
	 * @return array<string,array{mixed,int}>
	 */
	public function provide_valid_ids() {
		return [
			'int'            => [ 42, 42 ],
			'numeric string' => [ '42', 42 ],
			'zero'           => [ 0, 0 ],
		];
	}

	/**
	 * Values that can't be an ID are logged with the method and argument, and the call is skipped.
	 *
	 * @dataProvider provide_invalid_ids
	 *
	 * @param mixed  $value    The argument.
	 * @param string $received The received type in the log.
	 */
	public function test_a_value_that_cannot_be_an_id_is_logged_and_skipped( $value, $received ) {
		$this->assertNull( $this->log->argument_id( $value, Caching::class . '::deleted_user', 'user_id' ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( Problem_Log::SOURCE_ARGUMENT, $rows[0]->source );
		$this->assertSame( 'Caching::deleted_user() $user_id', $rows[0]->location );
		$this->assertSame( 'int', $rows[0]->expected );
		$this->assertSame( $received, $rows[0]->received );
		$this->assertSame( Problem_Log::RESULT_SKIPPED, $rows[0]->message );
	}

	/**
	 * Invalid IDs.
	 *
	 * @return array<string,array{mixed,string}>
	 */
	public function provide_invalid_ids() {
		return [
			'null'     => [ null, 'null' ],
			'slug'     => [ 'hello-world', 'string' ],
			'negative' => [ -1, 'int' ],
			'array'    => [ [ 42 ], 'array' ],
			'object'   => [ new stdClass(), 'stdClass' ],
		];
	}

	public function test_a_number_for_a_string_is_cast_and_logged() {
		$this->assertSame( '12', $this->log->argument_string( 12, Caching::class . '::delete_cache', 'cache_key' ) );
		$this->assertSame( Problem_Log::RESULT_CAST, $this->rows()[0]->message );
	}

	public function test_any_object_counts_as_a_post() {
		$this->assertTrue( $this->log->argument_object( (object) [ 'post_type' => 'post' ], 'WP_Post', Caching::class . '::save_post', 'post' ) );
		$this->assertFalse( $this->log->argument_object( 42, 'WP_Post', Caching::class . '::save_post', 'post' ) );
		$this->assertSame( 'WP_Post', $this->rows()[0]->expected );
	}

	public function test_delete_related_caches_with_an_invalid_id_flushes_nothing() {
		$this->assertSame( 0, Caching::get_instance()->delete_related_caches( [ 42 ], 'post' ) );
		$this->assertSame( 'Caching::delete_related_caches() $id', $this->rows()[0]->location );
	}

	public function test_delete_object_type_caches_with_an_array_flushes_nothing() {
		$this->assertSame( 0, Caching::get_instance()->delete_object_type_caches( [ 'post' ] ) );
		$this->assertSame( 'Caching::delete_object_type_caches() $object_type', $this->rows()[0]->location );
	}

	public function test_delete_cache_by_endpoint_with_an_array_returns_false() {
		$this->assertFalse( Caching::get_instance()->delete_cache_by_endpoint( [ '/wp-json/wp/v2/posts' ] ) );
		$this->assertSame( 'Caching::delete_cache_by_endpoint() $endpoint', $this->rows()[0]->location );
	}

	public function test_save_post_without_a_post_object_does_nothing() {
		Caching::get_instance()->save_post( 42, null, true );

		$this->assertSame( 'Caching::save_post() $post', $this->rows()[0]->location );
	}

	public function test_a_skipped_call_is_described_in_the_log_tab() {
		$this->assertSame( 'The call was skipped.', \WP_Rest_Cache_Plugin\Admin\Log_Admin::describe_message( Problem_Log::RESULT_SKIPPED ) );
	}
}
