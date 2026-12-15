<?php
/**
 * Tests for the Access-Control-Allow-Methods list of a cached response (WordPress 7.2+ behaviour): the methods the
 * response set itself, the `rest_allowed_cors_methods` filter and the request passed to it.
 *
 * Sending the header itself is covered in test-class-exit-paths.php, as header() needs a separate process.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\API\Endpoint_Api;

/**
 * @covers \WP_Rest_Cache_Plugin\Includes\API\Endpoint_Api
 */
class Test_Endpoint_Api_Cors extends Caching_Test_Case {

	/** @var Endpoint_Api */
	private $api;

	/** @var array<string,mixed> Snapshot of the $_SERVER and $_GET keys we mutate, restored in tear_down. */
	private $backup = [];

	public function set_up() {
		parent::set_up();
		$this->backup = [
			'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
			'rest_route'     => $_GET['rest_route'] ?? null,
		];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset( $_GET['rest_route'] );

		$this->api = new Endpoint_Api();
		$this->set_private_property( $this->api, 'request_uri', '/wp-json/wp/v2/posts?per_page=10' );
	}

	public function tear_down() {
		if ( null === $this->backup['REQUEST_METHOD'] ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->backup['REQUEST_METHOD'];
		}
		if ( null === $this->backup['rest_route'] ) {
			unset( $_GET['rest_route'] );
		} else {
			$_GET['rest_route'] = $this->backup['rest_route'];
		}
		remove_all_filters( 'rest_allowed_cors_methods' );
		parent::tear_down();
	}

	/**
	 * Get the methods for the Access-Control-Allow-Methods header for a cached response with these headers.
	 *
	 * @param array<string,string> $headers The cached headers.
	 * @return string[]
	 */
	private function get_methods( array $headers = [] ) {
		return $this->invoke_private( $this->api, 'get_cors_allowed_methods', [ $headers ] );
	}

	public function test_without_methods_of_its_own_the_default_list_is_used() {
		$this->assertSame( Endpoint_Api::DEFAULT_CORS_METHODS, $this->get_methods( [ 'X-Foo' => 'bar' ] ) );
	}

	public function test_the_methods_the_response_set_itself_are_used() {
		$this->assertSame( [ 'GET', 'PURGE' ], $this->get_methods( [ 'Access-Control-Allow-Methods' => 'GET, PURGE' ] ) );
	}

	public function test_the_filter_result_is_used() {
		add_filter(
			'rest_allowed_cors_methods',
			function () {
				return [ 'GET', 'OPTIONS' ];
			}
		);

		$this->assertSame( [ 'GET', 'OPTIONS' ], $this->get_methods() );
	}

	public function test_a_comma_separated_filter_result_is_split() {
		add_filter(
			'rest_allowed_cors_methods',
			function () {
				return 'GET, POST';
			}
		);

		$this->assertSame( [ 'GET', 'POST' ], $this->get_methods() );
	}

	public function test_an_empty_filter_result_gives_an_empty_list() {
		add_filter( 'rest_allowed_cors_methods', '__return_empty_array' );

		$this->assertSame( [], $this->get_methods() );
	}

	public function test_an_invalid_filter_result_is_ignored() {
		add_filter(
			'rest_allowed_cors_methods',
			function () {
				return 42;
			}
		);

		$this->assertSame( [ 'GET', 'PURGE' ], $this->get_methods( [ 'access-control-allow-methods' => 'GET, PURGE' ] ) );
	}

	public function test_invalid_method_tokens_are_dropped() {
		add_filter(
			'rest_allowed_cors_methods',
			function () {
				return [ 'GET', 'X-Injected:1', 'B@D', 'GET', 5 ];
			}
		);

		$this->assertSame( [ 'GET' ], $this->get_methods() );
	}

	public function test_a_method_with_a_line_break_cannot_inject_a_header() {
		add_filter(
			'rest_allowed_cors_methods',
			function () {
				return [ "POST\r\nX-Injected: 1" ];
			}
		);

		foreach ( $this->get_methods() as $method ) {
			$this->assertStringNotContainsString( ':', $method );
			$this->assertStringNotContainsString( "\r", $method );
			$this->assertStringNotContainsString( "\n", $method );
		}
	}

	public function test_the_filter_gets_a_request_with_the_method_and_route_of_the_current_request() {
		$received = null;
		add_filter(
			'rest_allowed_cors_methods',
			function ( array $methods, WP_REST_Request $request ) use ( &$received ) {
				$received = $request;
				return $methods;
			},
			10,
			2
		);

		$this->get_methods();

		$this->assertInstanceOf( WP_REST_Request::class, $received );
		$this->assertSame( 'GET', $received->get_method() );
		$this->assertSame( '/wp/v2/posts', $received->get_route() );
	}

	public function test_the_route_is_taken_from_the_rest_route_parameter() {
		$this->set_private_property( $this->api, 'request_uri', '/?rest_route=%2Fwp%2Fv2%2Fpages%2F' );
		$_GET['rest_route'] = '/wp/v2/pages/';

		$this->assertSame( '/wp/v2/pages', $this->invoke_private( $this->api, 'get_rest_route', [] ) );
	}

	public function test_the_route_is_url_decoded() {
		$this->set_private_property( $this->api, 'request_uri', '/wp-json/wp/v2/posts/%31' );

		$this->assertSame( '/wp/v2/posts/1', $this->invoke_private( $this->api, 'get_rest_route', [] ) );
	}

	public function test_the_route_of_the_rest_index_is_a_slash() {
		$this->set_private_property( $this->api, 'request_uri', '/wp-json' );

		$this->assertSame( '/', $this->invoke_private( $this->api, 'get_rest_route', [] ) );
	}

	public function test_the_cached_request_headers_are_kept_on_the_request() {
		$request = new WP_REST_Request();
		$request->set_header( 'X-Foo', 'bar' );
		$this->set_private_property( $this->api, 'request', $request );

		$cors_request = $this->invoke_private( $this->api, 'get_cors_request', [] );

		$this->assertSame( 'bar', $cors_request->get_header( 'X-Foo' ) );
		$this->assertNotSame( $request, $cors_request, 'The request used for the cache key must not be changed.' );
		$this->assertSame( '', $request->get_route() );
	}
}
