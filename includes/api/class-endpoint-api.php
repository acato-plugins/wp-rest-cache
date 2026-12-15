<?php
/**
 * API for endpoint caching.
 *
 * @link: https://www.acato.nl
 * @since 2018.1
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Includes/API
 */

namespace WP_Rest_Cache_Plugin\Includes\API;

use WP_Rest_Cache_Plugin\Includes\Caching\Credential_Skips;
use WP_Rest_Cache_Plugin\Includes\Util;
use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

/**
 * API for endpoint caching.
 *
 * Caches complete endpoints and handles the deletion if single items are updated.
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Includes/API
 * @author:    Richard Korthuis - Acato <richardkorthuis@acato.nl>
 */
class Endpoint_Api {

	/**
	 * The methods in the Access-Control-Allow-Methods header WordPress core sends by default.
	 *
	 * @var string[]
	 */
	const DEFAULT_CORS_METHODS = [ 'OPTIONS', 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ];

	/**
	 * The requested URI.
	 *
	 * @access private
	 * @var    string $request_uri The requested URI string.
	 */
	private $request_uri;

	/**
	 * Whether the normalised request URI might not describe the request WordPress core handles.
	 *
	 * @access private
	 * @var    bool $request_uri_is_ambiguous True if the request URI can not safely be used in the cache key.
	 */
	private $request_uri_is_ambiguous = false;

	/**
	 * The current cache key.
	 *
	 * @access private
	 * @var    string $cache_key The current cache key.
	 */
	private $cache_key;

	/**
	 * The cache key before the `wp_rest_cache/cache_key` filter, and the other arguments passed to that filter.
	 *
	 * @access private
	 * @var    array<int,mixed> $cache_key_filter_args The filter arguments.
	 */
	private $cache_key_filter_args = [];

	/**
	 * The response headers that need to be send with the cached call.
	 *
	 * @access private
	 * @var    array<string,string> $response_headers The response headers.
	 */
	private $response_headers = array(
		'Content-Type'                  => 'application/json; charset=UTF-8',
		'X-WP-Cached-Call'              => 'served-cache',
		'X-Robots-Tag'                  => 'noindex',
		'X-Content-Type-Options'        => 'nosniff',
		'Access-Control-Expose-Headers' => 'X-WP-Total, X-WP-TotalPages',
		'Access-Control-Allow-Headers'  => 'Authorization, Content-Type',
	);

	/**
	 * The request headers that need to be used to distinguish separate caches.
	 *
	 * @access private
	 * @var    array<string,string> $request_headers The request headers.
	 */
	private $request_headers = array();

	/**
	 * The request object for the current request.
	 *
	 * @access private
	 * @var    \WP_REST_Request|null $request The request object, null until a request is being served.
	 */
	private $request;

	/**
	 * Whether the current cache key contains a credential (session or Authorization header) specific part.
	 *
	 * @access private
	 * @var    bool $cache_key_is_user_specific True if the cache key is unique per set of credentials.
	 */
	private $cache_key_is_user_specific = false;

	/**
	 * The raw body of the current request.
	 *
	 * @access private
	 * @var    string|null $request_body The raw request body, null if not read yet.
	 */
	private $request_body = null;

	/**
	 * The default WordPress REST endpoints, that can be cached.
	 *
	 * @access private
	 * @var    array<string,array<int,string>> $wordpress_endpoints An array of default WordPress endpoints.
	 */
	private $wordpress_endpoints = array(
		'wp/v2' => array(
			'statuses',
			'taxonomies',
			'types',
			'users',
			'comments',
		),
	);

	/**
	 * Get the requested URI.
	 *
	 * @return string The request URI.
	 */
	private function build_request_uri() {
		$this->request_uri_is_ambiguous = false;

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with its sanitized version below.
		$raw_request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		// No filter_input, see https://stackoverflow.com/questions/25232975/php-filter-inputinput-server-request-method-returns-null/36205923.
		$request_uri = (string) filter_var( $raw_request_uri, FILTER_SANITIZE_URL );
		// WordPress core uses the unsanitized URI, if sanitizing changes it the cache key would describe another request.
		if ( $request_uri !== $raw_request_uri ) {
			$this->request_uri_is_ambiguous = true;
		}

		// Remove home_url from the start of request_uri (for absolute request URIs). Never remove it anywhere else, it
		// could be part of a parameter name or value, which WordPress core does not remove.
		$home_url = Util::get_home_url();
		if ( '' !== $home_url && str_starts_with( $request_uri, $home_url ) ) {
			$request_uri = substr( $request_uri, strlen( $home_url ) );
		}

		// remove subsite path from request_uri.
		if ( is_multisite() ) {
			$site = get_site();
			$path = $site ? $site->path : '';
			if ( ! empty( $path ) && '/' !== $path && str_starts_with( $request_uri, $path ) ) {
				$request_uri = substr( $request_uri, strlen( untrailingslashit( $path ) ) );
			}
		}

		if ( '//' === substr( $request_uri, 0, 2 ) ) {
			$request_uri = substr( $request_uri, 1 );
		}
		$uri_parts    = wp_parse_url( $request_uri );
		$request_path = rtrim( $uri_parts['path'] ?? '', '/' );

		if ( isset( $uri_parts['query'] ) && ! empty( $uri_parts['query'] ) ) {
			parse_str( $uri_parts['query'], $params );

			// Every parameter in the cache key must have the same value in the query string WordPress core uses ($_GET).
			// The web server may add parameters (e.g. rest_route through a rewrite), so only the URI's parameters are compared.
			if ( isset( $_SERVER['QUERY_STRING'] ) ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared, never output.
				parse_str( (string) $_SERVER['QUERY_STRING'], $query_params );
				foreach ( $params as $key => $value ) {
					if ( ! array_key_exists( $key, $query_params ) || $query_params[ $key ] !== $value ) {
						$this->request_uri_is_ambiguous = true;
						break;
					}
				}
			}

			ksort( $params );
			$uncached_parameters = Problem_Log::get_instance()->setting_array( 'wp_rest_cache_uncached_parameters', [] );
			if ( $uncached_parameters ) {
				foreach ( $uncached_parameters as $uncached_parameter ) {
					if ( isset( $params[ $uncached_parameter ] ) ) {
						unset( $params[ $uncached_parameter ] );
					}
				}
			}
			$request_path .= '?' . http_build_query( $params );
		}

		$this->request_uri = $request_path;

		return $request_path;
	}

	/**
	 * Create an array of cacheable request headers based upon settings and hooks.
	 *
	 * @return void
	 */
	private function set_cacheable_request_headers() {
		$this->request = new \WP_REST_Request();
		$server        = new \WP_REST_Server();
		$this->request->set_headers( $server->get_headers( wp_unslash( $_SERVER ) ) );

		$cacheable_headers = \WP_Rest_Cache_Plugin\Includes\Caching\Caching::get_instance()->get_global_cacheable_request_headers();
		$cacheable_headers = explode( ',', $cacheable_headers );
		if ( is_array( $cacheable_headers ) ) {
			foreach ( $cacheable_headers as $header ) {
				if ( '' !== $header ) {
					$this->request_headers[ $header ] = $this->get_request_header( $header );
				}
			}
		}

		$cacheable_request_headers = Problem_Log::get_instance()->setting_array( 'wp_rest_cache_cacheable_request_headers', [] );
		$route                     = $this->get_requested_route();
		if ( null !== $route && is_array( $cacheable_request_headers ) && count( $cacheable_request_headers ) ) {
			foreach ( $cacheable_request_headers as $endpoint => $cacheable_headers ) {
				if ( ! $this->route_matches( $route, (string) $endpoint, false ) ) {
					continue;
				}

				$cacheable_headers = explode( ',', $cacheable_headers );
				if ( is_array( $cacheable_headers ) ) {
					foreach ( $cacheable_headers as $header ) {
						if ( strlen( $header ) ) {
							$this->request_headers[ $header ] = $this->get_request_header( $header );
						}
					}
				}
			}
		}

		ksort( $this->request_headers );
	}

	/**
	 * Get the value of a request header.
	 *
	 * When the web server handles HTTP Basic authentication, PHP may only receive the credentials in `PHP_AUTH_USER`
	 * and `PHP_AUTH_PW`, without an Authorization header. Such a request is skipped for caching because it carries
	 * credentials, so when `Authorization` is a cacheable request header the header is rebuilt from them. That way
	 * these requests are cached per set of credentials as well.
	 *
	 * @param string $header The header name.
	 *
	 * @return string|null The header value, or null if the header isn't present.
	 */
	private function get_request_header( $header ) {
		$value = $this->request->get_header( $header );

		if ( empty( $value )
			&& 'authorization' === strtolower( str_replace( '-', '_', trim( $header ) ) )
			&& ! empty( $_SERVER['PHP_AUTH_USER'] )
		) {
			$user     = sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) );
			$password = isset( $_SERVER['PHP_AUTH_PW'] ) ? wp_unslash( $_SERVER['PHP_AUTH_PW'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password, used as is.
			$value    = 'Basic ' . base64_encode( $user . ':' . $password ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- builds a standard Basic auth header.
		}

		return $value;
	}

	/**
	 * Build the cache key. A hashed combination of request uri and cacheable request headers.
	 *
	 * @return void
	 */
	private function build_cache_key() {
		$this->build_request_uri();
		$this->set_cacheable_request_headers();
		// No filter_input, see https://stackoverflow.com/questions/25232975/php-filter-inputinput-server-request-method-returns-null/36205923.
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? filter_var( $_SERVER['REQUEST_METHOD'], FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';
		// For backwards compatibility empty string for request method = GET.
		if ( 'GET' === $request_method ) {
			$request_method = '';
		}

		$this->cache_key_is_user_specific = $this->authorization_header_is_cacheable();

		// A nonce means a cookie authenticated request (only cached when the `wp_rest_cache/skip_nonce_caching` filter
		// allows it), make sure every session gets its own cache.
		$session_hash = '';
		if ( ! is_null( $this->request->get_header( 'x_wp_nonce' ) ) ) {
			$session_hash                     = $this->get_session_hash();
			$this->cache_key_is_user_specific = $this->cache_key_is_user_specific || '' !== $session_hash;
		}

		// The request body (JSON or form parameters) takes precedence over the query string in WordPress core, so
		// requests with a body must never share a cache with requests without one. For backwards compatibility the
		// cache key of a request without a body is unchanged.
		$body_hash = '';
		if ( $this->has_request_body() ) {
			$body_hash = md5( $this->get_request_body() . wp_json_encode( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only used for the cache key.
		}

		$this->cache_key             = md5( $this->request_uri . wp_json_encode( $this->request_headers ) . $request_method . $session_hash . $body_hash );
		$this->cache_key_filter_args = [ $this->cache_key, $this->request_uri, $this->request_headers, $request_method ];

		/**
		 * Filter the generated cache key.
		 *
		 * Allows modification of the cache key before it is used for caching.
		 * Useful for adding user-specific or role-based cache separation.
		 *
		 * @since 2026.2.0
		 *
		 * @param string $cache_key       The generated cache key.
		 * @param string $request_uri     The request URI.
		 * @param array  $request_headers The cacheable request headers.
		 * @param string $request_method  The request method.
		 */
		$this->cache_key = Problem_Log::get_instance()->filter_string( 'wp_rest_cache/cache_key', $this->cache_key, $this->request_uri, $this->request_headers, $request_method );
	}

	/**
	 * Get a hash of the logged in cookie(s), to be able to distinguish caches per session.
	 *
	 * The cache is served from the Must-Use plugin, before pluggable functions are loaded, so the current user
	 * cannot be determined. The logged in cookie is unique per session and cannot be guessed.
	 *
	 * @return string The hash, or an empty string if no logged in cookie is present.
	 */
	private function get_session_hash() {
		$session_cookies = [];
		foreach ( $_COOKIE as $name => $value ) {
			if ( ( defined( 'LOGGED_IN_COOKIE' ) && LOGGED_IN_COOKIE === $name ) || str_starts_with( (string) $name, 'wordpress_logged_in_' ) ) {
				$session_cookies[ $name ] = $value;
			}
		}

		if ( empty( $session_cookies ) ) {
			return '';
		}

		ksort( $session_cookies );

		return hash( 'sha256', (string) wp_json_encode( $session_cookies ) );
	}

	/**
	 * Get the raw body of the current request.
	 *
	 * @return string The raw request body.
	 */
	private function get_request_body() {
		if ( is_null( $this->request_body ) ) {
			$this->request_body = (string) \WP_REST_Server::get_raw_data();
		}

		return $this->request_body;
	}

	/**
	 * Check if the current request has a body (raw data or form parameters). WordPress core uses the body parameters
	 * for every request method, including GET, and they take precedence over the query string.
	 *
	 * @return bool True if the request has a body.
	 */
	private function has_request_body() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only check.
		return '' !== $this->get_request_body() || ! empty( $_POST ) || ! empty( $_FILES );
	}

	/**
	 * Get the HTTP method of the current request as sent by the client.
	 *
	 * @return string The request method.
	 */
	private function get_server_request_method() {
		// No filter_input, see https://stackoverflow.com/questions/25232975/php-filter-inputinput-server-request-method-returns-null/36205923.
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( filter_var( $_SERVER['REQUEST_METHOD'], FILTER_SANITIZE_FULL_SPECIAL_CHARS ) ) : 'GET';
	}

	/**
	 * Get the method WordPress core will use to handle the current REST request. Like WP_REST_Server::serve_request()
	 * this honours the `_method` parameter and the X-HTTP-Method-Override header.
	 *
	 * @return string The effective request method.
	 */
	private function get_effective_request_method() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- sanitized below, read-only.
		if ( isset( $_GET['_method'] ) ) {
			$method = $_GET['_method'];
		} elseif ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) {
			$method = $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'];
		} else {
			return $this->get_server_request_method();
		}
		// phpcs:enable

		return is_string( $method ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', $method ) ) : '';
	}

	/**
	 * Check if the current request carries credentials through the Authorization header or HTTP authentication, as
	 * used by Application Passwords, Basic auth, JWT, OAuth etc.
	 *
	 * @return bool True if credentials are present.
	 */
	private function has_authorization_credentials() {
		if ( ! empty( $this->request->get_header( 'authorization' ) ) ) {
			return true;
		}

		return ! empty( $_SERVER['PHP_AUTH_USER'] )
			|| ! empty( $_SERVER['HTTP_AUTHORIZATION'] )
			|| ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
	}

	/**
	 * Check if the Authorization header of the current request is part of the cache key (because it is configured
	 * as a cacheable request header), which makes the cache unique per set of credentials.
	 *
	 * @return bool True if the Authorization header is part of the cache key.
	 */
	private function authorization_header_is_cacheable() {
		foreach ( $this->request_headers as $header => $value ) {
			if ( 'authorization' === strtolower( str_replace( '-', '_', trim( (string) $header ) ) ) && ! empty( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Save the response headers so they can be added to the cache.
	 *
	 * @param bool              $served Whether the request has already been served. Default false.
	 * @param \WP_HTTP_Response $result Result to send to the client.
	 *
	 * @return bool
	 */
	public function save_cache_headers( $served, \WP_HTTP_Response $result ) {
		$headers = $result->get_headers();

		/**
		 * Filter the cache headers.
		 *
		 * Allow to filter the cache headers before they are send with the cache response.
		 *
		 * @since 2019.1.5
		 *
		 * @param array $headers An array of all headers for this cache response.
		 * @param string $request_uri The requested URI.
		 */
		$headers = Problem_Log::get_instance()->filter_array( 'wp_rest_cache/cache_headers', $headers, $this->request_uri );
		if ( ! empty( $headers ) && is_array( $headers ) ) {
			foreach ( $headers as $key => $value ) {
				/**
				 * Filter the cache header.
				 *
				 * Allow to change the cache header value.
				 *
				 * @since 2019.1.5
				 *
				 * @param string $value The value for the cache header.
				 * @param string $key The cache header field name.
				 * @param string $request_uri The requested URI.
				 */
				$value                          = apply_filters( 'wp_rest_cache/cache_header', $value, $key, $this->request_uri );
				$this->response_headers[ $key ] = $value;
			}
		}
		return $served;
	}

	/**
	 * Cache the response data.
	 *
	 * @param array<string,mixed>   $result  Response data to send to the client.
	 * @param \WP_REST_Server|null  $server  Server instance.
	 * @param \WP_REST_Request|null $request Request used to generate the response.
	 *
	 * @return array<string,mixed> Response data to send to the client.
	 */
	public function save_cache( $result, $server = null, $request = null ) {
		// The cache was looked up from the Must-Use plugin, before regular plugins and the theme were loaded. Check again
		// now that every filter has been added, and never store a cache under a key that the lookup didn't use.
		if ( ! $this->may_still_be_cached() ) {
			return $result;
		}

		// Never cache a response that was generated for a different method than the one in the cache key.
		if ( $request instanceof \WP_REST_Request && strtoupper( $request->get_method() ) !== $this->get_server_request_method() ) {
			return $result;
		}

		// Never cache a response that was generated without a parameter that is in the cache key.
		if ( $request instanceof \WP_REST_Request && ! $this->request_uri_matches_query_params( $request ) ) {
			return $result;
		}

		$user_id = get_current_user_id();

		/**
		 * Allow caching of responses generated for an authenticated user.
		 *
		 * A response generated for an authenticated user can contain data that is not meant for other visitors. By
		 * default it is only cached if the cache key is unique per set of credentials (i.e. nonce caching is enabled,
		 * or the Authorization header is a cacheable request header). Only return true if the cache key is made user
		 * specific in another way, for example through the `wp_rest_cache/cache_key` filter.
		 *
		 * @since 2026.4.0
		 *
		 * @param bool             $allow       Whether to cache the response.
		 * @param int              $user_id     The ID of the user the response was generated for.
		 * @param \WP_REST_Request $request     The current REST Request.
		 * @param string           $request_uri The REST URI that is being requested.
		 */
		if ( 0 !== $user_id && ! Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/cache_authenticated_response', $this->cache_key_is_user_specific, $user_id, $this->request, $this->request_uri ) ) {
			Credential_Skips::get_instance()->record( Credential_Skips::REASON_AUTHENTICATED_USER );

			return $result;
		}

		// Only Avoid cache if not 200.
		if ( ! empty( $result )
			&& is_array( $result )
			&& (
				(
					isset( $result['data'] )
					&& is_array( $result['data'] )
					&& isset( $result['data']['status'] )
					&& 200 !== (int) $result['data']['status']
				)
				|| 200 !== http_response_code()
			)
		) {
			return $result;
		}

		/**
		 * Allow for programmatically enable empty set caching.
		 *
		 * Allows to programmatically enable caching of requests with an empty result set.
		 *
		 * @since 2023.2.0
		 *
		 * @param bool $skip_empty_result_set False if cache should not be skipped when result set is empty.
		 * @param \WP_REST_Request $request The current REST Request.
		 * @param string $request_uri The REST URI that is being requested.
		 */
		if ( Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/skip_empty_result_set', true, $this->request, $this->request_uri ) && empty( $result ) ) {
			return $result;
		}

		// No filter_input, see https://stackoverflow.com/questions/25232975/php-filter-inputinput-server-request-method-returns-null/36205923.
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? filter_var( $_SERVER['REQUEST_METHOD'], FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : 'GET';

		// Cache a copy forced to valid JSON, but pass the original result on to later callbacks unchanged.
		$data = array(
			'data'    => json_decode( wp_json_encode( $result ) ),
			'headers' => $this->response_headers,
		);
		// A response without a type (e.g. limited with `_fields`) gets the object type of the route, so it is still flushed.
		$route_object_type      = $request instanceof \WP_REST_Request ? $this->get_route_object_type( $request->get_route() ) : '';
		$route_object_type_hook = function ( $object_type ) use ( $route_object_type ) {
			return 'unknown' === $object_type && '' !== $route_object_type ? $route_object_type : $object_type;
		};
		add_filter( 'wp_rest_cache/determine_object_type', $route_object_type_hook, 5 );

		\WP_Rest_Cache_Plugin\Includes\Caching\Caching::get_instance()->set_cache( $this->cache_key, $data, 'endpoint', $this->request_uri, '', $this->request_headers, $request_method );

		remove_filter( 'wp_rest_cache/determine_object_type', $route_object_type_hook, 5 );

		return $result;
	}

	/**
	 * Check whether the `wp_rest_cache/cache_key` filter still returns the key the cache was looked up with.
	 *
	 * A callback added after the Must-Use plugin ran (in a regular plugin or the theme) didn't change the key of the
	 * lookup. Storing the response under the key without that callback could serve it to requests the callback means
	 * to keep apart (e.g. other users), so it isn't cached at all.
	 *
	 * @return bool True if the key is unchanged.
	 */
	private function cache_key_is_consistent() {
		if ( empty( $this->cache_key_filter_args ) ) {
			return true;
		}

		/** This filter is documented in includes/api/class-endpoint-api.php::build_cache_key(). */
		$cache_key = Problem_Log::get_instance()->filter_string( 'wp_rest_cache/cache_key', ...$this->cache_key_filter_args );
		if ( $cache_key === $this->cache_key ) {
			return true;
		}

		_doing_it_wrong(
			'wp_rest_cache/cache_key',
			esc_html__( 'The cache key filter must be added in a Must-Use plugin, because cached responses are served before regular plugins and the theme are loaded. Responses are not cached until it is.', 'wp-rest-cache' ),
			'2026.4.6'
		);

		return false;
	}

	/**
	 * Check the cache key and the skip filters again before a response is saved. Callbacks of regular plugins and the
	 * theme run here for the first time in the request: when one of them throws, the response is sent without being
	 * cached, instead of the request ending in a fatal error.
	 *
	 * @return bool True if the response may be cached.
	 */
	private function may_still_be_cached() {
		try {
			return $this->cache_key_is_consistent() && ! ( $this->request instanceof \WP_REST_Request && $this->skip_caching( false ) );
		} catch ( \Throwable $e ) {
			wp_trigger_error(
				__METHOD__,
				sprintf(
					/* translators: 1: the error message, 2: file, 3: line. */
					esc_html__( 'A callback on a WP REST Cache filter failed, so this response is not cached: %1$s in %2$s on line %3$d.', 'wp-rest-cache' ),
					esc_html( $e->getMessage() ),
					esc_html( $e->getFile() ),
					(int) $e->getLine()
				),
				E_USER_WARNING
			);

			return false;
		}
	}

	/**
	 * Check if all parameters in the cache key were received by the REST request.
	 *
	 * @param \WP_REST_Request $request The REST request used to generate the response.
	 *
	 * @return bool True if every query parameter in the cache key is a query parameter of the REST request.
	 */
	private function request_uri_matches_query_params( $request ) {
		$query = wp_parse_url( (string) $this->request_uri, PHP_URL_QUERY );
		if ( empty( $query ) ) {
			return true;
		}

		parse_str( $query, $params );

		return [] === array_diff_key( $params, $request->get_query_params() );
	}

	/**
	 * Determine the post type or taxonomy of a REST route.
	 *
	 * @param string $route The REST route, e.g. /wp/v2/posts/1.
	 *
	 * @return string The post type or taxonomy, or an empty string if it could not be determined.
	 */
	private function get_route_object_type( $route ) {
		$route = untrailingslashit( (string) $route );
		if ( '' === $route ) {
			return '';
		}

		$objects = array_merge(
			array_values( get_post_types( [ 'show_in_rest' => true ], 'objects' ) ),
			array_values( get_taxonomies( [ 'show_in_rest' => true ], 'objects' ) )
		);
		foreach ( $objects as $object ) {
			$namespace = ! empty( $object->rest_namespace ) ? $object->rest_namespace : 'wp/v2';
			$rest_base = ! empty( $object->rest_base ) ? $object->rest_base : $object->name;
			$base      = '/' . trim( $namespace, '/' ) . '/' . trim( $rest_base, '/' );
			if ( $route === $base || str_starts_with( $route, $base . '/' ) ) {
				return $object->name;
			}
		}

		return '';
	}

	/**
	 * Check if caching should be skipped.
	 *
	 * @param bool $record_skips Whether to count a skip because of credentials (for the admin notice). False when the
	 *                           check is repeated for the same request.
	 *
	 * @return bool True if no caching should be applied, false if caching can be applied.
	 */
	public function skip_caching( $record_skips = true ) {
		/**
		 * Allow for programmatically disabling of caching.
		 *
		 * Allows to programmatically skip caching.
		 *
		 * @since 2020.2.0
		 *
		 * @param bool $skip_caching True if cache should be skipped.
		 */
		if ( Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/skip_caching', false ) ) {
			return true;
		}

		// Never read or write a cache with a key that might not describe the request WordPress core handles.
		if ( $this->request_uri_is_ambiguous ) {
			return true;
		}

		$wp_nonce = $this->request->get_header( 'x_wp_nonce' );

		/**
		 * Allow for programmatically enable nonce caching.
		 *
		 * Allows to programmatically enable caching of requests with a nonce.
		 *
		 * @since 2021.1.0
		 *
		 * @param bool $skip_nonce_caching False if cache should not be skipped when nonce is present.
		 * @param \WP_REST_Request $request The current REST Request.
		 * @param string $request_uri The REST URI that is being requested.
		 */
		if ( Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/skip_nonce_caching', true, $this->request, $this->request_uri ) && ! is_null( $wp_nonce ) ) {
			return true;
		}

		// Never cache the edit context, it contains data meant for privileged users only.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check.
		if ( isset( $_GET['context'] ) && 'edit' === $_GET['context'] ) {
			return true;
		}

		// Requests authenticated through the Authorization header (Application Passwords, Basic auth, JWT etc.)
		// should not share their cache with other visitors. Don't return yet: the skip is only counted (for the admin
		// notice) if the request would otherwise have been cached, which the checks below determine.
		$skip_for_credentials = $this->has_authorization_credentials() && ! $this->authorization_header_is_cacheable();

		// Default only cache GET-requests.
		$allowed_request_methods = Problem_Log::get_instance()->setting_array( 'wp_rest_cache_allowed_request_methods', [ 'GET' ] );
		// No filter_input, see https://stackoverflow.com/questions/25232975/php-filter-inputinput-server-request-method-returns-null/36205923.
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? filter_var( $_SERVER['REQUEST_METHOD'], FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : 'GET';
		if ( ! in_array( $request_method, $allowed_request_methods, true ) ) {
			return true;
		}

		// WordPress core handles the request with the method from `_method` or the X-HTTP-Method-Override header,
		// never cache a response generated for a different method than the one in the cache key.
		if ( $this->get_effective_request_method() !== $this->get_server_request_method() ) {
			return true;
		}

		/**
		 * Filter whether to skip caching of GET or HEAD requests with a request body.
		 *
		 * WordPress core uses the body parameters of a GET request, and they take precedence over the query string.
		 * Regular clients never send a body with a GET request. The body is part of the cache key, so returning false
		 * is safe, but allows anyone to fill the cache with an unlimited number of caches.
		 *
		 * @since 2026.4.3
		 *
		 * @param bool             $skip        True if caching should be skipped for GET and HEAD requests with a body.
		 * @param \WP_REST_Request $request     The current REST Request.
		 * @param string           $request_uri The REST URI that is being requested.
		 */
		if ( in_array( $this->get_server_request_method(), [ 'GET', 'HEAD' ], true )
			&& $this->has_request_body()
			&& Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/skip_get_request_with_body', true, $this->request, $this->request_uri )
		) {
			return true;
		}

		// Parameter to skip caching.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check on a GET marker.
		if ( isset( $_GET['skip_cache'] ) ) {
			/**
			 * Filter whether to allow the skip_cache parameter.
			 *
			 * Allows to disable or restrict the skip_cache GET parameter to prevent
			 * unauthorized cache bypassing which could be used for denial-of-service attacks.
			 *
			 * @since 2026.1.2
			 *
			 * @param bool $allow Whether to allow skip_cache. Default true.
			 */
			if ( Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/allow_skip_cache', true ) ) {
				return true;
			}
		}

		// Make sure we only apply to allowed api calls.
		$route = $this->get_requested_route();
		if ( null === $route ) {
			return true;
		}

		if ( ! $this->route_matches_endpoints( $route, Problem_Log::get_instance()->setting_array( 'wp_rest_cache_allowed_endpoints', [] ) ) ) {
			return true;
		}

		if ( $this->route_matches_endpoints( $route, Problem_Log::get_instance()->setting_array( 'wp_rest_cache_disallowed_endpoints', [] ) ) ) {
			return true;
		}

		if ( $skip_for_credentials ) {
			if ( $record_skips ) {
				Credential_Skips::get_instance()->record( Credential_Skips::REASON_AUTHORIZATION );
			}

			return true;
		}

		// We dont skip.
		return false;
	}

	/**
	 * Get the REST route of the requested URI, from the path after the REST prefix or from the `rest_route` parameter.
	 *
	 * Only the path is searched for the REST prefix, and only the `rest_route` parameter itself is used, so neither can
	 * be matched inside another parameter.
	 *
	 * @return string|null The route without leading or trailing slash (like wp/v2/posts/1), or null if this isn't a
	 *                     REST request.
	 */
	private function get_requested_route() {
		$request_uri = (string) $this->request_uri;
		$rest_prefix = sprintf( '/%s/', Problem_Log::get_instance()->setting_string( 'wp_rest_cache_rest_prefix', 'wp-json' ) );
		$path        = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$position    = strpos( $path, $rest_prefix );
		if ( false !== $position ) {
			return trim( substr( $path, $position + strlen( $rest_prefix ) ), '/' );
		}

		$query = (string) wp_parse_url( $request_uri, PHP_URL_QUERY );
		if ( '' !== $query ) {
			parse_str( $query, $params );
			if ( isset( $params['rest_route'] ) && is_string( $params['rest_route'] ) ) {
				return trim( $params['rest_route'], '/' );
			}
		}

		return null;
	}

	/**
	 * Check whether a route matches any of a list of endpoints.
	 *
	 * @param string $route     The route, like wp/v2/posts/1.
	 * @param mixed  $endpoints The endpoints per namespace, like [ 'wp/v2' => [ 'posts', 'pages' ] ].
	 *
	 * @return bool True if the route matches one of the endpoints.
	 */
	private function route_matches_endpoints( $route, $endpoints ) {
		if ( ! is_array( $endpoints ) ) {
			return false;
		}

		foreach ( $endpoints as $namespace => $namespace_endpoints ) {
			foreach ( (array) $namespace_endpoints as $endpoint ) {
				if ( $this->route_matches( $route, $namespace . '/' . $endpoint ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Check whether a route is an endpoint, or a sub route of it (like wp/v2/posts/1 for wp/v2/posts).
	 *
	 * @param string $route      The route, like wp/v2/posts/1.
	 * @param string $endpoint   The endpoint, like wp/v2/posts.
	 * @param bool   $allow_regex Whether the endpoint may also be a regular expression, matched from the start of the
	 *                            route up to a slash or the end of the route.
	 *
	 * @return bool True if the route matches the endpoint.
	 */
	private function route_matches( $route, $endpoint, $allow_regex = true ) {
		$endpoint = trim( $endpoint, '/' );
		if ( '' === $endpoint ) {
			return false;
		}

		if ( $route === $endpoint || str_starts_with( $route, $endpoint . '/' ) ) {
			return true;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- incorrect pattern ignored, it will simply not match.
		return $allow_regex && @preg_match( '#^(?:' . $endpoint . ')(?:/|$)#', $route ) === 1;
	}

	/**
	 * Check if the current call is a REST API call, if so check if it has already been cached, otherwise cache it.
	 *
	 * @return void
	 */
	public function get_api_cache() {

		$this->build_cache_key();

		if ( $this->skip_caching() ) {
			return;
		}

		$cache = \WP_Rest_Cache_Plugin\Includes\Caching\Caching::get_instance()->get_cache( $this->cache_key );

		if ( false !== $cache ) {
			/**
			 * Filter cache data.
			 *
			 * Allow filtering of the cached data.
			 *
			 * @since 2022.2.0
			 *
			 * @param mixed $data The cached JSON data object.
			 */
			$data = apply_filters( 'wp_rest_cache/filter_cache_output', $cache['data'] );

			// We want the data to be json.
			$data       = wp_json_encode( $data );
			$last_error = json_last_error();

			if ( JSON_ERROR_NONE === $last_error ) {
				$headers = $cache['headers'];

				/**
				 * Disable CORS headers.
				 *
				 * Allows to disable the sending of CORS headers.
				 *
				 * @since 2021.4.0
				 *
				 * @param boolean $disable_cors_headers True if CORS headers should not be send.
				 */
				if ( ! Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/disable_cors_headers', false ) ) {
					$headers = $this->rest_send_cors_headers( $headers );
				}

				/**
				 * Filter the cached headers prior to outputting them with the cached response.
				 *
				 * Allow to filter the cached headers prior to outputting them with the cached response.
				 *
				 * @since 2023.2.0
				 *
				 * @param array $headers An array of all headers for this cached response.
				 * @param string $request_uri The requested URI.
				 */
				$headers = Problem_Log::get_instance()->filter_array( 'wp_rest_cache/pre_output_headers', $headers, $this->request_uri );
				foreach ( $headers as $key => $value ) {
					$header = sprintf( '%s: %s', $key, $value );
					header( $header );
				}

				echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				exit;
			}
		}

		// Catch the headers after serving.
		add_filter( 'rest_pre_serve_request', [ $this, 'save_cache_headers' ], 9999, 2 );

		// Catch the result after serving.
		add_filter( 'rest_pre_echo_response', [ $this, 'save_cache' ], 1000, 3 );
	}

	/**
	 * Sends Cross-Origin Resource Sharing headers with API requests.
	 *
	 * @param array<string,string> $headers The cached headers of the response.
	 * @return array<string,string> The cached headers, without the Access-Control-Allow-Methods header once it has been
	 *                              sent (or omitted) here.
	 */
	private function rest_send_cors_headers( $headers ) {
		$origin         = get_http_origin();
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? filter_var( $_SERVER['REQUEST_METHOD'], FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : 'GET';

		if ( $origin ) {
			// Requests from file:// and data: URLs send "Origin: null".
			if ( 'null' !== $origin ) {
				$origin = esc_url_raw( $origin );
			}
			header( 'Access-Control-Allow-Origin: ' . $origin );
			if ( function_exists( 'is_wp_version_compatible' ) && is_wp_version_compatible( '7.2' ) ) {
				$headers = $this->send_cors_allowed_methods( $headers );
			} else {
				header( 'Access-Control-Allow-Methods: ' . implode( ', ', self::DEFAULT_CORS_METHODS ) );
			}
			header( 'Access-Control-Allow-Credentials: true' );
			header( 'Vary: Origin', false );
		} elseif ( ! headers_sent() && 'GET' === $request_method ) {
			header( 'Vary: Origin' );
		}

		return $headers;
	}

	/**
	 * Send the Access-Control-Allow-Methods header the way WordPress 7.2+ does, and take the response's own header out
	 * of the cached headers, so replaying them doesn't overwrite the result.
	 *
	 * @param array<string,string> $headers The cached headers of the response.
	 * @return array<string,string> The cached headers, without the Access-Control-Allow-Methods header.
	 */
	private function send_cors_allowed_methods( $headers ) {
		$allow_methods = $this->get_cors_allowed_methods( $headers );
		if ( ! empty( $allow_methods ) ) {
			header( 'Access-Control-Allow-Methods: ' . implode( ', ', $allow_methods ) );
		}

		foreach ( array_keys( $headers ) as $key ) {
			if ( 'access-control-allow-methods' === strtolower( $key ) ) {
				unset( $headers[ $key ] );
			}
		}

		return $headers;
	}

	/**
	 * Get the methods for the Access-Control-Allow-Methods header of a cached response, the way WordPress 7.2+ does.
	 *
	 * Since WordPress 7.2 core starts from the methods the response set itself (if any), runs them through the
	 * `rest_allowed_cors_methods` filter and omits the header for an empty list.
	 *
	 * Note: a cached response is served by the WP REST Cache must-use plugin, while must-use plugins load. So only a
	 * `rest_allowed_cors_methods` callback added before it runs is applied to a cached response: one in a must-use
	 * plugin whose file name sorts before `wp-rest-cache.php`, or in wp-config.php.
	 *
	 * @param array<string,string> $headers The cached headers of the response.
	 * @return string[] The methods, an empty array if the header should be omitted.
	 */
	private function get_cors_allowed_methods( $headers ) {
		$allow_methods = [];
		foreach ( $headers as $key => $value ) {
			if ( 'access-control-allow-methods' === strtolower( $key ) ) {
				$allow_methods = $this->parse_cors_methods( $value );
			}
		}
		if ( empty( $allow_methods ) ) {
			$allow_methods = self::DEFAULT_CORS_METHODS;
		}

		/** This filter is documented in wp-includes/rest-api.php */
		$filtered = apply_filters( 'rest_allowed_cors_methods', $allow_methods, $this->get_cors_request() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.

		// Like core, ignore a filter result that is neither an array nor a string.
		if ( is_array( $filtered ) || is_string( $filtered ) ) {
			$allow_methods = $this->parse_cors_methods( $filtered );
		}

		return $allow_methods;
	}

	/**
	 * Get a request to pass to the `rest_allowed_cors_methods` filter for a cached response. Core passes the
	 * WP_REST_Request it is serving, so callbacks may require one. This one has the headers, method and route of the
	 * current request, but no parameters.
	 *
	 * @return \WP_REST_Request The request.
	 */
	private function get_cors_request() {
		$request = $this->request instanceof \WP_REST_Request ? clone $this->request : new \WP_REST_Request();
		$method  = $this->get_effective_request_method();
		$request->set_method( '' !== $method ? $method : 'GET' );
		$request->set_route( $this->get_rest_route() );

		return $request;
	}

	/**
	 * Get the REST route of the current request, from the `rest_route` parameter or from the path after the REST prefix.
	 *
	 * @return string The route, like /wp/v2/posts.
	 */
	private function get_rest_route() {
		$route = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only.
		if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only.
			$route = sanitize_text_field( wp_unslash( $_GET['rest_route'] ) );
		} else {
			$rest_prefix = sprintf( '/%s/', Problem_Log::get_instance()->setting_string( 'wp_rest_cache_rest_prefix', 'wp-json' ) );
			$path        = (string) wp_parse_url( (string) $this->request_uri, PHP_URL_PATH );
			$position    = strpos( $path, $rest_prefix );
			if ( false !== $position ) {
				// Keep the slash the route starts with, and decode it as core does.
				$route = rawurldecode( substr( $path, $position + strlen( $rest_prefix ) - 1 ) );
			}
		}
		$route = untrailingslashit( $route );

		return '' !== $route ? $route : '/';
	}

	/**
	 * Parse a list of HTTP methods, keeping only valid method tokens (RFC 9110, section 9.1), as core does.
	 *
	 * @param mixed $methods An array of methods, or a comma-separated string.
	 * @return string[] The valid methods.
	 */
	private function parse_cors_methods( $methods ) {
		if ( is_array( $methods ) ) {
			// Join the entries so each one is split like a string value, as in array( 'GET, POST' ).
			$methods = implode( ',', array_filter( $methods, 'is_string' ) );
		} elseif ( ! is_string( $methods ) ) {
			return [];
		}

		$methods = preg_grep( '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', array_unique( wp_parse_list( $methods ) ) );

		return is_array( $methods ) ? array_values( $methods ) : [];
	}

	/**
	 * The options read for every request (by the Must-Use plugin, before the cache is served).
	 *
	 * @var string[]
	 */
	const AUTOLOAD_OPTIONS = [
		'wp_rest_cache_allowed_endpoints',
		'wp_rest_cache_disallowed_endpoints',
		'wp_rest_cache_rest_prefix',
		'wp_rest_cache_cacheable_request_headers',
		'wp_rest_cache_allowed_request_methods',
		'wp_rest_cache_uncached_parameters',
		'wp_rest_cache_database_version',
	];

	/**
	 * The version of the AUTOLOAD_OPTIONS list, raise it when an option is added.
	 *
	 * @var int
	 */
	const AUTOLOAD_OPTIONS_VERSION = 1;

	/**
	 * Autoload the options read for every request, so they cost no query of their own. Up to 2026.4.5 they were stored
	 * without autoload, this switches existing sites over once.
	 *
	 * @return void
	 */
	private function autoload_options() {
		if ( (int) get_option( 'wp_rest_cache_autoload_options_version', 0 ) >= self::AUTOLOAD_OPTIONS_VERSION ) {
			return;
		}

		wp_set_option_autoload_values( array_fill_keys( self::AUTOLOAD_OPTIONS, true ) );

		// An option that was never saved costs a query on every request to find out it doesn't exist.
		add_option( 'wp_rest_cache_global_cacheable_request_headers', '', '', true );
		update_option( 'wp_rest_cache_autoload_options_version', self::AUTOLOAD_OPTIONS_VERSION, true );
	}

	/**
	 * Re-save the options if they have changed. We need them as options since we are going to use them early in the
	 * WordPress process even before several hooks are fired.
	 *
	 * @return void
	 */
	public function save_options() {
		$this->autoload_options();

		$original_allowed_endpoints    = get_option( 'wp_rest_cache_allowed_endpoints', [] );
		$item_allowed_endpoints        = get_option( 'wp_rest_cache_item_allowed_endpoints', [] );
		$original_disallowed_endpoints = get_option( 'wp_rest_cache_disallowed_endpoints', [] );

		/**
		 * Override cache-enabled endpoints.
		 *
		 * Allows to override the endpoints that will be cached by the WP REST Cache plugin.
		 *
		 * @since 2018.2.0
		 *
		 * @param array $original_allowed_endpoints An array of endpoints that are allowed to be cached.
		 */
		$allowed_endpoints = Problem_Log::get_instance()->filter_array( 'wp_rest_cache/allowed_endpoints', $item_allowed_endpoints );
		if ( $original_allowed_endpoints !== $allowed_endpoints ) {
			update_option( 'wp_rest_cache_allowed_endpoints', $allowed_endpoints, true );
		}

		/**
		 * Override cache-disabled endpoints.
		 *
		 * Allows to override the endpoints that will not be cached by the WP REST Cache plugin.
		 *
		 * @since 2021.4.0
		 *
		 * @param array $original_disallowed_endpoints An array of endpoints that are not allowed to be cached.
		 */
		$disallowed_endpoints = Problem_Log::get_instance()->filter_array( 'wp_rest_cache/disallowed_endpoints', $original_disallowed_endpoints );
		if ( $original_disallowed_endpoints !== $disallowed_endpoints ) {
			update_option( 'wp_rest_cache_disallowed_endpoints', $disallowed_endpoints, true );
		}

		$original_rest_prefix = get_option( 'wp_rest_cache_rest_prefix' );
		$rest_prefix          = rest_get_url_prefix();
		if ( $original_rest_prefix !== $rest_prefix ) {
			update_option( 'wp_rest_cache_rest_prefix', $rest_prefix, true );
		}

		$original_cacheable_request_headers = get_option( 'wp_rest_cache_cacheable_request_headers', [] );

		/**
		 * Filter cacheable request headers.
		 *
		 * Allow to set cacheable request headers per endpoint in the format [ '/wp/v2/posts' => 'HEADER_1,HEADER_2' ].
		 *
		 * @since 2019.4.0
		 *
		 * @param array $original_cacheable_request_headers An array of endpoints and
		 */
		$cacheable_request_headers = Problem_Log::get_instance()->filter_array( 'wp_rest_cache/cacheable_request_headers', $original_cacheable_request_headers );
		if ( $original_cacheable_request_headers !== $cacheable_request_headers ) {
			update_option( 'wp_rest_cache_cacheable_request_headers', $cacheable_request_headers, true );
		}

		$original_allowed_request_methods = get_option( 'wp_rest_cache_allowed_request_methods', [ 'GET' ] );

		/**
		 * Override cache-enabled request methods.
		 *
		 * Allows to override the request methods that will be cached by the WP REST Cache plugin.
		 *
		 * @since 2020.1.0
		 *
		 * @param array $original_allowed_request_methods An array of request_methods that are allowed to be cached.
		 */
		$allowed_request_methods = Problem_Log::get_instance()->filter_array( 'wp_rest_cache/allowed_request_methods', $original_allowed_request_methods );
		if ( $original_allowed_request_methods !== $allowed_request_methods ) {
			update_option( 'wp_rest_cache_allowed_request_methods', $allowed_request_methods, true );
		}

		$original_uncached_parameters = get_option( 'wp_rest_cache_uncached_parameters', [] );

		/**
		 * Filter uncached query parameters.
		 *
		 * Allows to specify which query parameters should be omitted from the cacheable query string.
		 *
		 * @since 2020.1.0
		 *
		 * @param array $original_uncached_parameters An array of query parameters that should be omitted from the cacheable query string.
		 */
		$uncached_parameters = Problem_Log::get_instance()->filter_array( 'wp_rest_cache/uncached_parameters', $original_uncached_parameters );
		if ( $original_uncached_parameters !== $uncached_parameters ) {
			update_option( 'wp_rest_cache_uncached_parameters', $uncached_parameters, true );
		}

		$original_cache_hit_recording = get_option( 'wp_rest_cache_hit_recording', true );
		/**
		 * Filter to disable cache hit recording.
		 *
		 * Allows to override the cache hit recording.
		 *
		 * @since 2020.2.0
		 *
		 * @param boolean $original_cache_hit_recording Set to false to disable cache hit recording.
		 */
		$cache_hit_recording = Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/cache_hit_recording', (bool) $original_cache_hit_recording );
		if ( (int) $original_cache_hit_recording !== (int) $cache_hit_recording ) {
			update_option( 'wp_rest_cache_hit_recording', (int) $cache_hit_recording, true );
		}
	}

	/**
	 * Add the default WordPress endpoints to the allowed endpoints for caching.
	 *
	 * @param array<string,array<int,string>> $allowed_endpoints The endpoints that are allowed to be cached.
	 *
	 * @return mixed An array of endpoints that are allowed to be cached.
	 */
	public function add_wordpress_endpoints( array $allowed_endpoints ) {
		foreach ( $this->wordpress_endpoints as $rest_base => $endpoints ) {
			foreach ( $endpoints as $endpoint ) {
				if ( ! isset( $allowed_endpoints[ $rest_base ] ) || ! in_array( $endpoint, $allowed_endpoints[ $rest_base ], true ) ) {
					$allowed_endpoints[ $rest_base ][] = $endpoint;
				}
			}
		}

		return $allowed_endpoints;
	}

	/**
	 * Determine the object type for caches of WordPress endpoints (if it has not yet been automatically determined).
	 *
	 * @param string $object_type The automatically determined object type ('unknown' if it couldn't be deterrmined).
	 * @param string $cache_key   The cache key.
	 * @param mixed  $data        The cached data.
	 * @param string $uri         The requested URI.
	 *
	 * @return string The determined object type.
	 */
	public function determine_object_type( $object_type, $cache_key, $data, $uri ) {
		if ( 'unknown' !== $object_type ) {
			return $object_type;
		}

		foreach ( $this->wordpress_endpoints as $rest_base => $endpoints ) {
			foreach ( $endpoints as $endpoint ) {
				if ( strpos( $uri, $rest_base . '/' . $endpoint ) !== false ) {
					return $endpoint;
				}
			}
		}

		return $object_type;
	}
}
