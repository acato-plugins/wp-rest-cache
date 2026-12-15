<?php
/**
 * Counts cache hits in a persistent object cache and writes them to the database in batches.
 *
 * @link: https://www.acato.nl
 * @since 2026.4.6
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Includes/Caching
 */

namespace WP_Rest_Cache_Plugin\Includes\Caching;

use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;

/**
 * Counts cache hits in a persistent object cache and writes them to the database in batches.
 *
 * Without this, every cache hit updates its row in the caches table. On a popular endpoint the same row is then updated
 * many times per second, and every hit waits for the others. With a persistent object cache the hits are counted there
 * per period of BUCKET_SECONDS, and a cron writes the counts of finished periods to the table. The hit counts in the
 * admin therefore lag behind by a few minutes, and hits counted in the object cache can get lost when it evicts them.
 *
 * Per period the object cache holds:
 * - `hits:{period}:{cache_key}`: the number of hits of a cache in that period;
 * - `length:{period}`: the number of caches with hits in that period;
 * - `key:{period}:{n}`: the cache key of the n-th cache with hits in that period.
 */
class Hit_Counter {

	/**
	 * The object cache group.
	 *
	 * @var string
	 */
	const GROUP = 'wp_rest_cache_hits';

	/**
	 * The length of a counting period in seconds.
	 *
	 * @var int
	 */
	const BUCKET_SECONDS = 300;

	/**
	 * The cron hook that writes the counted hits to the database.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'wp_rest_cache_write_hits';

	/**
	 * The option that holds the last period that has been written to the database.
	 *
	 * @var string
	 */
	const WRITTEN_OPTION = 'wp_rest_cache_hits_written_period';

	/**
	 * How long counts are kept in the object cache, in case the cron doesn't run for a while.
	 *
	 * @var int
	 */
	const EXPIRE = DAY_IN_SECONDS;

	/**
	 * The number of caches whose hits are read from the object cache at once.
	 *
	 * @var int
	 */
	const CHUNK_SIZE = 500;

	/**
	 * The singleton instance of this class.
	 *
	 * @var Hit_Counter|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance of this class.
	 *
	 * @return Hit_Counter
	 */
	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new Hit_Counter();
		}

		return self::$instance;
	}

	/**
	 * Whether hits are counted in the object cache, which needs a persistent object cache.
	 *
	 * @return bool True if hits are counted in the object cache.
	 */
	public function is_enabled() {
		/**
		 * Filter whether cache hits are counted in the persistent object cache and written to the database in batches.
		 *
		 * @since 2026.4.6
		 *
		 * @param bool $enabled True if a persistent object cache is used.
		 */
		return Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/count_hits_in_object_cache', wp_using_ext_object_cache() );
	}

	/**
	 * Count a cache hit.
	 *
	 * @param string $cache_key The cache key.
	 *
	 * @return bool True if the hit has been counted, false if the object cache couldn't count it.
	 */
	public function count( $cache_key ) {
		$period    = $this->get_period( time() );
		$count_key = "hits:{$period}:{$cache_key}";

		wp_cache_add( $count_key, 0, self::GROUP, self::EXPIRE );
		$hits = wp_cache_incr( $count_key, 1, self::GROUP );
		if ( false === $hits ) {
			return false;
		}

		// Only the first hit of a cache in a period adds it to the list of that period.
		if ( 1 === (int) $hits ) {
			$length_key = "length:{$period}";
			wp_cache_add( $length_key, 0, self::GROUP, self::EXPIRE );
			$slot = wp_cache_incr( $length_key, 1, self::GROUP );
			if ( false !== $slot ) {
				wp_cache_set( "key:{$period}:{$slot}", $cache_key, self::GROUP, self::EXPIRE );
			}

			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( ( $period + 1 ) * self::BUCKET_SECONDS + MINUTE_IN_SECONDS, self::CRON_HOOK );
			}
		}

		return true;
	}

	/**
	 * Write the hits of all finished periods to the database. Called by a cron job.
	 *
	 * @return void
	 */
	public function write() {
		// Only one run at a time, or hits could be written twice.
		if ( ! wp_cache_add( 'lock', 1, self::GROUP, 5 * MINUTE_IN_SECONDS ) ) {
			return;
		}

		try {
			$current = $this->get_period( time() );
			$oldest  = $current - (int) ( self::EXPIRE / self::BUCKET_SECONDS );
			$period  = max( $oldest, (int) get_option( self::WRITTEN_OPTION, $oldest - 1 ) + 1 );

			for ( ; $period < $current; $period++ ) {
				$this->write_period( $period );
				update_option( self::WRITTEN_OPTION, $period, false );
			}

			// Hits of the current period are written by the next run.
			if ( wp_cache_get( "length:{$current}", self::GROUP ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( ( $current + 1 ) * self::BUCKET_SECONDS + MINUTE_IN_SECONDS, self::CRON_HOOK );
			}
		} finally {
			wp_cache_delete( 'lock', self::GROUP );
		}
	}

	/**
	 * Write the hits of one period to the database and remove them from the object cache.
	 *
	 * @param int $period The period.
	 *
	 * @return void
	 */
	private function write_period( $period ) {
		global $wpdb;

		$length = (int) wp_cache_get( "length:{$period}", self::GROUP );
		$table  = $wpdb->prefix . Caching::TABLE_CACHES;

		for ( $start = 1; $start <= $length; $start += self::CHUNK_SIZE ) {
			$slot_keys = [];
			for ( $slot = $start; $slot < $start + self::CHUNK_SIZE && $slot <= $length; $slot++ ) {
				$slot_keys[] = "key:{$period}:{$slot}";
			}

			$cache_keys = array_values( array_filter( wp_cache_get_multiple( $slot_keys, self::GROUP ), 'is_string' ) );
			$count_keys = array_map(
				function ( $cache_key ) use ( $period ) {
					return "hits:{$period}:{$cache_key}";
				},
				$cache_keys
			);
			$counts     = wp_cache_get_multiple( $count_keys, self::GROUP );

			// One query per distinct number of hits.
			$by_hits = [];
			foreach ( $cache_keys as $cache_key ) {
				$hits = (int) ( $counts[ "hits:{$period}:{$cache_key}" ] ?? 0 );
				if ( $hits > 0 ) {
					$by_hits[ $hits ][] = $cache_key;
				}
			}

			foreach ( $by_hits as $hits => $keys ) {
				$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
						"UPDATE `{$table}` SET `cache_hits` = `cache_hits` + %d WHERE `cache_key` IN ({$placeholders})",
						array_merge( [ $hits ], $keys )
					)
				);
			}

			wp_cache_delete_multiple( array_merge( $slot_keys, $count_keys ), self::GROUP );
		}

		wp_cache_delete( "length:{$period}", self::GROUP );
	}

	/**
	 * Get the counting period of a timestamp.
	 *
	 * @param int $timestamp The timestamp.
	 *
	 * @return int The period.
	 */
	private function get_period( $timestamp ) {
		return (int) floor( $timestamp / self::BUCKET_SECONDS );
	}
}
