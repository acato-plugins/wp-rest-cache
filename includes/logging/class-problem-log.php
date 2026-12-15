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

use WP_Rest_Cache_Plugin\Includes\Util;

/**
 * A log of problems with the plugin's input.
 *
 * The typed helpers (expect_int(), expect_bool(), expect_string(), expect_array()) check a value, cast it when possible
 * or fall back to a default, and record the problem when the log is on. A problem is stored once per signature (source,
 * location, expected type and received type) with a counter, so a problem on every request doesn't add rows.
 *
 * The log is off by default. Checking a correct value costs nothing: the switch is only read once a problem is found.
 * Writing never breaks a request: database errors are suppressed, and a failing write isn't logged again.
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
	 * The hour (site time) around which the cleanup runs.
	 *
	 * @var int
	 */
	const CLEANUP_HOUR = 3;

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
	 * The maximum length of each text column.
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
	 * The singleton instance of this class.
	 *
	 * @var Problem_Log|null
	 */
	private static $instance = null;

	/**
	 * The signatures written in this request, to write each problem only once per request.
	 *
	 * @var array<string,bool>
	 */
	private $written = [];

	/**
	 * Whether a log entry is being written, to never log a problem of the log itself.
	 *
	 * @var bool
	 */
	private $writing = false;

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
	 * Get the CREATE TABLE statement of the log table, for dbDelta().
	 *
	 * @param string $table_name The table name.
	 *
	 * @return string The CREATE TABLE statement.
	 */
	public static function get_table_sql( $table_name ) {
		return "CREATE TABLE `{$table_name}` (
					`log_id` BIGINT(20) NOT NULL AUTO_INCREMENT,
					`signature` CHAR(32) NOT NULL,
					`source` VARCHAR(20) NOT NULL,
					`location` VARCHAR(191) NOT NULL,
					`expected` VARCHAR(50) NOT NULL,
					`received` VARCHAR(50) NOT NULL,
					`sample` VARCHAR(255) NOT NULL DEFAULT '',
					`message` VARCHAR(255) NOT NULL DEFAULT '',
					`caller` VARCHAR(191) NOT NULL DEFAULT '',
					`count` BIGINT(20) NOT NULL DEFAULT 1,
					`first_seen` DATETIME NOT NULL,
					`last_seen` DATETIME NOT NULL,
					PRIMARY KEY (`log_id`),
					UNIQUE KEY `signature` (`signature`),
					KEY `last_seen` (`last_seen`)
				)";
	}

	/**
	 * Read a setting of the log: a network option on a multisite (set by a super admin for all sites), a site option
	 * otherwise.
	 *
	 * @param string $option  The option name.
	 * @param mixed  $fallback The default value.
	 *
	 * @return mixed The value.
	 */
	public static function get_setting( $option, $fallback = false ) {
		return is_multisite() ? get_site_option( $option, $fallback ) : get_option( $option, $fallback );
	}

	/**
	 * Save a setting of the log.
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
			// The switch is read when a problem is found, possibly on every request: autoload it.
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
		return self::sanitize_frequency( self::get_setting( self::FREQUENCY_OPTION, 'daily' ) );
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
	 * @return string The frequency, daily when the value isn't valid.
	 */
	public static function sanitize_frequency( $value ) {
		return in_array( $value, self::FREQUENCIES, true ) ? $value : 'daily';
	}

	/**
	 * Expect an integer. A numeric string, float or boolean is cast, anything else is replaced by the default.
	 *
	 * @param mixed  $value    The value.
	 * @param int    $fallback  The value to use when the value can't be cast.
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
			$this->record( $source, $location, 'int', $value, __( 'Cast to int.', 'wp-rest-cache' ), $caller );

			return (int) ( is_string( $value ) ? trim( $value ) : $value );
		}

		$this->record( $source, $location, 'int', $value, __( 'The default value was used.', 'wp-rest-cache' ), $caller );

		return (int) $fallback;
	}

	/**
	 * Expect a boolean. 0, 1 and strings like '1', '0', 'true', 'false', 'yes', 'no', 'on', 'off' and '' are cast,
	 * anything else is replaced by the default.
	 *
	 * @param mixed  $value    The value.
	 * @param bool   $fallback  The value to use when the value can't be cast.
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
				$this->record( $source, $location, 'bool', $value, __( 'Cast to bool.', 'wp-rest-cache' ), $caller );

				return $bool;
			}
		}

		$this->record( $source, $location, 'bool', $value, __( 'The default value was used.', 'wp-rest-cache' ), $caller );

		return (bool) $fallback;
	}

	/**
	 * Expect a string. A number, boolean or object with __toString() is cast, anything else is replaced by the default.
	 *
	 * @param mixed  $value    The value.
	 * @param string $fallback  The value to use when the value can't be cast.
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
			$this->record( $source, $location, 'string', $value, __( 'Cast to string.', 'wp-rest-cache' ), $caller );

			return (string) $value;
		}

		$this->record( $source, $location, 'string', $value, __( 'The default value was used.', 'wp-rest-cache' ), $caller );

		return (string) $fallback;
	}

	/**
	 * Expect an array. Anything else is replaced by the default.
	 *
	 * @param mixed              $value    The value.
	 * @param array<mixed,mixed> $fallback  The value to use when the value isn't an array.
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

		$this->record( $source, $location, 'array', $value, __( 'The default value was used.', 'wp-rest-cache' ), $caller );

		return (array) $fallback;
	}

	/**
	 * Record a problem, when the log is on.
	 *
	 * @param string $source   The source, one of the SOURCE_* constants.
	 * @param string $location Where it happened (filter name, option, constant, Class::method() or query).
	 * @param string $expected What was expected (a type, or a description).
	 * @param mixed  $received What was received. Only its type and a short, masked preview are stored.
	 * @param string $message  What was done about it, or the database error.
	 * @param string $caller   Optional: who supplied the value (e.g. the callback of a filter).
	 *
	 * @return void
	 */
	public function record( $source, $location, $expected, $received, $message = '', $caller = '' ) {
		if ( $this->writing || ! $this->is_enabled() ) {
			return;
		}

		$received_type = self::describe_type( $received );
		// The value isn't part of the signature, so varying values (e.g. from a query string) can't flood the log.
		$signature = md5( implode( '|', [ $source, $location, $expected, $received_type, $caller ] ) );

		// Once per request.
		if ( isset( $this->written[ $signature ] ) ) {
			return;
		}
		$this->written[ $signature ] = true;

		// At most once a minute per problem, when a persistent object cache can keep track. The skipped occurrences are
		// counted there and added with the next write.
		$extra = 0;
		if ( wp_using_ext_object_cache() ) {
			if ( ! wp_cache_add( "throttle:{$signature}", 1, self::CACHE_GROUP, MINUTE_IN_SECONDS ) ) {
				wp_cache_add( "pending:{$signature}", 0, self::CACHE_GROUP, HOUR_IN_SECONDS );
				wp_cache_incr( "pending:{$signature}", 1, self::CACHE_GROUP );

				return;
			}
			$extra = (int) wp_cache_get( "pending:{$signature}", self::CACHE_GROUP );
			if ( $extra ) {
				wp_cache_delete( "pending:{$signature}", self::CACHE_GROUP );
			}
		}

		$this->write(
			[
				'signature' => $signature,
				'source'    => (string) $source,
				'location'  => (string) $location,
				'expected'  => (string) $expected,
				'received'  => $received_type,
				'sample'    => self::preview( $received ),
				'message'   => (string) $message,
				'caller'    => (string) $caller,
			],
			1 + $extra
		);
	}

	/**
	 * Write an entry, or add to the count of an existing one.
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

		$this->writing = true;
		$suppress      = $wpdb->suppress_errors( true );
		try {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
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
		} finally {
			$wpdb->suppress_errors( $suppress );
			$this->writing = false;
		}
	}

	/**
	 * Get the entries, the most recently seen first.
	 *
	 * @param int $per_page    The number of entries per page.
	 * @param int $page_number The page number, starting at 1.
	 *
	 * @return array<int,object> The entries.
	 */
	public function get_entries( $per_page, $page_number = 1 ) {
		global $wpdb;

		$table    = self::get_table_name();
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$entries = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY `last_seen` DESC, `log_id` DESC LIMIT %d, %d", max( 0, $page_number - 1 ) * $per_page, $per_page ) );
		$wpdb->suppress_errors( $suppress );

		return is_array( $entries ) ? $entries : [];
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
		if ( $days > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE `last_seen` >= %s", gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			$count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		}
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
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM `{$table}`" );
		$wpdb->suppress_errors( $suppress );
		$this->written = [];
	}

	/**
	 * Remove the entries that were last seen longer ago than the retention. Called by the cleanup cron, which then
	 * schedules its next run.
	 *
	 * @param string $frequency The frequency the event was scheduled for (the event argument), not used.
	 *
	 * @return void
	 */
	public function cleanup( $frequency = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Cron event argument.
		global $wpdb;

		$table    = self::get_table_name();
		$before   = gmdate( 'Y-m-d H:i:s', time() - $this->get_retention() * DAY_IN_SECONDS );
		$suppress = $wpdb->suppress_errors( true );
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE `last_seen` < %s LIMIT 1000", $before ) );
		} while ( 1000 === $deleted );
		$wpdb->suppress_errors( $suppress );

		$this->schedule_cleanup( true );
	}

	/**
	 * Make sure the cleanup is scheduled for the chosen frequency. The frequency is passed as the event argument, so
	 * a changed frequency (also one changed for the whole network) is noticed and the event rescheduled.
	 *
	 * @param bool $force_next Schedule the next run, also when an event is still scheduled (after a run).
	 *
	 * @return void
	 */
	public function schedule_cleanup( $force_next = false ) {
		$frequency = $this->get_frequency();
		$scheduled = wp_next_scheduled( self::CRON_HOOK, [ $frequency ] );
		if ( $scheduled && ! $force_next ) {
			return;
		}

		// An event for another frequency, or the run that just finished.
		wp_unschedule_hook( self::CRON_HOOK );
		wp_schedule_single_event( self::get_next_cleanup_time( $frequency, time() ), self::CRON_HOOK, [ $frequency ] );
	}

	/**
	 * Get the time of the next cleanup: around 03:00 site time, the next day (daily), the next Sunday (weekly) or the
	 * next 1st of the month (monthly).
	 *
	 * @param string $frequency The frequency.
	 * @param int    $now       The current timestamp.
	 *
	 * @return int The timestamp of the next cleanup.
	 */
	public static function get_next_cleanup_time( $frequency, $now ) {
		$timezone = wp_timezone();
		$current  = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $timezone );
		$next     = $current->setTime( self::CLEANUP_HOUR, 0 );

		switch ( $frequency ) {
			case 'monthly':
				$next = $next->modify( 'first day of this month' );
				if ( $next->getTimestamp() <= $now ) {
					$next = $next->modify( 'first day of next month' );
				}
				break;
			case 'weekly':
				while ( $next->getTimestamp() <= $now || '0' !== $next->format( 'w' ) ) {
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
			return get_class( $value );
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
	 * A short preview of a value, with credentials in request headers masked.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The preview, at most PREVIEW_LENGTH characters.
	 */
	public static function preview( $value ) {
		if ( is_array( $value ) ) {
			$value   = Util::mask_request_headers( $value );
			$preview = (string) wp_json_encode( $value );
		} elseif ( is_object( $value ) ) {
			$preview = get_class( $value );
		} elseif ( is_bool( $value ) ) {
			$preview = $value ? 'true' : 'false';
		} elseif ( null === $value ) {
			$preview = 'null';
		} else {
			$preview = (string) $value;
			// A credential on its own, like 'Basic dXNlcjpwYXNz' or 'Bearer eyJ...'.
			if ( preg_match( '/^\s*(Basic|Bearer|Digest|Negotiate)\s+\S/i', $preview, $matches ) ) {
				$preview = $matches[1] . ' ********';
			}
		}

		return self::truncate( $preview, self::PREVIEW_LENGTH );
	}

	/**
	 * Shorten a string to a maximum number of characters.
	 *
	 * @param string $value  The string.
	 * @param int    $length The maximum length.
	 *
	 * @return string The string, ending in … when it was shortened.
	 */
	private static function truncate( $value, $length ) {
		$value = (string) $value;
		if ( mb_strlen( $value ) <= $length ) {
			return $value;
		}

		return mb_substr( $value, 0, $length - 1 ) . '…';
	}
}
