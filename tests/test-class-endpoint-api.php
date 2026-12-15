<?php
/**
 * Tests for the Endpoint_Api class — the REST request-caching path.
 *
 * Focus is the testable-in-CLI surface: URI normalization, cache-key derivation, response
 * inspection (save_cache_headers / save_cache), and the skip-decision tree (skip_caching).
 * The full `get_api_cache` orchestrator exits the process on cache hit, so it isn't covered
 * here — that needs a separate process-isolation harness.
 *
 * The class uses `filter_var( $_SERVER[ ... ], ... )` (not `filter_input(INPUT_SERVER, ... )`),
 * which means runtime mutations of $_SERVER actually flow through. The `filter_has_var(INPUT_GET)`
 * branch in skip_caching is the one branch tied to SAPI request startup and is documented
 * as skipped.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\API\Endpoint_Api;
use WP_Rest_Cache_Plugin\Includes\Caching\Caching;
use WP_Rest_Cache_Plugin\Includes\Util;

/**
 * @covers \WP_Rest_Cache_Plugin\Includes\API\Endpoint_Api
 */
class Test_Endpoint_Api extends Caching_Test_Case {

	/** @var array<string,mixed> Snapshot of $_SERVER keys we mutate, restored in tear_down. */
	private $server_backup = [];

	public function set_up() {
		parent::set_up();
		$this->server_backup = [
			'REQUEST_URI'    => $_SERVER['REQUEST_URI']    ?? null,
			'REQUEST_METHOD'  => $_SERVER['REQUEST_METHOD'] ?? null,
			'HTTP_X_WP_NONCE' => $_SERVER['HTTP_X_WP_NONCE'] ?? null,
			'QUERY_STRING'    => $_SERVER['QUERY_STRING'] ?? null,
		];
	}

	public function tear_down() {
		foreach ( $this->server_backup as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}
		parent::tear_down();
	}

	// ---------- build_request_uri ----------

	public function test_build_request_uri_strips_trailing_slash() {
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts/';

		$api    = new Endpoint_Api();
		$result = $this->invoke_private( $api, 'build_request_uri', [] );

		$this->assertSame( '/wp-json/wp/v2/posts', $result );
	}

	public function test_build_request_uri_sorts_query_parameters_alphabetically() {
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts?per_page=10&page=2&context=view';

		$api    = new Endpoint_Api();
		$result = $this->invoke_private( $api, 'build_request_uri', [] );

		$this->assertSame( '/wp-json/wp/v2/posts?context=view&page=2&per_page=10', $result );
	}

	public function test_build_request_uri_drops_uncached_parameters_from_query_string() {
		// Anything listed in `wp_rest_cache_uncached_parameters` is stripped so cache keys
		// don't fragment on cache-busting params (timestamps, request IDs, etc.).
		update_option( 'wp_rest_cache_uncached_parameters', [ '_t', 'nonce' ] );
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts?a=1&_t=999&nonce=xyz&b=2';

		$api    = new Endpoint_Api();
		$result = $this->invoke_private( $api, 'build_request_uri', [] );

		$this->assertSame( '/wp-json/wp/v2/posts?a=1&b=2', $result );
	}

	public function test_build_request_uri_collapses_leading_double_slash() {
		$_SERVER['REQUEST_URI'] = '//wp-json/wp/v2/posts';

		$api    = new Endpoint_Api();
		$result = $this->invoke_private( $api, 'build_request_uri', [] );

		$this->assertSame( '/wp-json/wp/v2/posts', $result );
	}

	public function test_build_request_uri_strips_home_url_prefix() {
		$_SERVER['REQUEST_URI'] = Util::get_home_url() . '/wp-json/wp/v2/posts';

		$api    = new Endpoint_Api();
		$result = $this->invoke_private( $api, 'build_request_uri', [] );

		$this->assertSame( '/wp-json/wp/v2/posts', $result );
	}

	public function test_build_request_uri_does_not_strip_home_url_inside_the_query_string() {
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts?slug=b&sl' . Util::get_home_url() . 'ug=a';

		$api    = new Endpoint_Api();
		$result = $this->invoke_private( $api, 'build_request_uri', [] );

		$this->assertStringContainsString( 'slug=b', $result );
		$this->assertStringNotContainsString( 'slug=a', $result );
	}

	public function test_build_request_uri_is_ambiguous_when_sanitizing_changes_the_uri() {
		$_SERVER['REQUEST_URI'] = "/wp-json/wp/v2/posts?_fields=id&sl\xFFug=a";

		$api = new Endpoint_Api();
		$this->invoke_private( $api, 'build_request_uri', [] );

		$this->assertTrue( $this->get_private_property( $api, 'request_uri_is_ambiguous' ) );
	}

	public function test_build_request_uri_is_ambiguous_when_query_string_differs() {
		$_SERVER['REQUEST_URI']  = '/wp-json/wp/v2/posts?slug=a';
		$_SERVER['QUERY_STRING'] = 'slug=b';

		$api = new Endpoint_Api();
		$this->invoke_private( $api, 'build_request_uri', [] );

		$this->assertTrue( $this->get_private_property( $api, 'request_uri_is_ambiguous' ) );
	}

	public function test_build_request_uri_allows_extra_parameters_in_query_string() {
		// A web server rewrite can add parameters, e.g. rest_route.
		$_SERVER['REQUEST_URI']  = '/wp-json/wp/v2/posts?slug=a';
		$_SERVER['QUERY_STRING'] = 'rest_route=/wp/v2/posts&slug=a';

		$api = new Endpoint_Api();
		$this->invoke_private( $api, 'build_request_uri', [] );

		$this->assertFalse( $this->get_private_property( $api, 'request_uri_is_ambiguous' ) );
	}

	public function test_skip_caching_when_request_uri_is_ambiguous() {
		$_SERVER['REQUEST_URI']    = '/wp-json/wp/v2/posts?slug=a';
		$_SERVER['QUERY_STRING']   = 'slug=b';
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$api = new Endpoint_Api();
		$this->invoke_private( $api, 'build_cache_key', [] );

		$this->assertTrue( $api->skip_caching() );
	}

	// ---------- build_cache_key ----------

	public function test_build_cache_key_is_stable_for_identical_requests() {
		$_SERVER['REQUEST_URI']    = '/wp-json/wp/v2/posts';
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$key_a = $this->build_key();
		$key_b = $this->build_key();

		$this->assertSame( $key_a, $key_b );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $key_a );
	}

	public function test_build_cache_key_differs_when_uri_differs() {
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';
		$key_a                  = $this->build_key();

		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/pages';
		$key_b                  = $this->build_key();

		$this->assertNotSame( $key_a, $key_b );
	}

	public function test_build_cache_key_treats_get_method_as_empty_for_backward_compat() {
		// GET and "no method given" must produce the same key — protects against a key
		// fragmentation surprise when the request method header is absent vs. literal GET.
		$_SERVER['REQUEST_URI']    = '/wp-json/wp/v2/posts';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$key_get                   = $this->build_key();

		unset( $_SERVER['REQUEST_METHOD'] );
		$key_unset = $this->build_key();

		$this->assertSame( $key_get, $key_unset );
	}

	public function test_build_cache_key_differs_for_non_get_methods() {
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$key_get                   = $this->build_key();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$key_post                  = $this->build_key();

		$this->assertNotSame( $key_get, $key_post );
	}

	public function test_cache_key_filter_can_override_the_generated_key() {
		add_filter(
			'wp_rest_cache/cache_key',
			fn( $key ) => 'overridden-' . substr( $key, 0, 8 )
		);

		$_SERVER['REQUEST_URI']    = '/wp-json/wp/v2/posts';
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$key = $this->build_key();

		$this->assertStringStartsWith( 'overridden-', $key );
	}

	public function test_build_cache_key_is_unique_per_session_for_nonce_requests() {
		$_SERVER['REQUEST_URI']     = '/wp-json/wp/v2/posts';
		$_SERVER['REQUEST_METHOD']  = 'GET';
		$_SERVER['HTTP_X_WP_NONCE'] = 'some-nonce-value';

		$key_anonymous = $this->build_key();

		$_COOKIE['wordpress_logged_in_abc'] = 'admin|123|token|hmac';
		$key_session_a                      = $this->build_key();

		$_COOKIE['wordpress_logged_in_abc'] = 'editor|456|token|hmac';
		$key_session_b                      = $this->build_key();

		unset( $_COOKIE['wordpress_logged_in_abc'] );

		$this->assertNotSame( $key_anonymous, $key_session_a );
		$this->assertNotSame( $key_session_a, $key_session_b );
	}

	public function test_build_cache_key_ignores_session_cookie_without_nonce() {
		// Without a nonce WordPress treats the request as anonymous, so it should share the anonymous cache.
		$_SERVER['REQUEST_URI']    = '/wp-json/wp/v2/posts';
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$key_anonymous = $this->build_key();

		$_COOKIE['wordpress_logged_in_abc'] = 'admin|123|token|hmac';
		$key_cookie                         = $this->build_key();

		unset( $_COOKIE['wordpress_logged_in_abc'] );

		$this->assertSame( $key_anonymous, $key_cookie );
	}

	// ---------- save_cache_headers ----------

	public function test_save_cache_headers_captures_response_headers_into_endpoint_state() {
		$response = new WP_HTTP_Response( null, 200, [ 'X-Total' => '42' ] );

		$api = new Endpoint_Api();
		$this->assertFalse( $api->save_cache_headers( false, $response ) );

		$captured = $this->get_private_property( $api, 'response_headers' );
		$this->assertArrayHasKey( 'X-Total', $captured );
		$this->assertSame( '42', $captured['X-Total'] );
	}

	public function test_save_cache_headers_passes_served_value_through_unchanged() {
		// save_cache_headers is hooked at priority 9999 onto rest_pre_serve_request, so its
		// return value must match the $served it was given.
		$response = new WP_HTTP_Response( null, 200, [] );

		$api = new Endpoint_Api();

		$this->assertFalse( $api->save_cache_headers( false, $response ) );
		$this->assertTrue( $api->save_cache_headers( true, $response ) );
	}

	public function test_cache_headers_filter_can_replace_headers_before_capture() {
		$response = new WP_HTTP_Response( null, 200, [ 'X-Total' => '42' ] );

		add_filter(
			'wp_rest_cache/cache_headers',
			fn( $headers ) => array_merge( $headers, [ 'X-Custom' => 'injected' ] )
		);

		$api = new Endpoint_Api();
		$api->save_cache_headers( false, $response );

		$captured = $this->get_private_property( $api, 'response_headers' );
		$this->assertSame( 'injected', $captured['X-Custom'] );
	}

	// ---------- save_cache ----------

	public function test_save_cache_does_not_persist_when_the_cache_key_filter_was_added_after_the_lookup() {
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts', 'GET' );
		$key = $this->get_private_property( $api, 'cache_key' );
		$this->set_private_property( $api, 'cache_key_filter_args', [ $key, '/wp-json/wp/v2/posts', [], '' ] );
		$this->setExpectedIncorrectUsage( 'wp_rest_cache/cache_key' );

		// A callback added by a regular plugin or the theme, after the Must-Use plugin looked up the cache.
		add_filter(
			'wp_rest_cache/cache_key',
			function ( $cache_key ) {
				return md5( $cache_key . 'user-42' );
			}
		);

		$api->save_cache( [ 'id' => 1 ] );

		$this->assertSame( 0, $this->count_cache_rows() );
	}

	public function test_save_cache_persists_when_the_cache_key_filter_returns_the_same_key() {
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts', 'GET' );
		$key = $this->get_private_property( $api, 'cache_key' );
		$this->set_private_property( $api, 'cache_key_filter_args', [ $key, '/wp-json/wp/v2/posts', [], '' ] );

		$api->save_cache( [ 'id' => 1 ] );

		$this->assertSame( 1, $this->count_cache_rows() );
	}

	public function test_save_cache_does_not_persist_when_skip_caching_was_added_after_the_lookup() {
		update_option( 'wp_rest_cache_allowed_endpoints', [ 'wp/v2' => [ 'posts' ] ] );
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts', 'GET' );
		$this->set_private_property( $api, 'request', new \WP_REST_Request() );
		$this->set_private_property( $api, 'request_body', '' );

		add_filter( 'wp_rest_cache/skip_caching', '__return_true' );

		$api->save_cache( [ 'id' => 1 ] );

		$this->assertSame( 0, $this->count_cache_rows() );
	}

	/**
	 * A skip filter callback of a regular plugin that throws (like PublishPress Revisions 3.5.15, which merges an
	 * undefined variable) runs for the first time when the response is saved: the response is sent uncached instead of
	 * the request ending in a fatal error.
	 *
	 * @dataProvider provide_late_filters
	 *
	 * @param string $hook The filter the failing callback is added to.
	 */
	public function test_save_cache_sends_the_response_uncached_when_a_late_filter_callback_throws( $hook ) {
		update_option( 'wp_rest_cache_allowed_endpoints', [ 'wp/v2' => [ 'posts' ] ] );
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts', 'GET' );
		$key = $this->get_private_property( $api, 'cache_key' );
		$this->set_private_property( $api, 'cache_key_filter_args', [ $key, '/wp-json/wp/v2/posts', [], '' ] );
		$this->set_private_property( $api, 'request', new \WP_REST_Request() );
		$this->set_private_property( $api, 'request_body', '' );

		add_filter(
			$hook,
			function () {
				return array_merge( null, [ 'rvy_ajax_field' ] ); // @phpstan-ignore argument.type
			}
		);
		// Record the warning instead of triggering it.
		$errors = [];
		$record = function ( $trigger, $function_name, $message ) use ( &$errors ) {
			$errors[] = $message;
			return false;
		};
		add_filter( 'wp_trigger_error_trigger_error', $record, 10, 3 );

		$result = $api->save_cache( [ 'id' => 1 ] );

		$this->assertSame( [ 'id' => 1 ], $result, 'The response is still sent' );
		$this->assertSame( 0, $this->count_cache_rows() );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'array_merge(): Argument #1', $errors[0] );
	}

	/**
	 * The filters that run again when a response is saved.
	 *
	 * @return array<string,array{string}>
	 */
	public function provide_late_filters() {
		return [
			'skip caching' => [ 'wp_rest_cache/skip_caching' ],
			'cache key'    => [ 'wp_rest_cache/cache_key' ],
		];
	}

	public function test_save_cache_does_not_persist_when_data_status_is_not_200() {
		// `data.status` is what WP REST sets when the handler returns a WP_Error.
		$result = [ 'data' => [ 'status' => 404 ] ];

		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/missing', 'GET' );

		$returned = $api->save_cache( $result );

		$this->assertSame( $result, $returned, 'save_cache must always return its input' );
		$this->assertSame( 0, $this->count_cache_rows() );
	}

	public function test_save_cache_caches_a_normal_200_response() {
		$result = [ 'id' => 1, 'title' => 'hello' ];

		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts/1', 'GET' );

		$api->save_cache( $result );

		$this->assertSame( 1, $this->count_cache_rows() );
		global $wpdb;
		$row = $wpdb->get_row(
			"SELECT request_uri, request_method, cache_type FROM `{$wpdb->prefix}wrc_caches`",
			ARRAY_A
		);
		$this->assertSame( '/wp-json/wp/v2/posts/1', $row['request_uri'] );
		$this->assertSame( 'GET', $row['request_method'] );
		$this->assertSame( 'endpoint', $row['cache_type'] );
	}

	public function test_save_cache_caches_a_scalar_response_without_a_fatal() {
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/test/v1/status', 'GET' );

		$returned = $api->save_cache( 'ok' );

		$this->assertSame( 'ok', $returned );
		$this->assertSame( 1, $this->count_cache_rows() );
		global $wpdb;
		$row = $wpdb->get_row( "SELECT object_type, is_single FROM `{$wpdb->prefix}wrc_caches`", ARRAY_A );
		$this->assertSame( 'unknown', $row['object_type'] );
		$this->assertSame( '0', $row['is_single'] );
	}

	public function test_save_cache_returns_the_original_result_to_later_callbacks() {
		$result = [ 'id' => 1, 'title' => [ 'rendered' => 'hello' ] ];

		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts/1', 'GET' );

		$returned = $api->save_cache( $result );

		$this->assertSame( $result, $returned, 'Later rest_pre_echo_response callbacks must still get an array' );
		$this->assertSame( 1, $this->count_cache_rows() );
	}

	public function test_save_cache_skips_empty_result_set_by_default() {
		// Default `wp_rest_cache/skip_empty_result_set` is true — empty bodies aren't cached.
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/empty', 'GET' );

		$api->save_cache( [] );

		$this->assertSame( 0, $this->count_cache_rows() );
	}

	public function test_save_cache_caches_empty_result_when_skip_filter_returns_false() {
		// Returning false from skip_empty_result_set allows caching of empty arrays
		// (useful for "no results" queries where the empty answer is itself a result).
		add_filter( 'wp_rest_cache/skip_empty_result_set', '__return_false' );

		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/empty', 'GET' );

		$api->save_cache( [] );

		$this->assertSame( 1, $this->count_cache_rows() );
	}

	public function test_save_cache_caches_non_get_method_when_arranged() {
		$result = [ 'id' => 99 ];

		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts/99', 'POST' );

		$api->save_cache( $result );

		global $wpdb;
		$method = $wpdb->get_var( "SELECT request_method FROM `{$wpdb->prefix}wrc_caches`" );
		$this->assertSame( 'POST', $method );
	}

	public function test_save_cache_does_not_persist_response_generated_for_authenticated_user() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/users', 'GET' );

		$result = [ [ 'id' => 1, 'email' => 'admin@example.com' ] ];
		$this->assertSame( $result, $api->save_cache( $result ) );
		$this->assertSame( 0, $this->count_cache_rows() );

		wp_set_current_user( 0 );
	}

	public function test_save_cache_persists_authenticated_response_when_cache_key_is_user_specific() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/users', 'GET' );
		$this->set_private_property( $api, 'cache_key_is_user_specific', true );

		$api->save_cache( [ [ 'id' => 1 ] ] );

		$this->assertSame( 1, $this->count_cache_rows() );

		wp_set_current_user( 0 );
	}

	public function test_cache_authenticated_response_filter_allows_caching() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'wp_rest_cache/cache_authenticated_response', '__return_true' );

		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/users', 'GET' );

		$api->save_cache( [ [ 'id' => 1 ] ] );

		$this->assertSame( 1, $this->count_cache_rows() );

		wp_set_current_user( 0 );
	}

	public function test_build_cache_key_differs_when_request_has_a_body() {
		$_SERVER['REQUEST_URI']    = '/wp-json/wp/v2/pages/1';
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertSame( $this->build_key(), $this->build_key_with_body( '' ) );
		$this->assertNotSame( $this->build_key(), $this->build_key_with_body( '{"id":2}' ) );
		$this->assertNotSame( $this->build_key_with_body( '{"id":2}' ), $this->build_key_with_body( '{"id":3}' ) );
	}

	public function test_save_cache_does_not_persist_response_generated_for_another_method() {
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/pages/1', 'GET' );

		$api->save_cache( [ 'id' => 1 ], null, new \WP_REST_Request( 'OPTIONS', '/wp/v2/pages/1' ) );

		$this->assertSame( 0, $this->count_cache_rows() );
	}

	public function test_save_cache_persists_response_generated_for_the_same_method() {
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/pages/1', 'GET' );

		$api->save_cache( [ 'id' => 1 ], null, new \WP_REST_Request( 'GET', '/wp/v2/pages/1' ) );

		$this->assertSame( 1, $this->count_cache_rows() );
	}

	public function test_save_cache_does_not_persist_when_request_lacks_a_key_parameter() {
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts?slug=a', 'GET' );

		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_query_params( [ 'slhttp://example.org/ug' => 'a' ] );
		$api->save_cache( [ [ 'id' => 1 ] ], null, $request );

		$this->assertSame( 0, $this->count_cache_rows() );
	}

	public function test_save_cache_persists_when_request_has_all_key_parameters() {
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts?slug=a', 'GET' );

		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_query_params( [ 'slug' => 'a' ] );
		$api->save_cache( [ [ 'id' => 1 ] ], null, $request );

		$this->assertSame( 1, $this->count_cache_rows() );
	}

	public function test_save_cache_uses_route_object_type_when_response_has_no_type() {
		global $wpdb;
		$api = new Endpoint_Api();
		$this->arrange_request( $api, '/wp-json/wp/v2/posts?_fields=id%2Cslug&slug=a', 'GET' );

		$request = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_query_params( [ '_fields' => 'id,slug', 'slug' => 'a' ] );
		$api->save_cache( [ [ 'id' => 1, 'slug' => 'a' ] ], null, $request );

		$this->assertSame( 'post', $wpdb->get_var( "SELECT `object_type` FROM `{$wpdb->prefix}wrc_caches`" ) );
	}

	public function test_get_route_object_type() {
		$api = new Endpoint_Api();

		$this->assertSame( 'post', $this->invoke_private( $api, 'get_route_object_type', [ '/wp/v2/posts/1' ] ) );
		$this->assertSame( 'page', $this->invoke_private( $api, 'get_route_object_type', [ '/wp/v2/pages' ] ) );
		$this->assertSame( 'post_tag', $this->invoke_private( $api, 'get_route_object_type', [ '/wp/v2/tags' ] ) );
		$this->assertSame( '', $this->invoke_private( $api, 'get_route_object_type', [ '/wp/v2/postsx' ] ) );
	}

	// ----- helpers -----

	/**
	 * Build the cache key end-to-end with a planted raw request body.
	 */
	private function build_key_with_body( $body ) {
		$api = new Endpoint_Api();
		$this->set_private_property( $api, 'request_body', $body );
		$this->invoke_private( $api, 'build_cache_key', [] );
		return $this->get_private_property( $api, 'cache_key' );
	}

	/**
	 * Build the cache key end-to-end (build_cache_key → reads private $cache_key).
	 */
	private function build_key() {
		$api = new Endpoint_Api();
		$this->invoke_private( $api, 'build_cache_key', [] );
		return $this->get_private_property( $api, 'cache_key' );
	}

	/**
	 * Plant the request state Endpoint_Api needs before save_cache reads it (instead of
	 * running the full build_cache_key flow with its $_SERVER reads — save_cache also reads
	 * REQUEST_METHOD directly and gates on http_response_code(), so set both).
	 */
	private function arrange_request( Endpoint_Api $api, $uri, $method ) {
		$this->set_private_property( $api, 'request_uri', $uri );
		$this->set_private_property( $api, 'cache_key', md5( $uri . $method ) );
		$this->set_private_property( $api, 'request_headers', [] );
		$_SERVER['REQUEST_METHOD'] = $method;
		// http_response_code is set to 200 once in tests/bootstrap.php; can't be changed
		// after WP test-lib output begins.
	}

	private function count_cache_rows() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}wrc_caches`" );
	}
}
