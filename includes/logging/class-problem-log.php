<?php
/**
 * A log of problems with the plugin's input: wrong types from filters, settings and constants, wrong method arguments
 * and database errors.
 *
 * @link: https://www.acato.nl
 * @since 2026.4.6
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Includes/Logging
 */

namespace WP_Rest_Cache_Plugin\Includes\Logging;

/**
 * A log of problems with the plugin's input.
 *
 * The typed helpers (expect_int(), expect_bool(), expect_string(), expect_array()) check a value, cast it when possible
 * or fall back to a default, and record the problem when the log is on. A problem is stored once per signature (source,
 * location, expected type, received type and caller) with a counter, so a problem on every request doesn't add rows.
 *
 * The log is off by default. Checking a correct value costs nothing: the switch is only read once a problem is found,
 * and nothing is translated until the Log tab shows an entry (the helpers can run in the Must-Use plugin, before
 * translations may be loaded). Writing never breaks a request and leaves the caller's $wpdb state as it was.
 *
 * Location, expected type and caller are part of the signature: callers pass only developer-supplied names there,
 * never request data, so visitors can't add rows by varying a request.
 */
class Problem_Log {

	/**
	 * A filter returned an unexpected value.
	 *
	 * @var string
	 */
	const SOURCE_FILTER = 'filter';

	/**
	 * A stored setting or a constant has an unexpected value.
	 *
	 * @var string
	 */
	const SOURCE_SETTING = 'setting';

	/**
	 * A public method was called with an unexpected argument.
	 *
	 * @var string
	 */
	const SOURCE_ARGUMENT = 'argument';

	/**
	 * A query of the plugin failed.
	 *
	 * @var string
	 */
	const SOURCE_DATABASE = 'database';

	/**
	 * All sources.
	 *
	 * @var string[]
	 */
	const SOURCES = [ self::SOURCE_FILTER, self::SOURCE_SETTING, self::SOURCE_ARGUMENT, self::SOURCE_DATABASE ];

	/**
	 * Message code: the value was cast to the expected type.
	 *
	 * @var string
	 */
	const RESULT_CAST = 'cast';

	/**
	 * Message code: the value couldn't be cast, the default was used.
	 *
	 * @var string
	 */
	const RESULT_DEFAULT = 'default';

	/**
	 * Message code: the value can't be used, the call was skipped.
	 *
	 * @var string
	 */
	const RESULT_SKIPPED = 'skipped';

	/**
	 * The table name, without the database prefix.
	 *
	 * @var string
	 */
	const TABLE = 'wrc_log';

	/**
	 * The option (network option on a multisite) that switches the log on.
	 *
	 * @var string
	 */
	const ENABLED_OPTION = 'wp_rest_cache_log_enabled';

	/**
	 * The option (network option on a multisite) with the number of days entries are kept.
	 *
	 * @var string
	 */
	const RETENTION_OPTION = 'wp_rest_cache_log_retention';

	/**
	 * The option (network option on a multisite) with the cleanup frequency.
	 *
	 * @var string
	 */
	const FREQUENCY_OPTION = 'wp_rest_cache_log_cleanup_frequency';

	/**
	 * The cron hook of the cleanup.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'wp_rest_cache_cleanup_log';

	/**
	 * The default number of days entries are kept.
	 *
	 * @var int
	 */
	const DEFAULT_RETENTION = 30;

	/**
	 * The minimum number of days entries are kept.
	 *
	 * @var int
	 */
	const MIN_RETENTION = 1;

	/**
	 * The maximum number of days entries are kept.
	 *
	 * @var int
	 */
	const MAX_RETENTION = 365;

	/**
	 * The cleanup frequencies.
	 *
	 * @var string[]
	 */
	const FREQUENCIES = [ 'daily', 'weekly', 'monthly' ];

	/**
	 * The default cleanup frequency.
	 *
	 * @var string
	 */
	const DEFAULT_FREQUENCY = 'daily';

	/**
	 * The default time (site time, HH:MM) of the cleanup. Filterable with `wp_rest_cache/log_cleanup_time`.
	 *
	 * @var string
	 */
	const CLEANUP_TIME = '03:00';

	/**
	 * The number of rows the cleanup deletes per query.
	 *
	 * @var int
	 */
	const CLEANUP_BATCH = 1000;

	/**
	 * The maximum number of distinct problems kept. When it is reached, the problems seen longest ago are removed.
	 *
	 * @var int
	 */
	const MAX_ROWS = 500;

	/**
	 * The maximum length of the preview of a received value.
	 *
	 * @var int
	 */
	const PREVIEW_LENGTH = 100;

	/**
	 * The object cache group used to throttle writes.
	 *
	 * @var string
	 */
	const CACHE_GROUP = 'wp_rest_cache_log';

	/**
	 * The maximum length of each text column. get_table_sql() uses the same widths.
	 *
	 * @var array<string,int>
	 */
	const COLUMN_LENGTHS = [
		'source'   => 20,
		'location' => 191,
		'expected' => 50,
		'received' => 50,
		'sample'   => 255,
		'message'  => 255,
		'caller'   => 191,
	];

	/**
	 * Names (lowercase, `-` as `_`, without an `http_` prefix) of keys whose values are always masked. Keys that
	 * contain token, secret, password, passwd or api_key are masked as well.
	 *
	 * @var string[]
	 */
	const SECRET_KEYS = [ 'authorization', 'proxy_authorization', 'cookie', 'set_cookie', 'x_wp_nonce', 'php_auth_pw' ];

	/**
	 * The $wpdb properties a write changes, restored afterwards so the caller still sees the state of its own query.
	 *
	 * @var string[]
	 */
	const WPDB_STATE = [ 'last_error', 'last_query', 'last_result', 'num_rows', 'rows_affected', 'insert_id' ];

	/**
	 * The singleton instance of this class.
	 *
	 * @var Problem_Log|null
	 */
	private static $instance = null;

	/**
	 * The signatures written in this request per site, to write each problem only once per request and site.
	 *
	 * @var array<int,array<string,bool>>
	 */
	private $written = [];

	/**
	 * Whether a log entry is being written, to never log a problem of the log itself.
	 *
	 * @var bool
	 */
	private $writing = false;

	/**
	 * Whether the plugin's queries are watched in this request.
	 *
	 * @var bool
	 */
	private $watching = false;

	/**
	 * Where the plugin's last query came from (Class::method()), while its result hasn't been checked; null otherwise.
	 *
	 * @var string|null
	 */
	private $pending_query = null;

	/**
	 * Get the singleton instance of this class.
	 *
	 * @return Problem_Log
	 */
	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new Problem_Log();
		}

		return self::$instance;
	}

	/**
	 * Get the table name of the current site.
	 *
	 * @return string The table name.
	 */
	public static function get_table_name() {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Get the CREATE TABLE statement of the log table, for dbDelta(). The text columns have the widths of
	 * COLUMN_LENGTHS.
	 *
	 * @param string $table_name The table name.
	 *
	 * @return string The CREATE TABLE statement.
	 */
	public static function get_table_sql( $table_name ) {
		global $wpdb;

		$length = self::COLUMN_LENGTHS;

		return "CREATE TABLE `{$table_name}` (
					`log_id` BIGINT(20) NOT NULL AUTO_INCREMENT,
					`signature` CHAR(32) NOT NULL,
					`source` VARCHAR({$length['source']}) NOT NULL,
					`location` VARCHAR({$length['location']}) NOT NULL,
					`expected` VARCHAR({$length['expected']}) NOT NULL,
					`received` VARCHAR({$length['received']}) NOT NULL,
					`sample` VARCHAR({$length['sample']}) NOT NULL DEFAULT '',
					`message` VARCHAR({$length['message']}) NOT NULL DEFAULT '',
					`caller` VARCHAR({$length['caller']}) NOT NULL DEFAULT '',
					`count` BIGINT(20) NOT NULL DEFAULT 1,
					`first_seen` DATETIME NOT NULL,
					`last_seen` DATETIME NOT NULL,
					PRIMARY KEY (`log_id`),
					UNIQUE KEY `signature` (`signature`),
					KEY `last_seen` (`last_seen`)
				) {$wpdb->get_charset_collate()}";
	}

	/**
	 * Add the settings with their defaults when they don't exist, so reading them costs no query: autoloaded on a
	 * single site, a network option (cached with the others) on a multisite. Called by the database upgrade.
	 *
	 * @return void
	 */
	public static function add_default_settings() {
		$defaults = [
			self::ENABLED_OPTION   => '0',
			self::RETENTION_OPTION => self::DEFAULT_RETENTION,
			self::FREQUENCY_OPTION => self::DEFAULT_FREQUENCY,
		];
		foreach ( $defaults as $option => $value ) {
			if ( is_multisite() ) {
				add_site_option( $option, $value );
			} else {
				add_option( $option, $value, '', true );
			}
		}
	}

	/**
	 * Remove the log of the current site: its table and its scheduled cleanup. Used on uninstall.
	 *
	 * @return void
	 */
	public static function uninstall_site() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dropping the plugin's own table on uninstall.
		$wpdb->query( 'DROP TABLE IF EXISTS `' . esc_sql( self::get_table_name() ) . '`' );
		wp_unschedule_hook( self::CRON_HOOK );
	}

	/**
	 * Remove the settings of the log (network options on a multisite). Used on uninstall.
	 *
	 * @return void
	 */
	public static function uninstall_settings() {
		foreach ( [ self::ENABLED_OPTION, self::RETENTION_OPTION, self::FREQUENCY_OPTION ] as $option ) {
			if ( is_multisite() ) {
				delete_site_option( $option );
			} else {
				delete_option( $option );
			}
		}
	}

	/**
	 * Read a setting of the log: a network option on a multisite (set by a super admin for all sites), a site option
	 * otherwise.
	 *
	 * @param string $option   The option name.
	 * @param mixed  $fallback The default value.
	 *
	 * @return mixed The value.
	 */
	public static function get_setting( $option, $fallback = false ) {
		return is_multisite() ? get_site_option( $option, $fallback ) : get_option( $option, $fallback );
	}

	/**
	 * Save a setting of the log. The settings page saves through options.php on a single site; this is used for the
	 * network settings and by other code.
	 *
	 * @param string $option The option name.
	 * @param mixed  $value  The value.
	 *
	 * @return void
	 */
	public static function update_setting( $option, $value ) {
		if ( is_multisite() ) {
			update_site_option( $option, $value );
		} else {
			update_option( $option, $value, true );
		}
	}

	/**
	 * Whether the log is on.
	 *
	 * @return bool True if problems are written to the log.
	 */
	public function is_enabled() {
		return (bool) self::get_setting( self::ENABLED_OPTION, false );
	}

	/**
	 * Get the number of days entries are kept.
	 *
	 * @return int The number of days.
	 */
	public function get_retention() {
		return self::sanitize_retention( self::get_setting( self::RETENTION_OPTION, self::DEFAULT_RETENTION ) );
	}

	/**
	 * Get the cleanup frequency.
	 *
	 * @return string The frequency: daily, weekly or monthly.
	 */
	public function get_frequency() {
		return self::sanitize_frequency( self::get_setting( self::FREQUENCY_OPTION, self::DEFAULT_FREQUENCY ) );
	}

	/**
	 * Sanitize a retention value.
	 *
	 * @param mixed $value The value.
	 *
	 * @return int The number of days, between MIN_RETENTION and MAX_RETENTION.
	 */
	public static function sanitize_retention( $value ) {
		$days = is_numeric( $value ) ? (int) $value : self::DEFAULT_RETENTION;

		return max( self::MIN_RETENTION, min( self::MAX_RETENTION, $days ) );
	}

	/**
	 * Sanitize a cleanup frequency.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The frequency, the default when the value isn't valid.
	 */
	public static function sanitize_frequency( $value ) {
		return in_array( $value, self::FREQUENCIES, true ) ? $value : self::DEFAULT_FREQUENCY;
	}

	/**
	 * Expect an integer. A numeric string, float or boolean is cast, anything else is replaced by the default.
	 *
	 * @param mixed  $value    The value.
	 * @param int    $fallback The value to use when the value can't be cast.
	 * @param string $source   The source of the value, one of the SOURCE_* constants.
	 * @param string $location Where the value comes from (filter name, option, constant or Class::method()).
	 * @param string $caller   Optional: who supplied the value (e.g. the callback of a filter).
	 *
	 * @return int The value.
	 */
	public function expect_int( $value, $fallback, $source, $location, $caller = '' ) {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_bool( $value ) || is_float( $value ) || ( is_string( $value ) && is_numeric( trim( $value ) ) ) ) {
			$this->record( $source, $location, 'int', $value, self::RESULT_CAST, $caller );

			return (int) ( is_string( $value ) ? trim( $value ) : $value );
		}

		$this->record( $source, $location, 'int', $value, self::RESULT_DEFAULT, $caller );

		return (int) $fallback;
	}

	/**
	 * Expect a boolean. 0, 1 and strings like '1', '0', 'true', 'false', 'yes', 'no', 'on', 'off' and '' are cast,
	 * anything else is replaced by the default.
	 *
	 * @param mixed  $value    The value.
	 * @param bool   $fallback The value to use when the value can't be cast.
	 * @param string $source   The source of the value, one of the SOURCE_* constants.
	 * @param string $location Where the value comes from (filter name, option, constant or Class::method()).
	 * @param string $caller   Optional: who supplied the value (e.g. the callback of a filter).
	 *
	 * @return bool The value.
	 */
	public function expect_bool( $value, $fallback, $source, $location, $caller = '' ) {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) || is_string( $value ) ) {
			$bool = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
			if ( null !== $bool ) {
				$this->record( $source, $location, 'bool', $value, self::RESULT_CAST, $caller );

				return $bool;
			}
		}

		$this->record( $source, $location, 'bool', $value, self::RESULT_DEFAULT, $caller );

		return (bool) $fallback;
	}

	/**
	 * Expect a string. A number, boolean or object with __toString() is cast, anything else is replaced by the default.
	 *
	 * @param mixed  $value    The value.
	 * @param string $fallback The value to use when the value can't be cast.
	 * @param string $source   The source of the value, one of the SOURCE_* constants.
	 * @param string $location Where the value comes from (filter name, option, constant or Class::method()).
	 * @param string $caller   Optional: who supplied the value (e.g. the callback of a filter).
	 *
	 * @return string The value.
	 */
	public function expect_string( $value, $fallback, $source, $location, $caller = '' ) {
		if ( is_string( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || ( is_object( $value ) && method_exists( $value, '__toString' ) ) ) {
			$this->record( $source, $location, 'string', $value, self::RESULT_CAST, $caller );

			return (string) $value;
		}

		$this->record( $source, $location, 'string', $value, self::RESULT_DEFAULT, $caller );

		return (string) $fallback;
	}

	/**
	 * Expect an array. Anything else is replaced by the default.
	 *
	 * @param mixed              $value    The value.
	 * @param array<mixed,mixed> $fallback The value to use when the value isn't an array.
	 * @param string             $source   The source of the value, one of the SOURCE_* constants.
	 * @param string             $location Where the value comes from (filter name, option, constant or Class::method()).
	 * @param string             $caller   Optional: who supplied the value (e.g. the callback of a filter).
	 *
	 * @return array<mixed,mixed> The value.
	 */
	public function expect_array( $value, $fallback, $source, $location, $caller = '' ) {
		if ( is_array( $value ) ) {
			return $value;
		}

		$this->record( $source, $location, 'array', $value, self::RESULT_DEFAULT, $caller );

		return (array) $fallback;
	}

	/**
	 * Read an integer setting: the constant when it is defined, otherwise the option. The constant must be an integer;
	 * the option may also hold the numeric string the settings page stores.
	 *
	 * @param string $option   The option name.
	 * @param int    $fallback The default value.
	 * @param string $constant The constant that overrides the option, if any.
	 *
	 * @return int The setting.
	 */
	public function setting_int( $option, $fallback, $constant = '' ) {
		if ( '' !== $constant && defined( $constant ) ) {
			return $this->expect_int( constant( $constant ), $fallback, self::SOURCE_SETTING, $constant );
		}

		$value = get_option( $option, $fallback );
		if ( is_string( $value ) && is_numeric( trim( $value ) ) && (string) (int) trim( $value ) === trim( $value ) ) {
			return (int) $value;
		}

		return $this->expect_int( $value, $fallback, self::SOURCE_SETTING, $option );
	}

	/**
	 * Read a boolean setting: the constant when it is defined, otherwise the option. The constant must be a boolean;
	 * the option may also hold what a checkbox or the plugin stores: '1', '0', '', 1 or 0.
	 *
	 * @param string $option   The option name.
	 * @param bool   $fallback The default value.
	 * @param string $constant The constant that overrides the option, if any.
	 *
	 * @return bool The setting.
	 */
	public function setting_bool( $option, $fallback, $constant = '' ) {
		if ( '' !== $constant && defined( $constant ) ) {
			return $this->expect_bool( constant( $constant ), $fallback, self::SOURCE_SETTING, $constant );
		}

		$value = get_option( $option, $fallback );
		if ( in_array( $value, [ '1', 1 ], true ) ) {
			return true;
		}
		if ( in_array( $value, [ '0', '', 0 ], true ) ) {
			return false;
		}

		return $this->expect_bool( $value, $fallback, self::SOURCE_SETTING, $option );
	}

	/**
	 * Read a string setting: the constant when it is defined, otherwise the option.
	 *
	 * @param string $option   The option name.
	 * @param string $fallback The default value.
	 * @param string $constant The constant that overrides the option, if any.
	 *
	 * @return string The setting.
	 */
	public function setting_string( $option, $fallback, $constant = '' ) {
		if ( '' !== $constant && defined( $constant ) ) {
			return $this->expect_string( constant( $constant ), $fallback, self::SOURCE_SETTING, $constant );
		}

		return $this->expect_string( get_option( $option, $fallback ), $fallback, self::SOURCE_SETTING, $option );
	}

	/**
	 * Read an array setting (an option without a constant).
	 *
	 * @param string             $option   The option name.
	 * @param array<mixed,mixed> $fallback The default value.
	 *
	 * @return array<mixed,mixed> The setting.
	 */
	public function setting_array( $option, $fallback ) {
		return $this->expect_array( get_option( $option, $fallback ), $fallback, self::SOURCE_SETTING, $option );
	}

	/**
	 * Watch the plugin's own queries for database errors.
	 *
	 * WordPress applies the `query` filter before a query clears the error of the previous one, so the filter checks
	 * whether the previous query failed; a shutdown check covers the last query of the request. Only queries on the
	 * plugin's cache tables are checked, with the plugin method that ran them.
	 *
	 * This runs on every request, also for cached responses, so it doesn't read the switch: on a multisite without a
	 * persistent object cache that would cost a query. record() reads it, only when a query failed.
	 *
	 * @return void
	 */
	public function watch_database() {
		if ( $this->watching ) {
			return;
		}
		$this->watching = true;

		add_filter( 'query', [ $this, 'check_previous_query' ], PHP_INT_MAX );
		add_action( 'shutdown', [ $this, 'check_last_query' ], 0 );
	}

	/**
	 * Check the previous query, and remember where the next one comes from when it is one of the plugin's.
	 *
	 * @param string $query The query about to run.
	 *
	 * @return string The query, unchanged.
	 */
	public function check_previous_query( $query ) {
		$this->check_last_query();

		if ( ! $this->writing && is_string( $query ) && ( false !== strpos( $query, 'wrc_caches' ) || false !== strpos( $query, 'wrc_relations' ) ) ) {
			$this->pending_query = self::find_plugin_caller();
		}

		return $query;
	}

	/**
	 * Record the error of the plugin's last query, if it failed.
	 *
	 * @return void
	 */
	public function check_last_query() {
		global $wpdb;

		if ( null === $this->pending_query ) {
			return;
		}
		$location            = $this->pending_query;
		$this->pending_query = null;

		if ( '' === (string) $wpdb->last_error ) {
			return;
		}

		// One line, so the shortened query shows as much of it as possible.
		$query = trim( (string) preg_replace( '/\s+/', ' ', (string) $wpdb->last_query ) );
		$this->record( self::SOURCE_DATABASE, $location, 'query', $query, (string) $wpdb->last_error );
	}

	/**
	 * The plugin method that is running a query: the first frame of the plugin's code outside the log.
	 *
	 * @return string Class::method() without the namespace, or 'wpdb' when the query didn't come from the plugin.
	 */
	private static function find_plugin_caller() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only for the plugin's own queries, without arguments.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 ) as $frame ) {
			$class = $frame['class'] ?? '';
			if ( 0 === strpos( $class, 'WP_Rest_Cache_Plugin\\' ) && self::class !== $class ) {
				return substr( (string) strrchr( $class, '\\' ), 1 ) . '::' . $frame['function'] . '()';
			}
		}

		return 'wpdb';
	}

	/**
	 * Check an object ID passed to one of the plugin's public methods. WordPress passes some IDs as numeric strings
	 * (e.g. a comment's ID), so those are accepted as they are.
	 *
	 * @param mixed  $value  The argument.
	 * @param string $method The method (__METHOD__).
	 * @param string $name   The argument's name, without the $.
	 *
	 * @return int|null The ID; null when the argument can't be an ID (logged): the method then does nothing.
	 */
	public function argument_id( $value, $method, $name ) {
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			return (int) $value;
		}

		$this->record( self::SOURCE_ARGUMENT, self::describe_argument( $method, $name ), 'int', $value, self::RESULT_SKIPPED );

		return null;
	}

	/**
	 * Check a string passed to one of the plugin's public methods.
	 *
	 * @param mixed  $value  The argument.
	 * @param string $method The method (__METHOD__).
	 * @param string $name   The argument's name, without the $.
	 *
	 * @return string The string; a number is cast (logged); '' when the argument can't be a string (logged): the
	 *                method then does nothing.
	 */
	public function argument_string( $value, $method, $name ) {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			$this->record( self::SOURCE_ARGUMENT, self::describe_argument( $method, $name ), 'string', $value, self::RESULT_CAST );

			return (string) $value;
		}

		$this->record( self::SOURCE_ARGUMENT, self::describe_argument( $method, $name ), 'string', $value, self::RESULT_SKIPPED );

		return '';
	}

	/**
	 * Check that an object was passed to one of the plugin's public methods (any object: other code may pass a
	 * stdClass with the same properties).
	 *
	 * @param mixed  $value    The argument.
	 * @param string $expected The expected type, as shown in the log (e.g. WP_Post).
	 * @param string $method   The method (__METHOD__).
	 * @param string $name     The argument's name, without the $.
	 *
	 * @return bool Whether the argument is an object; when not, it is logged and the method does nothing.
	 */
	public function argument_object( $value, $expected, $method, $name ) {
		if ( is_object( $value ) ) {
			return true;
		}

		$this->record( self::SOURCE_ARGUMENT, self::describe_argument( $method, $name ), $expected, $value, self::RESULT_SKIPPED );

		return false;
	}

	/**
	 * The location of an argument: `Class::method() $name`, without the namespace.
	 *
	 * @param string $method The method (__METHOD__).
	 * @param string $name   The argument's name, without the $.
	 *
	 * @return string The location.
	 */
	private static function describe_argument( $method, $name ) {
		$short = false !== strrpos( $method, '\\' ) ? substr( $method, strrpos( $method, '\\' ) + 1 ) : $method;

		return $short . '() $' . $name;
	}

	/**
	 * Apply a filter that must return an integer. A wrong value is cast or replaced by the unfiltered value, and
	 * logged with the callback that returned it.
	 *
	 * @param string $hook  The filter name.
	 * @param int    $value The value to filter, also the fallback.
	 * @param mixed  ...$args Further arguments passed to the callbacks.
	 *
	 * @return int The filtered value.
	 */
	public function filter_int( $hook, $value, ...$args ) {
		return $this->apply_typed_filter( 'int', $hook, $value, $args );
	}

	/**
	 * Apply a filter that must return a boolean. A wrong value is cast to a boolean (its truthiness), and
	 * logged with the callback that returned it.
	 *
	 * @param string $hook  The filter name.
	 * @param bool   $value The value to filter, also the fallback.
	 * @param mixed  ...$args Further arguments passed to the callbacks.
	 *
	 * @return bool The filtered value.
	 */
	public function filter_bool( $hook, $value, ...$args ) {
		return $this->apply_typed_filter( 'bool', $hook, $value, $args );
	}

	/**
	 * Apply a filter that must return a string. A wrong value is cast or replaced by the unfiltered value, and
	 * logged with the callback that returned it.
	 *
	 * @param string $hook  The filter name.
	 * @param string $value The value to filter, also the fallback.
	 * @param mixed  ...$args Further arguments passed to the callbacks.
	 *
	 * @return string The filtered value.
	 */
	public function filter_string( $hook, $value, ...$args ) {
		return $this->apply_typed_filter( 'string', $hook, $value, $args );
	}

	/**
	 * Apply a filter that must return an array. A wrong value is replaced by the unfiltered value, and logged with the
	 * callback that returned it.
	 *
	 * @param string             $hook  The filter name.
	 * @param array<mixed,mixed> $value The value to filter, also the fallback.
	 * @param mixed              ...$args Further arguments passed to the callbacks.
	 *
	 * @return array<mixed,mixed> The filtered value.
	 */
	public function filter_array( $hook, $value, ...$args ) {
		return $this->apply_typed_filter( 'array', $hook, $value, $args );
	}

	/**
	 * Apply a filter and check the type of its result.
	 *
	 * - A result of the expected type is returned as is.
	 * - A result that no callback changed is returned as is: a wrong type there comes from the value the plugin passed
	 *   in (a stored setting), not from a callback.
	 * - A boolean is cast, never replaced by the default, so a callback that returns 1, 'yes' or null keeps the effect
	 *   it has with a loose check (`if ( apply_filters( ... ) )`).
	 * - Other types are cast where that makes sense and otherwise replaced by the unfiltered value (see expect_*()).
	 *
	 * @param string       $type  The expected type: int, bool, string or array.
	 * @param string       $hook  The filter name.
	 * @param mixed        $value The value to filter, also the fallback.
	 * @param array<mixed> $args  Further arguments passed to the callbacks.
	 *
	 * @return mixed The filtered value.
	 */
	private function apply_typed_filter( $type, $hook, $value, $args ) {
		$result = apply_filters( $hook, $value, ...$args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Always one of the plugin's own wp_rest_cache/* filters.

		$checks = [
			'int'    => 'is_int',
			'bool'   => 'is_bool',
			'string' => 'is_string',
			'array'  => 'is_array',
		];
		if ( $checks[ $type ]( $result ) || $result === $value ) {
			return $result;
		}

		$caller = self::describe_filter_callback( $hook );
		if ( 'bool' === $type ) {
			$this->record( self::SOURCE_FILTER, $hook, 'bool', $result, self::RESULT_CAST, $caller );

			return (bool) $result;
		}

		return $this->{'expect_' . $type}( $result, $value, self::SOURCE_FILTER, $hook, $caller );
	}

	/**
	 * Describe the callback that runs last on a filter: `function()`, `Class::method()` or
	 * `Closure (plugins/my-plugin/file.php:12)`. It returned the final value, so it is the likely source of a wrong
	 * one; an earlier callback may have returned it and the last one passed it on.
	 *
	 * @param string $hook The filter name.
	 *
	 * @return string The description, '' when the filter has no callbacks.
	 */
	public static function describe_filter_callback( $hook ) {
		global $wp_filter;

		if ( empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook || empty( $wp_filter[ $hook ]->callbacks ) ) {
			return '';
		}

		$priorities = $wp_filter[ $hook ]->callbacks;
		ksort( $priorities );
		$last     = end( $priorities );
		$callback = is_array( $last ) ? end( $last ) : null;
		$function = $callback['function'] ?? null;

		if ( is_string( $function ) ) {
			return $function . '()';
		}
		if ( is_array( $function ) && 2 === count( $function ) ) {
			$class = is_object( $function[0] ) ? self::describe_type( $function[0] ) : (string) $function[0];

			return $class . '::' . $function[1] . '()';
		}
		if ( $function instanceof \Closure ) {
			$reflection = new \ReflectionFunction( $function );
			$file       = wp_normalize_path( (string) $reflection->getFileName() );
			$base       = wp_normalize_path( WP_CONTENT_DIR ) . '/';

			return sprintf( 'Closure (%s:%d)', 0 === strpos( $file, $base ) ? substr( $file, strlen( $base ) ) : basename( $file ), (int) $reflection->getStartLine() );
		}
		if ( is_object( $function ) ) {
			return self::describe_type( $function ) . '::__invoke()';
		}

		return '';
	}

	/**
	 * Record a problem, when the log is on.
	 *
	 * @param string $source   The source, one of the SOURCE_* constants. Other values are ignored.
	 * @param string $location Where it happened (filter name, option, constant or Class::method()). A fixed name,
	 *                         never request data: it is part of the signature.
	 * @param string $expected What was expected (a type, or a description). Part of the signature.
	 * @param mixed  $received What was received. Only its type and a short, masked preview are stored.
	 * @param string $message  A RESULT_* code, or the text to show (e.g. a database error; credentials are masked).
	 * @param string $caller   Optional: who supplied the value (e.g. the callback of a filter). Part of the signature.
	 *
	 * @return void
	 */
	public function record( $source, $location, $expected, $received, $message = '', $caller = '' ) {
		if ( $this->writing || ! in_array( $source, self::SOURCES, true ) || ! $this->is_enabled() ) {
			return;
		}

		$received_type = self::describe_type( $received );
		// The value isn't part of the signature, so varying values (e.g. from a query string) can't flood the log.
		$signature = md5( implode( '|', [ $source, $location, $expected, $received_type, $caller ] ) );

		// Once per request and site.
		$site = get_current_blog_id();
		if ( isset( $this->written[ $site ][ $signature ] ) ) {
			return;
		}
		$this->written[ $site ][ $signature ] = true;

		// At most once a minute per problem, when a persistent object cache can keep track. The skipped occurrences are
		// counted there and added with the next write.
		$skipped = 0;
		if ( wp_using_ext_object_cache() ) {
			if ( ! wp_cache_add( "throttle:{$signature}", 1, self::CACHE_GROUP, MINUTE_IN_SECONDS ) ) {
				wp_cache_add( "pending:{$signature}", 0, self::CACHE_GROUP, HOUR_IN_SECONDS );
				wp_cache_incr( "pending:{$signature}", 1, self::CACHE_GROUP );

				return;
			}
			$skipped = (int) wp_cache_get( "pending:{$signature}", self::CACHE_GROUP );
			if ( $skipped ) {
				wp_cache_delete( "pending:{$signature}", self::CACHE_GROUP );
			}
		}

		$this->write(
			[
				'signature' => $signature,
				'source'    => $source,
				'location'  => (string) $location,
				'expected'  => (string) $expected,
				'received'  => $received_type,
				'sample'    => self::preview( $received ),
				'message'   => self::mask_credentials( (string) $message ),
				'caller'    => (string) $caller,
			],
			1 + $skipped
		);
	}

	/**
	 * Write an entry, or add to the count of an existing one. Errors are suppressed, exceptions caught, and the $wpdb
	 * state of the caller's last query is restored afterwards.
	 *
	 * @param array<string,string> $entry The entry.
	 * @param int                  $count The number of occurrences to add.
	 *
	 * @return void
	 */
	private function write( $entry, $count ) {
		global $wpdb;

		foreach ( self::COLUMN_LENGTHS as $column => $length ) {
			$entry[ $column ] = self::truncate( $entry[ $column ], $length );
		}

		$table = self::get_table_name();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$state = [];
		foreach ( self::WPDB_STATE as $property ) {
			$state[ $property ] = $wpdb->$property ?? null;
		}

		$this->writing = true;
		$suppress      = $wpdb->suppress_errors( true );
		try {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- The plugin's own table, named from $wpdb->prefix; nothing to cache.
			$result = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$table}`
						( `signature`, `source`, `location`, `expected`, `received`, `sample`, `message`, `caller`, `count`, `first_seen`, `last_seen` )
						VALUES ( %s, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s )
						ON DUPLICATE KEY UPDATE `count` = `count` + %d, `sample` = %s, `message` = %s, `last_seen` = %s",
					$entry['signature'],
					$entry['source'],
					$entry['location'],
					$entry['expected'],
					$entry['received'],
					$entry['sample'],
					$entry['message'],
					$entry['caller'],
					$count,
					$now,
					$now,
					$count,
					$entry['sample'],
					$entry['message'],
					$now
				)
			);

			// 1 means a new row (2 an updated one): keep the number of distinct problems within MAX_ROWS, and make sure
			// the cleanup is scheduled (also on a site of a network whose admin is never visited).
			if ( 1 === $result ) {
				$this->schedule_cleanup();
				$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
				if ( $rows > self::MAX_ROWS ) {
					$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` ORDER BY `last_seen` ASC, `log_id` ASC LIMIT %d", $rows - self::MAX_ROWS ) );
				}
			}
			// phpcs:enable
		} catch ( \Throwable $e ) {
			// A database drop-in that throws must not break the request either.
			unset( $e );
		} finally {
			$wpdb->suppress_errors( $suppress );
			foreach ( $state as $property => $value ) {
				$wpdb->$property = $value;
			}
			$this->writing = false;
		}
	}

	/**
	 * Get the entries, the most recently seen first.
	 *
	 * @param int    $per_page    The number of entries per page.
	 * @param int    $page_number The page number, starting at 1.
	 * @param string $source      Only entries of this source (one of the SOURCE_* constants), '' for all.
	 *
	 * @return array<int,object> The entries.
	 */
	public function get_entries( $per_page, $page_number = 1, $source = '' ) {
		global $wpdb;

		$table    = self::get_table_name();
		$offset   = max( 0, $page_number - 1 ) * $per_page;
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- The plugin's own table, named from $wpdb->prefix; nothing to cache.
		if ( '' !== $source ) {
			$entries = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE `source` = %s ORDER BY `last_seen` DESC, `log_id` DESC LIMIT %d, %d", $source, $offset, $per_page ) );
		} else {
			$entries = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY `last_seen` DESC, `log_id` DESC LIMIT %d, %d", $offset, $per_page ) );
		}
		// phpcs:enable
		$wpdb->suppress_errors( $suppress );

		return is_array( $entries ) ? $entries : [];
	}

	/**
	 * Count the entries per source.
	 *
	 * @return array<string,int> The number of entries per source, only sources with entries.
	 */
	public function count_entries_by_source() {
		global $wpdb;

		$table    = self::get_table_name();
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- The plugin's own table, named from $wpdb->prefix; nothing to cache.
		$rows = $wpdb->get_results( "SELECT `source`, COUNT(*) AS `entries` FROM `{$table}` GROUP BY `source`" );
		$wpdb->suppress_errors( $suppress );

		$counts = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$counts[ $row->source ] = (int) $row->entries;
		}

		return $counts;
	}

	/**
	 * Count the entries, optionally only those seen in the last number of days.
	 *
	 * @param int $days Only count entries seen in the last number of days, 0 for all entries.
	 *
	 * @return int The number of entries.
	 */
	public function count_entries( $days = 0 ) {
		global $wpdb;

		$table    = self::get_table_name();
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- The plugin's own table, named from $wpdb->prefix; nothing to cache.
		if ( $days > 0 ) {
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE `last_seen` >= %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		} else {
			$count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		}
		// phpcs:enable
		$wpdb->suppress_errors( $suppress );

		return (int) $count;
	}

	/**
	 * Remove all entries of the current site.
	 *
	 * @return void
	 */
	public function clear() {
		global $wpdb;

		$table    = self::get_table_name();
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- The plugin's own table, named from $wpdb->prefix; nothing to cache.
		$wpdb->query( "DELETE FROM `{$table}`" );
		$wpdb->suppress_errors( $suppress );
		unset( $this->written[ get_current_blog_id() ] );
	}

	/**
	 * Remove the entries that were last seen longer ago than the retention. Called by the cleanup cron (its frequency
	 * and time arguments are ignored). The next run is scheduled while the log is on or entries are left.
	 *
	 * @return void
	 */
	public function cleanup() {
		global $wpdb;

		$table    = self::get_table_name();
		$before   = gmdate( 'Y-m-d H:i:s', time() - $this->get_retention() * DAY_IN_SECONDS );
		$suppress = $wpdb->suppress_errors( true );
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- The plugin's own table, named from $wpdb->prefix; nothing to cache.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE `last_seen` < %s LIMIT %d", $before, self::CLEANUP_BATCH ) );
		} while ( self::CLEANUP_BATCH === $deleted );
		$wpdb->suppress_errors( $suppress );

		if ( $this->is_enabled() || $this->count_entries() > 0 ) {
			$this->schedule_cleanup( true );
		}
	}

	/**
	 * Get the time of day (site time) the cleanup runs.
	 *
	 * @return string The time, HH:MM.
	 */
	public function get_cleanup_time() {
		/**
		 * Change the time of day the problem log is cleaned up.
		 *
		 * @since 2026.4.6
		 *
		 * @param string $time The time in site time, HH:MM (24 hours). Default 03:00.
		 */
		$time = apply_filters( 'wp_rest_cache/log_cleanup_time', self::CLEANUP_TIME );

		if ( ! is_string( $time ) || ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', trim( $time ), $matches ) ) {
			$this->record( self::SOURCE_FILTER, 'wp_rest_cache/log_cleanup_time', 'HH:MM', $time, self::RESULT_DEFAULT );

			return self::CLEANUP_TIME;
		}

		return sprintf( '%02d:%s', (int) $matches[1], $matches[2] );
	}

	/**
	 * Get the arguments of the cleanup event: the frequency and the time. A changed frequency or time (also one
	 * changed for the whole network) then no longer matches the scheduled event, so it is noticed and rescheduled.
	 *
	 * @return string[] The frequency and the time.
	 */
	public function get_cleanup_event_args() {
		return [ $this->get_frequency(), $this->get_cleanup_time() ];
	}

	/**
	 * Get the timestamp of the next scheduled cleanup.
	 *
	 * @return int|false The timestamp, or false when none is scheduled for the current settings.
	 */
	public function get_next_scheduled_cleanup() {
		return wp_next_scheduled( self::CRON_HOOK, $this->get_cleanup_event_args() );
	}

	/**
	 * Make sure the cleanup is scheduled for the chosen frequency and time.
	 *
	 * @param bool $force_next Schedule the next run, also when an event is still scheduled (after a run).
	 *
	 * @return void
	 */
	public function schedule_cleanup( $force_next = false ) {
		$args = $this->get_cleanup_event_args();
		if ( ! $force_next && wp_next_scheduled( self::CRON_HOOK, $args ) ) {
			return;
		}

		// An event for another frequency or time, or the run that just finished.
		wp_unschedule_hook( self::CRON_HOOK );
		wp_schedule_single_event( self::get_next_cleanup_time( $args[0], time(), $args[1] ), self::CRON_HOOK, $args );
	}

	/**
	 * Get the time of the next cleanup at the cleanup time (site time): the next one (daily), the next Sunday (weekly)
	 * or the next 1st of the month (monthly). Today counts when the time hasn't passed yet.
	 *
	 * @param string $frequency The frequency.
	 * @param int    $now       The current timestamp.
	 * @param string $time      The time of day, HH:MM.
	 *
	 * @return int The timestamp of the next cleanup.
	 */
	public static function get_next_cleanup_time( $frequency, $now, $time = self::CLEANUP_TIME ) {
		$timezone = wp_timezone();
		$current  = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $timezone );
		$parts    = array_map( 'intval', explode( ':', $time ) );
		$next     = $current->setTime( $parts[0], $parts[1] ?? 0 );

		switch ( $frequency ) {
			case 'monthly':
				$next = $next->modify( 'first day of this month' );
				if ( $next->getTimestamp() <= $now ) {
					$next = $next->modify( 'first day of next month' );
				}
				break;
			case 'weekly':
				// 7 = Sunday (ISO-8601 day of the week).
				while ( $next->getTimestamp() <= $now || '7' !== $next->format( 'N' ) ) {
					$next = $next->modify( '+1 day' );
				}
				break;
			default:
				if ( $next->getTimestamp() <= $now ) {
					$next = $next->modify( '+1 day' );
				}
		}

		return $next->getTimestamp();
	}

	/**
	 * Describe the type of a value.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The type, like int, string, array or the class name of an object.
	 */
	public static function describe_type( $value ) {
		if ( is_object( $value ) ) {
			$class = get_class( $value );

			// An anonymous class name holds a NUL byte and the file path.
			return false !== strpos( $class, '@anonymous' ) ? 'class@anonymous' : $class;
		}

		$type = gettype( $value );
		$map  = [
			'integer' => 'int',
			'double'  => 'float',
			'boolean' => 'bool',
			'NULL'    => 'null',
		];

		return $map[ $type ] ?? $type;
	}

	/**
	 * A short preview of a value, with credentials masked.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The preview, at most PREVIEW_LENGTH characters.
	 */
	public static function preview( $value ) {
		if ( is_array( $value ) ) {
			$preview = (string) wp_json_encode( self::mask_secret_keys( $value ) );
		} elseif ( is_object( $value ) ) {
			$preview = self::describe_type( $value );
		} elseif ( is_bool( $value ) ) {
			$preview = $value ? 'true' : 'false';
		} elseif ( null === $value ) {
			$preview = 'null';
		} else {
			$preview = (string) $value;
		}

		return self::truncate( self::mask_credentials( $preview ), self::PREVIEW_LENGTH );
	}

	/**
	 * Mask the values of keys that hold credentials (see SECRET_KEYS), at any depth.
	 *
	 * @param array<mixed,mixed> $values The values.
	 * @param int                $depth  The current depth, to stop at deeply nested values.
	 *
	 * @return array<mixed,mixed> The values, with credentials masked.
	 */
	private static function mask_secret_keys( $values, $depth = 0 ) {
		foreach ( $values as $key => $value ) {
			$name = preg_replace( '/^http_/', '', strtolower( str_replace( '-', '_', trim( (string) $key ) ) ) );
			if ( in_array( $name, self::SECRET_KEYS, true ) || preg_match( '/token|secret|password|passwd|api_?key/', (string) $name ) ) {
				$values[ $key ] = is_string( $value ) && preg_match( '/^\s*(Basic|Bearer|Digest|Negotiate)\s/i', $value, $matches ) ? $matches[1] . ' ********' : '********';
			} elseif ( is_array( $value ) ) {
				$values[ $key ] = $depth < 10 ? self::mask_secret_keys( $value, $depth + 1 ) : '…';
			}
		}

		return $values;
	}

	/**
	 * Mask credentials in a text: anything after an authentication scheme (`Bearer eyJ…` becomes `Bearer ********`).
	 *
	 * @param string $text The text.
	 *
	 * @return string The text, with credentials masked.
	 */
	private static function mask_credentials( $text ) {
		return (string) preg_replace( '/\b(Basic|Bearer|Digest|Negotiate)\s+[^\s"\',}\]]+/i', '$1 ********', $text );
	}

	/**
	 * Shorten a string to a maximum number of characters. Invalid UTF-8 and characters outside the Basic Multilingual
	 * Plane (e.g. emoji) are replaced first, as a table with a utf8mb3 charset would refuse the whole entry.
	 *
	 * @param string $value  The string.
	 * @param int    $length The maximum length.
	 *
	 * @return string The string, ending in … when it was shortened.
	 */
	private static function truncate( $value, $length ) {
		$value = wp_check_invalid_utf8( (string) $value, true );
		$value = (string) preg_replace( '/[\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", $value );
		if ( mb_strlen( $value ) <= $length ) {
			return $value;
		}

		return mb_substr( $value, 0, $length - 1 ) . '…';
	}
}
