<?php
/**
 * Class responsible for caching and saving cache relations.
 *
 * @link: https://www.acato.nl
 * @since 2018.3
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Includes/Caching
 */

namespace WP_Rest_Cache_Plugin\Includes\Caching;

use WP_Rest_Cache_Plugin\Includes\Logging\Problem_Log;
use WP_Rest_Cache_Plugin\Includes\Util;

/**
 * Class responsible for caching and saving cache relations.
 *
 * @package    WP_Rest_Cache_Plugin
 * @subpackage WP_Rest_Cache_Plugin/Includes/Caching
 * @author     Richard Korthuis - Acato <richardkorthuis@acato.nl>
 */
class Caching {

	/**
	 * The current version of the database tables, used to determine if they need updating after plugin update.
	 *
	 * @var string DB_VERSION The current version of the database tables.
	 */
	const DB_VERSION = '2026.4.6';

	/**
	 * The option used as a lock, so only one request at a time runs the database upgrade.
	 *
	 * @var string UPGRADE_LOCK_OPTION
	 */
	const UPGRADE_LOCK_OPTION = 'wp_rest_cache_upgrade_lock';

	/**
	 * The last version that flushes all caches on upgrade, because caches of earlier versions could contain responses
	 * that should never have been served to all visitors.
	 *
	 * @var string
	 */
	const SECURITY_FLUSH_VERSION = '2026.4.5';

	/**
	 * The option that stores the SECURITY_FLUSH_VERSION once its flush has run, so a retried upgrade doesn't flush
	 * all caches again.
	 *
	 * @var string
	 */
	const SECURITY_FLUSH_OPTION = 'wp_rest_cache_security_flush_version';

	/**
	 * After how many seconds the database upgrade lock is considered stale.
	 *
	 * @var int UPGRADE_LOCK_TIMEOUT
	 */
	const UPGRADE_LOCK_TIMEOUT = 900;

	/**
	 * The value of the upgrade lock this request wrote, while it holds the lock. Null when it doesn't hold it.
	 *
	 * @var string|null
	 */
	private $upgrade_lock_value = null;

	/**
	 * The table name for the table where caches are stored together with their statistics.
	 *
	 * @var string TABLE_CACHES The table name for the table where caches are stored.
	 */
	const TABLE_CACHES = 'wrc_caches';

	/**
	 * The table name for the table where cache relations are stored.
	 *
	 * @var string TABLE_RELATIONS The table name for the table where cache relations are stored.
	 */
	const TABLE_RELATIONS = 'wrc_relations';

	/**
	 * Delete caches by an endpoint path matching only this exact same endpoint path (and query params).
	 *
	 * @var string FLUSH_STRICT
	 */
	const FLUSH_STRICT = 'strict';

	/**
	 * Delete caches by an endpoint path matching the exact same endpoint path with any query params that might have
	 * been used.
	 *
	 * @var string FLUSH_PARAMS
	 */
	const FLUSH_PARAMS = 'params';

	/**
	 * Delete caches by an endpoint path matching any cache that was called starting with the endpoint path (ignoring
	 * any query params or subpaths following the given path).
	 *
	 * @var string FLUSH_LOOSE
	 */
	const FLUSH_LOOSE = 'loose';

	/**
	 * The number of caches deleted per batch by clear_caches() and cleanup_deleted_caches().
	 *
	 * @var int
	 */
	const BATCH_SIZE = 500;

	/**
	 * The singleton instance of this class.
	 *
	 * @access private
	 * @var    \WP_Rest_Cache_Plugin\Includes\Caching\Caching|null $instance The singleton instance of this class.
	 */
	private static $instance = null;

	/**
	 * The complete table name for the table where caches are stored. A combination of the database prefix and the
	 * constant TABLE_CACHES.
	 *
	 * @access private
	 * @var    string $db_table_caches The complete table name for the table where caches are stored.
	 */
	private $db_table_caches;

	/**
	 * The complete table name for the table where cache relations are stored. A combination of the database prefix and
	 * the constant TABLE_RELATIONS.
	 *
	 * @access private
	 * @var    string $db_table_relations The complete table name for the table where cache relations are stored.
	 */
	private $db_table_relations;

	/**
	 * A boolean defining if the current cache is a single item cache or a multi-item endpoint cache.
	 *
	 * @access private
	 * @var    bool $is_single Whether the current cache is a single item cache.
	 */
	private $is_single;

	/**
	 * Relations collected while a cache is registered, written in one query afterwards. Null when relations are written
	 * one by one.
	 *
	 * @access private
	 * @var    array<string,array{0:int,1:string,2:string}>|null $pending_relations The relations, keyed to remove duplicates.
	 */
	private $pending_relations = null;

	/**
	 * When the current run of the regenerate cron started, null when it isn't running.
	 *
	 * @access private
	 * @var    float|null $regenerate_started The start time.
	 */
	private $regenerate_started = null;

	/**
	 * Class constructor.
	 *
	 * Set the database table variables.
	 */
	private function __construct() {
		$this->set_table_names();

		// On a multisite every site has its own tables: follow switch_to_blog() and restore_current_blog().
		add_action( 'switch_blog', [ $this, 'set_table_names' ], 0 );
	}

	/**
	 * Set the table names for the current site.
	 *
	 * @since 2026.4.6
	 *
	 * @return void
	 */
	public function set_table_names() {
		global $wpdb;

		$this->db_table_caches    = $wpdb->prefix . self::TABLE_CACHES;
		$this->db_table_relations = $wpdb->prefix . self::TABLE_RELATIONS;
	}

	/**
	 * Get the singleton instance of this class.
	 *
	 * @return \WP_Rest_Cache_Plugin\Includes\Caching\Caching
	 */
	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new Caching();
		}

		return self::$instance;
	}

	/**
	 * Get a cached item from the transient cache and register a cache hit.
	 *
	 * @param string $cache_key The cache key for the requested cache.
	 *
	 * @return mixed The cache item.
	 */
	public function get_cache( $cache_key ) {
		$cache = get_transient( $this->transient_key( $cache_key ) );
		if ( ! $cache ) {
			return $cache;
		}

		$cache_hit_recording = Problem_Log::get_instance()->setting_bool( 'wp_rest_cache_hit_recording', true );
		$hit_counter         = Hit_Counter::get_instance();

		// Without a persistent object cache, one query checks that the cache wasn't flushed and counts the hit.
		if ( $cache_hit_recording && ! $hit_counter->is_enabled() ) {
			$hit = $this->register_cache_hit( $cache_key );

			// No hit means there is no row, the cache was flushed, or a database error.
			return $hit ? $cache : false;
		}

		$expiration = $this->get_cache_expiration( $cache_key );
		if ( null !== $expiration && 1 === strtotime( $expiration ) ) {
			return false;
		}

		if ( $cache_hit_recording ) {
			if ( null === $expiration ) {
				// Weird situation where there is a transient but nothing in the cache tables. Return no cache.
				return false;
			}

			if ( ! $hit_counter->count( $cache_key ) ) {
				$this->register_cache_hit( $cache_key );
			}
		}

		return $cache;
	}

	/**
	 * Set the transient cache and register the cache + its relations.
	 *
	 * @param string               $cache_key The cache key for the cache.
	 * @param mixed                $value The item to be cached.
	 * @param string               $type The type of cache (endpoint).
	 * @param string               $uri The requested uri for this cache if available.
	 * @param string               $object_type The object type for this cache if available.
	 * @param array<string,string> $request_headers An array of cacheable request headers.
	 * @param string               $request_method The request method for this call.
	 *
	 * @return void
	 */
	public function set_cache( $cache_key, $value, $type, $uri = '', $object_type = '', $request_headers = [], $request_method = 'GET' ) {
		if ( 'endpoint' !== $type ) {
			_deprecated_argument( __FUNCTION__, '2020.3.0', 'Only \'endpoint\' is allowed for $type.' );

			return;
		}

		$this->register_endpoint_cache( $cache_key, $value, $uri, $request_headers, $request_method );

		$result = set_transient(
			$this->transient_key( $cache_key ),
			$value,
			$this->get_timeout(
				true,
				[
					'uri'             => $uri,
					'object_type'     => $object_type,
					'request_headers' => $request_headers,
					'request_method'  => $request_method,
				]
			)
		);

		if ( false === $result && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// translators: %1$s: The endpoint URI, %2$s: The cache key.
			$message = sprintf( __( 'WP REST Cache: Failed to set cache for endpoint: %1$s (cache_key: %2$s)', 'wp-rest-cache' ), $uri, $cache_key );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( $message );
		}
	}

	/**
	 * Delete a cached item. Possibly also delete cache statistics.
	 *
	 * @param string $cache_key The cache key for the cache.
	 * @param bool   $force Whether to delete the cache statistics.
	 *
	 * @return void
	 */
	public function delete_cache( $cache_key, $force = false ) {
		global $wpdb;
		$cache_key = Problem_Log::get_instance()->argument_string( $cache_key, __METHOD__, 'cache_key' );
		if ( '' === $cache_key ) {
			return;
		}

		delete_transient( $this->transient_key( $cache_key ) );

		$cache_id = $this->get_cache_row_id( $cache_key );

		if ( is_null( $cache_id ) ) {
			return;
		}

		$sql =
			"DELETE FROM `{$this->db_table_relations}` 
                WHERE `cache_id` = %d";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( $sql, $cache_id ) );

		if ( $force ) {
			$sql =
				"DELETE FROM `{$this->db_table_caches}`
                    WHERE `cache_id` = %d";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( $sql, $cache_id ) );
		} else {
			$this->update_cache_expiration( $cache_id, date_i18n( 'Y-m-d H:i:s', 1 ), true );
		}
	}

	/**
	 * Delete caches by endpoint path.
	 *
	 * Delete caches by an endpoint path either strict (\WP_Rest_Cache_Plugin\Includes\Caching\Caching::FLUSH_STRICT)
	 * matching only this exact same endpoint path (and query params), params (\WP_Rest_Cache_Plugin\Includes\Caching\Caching::FLUSH_PARAMS)
	 * matching the exact same endpoint path with any query params that might have been used, or loose
	 * (\WP_Rest_Cache_Plugin\Includes\Caching\Caching::FLUSH_LOOSE) matching any cache that was called starting with
	 * the endpoint path (ignoring any query params or subpaths following the given path).
	 *
	 * @param string $endpoint The endpoint path to match.
	 * @param string $strictness The match type. (Can be either \WP_Rest_Cache_Plugin\Includes\Caching\Caching::FLUSH_STRICT, \WP_Rest_Cache_Plugin\Includes\Caching\Caching::FLUSH_PARAMS or \WP_Rest_Cache_Plugin\Includes\Caching\Caching::FLUSH_LOOSE).
	 * @param bool   $force Should the caches be deleted ($force = true) or just flushed ($force = false).
	 *
	 * @return bool|\WP_Error
	 */
	public function delete_cache_by_endpoint( $endpoint, $strictness = self::FLUSH_STRICT, $force = false ) {
		global $wpdb;

		$endpoint = Problem_Log::get_instance()->argument_string( $endpoint, __METHOD__, 'endpoint' );
		if ( '' === $endpoint ) {
			return false;
		}

		$uri_parts    = wp_parse_url( $endpoint );
		$request_path = rtrim( $uri_parts['path'] ?? '', '/' );

		if ( self::FLUSH_STRICT === $strictness && isset( $uri_parts['query'] ) && ! empty( $uri_parts['query'] ) ) {
			parse_str( $uri_parts['query'], $params );
			ksort( $params );
			$request_path .= '?' . http_build_query( $params );
		}

		$sql              = "UPDATE `{$this->db_table_caches}`
		SET `expiration` = %s";
		$prepare_params[] = date_i18n( 'Y-m-d H:i:s', 1 );
		if ( $force ) {
			$sql .= ', `deleted` = 1';
		}
		$sql .= ' WHERE ';
		switch ( $strictness ) {
			case self::FLUSH_STRICT:
				$sql             .= ' `request_uri` = %s ';
				$prepare_params[] = $request_path;
				break;
			case self::FLUSH_PARAMS:
				$sql             .= ' `request_uri` LIKE %s ';
				$prepare_params[] = $request_path . '?%';
				break;
			case self::FLUSH_LOOSE:
				$sql             .= ' `request_uri` LIKE %s ';
				$prepare_params[] = $request_path . '%';
				break;
			default:
				return new \WP_Error( 'wp_rest_cache_invalid_strictness', __( 'Invalid strictness', 'wp-rest-cache' ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$affected_rows = $wpdb->query( $wpdb->prepare( $sql, $prepare_params ) );

		if ( 0 !== $affected_rows && false !== $affected_rows ) {
			$this->schedule_cleanup();
		}

		return 0 !== $affected_rows && false !== $affected_rows;
	}

	/**
	 * Clear all saved caches. Possibly also delete all statistics.
	 *
	 * @param bool $force Whether to delete statistics.
	 *
	 * @return bool True if there were caches to delete.
	 */
	public function clear_caches( $force = false ) {
		global $wpdb;

		$last_id   = 0;
		$has_cache = false;
		do {
			// Keyset pagination: each batch starts after the last row of the previous one, whether it was deleted or not.
			$sql = "SELECT `cache_id`, `cache_key`
				FROM `{$this->db_table_caches}`
				WHERE `cache_id` > %d
				ORDER BY `cache_id`
				LIMIT %d";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$caches = $wpdb->get_results( $wpdb->prepare( $sql, $last_id, self::BATCH_SIZE ) );
			if ( ! $caches ) {
				break;
			}

			$has_cache  = true;
			$last_id    = (int) end( $caches )->cache_id;
			$batch_size = count( $caches );
			$this->delete_caches_batch( $caches, $force );
		} while ( self::BATCH_SIZE === $batch_size );

		return $has_cache;
	}

	/**
	 * Delete the transients and relations of a batch of caches, and delete their rows or mark them as flushed and
	 * cleaned. The batch equivalent of delete_cache().
	 *
	 * @since 2026.4.6
	 *
	 * @param array<int,object> $caches The caches, each with a `cache_id` and `cache_key` (and optionally `deleted`).
	 * @param bool              $force  Whether to delete all rows. Otherwise only rows with `deleted` set are deleted.
	 *
	 * @return void
	 */
	private function delete_caches_batch( $caches, $force ) {
		global $wpdb;

		if ( empty( $caches ) ) {
			return;
		}

		$transient_keys = [];
		$cache_ids      = [];
		$deleted_ids    = [];
		foreach ( $caches as $cache ) {
			$transient_keys[] = $this->transient_key( $cache->cache_key );
			$cache_ids[]      = (int) $cache->cache_id;
			if ( $force || ! empty( $cache->deleted ) ) {
				$deleted_ids[] = (int) $cache->cache_id;
			}
		}

		$this->delete_transients( $transient_keys );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$id_list = implode( ',', $cache_ids );
		$wpdb->query( "DELETE FROM `{$this->db_table_relations}` WHERE `cache_id` IN ({$id_list})" );

		if ( $deleted_ids ) {
			$deleted_list = implode( ',', $deleted_ids );
			$wpdb->query( "DELETE FROM `{$this->db_table_caches}` WHERE `cache_id` IN ({$deleted_list})" );
		}

		$flushed_ids = array_diff( $cache_ids, $deleted_ids );
		if ( $flushed_ids ) {
			$flushed_list = implode( ',', $flushed_ids );
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE `{$this->db_table_caches}` SET `expiration` = %s, `cleaned` = 1 WHERE `cache_id` IN ({$flushed_list})",
					date_i18n( 'Y-m-d H:i:s', 1 )
				)
			);
		}
		// phpcs:enable
	}

	/**
	 * Delete transients in bulk: from the object cache when transients are stored there, otherwise from the options
	 * table in one query (on its unique option_name index).
	 *
	 * @since 2026.4.6
	 *
	 * @param array<int,string> $transient_keys The transient names.
	 *
	 * @return void
	 */
	private function delete_transients( $transient_keys ) {
		global $wpdb;

		if ( empty( $transient_keys ) ) {
			return;
		}

		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete_multiple( $transient_keys, 'transient' );

			return;
		}

		$option_names = [];
		foreach ( $transient_keys as $transient_key ) {
			$option_names[] = '_transient_' . $transient_key;
			$option_names[] = '_transient_timeout_' . $transient_key;
		}

		$placeholders = implode( ',', array_fill( 0, count( $option_names ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE `option_name` IN ({$placeholders})", $option_names ) );

		// Transients without an expiration may have been loaded with the autoloaded options.
		wp_cache_delete_multiple( $option_names, 'options' );
	}

	/**
	 * Fired upon WordPress 'save_post' hook. On post update delete all related caches, on post creation delete all
	 * non-single endpoint caches for this post type.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post Post object.
	 * @param bool     $update Whether this is an existing post being updated or not.
	 *
	 * @return void
	 */
	public function save_post( $post_id, $post, $update ) {
		$post_id = Problem_Log::get_instance()->argument_id( $post_id, __METHOD__, 'post_id' );
		if ( null === $post_id || ! Problem_Log::get_instance()->argument_object( $post, 'WP_Post', __METHOD__, 'post' ) ) {
			return;
		}

		if ( 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( $update ) {
			$this->delete_related_caches( $post_id, $post->post_type );
		} else {
			$this->delete_object_type_caches( $post->post_type );
		}
	}

	/**
	 * Fired upon WordPress 'delete_post' hook. Delete all related caches, including all single cache statistics.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	public function delete_post( $post_id ) {
		$post_id = Problem_Log::get_instance()->argument_id( $post_id, __METHOD__, 'post_id' );
		if ( null === $post_id ) {
			return;
		}

		$post = get_post( $post_id );
		if ( wp_is_post_revision( $post ) ) {
			return;
		}

		$this->delete_related_caches( $post_id, $post->post_type, true );

		if ( post_type_supports( $post->post_type, 'comments' ) ) {
			$this->delete_comment_type_related_caches();
		}
	}

	/**
	 * Fired upon WordPress 'transition_post_status' hook. Delete all non-single endpoint caches for this post type if
	 * the new or the old status (but not both) is 'publish'.
	 *
	 * @param string   $new_status The new status of the post.
	 * @param string   $old_status The old status of the post.
	 * @param \WP_Post $post The post which status has been transitioned.
	 *
	 * @return void
	 */
	public function transition_post_status( $new_status, $old_status, $post ) {
		if ( ! Problem_Log::get_instance()->argument_object( $post, 'WP_Post', __METHOD__, 'post' ) ) {
			return;
		}

		if ( $new_status === $old_status || ( 'publish' !== $new_status && 'publish' !== $old_status ) ) {
			return;
		}

		$this->delete_object_type_caches( $post->post_type );

		if ( 'publish' === $old_status && post_type_supports( $post->post_type, 'comments' ) ) {
			$this->delete_comment_type_related_caches();
		}
	}

	/**
	 * Fired upon WordPress 'updated_post_meta' hook. Delete all related caches.
	 *
	 * @param int    $meta_id ID of updated metadata entry.
	 * @param int    $object_id ID of the object metadata is for.
	 * @param string $meta_key Metadata key.
	 * @param mixed  $_meta_value Metadata value.
	 *
	 * @return void
	 */
	public function updated_post_meta( $meta_id, $object_id, $meta_key, $_meta_value ) {
		$object_id = Problem_Log::get_instance()->argument_id( $object_id, __METHOD__, 'object_id' );
		if ( null === $object_id ) {
			return;
		}

		$this->updated_meta( 'post', $meta_id, $object_id, $meta_key, $_meta_value );
	}

	/**
	 * Delete related caches when metadata is updated.
	 *
	 * @param string $meta_type The meta type, can be any of post, comment, term or user.
	 * @param int    $meta_id ID of updated metadata entry.
	 * @param int    $object_id ID of the object metadata is for.
	 * @param string $meta_key Metadata key.
	 * @param mixed  $_meta_value Metadata value.
	 *
	 * @return void
	 */
	private function updated_meta( $meta_type, $meta_id, $object_id, $meta_key, $_meta_value ) {
		/**
		 * Should caches be flushed on meta update?
		 *
		 * Allows external determination if caches should be flushed when meta is updated.
		 *
		 * @param boolean $flush Whether the cache should be flushed (true) or not (false)
		 * @param string $meta_type The meta type, can be any of post, comment, term or user.
		 * @param int $meta_id ID of updated metadata entry.
		 * @param int $object_id ID of the object metadata is for.
		 * @param string $meta_key Metadata key.
		 * @param mixed $_meta_value Metadata value.
		 *
		 * @since 2026.1.0
		 */
		$flush = Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/flush_on_meta_update', false, $meta_type, $meta_id, $object_id, $meta_key, $_meta_value );

		/**
		 * Should caches be flushed on meta update? Based on meta type / meta key.
		 *
		 * Allows external determination if caches should be flushed when meta is updated.
		 *
		 * @param boolean $flush Whether the cache should be flushed (true) or not (false)
		 * @param int $meta_id ID of updated metadata entry.
		 * @param int $object_id ID of the object metadata is for.
		 * @param mixed $_meta_value Metadata value.
		 *
		 * @since 2026.1.0
		 */
		$flush = Problem_Log::get_instance()->filter_bool( "wp_rest_cache/flush_on_meta_update/{$meta_type}/{$meta_key}", $flush, $meta_id, $object_id, $_meta_value );
		if ( true === $flush ) {
			$meta_subtype = get_object_subtype( $meta_type, $object_id );
			$this->delete_related_caches( $object_id, $meta_subtype );
		}
	}

	/**
	 * Fired upon WordPress 'add_attachment' hook. Delete all non-single endpoint caches for attachments.
	 *
	 * @return void
	 */
	public function add_attachment() {
		$this->delete_object_type_caches( 'attachment' );
	}

	/**
	 * Fired upon WordPress 'edit_attachment' hook. Delete all related caches for this attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 *
	 * @return void
	 */
	public function edit_attachment( $attachment_id ) {
		$attachment_id = Problem_Log::get_instance()->argument_id( $attachment_id, __METHOD__, 'attachment_id' );
		if ( null === $attachment_id ) {
			return;
		}

		$this->delete_related_caches( $attachment_id, 'attachment' );
	}

	/**
	 * Fired upon WordPress 'created_term' hook. Delete all non-single endpoint caches for this taxonomy.
	 *
	 * @param int    $term_id Term ID.
	 * @param int    $tt_id Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 *
	 * @return void
	 */
	public function created_term( $term_id, $tt_id, $taxonomy ) {
		$taxonomy = Problem_Log::get_instance()->argument_string( $taxonomy, __METHOD__, 'taxonomy' );
		if ( '' === $taxonomy ) {
			return;
		}

		$this->delete_object_type_caches( $taxonomy );
	}

	/**
	 * Fired upon WordPress 'edited_term' hook. Delete all related caches for this term.
	 *
	 * @param int    $term_id Term ID.
	 * @param int    $tt_id Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 *
	 * @return void
	 */
	public function edited_term( $term_id, $tt_id, $taxonomy ) {
		$term_id  = Problem_Log::get_instance()->argument_id( $term_id, __METHOD__, 'term_id' );
		$taxonomy = Problem_Log::get_instance()->argument_string( $taxonomy, __METHOD__, 'taxonomy' );
		if ( null === $term_id || '' === $taxonomy ) {
			return;
		}

		$this->delete_related_caches( $term_id, $taxonomy );
	}

	/**
	 * Fired upon WordPress 'delete_term' hook. Delete all related caches for this term, including all single cache
	 * statistics.
	 *
	 * @param int    $term Term ID.
	 * @param int    $tt_id Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 *
	 * @return void
	 */
	public function delete_term( $term, $tt_id, $taxonomy ) {
		$term     = Problem_Log::get_instance()->argument_id( $term, __METHOD__, 'term' );
		$taxonomy = Problem_Log::get_instance()->argument_string( $taxonomy, __METHOD__, 'taxonomy' );
		if ( null === $term || '' === $taxonomy ) {
			return;
		}

		$this->delete_related_caches( $term, $taxonomy, true );
	}

	/**
	 * Fired upon WordPress 'updated_term_meta' hook. Delete all related caches.
	 *
	 * @param int    $meta_id ID of updated metadata entry.
	 * @param int    $object_id ID of the object metadata is for.
	 * @param string $meta_key Metadata key.
	 * @param mixed  $_meta_value Metadata value.
	 *
	 * @return void
	 */
	public function updated_term_meta( $meta_id, $object_id, $meta_key, $_meta_value ) {
		$object_id = Problem_Log::get_instance()->argument_id( $object_id, __METHOD__, 'object_id' );
		if ( null === $object_id ) {
			return;
		}

		$this->updated_meta( 'term', $meta_id, $object_id, $meta_key, $_meta_value );
	}

	/**
	 * Fired upon WordPress 'set_object_terms' hook. Delete all related caches.
	 *
	 * @since 2026.1.2
	 *
	 * @param int               $object_id  ID of the object.
	 * @param array<int,string> $terms      An array of object term IDs or slugs.
	 * @param array<int,int>    $tt_ids     An array of term taxonomy IDs.
	 * @param string            $taxonomy   Taxonomy slug.
	 * @param bool              $append     Whether to append new terms to the old terms.
	 * @param array<int,int>    $old_tt_ids Old array of term taxonomy IDs.
	 *
	 * @return void
	 */
	public function set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		$object_id = Problem_Log::get_instance()->argument_id( $object_id, __METHOD__, 'object_id' );
		if ( null === $object_id ) {
			return;
		}

		/**
		 * Should caches be flushed on setting object terms?
		 *
		 * Allows to disable cache flushing when terms are set on an object.
		 *
		 * @since 2026.1.2
		 *
		 * @param bool               $flush       Whether the cache should be flushed (true) or not (false).
		 * @param int                $object_id   ID of the object.
		 * @param array<int,string>  $terms       An array of object term IDs or slugs.
		 * @param array<int,int>     $tt_ids      An array of term taxonomy IDs.
		 * @param string             $taxonomy    Taxonomy slug.
		 * @param bool               $append      Whether to append new terms to the old terms.
		 * @param array<int,int>     $old_tt_ids  Old array of term taxonomy IDs.
		 */
		$flush = Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/flush_on_set_terms', true, $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids );

		if ( true !== $flush ) {
			return;
		}

		// Early exit if no terms changed (compare term taxonomy IDs directly to avoid database queries).
		$tt_ids_sorted     = array_map( 'intval', (array) $tt_ids );
		$old_tt_ids_sorted = array_map( 'intval', (array) $old_tt_ids );
		sort( $tt_ids_sorted );
		sort( $old_tt_ids_sorted );
		if ( $tt_ids_sorted === $old_tt_ids_sorted ) {
			return;
		}

		// Calculate affected terms using the difference between old and new term taxonomy IDs.
		$added_tt_ids   = array_diff( $tt_ids_sorted, $old_tt_ids_sorted );
		$removed_tt_ids = array_diff( $old_tt_ids_sorted, $tt_ids_sorted );

		if ( $append ) {
			$affected_tt_ids = $added_tt_ids;
		} else {
			$affected_tt_ids = array_unique( array_merge( $added_tt_ids, $removed_tt_ids ) );
		}

		if ( empty( $affected_tt_ids ) ) {
			return;
		}

		// Get affected term IDs from term taxonomy IDs.
		$affected_term_ids = get_terms(
			[
				'taxonomy'         => $taxonomy,
				'term_taxonomy_id' => $affected_tt_ids,
				'hide_empty'       => false,
				'fields'           => 'ids',
			]
		);

		if ( is_wp_error( $affected_term_ids ) || empty( $affected_term_ids ) ) {
			return;
		}

		$term_ids_to_invalidate = array_map( 'intval', $affected_term_ids );

		// Get all ancestor term IDs for hierarchical taxonomies in a single query.
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			$ancestor_ids = $this->get_all_term_ancestors( $affected_term_ids, $taxonomy );
			if ( ! empty( $ancestor_ids ) ) {
				$term_ids_to_invalidate = array_unique( array_merge( $term_ids_to_invalidate, $ancestor_ids ) );
			}
		}

		// Batch delete all related caches in a single query.
		$this->delete_related_caches_batch( $term_ids_to_invalidate, $taxonomy );
	}

	/**
	 * Get all ancestor term IDs for a set of terms in a single query.
	 *
	 * @since 2026.1.3
	 *
	 * @param array<int,int> $term_ids  Array of term IDs to get ancestors for.
	 * @param string         $taxonomy  Taxonomy slug.
	 *
	 * @return array<int,int> Array of ancestor term IDs.
	 */
	private function get_all_term_ancestors( $term_ids, $taxonomy ) {
		global $wpdb;

		$ancestors = [];
		$visited   = array_fill_keys( array_map( 'intval', $term_ids ), true );
		$current   = array_keys( $visited );

		// One query per level of the hierarchy, only for the terms on the path up, instead of every term with a parent.
		while ( ! empty( $current ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $current ), '%d' ) );
			$parents      = $wpdb->get_col(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					"SELECT DISTINCT `parent` FROM {$wpdb->term_taxonomy} WHERE `taxonomy` = %s AND `term_id` IN ({$placeholders}) AND `parent` > 0",
					array_merge( [ $taxonomy ], $current )
				)
			);

			$current = [];
			foreach ( array_map( 'intval', $parents ) as $parent ) {
				// The visited list also stops a corrupt hierarchy with a loop.
				if ( ! isset( $visited[ $parent ] ) ) {
					$visited[ $parent ] = true;
					$ancestors[]        = $parent;
					$current[]          = $parent;
				}
			}
		}

		return $ancestors;
	}

	/**
	 * Delete related caches for multiple object IDs of the same type in a single query.
	 *
	 * @since 2026.1.3
	 *
	 * @param array<int,int> $ids         Array of object IDs.
	 * @param string         $object_type The type of the objects.
	 *
	 * @return int The number of affected cache rows.
	 */
	private function delete_related_caches_batch( $ids, $object_type ) {
		global $wpdb;

		if ( empty( $ids ) ) {
			return 0;
		}

		$ids = array_map( 'intval', $ids );

		/**
		 * Fires before caches related to objects are flushed in batch.
		 *
		 * @since 2026.1.3
		 *
		 * @param array<int,int> $ids         The object IDs.
		 * @param string         $object_type The object type.
		 */
		do_action( 'wp_rest_cache/pre_delete_related_caches_batch', $ids, $object_type );

		foreach ( $ids as $id ) {
			/** This action is documented in includes/caching/class-caching.php::delete_related_caches(). */
			do_action( 'wp_rest_cache/pre_delete_related_caches', $id, $object_type );
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );

		$sql = "UPDATE `{$this->db_table_caches}` AS `c`
			INNER JOIN `{$this->db_table_relations}` AS `r`
				ON `r`.`cache_id` = `c`.`cache_id`
			SET `c`.`expiration` = %s
			WHERE `r`.`object_id` IN ({$placeholders})
			AND `r`.`object_type` = %s
			AND `c`.`expiration` <> %s";

		$prepare_args   = [ date_i18n( 'Y-m-d H:i:s', 1 ) ];
		$prepare_args   = array_merge( $prepare_args, array_map( 'strval', $ids ) );
		$prepare_args[] = $object_type;
		$prepare_args[] = date_i18n( 'Y-m-d H:i:s', 1 );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$affected_rows = $wpdb->query( $wpdb->prepare( $sql, $prepare_args ) );

		if ( 0 !== $affected_rows && false !== $affected_rows ) {
			$this->schedule_cleanup();
		}

		return $affected_rows;
	}

	/**
	 * Fired upon WordPress 'profile_update' hook. Delete all related caches for this user.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public function profile_update( $user_id ) {
		$user_id = Problem_Log::get_instance()->argument_id( $user_id, __METHOD__, 'user_id' );
		if ( null === $user_id ) {
			return;
		}

		$this->delete_related_caches( $user_id, 'user' );
	}

	/**
	 * Fired upon WordPress 'user_register' hook. Delete all non-single endpoint caches for users.
	 *
	 * @return void
	 */
	public function user_register() {
		$this->delete_object_type_caches( 'users' );
	}

	/**
	 * Fired upon WordPress 'deleted_user' hook. Delete all related caches for this user, including all single cache
	 * statistics.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public function deleted_user( $user_id ) {
		$user_id = Problem_Log::get_instance()->argument_id( $user_id, __METHOD__, 'user_id' );
		if ( null === $user_id ) {
			return;
		}

		$this->delete_related_caches( $user_id, 'user', true );
	}

	/**
	 * Fired upon WordPress 'updated_user_meta' hook. Delete all related caches.
	 *
	 * @param int    $meta_id ID of updated metadata entry.
	 * @param int    $object_id ID of the object metadata is for.
	 * @param string $meta_key Metadata key.
	 * @param mixed  $_meta_value Metadata value.
	 *
	 * @return void
	 */
	public function updated_user_meta( $meta_id, $object_id, $meta_key, $_meta_value ) {
		$object_id = Problem_Log::get_instance()->argument_id( $object_id, __METHOD__, 'object_id' );
		if ( null === $object_id ) {
			return;
		}

		$this->updated_meta( 'user', $meta_id, $object_id, $meta_key, $_meta_value );
	}

	/**
	 * Fired upon WordPress 'deleted_comment', 'trashed_comment' and 'spammed_comment' hooks. Delete all related caches
	 * for this comment, including all single cache statistics if comment is deleted.
	 *
	 * @param int $comment_id Comment ID.
	 *
	 * @return void
	 */
	public function delete_comment_related_caches( $comment_id ) {
		$comment_id = Problem_Log::get_instance()->argument_id( $comment_id, __METHOD__, 'comment_id' );
		if ( null === $comment_id ) {
			return;
		}

		switch ( current_filter() ) {
			case 'deleted_comment':
				$force_single_delete = true;
				break;
			default:
				$force_single_delete = false;
				break;
		}
		$this->delete_related_caches( $comment_id, 'comment', $force_single_delete );
	}

	/**
	 * Fired upon WordPress 'edit_comment', 'untrashed_comment', 'unspammed_comment', 'wp_insert_comment' and
	 * 'comment_post' hooks. Delete all non-single endpoint caches for comments.
	 *
	 * @return void
	 */
	public function delete_comment_type_related_caches() {
		$this->delete_object_type_caches( 'comment' );
	}

	/**
	 * Fired upon WordPress 'transition_comment_status' hook. When a comment is approved or unapproved, delete all
	 * related caches for this comment and all non-single endpoint caches for comments. Moving a comment to or from the
	 * spam or trash is handled by the dedicated hooks.
	 *
	 * @since 2026.4.6
	 *
	 * @param int|string  $new_status The new comment status.
	 * @param int|string  $old_status The old comment status.
	 * @param \WP_Comment $comment    The comment.
	 *
	 * @return void
	 */
	public function transition_comment_status( $new_status, $old_status, $comment ) {
		$statuses = [ 'approved', 'unapproved' ];
		if ( $new_status === $old_status
			|| ! in_array( $new_status, $statuses, true )
			|| ! in_array( $old_status, $statuses, true )
			|| ! $comment instanceof \WP_Comment
		) {
			return;
		}

		$this->delete_related_caches( (int) $comment->comment_ID, 'comment' );
		$this->delete_object_type_caches( 'comment' );
	}

	/**
	 * Fired upon WordPress 'deleted_{$meta_type}_meta' hooks. Delete all related caches if the meta update should
	 * flush caches.
	 *
	 * @since 2026.4.6
	 *
	 * @param array<int,int>|int $meta_ids    The IDs of the deleted metadata entries.
	 * @param int                $object_id   ID of the object metadata is for.
	 * @param string             $meta_key    Metadata key.
	 * @param mixed              $_meta_value Metadata value.
	 *
	 * @return void
	 */
	public function deleted_meta( $meta_ids, $object_id, $meta_key, $_meta_value ) {
		if ( ! preg_match( '/^deleted_(post|term|user|comment)_meta$/', (string) current_filter(), $matches ) ) {
			return;
		}

		$meta_id = is_array( $meta_ids ) ? (int) reset( $meta_ids ) : (int) $meta_ids;
		$this->updated_meta( $matches[1], $meta_id, (int) $object_id, (string) $meta_key, $_meta_value );
	}

	/**
	 * Fired upon WordPress 'updated_comment_meta' hook. Delete all related caches.
	 *
	 * @param int    $meta_id ID of updated metadata entry.
	 * @param int    $object_id ID of the object metadata is for.
	 * @param string $meta_key Metadata key.
	 * @param mixed  $_meta_value Metadata value.
	 *
	 * @return void
	 */
	public function updated_comment_meta( $meta_id, $object_id, $meta_key, $_meta_value ) {
		$object_id = Problem_Log::get_instance()->argument_id( $object_id, __METHOD__, 'object_id' );
		if ( null === $object_id ) {
			return;
		}

		$this->updated_meta( 'comment', $meta_id, $object_id, $meta_key, $_meta_value );
	}

	/**
	 * Delete all caches.
	 *
	 * @param bool         $delete       True if caches need to be deleted instead of flushed.
	 * @param string|false $cache_filter Optional filter identifier passed to wp_rest_cache/filtered_cache_keys.
	 *
	 * @return int|false The number of deleted caches, or false on a database error (or, during a database upgrade, when
	 *                   another request has taken over the upgrade lock).
	 */
	public function delete_all_caches( $delete, $cache_filter = false ) {
		global $wpdb;

		$deleted = "( CASE
						WHEN `object_type` = 'unknown' THEN 1
						ELSE `deleted`
						END )";
		if ( $delete ) {
			$deleted = '1';
		}

		$where_clause = '';

		// Apply cache filter if specified.
		if ( false !== $cache_filter ) {
			/**
			 * Filter to get cache keys matching a specific filter type.
			 *
			 * Returns an array of cache keys that match the filter criteria.
			 * Used for filtering which caches to clear based on custom criteria.
			 * If an empty array is returned, no caches will be cleared for this filter.
			 *
			 * @since 2026.2.0
			 *
			 * @param array  $cache_keys   Array of cache keys matching the filter (empty by default).
			 * @param string $cache_filter The filter type identifier.
			 */
			$filtered_cache_keys = Problem_Log::get_instance()->filter_array( 'wp_rest_cache/filtered_cache_keys', [], $cache_filter );

			if ( ! empty( $filtered_cache_keys ) ) {
				// Sanitize cache keys - they should be MD5 hashes (32 hex chars).
				$safe_keys = array_filter(
					$filtered_cache_keys,
					function ( $key ) {
						return preg_match( '/^[a-f0-9]{32}$/i', $key );
					}
				);

				if ( ! empty( $safe_keys ) ) {
					$placeholders = implode( ',', array_fill( 0, count( $safe_keys ), '%s' ) );
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$where_clause = $wpdb->prepare( "WHERE `cache_key` IN ({$placeholders})", $safe_keys );
				} else {
					// All keys were filtered out as invalid, nothing to clear.
					return 0;
				}
			} else {
				// Filter returned empty array, nothing to clear for this filter type.
				return 0;
			}
		}

		if ( '' === $where_clause ) {
			$affected_rows = $this->flush_all_cache_rows( $deleted );
		} else {
			$sql =
				"UPDATE `{$this->db_table_caches}`
					SET `expiration` = %s,
						`deleted` = {$deleted}
					{$where_clause}";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$affected_rows = $wpdb->query( $wpdb->prepare( $sql, date_i18n( 'Y-m-d H:i:s', 1 ) ) );
		}

		if ( 0 !== $affected_rows && false !== $affected_rows ) {
			$this->schedule_cleanup();
		}

		return $affected_rows;
	}

	/**
	 * Flush all cache rows, in primary key chunks.
	 *
	 * A single UPDATE over a large caches table locks every row until it finishes, blocking every request that reads
	 * or writes a cache in the meantime (e.g. during the 2026.4.0 upgrade, which flushes all caches on `init`).
	 * Chunks keep each statement, and with it each lock, short. All chunks are still flushed before returning.
	 *
	 * @param string $deleted The SQL expression for the new value of the `deleted` column.
	 *
	 * @return int|false The number of flushed caches, or false on a database error.
	 */
	private function flush_all_cache_rows( $deleted ) {
		global $wpdb;

		/**
		 * Filter the number of caches flushed per query when all caches are flushed.
		 *
		 * @since 2026.4.6
		 *
		 * @param int $chunk_size The number of caches per query. Default 5000.
		 */
		$chunk_size = max( 1, Problem_Log::get_instance()->filter_int( 'wp_rest_cache/flush_chunk_size', 5000 ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$range         = $wpdb->get_row( "SELECT MIN( `cache_id` ) AS `min_id`, MAX( `cache_id` ) AS `max_id` FROM `{$this->db_table_caches}`" );
		$affected_rows = 0;

		if ( ! $range || is_null( $range->min_id ) ) {
			return $affected_rows;
		}

		// Start from the lowest ID, there can be a large gap of deleted caches before it.
		for ( $from = (int) $range->min_id - 1; $from < (int) $range->max_id; $from += $chunk_size ) {
			// During a database upgrade, stop as soon as another request has taken over the upgrade lock.
			if ( null !== $this->upgrade_lock_value && ! $this->refresh_upgrade_lock() ) {
				return false;
			}

			$sql =
				"UPDATE `{$this->db_table_caches}`
					SET `expiration` = %s,
						`deleted` = {$deleted}
					WHERE `cache_id` > %d
					AND `cache_id` <= %d";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$result = $wpdb->query( $wpdb->prepare( $sql, date_i18n( 'Y-m-d H:i:s', 1 ), $from, $from + $chunk_size ) );
			if ( false === $result ) {
				return false;
			}
			$affected_rows += $result;
		}

		return $affected_rows;
	}

	/**
	 * Delete all related caches for an object ID and object type. Possibly also delete cache statistics for single
	 * endpoint caches.
	 *
	 * @param int|string $id The ID of the object.
	 * @param string     $object_type The type of the object.
	 * @param bool       $force_single_delete Whether to delete cache statistics for single endpoint caches.
	 * @param bool       $delete True if caches need to be deleted instead of flushed.
	 *
	 * @return int       The number of deleted caches.
	 */
	public function delete_related_caches( $id, $object_type, $force_single_delete = false, $delete = false ) {
		global $wpdb;

		$id          = Problem_Log::get_instance()->argument_id( $id, __METHOD__, 'id' );
		$object_type = Problem_Log::get_instance()->argument_string( $object_type, __METHOD__, 'object_type' );
		if ( null === $id || '' === $object_type ) {
			return 0;
		}

		/**
		 * Fires before caches related to an object are flushed.
		 *
		 * @since 2024.1.0
		 *
		 * @param int    $id          The object ID.
		 * @param string $object_type The object type.
		 */
		do_action( 'wp_rest_cache/pre_delete_related_caches', $id, $object_type );

		$set_clause = '`c`.`expiration` = %s';

		if ( $delete ) {
			$set_clause .= ', `c`.`deleted` = 1';
		} elseif ( $force_single_delete ) {
			$set_clause .= ', `c`.`deleted` = `c`.`is_single`';
		}

		// A cache that is already flushed doesn't need to be written again (e.g. by both save_post and
		// transition_post_status), unless it also needs to be marked as deleted.
		$where_not_flushed = ( $delete || $force_single_delete ) ? '' : 'AND `c`.`expiration` <> %s';

		$sql =
			"UPDATE `{$this->db_table_caches}` AS `c`
                JOIN `{$this->db_table_relations}` AS `r`
                    ON `r`.`cache_id` = `c`.`cache_id`
                SET {$set_clause}
                WHERE `r`.`object_id` = %s
                AND `r`.`object_type` = %s
                {$where_not_flushed}";

		$prepare_args = [ date_i18n( 'Y-m-d H:i:s', 1 ), $id, $object_type ];
		if ( '' !== $where_not_flushed ) {
			$prepare_args[] = date_i18n( 'Y-m-d H:i:s', 1 );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$affected_rows = $wpdb->query( $wpdb->prepare( $sql, $prepare_args ) );

		if ( 0 !== $affected_rows && false !== $affected_rows ) {
			$this->schedule_cleanup();
		}

		return $affected_rows;
	}

	/**
	 * Delete all non-single caches for an object type.
	 *
	 * @param string $object_type The type of the object.
	 * @param bool   $delete True if caches need to be deleted instead of flushed.
	 *
	 * @return int      The number of deleted caches.
	 */
	public function delete_object_type_caches( $object_type, $delete = false ) {
		global $wpdb;

		$object_type = Problem_Log::get_instance()->argument_string( $object_type, __METHOD__, 'object_type' );
		if ( '' === $object_type ) {
			return 0;
		}

		/**
		 * Fires before all non-single caches for an object type are flushed.
		 *
		 * @since 2024.1.0
		 *
		 * @param string $object_type The object type.
		 */
		do_action( 'wp_rest_cache/pre_delete_object_type_caches', $object_type );

		if ( $delete ) {
			$set_clause = '`expiration` = %s,
                	`deleted` = 1';
			// Also mark flushed caches as deleted.
			$where_not_done = 'AND `deleted` <> %d';
			$not_done_value = 1;
		} else {
			$set_clause =
				'`expiration` = %s';
			// A cache that is already flushed doesn't need to be written again.
			$where_not_done = 'AND `expiration` <> %s';
			$not_done_value = date_i18n( 'Y-m-d H:i:s', 1 );
		}

		$sql =
			"UPDATE `{$this->db_table_caches}`
				SET {$set_clause}
                WHERE `cache_type` = %s 
                AND `object_type` = %s
                AND `is_single` = %d
                {$where_not_done}";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$affected_rows = $wpdb->query( $wpdb->prepare( $sql, date_i18n( 'Y-m-d H:i:s', 1 ), 'endpoint', $object_type, false, $not_done_value ) );

		if ( 0 !== $affected_rows && false !== $affected_rows ) {
			$this->schedule_cleanup();
		}

		return $affected_rows;
	}

	/**
	 * Get the cache row ID for a specific cache key.
	 *
	 * @param string $cache_key The cache key.
	 *
	 * @return null|int The ID of the cache row.
	 */
	private function get_cache_row_id( $cache_key ) {
		global $wpdb;

		$sql =
			"SELECT `cache_id`
                FROM `{$this->db_table_caches}`
                WHERE `cache_key` = %s 
                LIMIT 1";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->get_var( $wpdb->prepare( $sql, $cache_key ) );
	}

	/**
	 * Get the cache expiration for a specific cache key.
	 *
	 * @param string $cache_key The cache key.
	 *
	 * @return null|string The expiration of the cache.
	 */
	private function get_cache_expiration( $cache_key ) {
		global $wpdb;

		$sql =
			"SELECT `expiration`
                FROM `{$this->db_table_caches}`
                WHERE `cache_key` = %s 
                LIMIT 1";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->get_var( $wpdb->prepare( $sql, $cache_key ) );
	}

	/**
	 * Insert a new cache into the database.
	 *
	 * @param string               $cache_key The cache key.
	 * @param string               $cache_type The cache type (endpoint).
	 * @param string               $uri The requested URI.
	 * @param string               $object_type The object type for the cache.
	 * @param bool                 $is_single Whether it is a single item cache.
	 * @param array<string,string> $request_headers An array of cacheable request headers.
	 * @param string               $request_method The request method for this call.
	 *
	 * @return int The ID of the inserted row.
	 */
	private function insert_cache_row( $cache_key, $cache_type, $uri, $object_type, $is_single = true, $request_headers = [], $request_method = 'GET' ) {
		global $wpdb;

		if ( 'endpoint' !== $cache_type ) {
			_deprecated_argument( __FUNCTION__, '2020.3.0', 'Only \'endpoint\' is allowed for $cache_type.' );
		}

		$expiration = $this->get_timeout(
			true,
			[
				'uri'             => $uri,
				'object_type'     => $object_type,
				'request_headers' => $request_headers,
				'request_method'  => $request_method,
			]
		);
		if ( 0 !== $expiration && ! $this->get_memcache_used() ) {
			// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
			$expiration += current_time( 'timestamp' );
		}

		$wpdb->insert(
			$this->db_table_caches,
			[
				'cache_key'       => $cache_key,
				'cache_type'      => $cache_type,
				'request_uri'     => $uri,
				'request_headers' => wp_json_encode( $request_headers ),
				'request_method'  => $request_method,
				'object_type'     => $object_type,
				'cache_hits'      => 1,
				'is_single'       => $is_single,
				'expiration'      => date_i18n( 'Y-m-d H:i:s', $expiration ),
			],
			[ '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' ]
		);

		return $wpdb->insert_id;
	}

	/**
	 * Get the cache row data for a single cache.
	 *
	 * @param string $cache_key The cache key.
	 *
	 * @return array<string,mixed>|null The cache row data, or null if there is no cache row.
	 */
	private function get_cache_row( $cache_key ) {
		global $wpdb;

		$sql =
			"SELECT *
                FROM `{$this->db_table_caches}`
                WHERE `cache_key` = %s
                LIMIT 1";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$result = $wpdb->get_row( $wpdb->prepare( $sql, $cache_key ), ARRAY_A );

		if ( ! $result ) {
			return null;
		}

		$results = [ $result ];
		$this->add_cache_status( $results );

		return $results[0];
	}

	/**
	 * Update the expiration date/time for a specific cache.
	 *
	 * @param int                 $cache_id The ID of the cache row.
	 * @param null|string         $expiration The specific expiration date/time. If none supplied it will be calculated.
	 * @param bool                $cleaned True if this is called when the transient is actually deleted.
	 * @param array<string,mixed> $options An array of options for the wp_rest_cache/timeout filter.
	 *
	 * @return void
	 */
	private function update_cache_expiration( $cache_id, $expiration = null, $cleaned = false, $options = [] ) {
		global $wpdb;

		$is_renew = is_null( $expiration );

		if ( $is_renew ) {
			$timeout = $this->get_timeout( true, $options );
			if ( 0 !== $timeout && ! $this->get_memcache_used() ) {
				// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
				$timeout += current_time( 'timestamp' );
			}
			$expiration = date_i18n( 'Y-m-d H:i:s', $timeout );
		}

		$data    = [
			'expiration' => $expiration,
			'cleaned'    => (int) $cleaned,
		];
		$formats = [ '%s', '%d' ];

		// Only clear `deleted` when renewing the cache (an existing key being re-cached). On an
		// explicit-expiration call from delete_cache(), leave `deleted` alone so a previously
		// hard-flagged row isn't accidentally resurrected.
		if ( $is_renew ) {
			$data['deleted'] = 0;
			$formats[]       = '%d';
		}

		$wpdb->update(
			$this->db_table_caches,
			$data,
			[ 'cache_id' => $cache_id ],
			$formats,
			[ '%d' ]
		);
	}

	/**
	 * Insert a cache relation into the database.
	 *
	 * @param int              $cache_id The ID of the cache row.
	 * @param int|string|mixed $object_id The ID of the related object.
	 * @param string|mixed     $object_type The object type of the relation.
	 *
	 * @return void
	 */
	public function insert_cache_relation( $cache_id, $object_id, $object_type ) {
		global $wpdb;

		// Prevent notice when recursively processing a OPTIONS call.
		if ( is_array( $object_id ) || is_array( $object_type ) ) {
			return;
		}

		/**
		 * Insert cache relation.
		 *
		 * Allows external action upon inserting a cache relation.
		 *
		 * @since 2025.2.0
		 *
		 * @param int $cache_id The row id of the current cache.
		 * @param int $object_id The id of the object the cache has a relation with.
		 * @param string $object_type The object type of the object the cache has a relation with.
		 */
		do_action( 'wp_rest_cache/insert_cache_relation', $cache_id, $object_id, $object_type );

		if ( is_array( $this->pending_relations ) ) {
			$relation = [ (int) $cache_id, (string) $object_id, (string) $object_type ];

			$this->pending_relations[ implode( '|', $relation ) ] = $relation;

			return;
		}

		$wpdb->replace(
			$this->db_table_relations,
			[
				'cache_id'    => $cache_id,
				'object_id'   => $object_id,
				'object_type' => $object_type,
			],
			[ '%d', '%s', '%s' ]
		);
	}

	/**
	 * Register a cache hit in the database.
	 *
	 * @param string $cache_key The cache key.
	 *
	 * @return int|boolean Number of rows affected. Boolean false on error
	 */
	private function register_cache_hit( $cache_key ) {
		global $wpdb;

		// A flushed cache is not a hit.
		$sql =
			"UPDATE `{$this->db_table_caches}`
                SET `cache_hits` = `cache_hits` + 1
                WHERE `cache_key` = %s
                AND `expiration` <> %s";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->query( $wpdb->prepare( $sql, $cache_key, date_i18n( 'Y-m-d H:i:s', 1 ) ) );
	}

	/**
	 * Register an endpoint cache in the database.
	 *
	 * @param string               $cache_key The cache key.
	 * @param mixed                $data The cached data.
	 * @param string               $uri The requested URI.
	 * @param array<string,string> $request_headers An array of cacheable request headers.
	 * @param string               $request_method The request method for this call.
	 *
	 * @return void
	 */
	private function register_endpoint_cache( $cache_key, $data, $uri, $request_headers, $request_method ) {
		$cache_id = $this->get_cache_row_id( $cache_key );

		/**
		 * Determine object type of cache.
		 *
		 * Allows external determination of object type of current cache.
		 *
		 * @since 2018.4.2
		 *
		 * @param string $object_type Object type
		 * @param string $cache_key Cache key
		 * @param mixed $data The data that is to be cached
		 * @param string $uri The requested URI
		 */
		// Force data to be an array, once.
		$array_data = json_decode( wp_json_encode( $data['data'] ), true );

		$object_type = Problem_Log::get_instance()->filter_string( 'wp_rest_cache/determine_object_type', $this->determine_object_type( [ 'data' => $array_data ], true ), $cache_key, $data, $uri );

		/**
		 * Determine if the cache contains a single item or is a collection of items.
		 *
		 * Allows external determination of single item status of current cache.
		 *
		 * @since 2019.4.3
		 *
		 * @param boolean $is_single Whether the cache contains a single item (true) or a collection of items (false)
		 * @param mixed $data The data that is to be cached
		 * @param string $uri The requested URI
		 */
		$this->is_single = Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/is_single_item', (bool) $this->is_single, $data, $uri );

		if ( is_null( $cache_id ) ) {
			$cache_id = $this->insert_cache_row( $cache_key, 'endpoint', $uri, $object_type, $this->is_single, $request_headers, $request_method );
		} else {
			$this->update_cache_expiration(
				$cache_id,
				null,
				false,
				[
					'uri'             => $uri,
					'object_type'     => $object_type,
					'request_headers' => $request_headers,
					'request_method'  => $request_method,
				]
			);
		}

		$data['data'] = $array_data;

		// Collect the relations (also those inserted by the process_cache_relations action) and write them at once.
		$this->pending_relations = [];
		try {
			$this->process_recursive_cache_relations( $cache_id, $data['data'] );

			/**
			 * Process cache relations.
			 *
			 * Allows external processing of cache relations.
			 *
			 * @since 2018.4.2
			 *
			 * @param int $cache_id The row id of the current cache.
			 * @param mixed $data The data that is to be cached.
			 * @param string $object_type Object type.
			 * @param string $uri The requested URI.
			 */
			do_action( 'wp_rest_cache/process_cache_relations', $cache_id, $data, $object_type, $uri );
		} finally {
			$relations               = $this->pending_relations;
			$this->pending_relations = null;
		}

		$this->insert_cache_relations( $relations );
	}

	/**
	 * Insert cache relations, in chunks of multi-row queries.
	 *
	 * @since 2026.4.6
	 *
	 * @param array<string,array{0:int,1:string,2:string}> $relations The relations: cache ID, object ID and object type.
	 *
	 * @return void
	 */
	private function insert_cache_relations( $relations ) {
		global $wpdb;

		foreach ( array_chunk( array_values( $relations ), self::BATCH_SIZE ) as $chunk ) {
			$values = [];
			$args   = [];
			foreach ( $chunk as $relation ) {
				$values[] = '(%d, %s, %s)';
				$args     = array_merge( $args, $relation );
			}

			$sql = "INSERT IGNORE INTO `{$this->db_table_relations}` ( `cache_id`, `object_id`, `object_type` ) VALUES " . implode( ',', $values );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( $sql, $args ) );
		}
	}

	/**
	 * Loop through the cached data to determine all cache relations recursively.
	 *
	 * @param int                 $cache_id The ID of the cache row.
	 * @param array<string,mixed> $record An array of data to be checked for relations.
	 *
	 * @return void
	 */
	private function process_recursive_cache_relations( $cache_id, $record ) {
		if ( ! is_array( $record ) ) {
			return;
		}
		$record = array_change_key_case( $record, CASE_LOWER );
		if ( array_key_exists( 'id', $record ) && array_key_exists( 'post_type', $record ) ) {
			$this->insert_cache_relation( $cache_id, $record['id'], $record['post_type'] );
		} elseif ( array_key_exists( 'taxonomy', $record ) ) {
			$this->process_taxonomy_relations( $cache_id, $record );
		} elseif ( array_key_exists( 'id', $record )
					&& array_key_exists( 'type', $record )
					&& ( array_key_exists( 'slug', $record ) || array_key_exists( 'status', $record ) )
		) {
			$this->insert_cache_relation( $cache_id, $record['id'], $record['type'] );
		} elseif ( array_key_exists( 'id', $record )
					&& array_key_exists( 'slug', $record )
					&& array_key_exists( '_links', $record )
		) {
			if ( isset( $record['_links']['collection'][0]['href'] ) ) {
				if ( substr( $record['_links']['collection'][0]['href'], - 12 ) === '/wp/v2/users' ) {
					$this->insert_cache_relation( $cache_id, $record['id'], 'user' );
				}
			}
		}

		if ( array_key_exists( 'type', $record )
					&& array_key_exists( 'post', $record )
					&& 'comment' === $record['type'] ) {
			$object_type = get_post_type( $record['post'] );
			if ( $object_type ) {
				$this->insert_cache_relation( $cache_id, $record['post'], $object_type );
			}
		}

		foreach ( $record as $field => $value ) {
			if ( is_array( $value ) ) {
				$this->process_recursive_cache_relations( $cache_id, $value );
			}
		}
	}

	/**
	 * Current record is a taxonomy, process its relations.
	 *
	 * @param int                 $cache_id The ID of the cache row.
	 * @param array<string,mixed> $record An array of data to be checked for relations.
	 *
	 * @return void
	 */
	private function process_taxonomy_relations( $cache_id, $record ) {
		if ( array_key_exists( 'id', $record )
			&& array_key_exists( 'name', $record )
			&& array_key_exists( 'slug', $record )
		) {
			$this->insert_cache_relation( $cache_id, $record['id'], $record['taxonomy'] );
		} elseif ( array_key_exists( 'term_id', $record ) ) {
			$this->insert_cache_relation( $cache_id, $record['term_id'], $record['taxonomy'] );
		}
	}

	/**
	 * Determine the cache object type, based upon the cached data.
	 *
	 * @param array<string,mixed> $data     The cached data.
	 * @param bool                $is_array Whether the data has already been converted to arrays.
	 *
	 * @return string The object type, or 'unknown' if it could not be determined.
	 */
	private function determine_object_type( $data, $is_array = false ) {
		// Force data to be an array.
		if ( ! $is_array ) {
			$data['data'] = json_decode( wp_json_encode( $data['data'] ), true );
		}

		// A scalar response (e.g. a string, number or boolean) holds no objects.
		if ( ! is_array( $data['data'] ) ) {
			$this->is_single = false;

			return 'unknown';
		}

		if ( array_key_exists( 'id', $data['data'] ) ) {
			$this->is_single = true;
			if ( array_key_exists( 'type', $data['data'] ) ) {
				return $data['data']['type'];
			} elseif ( array_key_exists( 'taxonomy', $data['data'] ) ) {
				return $data['data']['taxonomy'];
			}
		} else {
			$this->is_single = false;
			if ( count( $data['data'] ) && isset( $data['data'][0] ) && is_array( $data['data'][0] ) ) {
				if ( array_key_exists( 'type', $data['data'][0] ) ) {
					return $data['data'][0]['type'];
				} elseif ( array_key_exists( 'taxonomy', $data['data'][0] ) ) {
					return $data['data'][0]['taxonomy'];
				}
			}
		}

		return 'unknown';
	}

	/**
	 * Get an array of cache data for a specific API type.
	 *
	 * @param string $api_type The type of the API for which the data is retrieved (endpoint).
	 * @param int    $per_page Number of items to return per page.
	 * @param int    $page_number The requested page.
	 *
	 * @return array<int,array<string,mixed>> An array containing the requested cache data.
	 */
	public function get_api_data( $api_type, $per_page, $page_number ) {
		global $wpdb;

		$page         = $page_number - 1;
		$prepare_args = [];

		$where = $this->get_where_clause( $api_type, $prepare_args );

		$order = $this->get_orderby_clause();

		$prepare_args[] = ( $page * $per_page );
		$prepare_args[] = $per_page;

		$sql =
			"SELECT * 
            FROM `{$this->db_table_caches}`
            WHERE {$where}
            ORDER BY {$order}
            LIMIT %d, %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$results = $wpdb->get_results( $wpdb->prepare( $sql, $prepare_args ), ARRAY_A );
		$this->add_cache_status( $results );

		/**
		 * Filter the cache data returned for the API Caches table.
		 *
		 * Allows adding custom data to each cache item for display in the admin table.
		 *
		 * @since 2026.2.0
		 *
		 * @param array<int,array<string,mixed>> $results  The cache data.
		 * @param string                         $api_type The API type (endpoint).
		 */
		return Problem_Log::get_instance()->filter_array( 'wp_rest_cache/api_caches_table_data', $results, $api_type );
	}

	/**
	 * Add whether each cache is active, and a readable expiration for inactive and unlimited caches.
	 *
	 * @since 2026.4.6
	 *
	 * @param array<int,array<string,mixed>> $rows The cache rows, changed in place.
	 *
	 * @return void
	 */
	private function add_cache_status( &$rows ) {
		$transient_keys = [];
		foreach ( $rows as $row ) {
			$transient_keys[] = $this->transient_key( $row['cache_key'] );
		}
		$existing = $this->get_existing_transients( $transient_keys );

		foreach ( $rows as &$row ) {
			$row['is_active'] = isset( $existing[ $this->transient_key( $row['cache_key'] ) ] ) && 1 !== strtotime( $row['expiration'] );
			if ( ! $row['is_active'] ) {
				if ( 1 === strtotime( $row['expiration'] ) ) {
					$row['expiration'] = __( 'Flushed', 'wp-rest-cache' );
				} else {
					$row['expiration'] = __( 'Expired', 'wp-rest-cache' );
				}
			} elseif ( 0 === strtotime( $row['expiration'] ) ) {
				$row['expiration'] = __( 'Unlimited', 'wp-rest-cache' );
			}
		}
		unset( $row );
	}

	/**
	 * Find out which transients exist and haven't expired, without loading the cached responses from the database.
	 *
	 * @since 2026.4.6
	 *
	 * @param array<int,string> $transient_keys The transient names.
	 *
	 * @return array<string,bool> The names of the existing transients as keys.
	 */
	private function get_existing_transients( $transient_keys ) {
		global $wpdb;

		if ( empty( $transient_keys ) ) {
			return [];
		}

		if ( wp_using_ext_object_cache() ) {
			$existing = [];
			foreach ( wp_cache_get_multiple( $transient_keys, 'transient' ) as $transient_key => $value ) {
				if ( false !== $value ) {
					$existing[ $transient_key ] = true;
				}
			}

			return $existing;
		}

		$option_names = [];
		foreach ( $transient_keys as $transient_key ) {
			$option_names[] = '_transient_' . $transient_key;
			$option_names[] = '_transient_timeout_' . $transient_key;
		}

		$placeholders = implode( ',', array_fill( 0, count( $option_names ), '%s' ) );
		// Only the timeouts are read, for the cached responses only the names.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				"SELECT `option_name`, IF( `option_name` LIKE %s, `option_value`, '' ) AS `timeout` FROM `{$wpdb->options}` WHERE `option_name` IN ({$placeholders})",
				array_merge( [ $wpdb->esc_like( '_transient_timeout_' ) . '%' ], $option_names )
			)
		);

		$values   = [];
		$timeouts = [];
		foreach ( $rows as $row ) {
			if ( str_starts_with( $row->option_name, '_transient_timeout_' ) ) {
				$timeouts[ substr( $row->option_name, strlen( '_transient_timeout_' ) ) ] = (int) $row->timeout;
			} else {
				$values[ substr( $row->option_name, strlen( '_transient_' ) ) ] = true;
			}
		}

		$existing = [];
		foreach ( array_keys( $values ) as $transient_key ) {
			// The same check as get_transient(): a timeout in the past means the transient has expired.
			if ( ! isset( $timeouts[ $transient_key ] ) || $timeouts[ $transient_key ] >= time() ) {
				$existing[ $transient_key ] = true;
			}
		}

		return $existing;
	}

	/**
	 * Get the number of records for the requested API type.
	 *
	 * @param string $api_type The type of the API for which the data is retrieved (endpoint).
	 *
	 * @return int The number of records.
	 */
	public function get_record_count( $api_type ) {
		global $wpdb;

		$prepare_args = [];
		$where        = $this->get_where_clause( $api_type, $prepare_args );

		$sql =
			"SELECT COUNT(*)
            FROM `{$this->db_table_caches}`
            WHERE {$where}";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $prepare_args ) );
	}

	/**
	 * Build the where clause for the query that retrieves the cache data for a specific API type.
	 *
	 * @param string           $api_type The type of the API for which the data is retrieved (endpoint).
	 * @param array<int,mixed> $prepare_args A reference to an array containing the arguments for the prepare statement.
	 *
	 * @return string The where clause.
	 */
	private function get_where_clause( $api_type, &$prepare_args ) {
		global $wpdb;

		$where          = '`cache_type` = %s AND `deleted` = %d';
		$prepare_args[] = $api_type;
		$prepare_args[] = false;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- read-only search filter from the list table form.
		$search = isset( $_POST['s'] ) ? sanitize_text_field( wp_unslash( $_POST['s'] ) ) : null;
		if ( ! $search ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing
			$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : null;
		}

		if ( ! empty( $search ) ) {
			$where         .= ' AND ( `request_uri` LIKE %s OR `object_type` LIKE %s )';
			$search_escaped = '%' . $wpdb->esc_like( $search ) . '%';
			$prepare_args[] = $search_escaped;
			$prepare_args[] = $search_escaped;
		}

		return $where;
	}

	/**
	 * Build the order by clause for the query.
	 *
	 * @return string The order by clause.
	 */
	private function get_orderby_clause() {
		$order = '`cache_id` DESC';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing
		$orderby = isset( $_GET['orderby'] ) ? filter_var( $_GET['orderby'], FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : null;

		if ( in_array(
			$orderby,
			[
				'request_uri',
				'object_type',
				'cache_hits',
				'cache_key',
				'expiration',
			],
			true
		)
		) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$order_param = isset( $_GET['order'] ) ? filter_var( $_GET['order'], FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : null;
			$order       = '`' . $orderby . '` ' . ( 'desc' === $order_param ? 'DESC' : 'ASC' );
		}

		return $order;
	}

	/**
	 * Get the cache data for a specific cache. Used for the details-page in the backend, so no cache hit is triggered.
	 *
	 * @param string $cache_key The cache key.
	 *
	 * @return array<string,mixed>|null An array of cache data, or null if the cache row could not be found.
	 */
	public function get_cache_data( $cache_key ) {
		$cache        = [];
		$cache['row'] = $this->get_cache_row( $cache_key );
		if ( ! $cache['row'] ) {
			return null;
		}

		if ( $cache['row']['is_active'] ) {
			$cache['data'] = get_transient( $this->transient_key( $cache_key ) );
		} else {
			$cache['data'] = false;
		}

		// Force data to be an array.
		$cache['data'] = json_decode( wp_json_encode( $cache['data'] ), true );

		return $cache;
	}

	/**
	 * Get the cache timeout as set in the plugin Settings.
	 *
	 * @param boolean             $calculated If the returned value should be calculated using the interval.
	 * @param array<string,mixed> $options An array of options for the wp_rest_cache/timeout filter.
	 *
	 * @return int Timeout (in seconds if calculated).
	 */
	public function get_timeout( $calculated = true, $options = [] ) {
		$timeout = Problem_Log::get_instance()->setting_int( 'wp_rest_cache_timeout', 1, 'WP_REST_CACHE_TIMEOUT' );
		if ( $calculated ) {
			$timeout_interval = $this->get_timeout_interval();
			$timeout          = $timeout * $timeout_interval;
			// A timeout of 0 means the cache never expires, also with Memcache (where it would otherwise expire now).
			if ( $timeout > 0 && $this->get_memcache_used() ) {
				$timeout += time();
			}
		}

		if ( $options ) {
			/**
			 * What timeout should be used for the current cache record?
			 *
			 * Allows to change the timeout for a specific cache record.
			 *
			 * @since 2020.3.0
			 *
			 * @param int $timeout The timeout as set in the settings.
			 * @param array $options An array of options, containing the current uri, the object type, the request headers and the request method.
			 */
			$timeout = Problem_Log::get_instance()->filter_int( 'wp_rest_cache/timeout', $timeout, $options );
		}

		return $timeout;
	}

	/**
	 * Get the cache timeout interval, default is 1 year.
	 *
	 * @return int Timeout interval in seconds.
	 */
	public function get_timeout_interval() {
		return Problem_Log::get_instance()->setting_int( 'wp_rest_cache_timeout_interval', YEAR_IN_SECONDS, 'WP_REST_CACHE_TIMEOUT_INTERVAL' );
	}

	/**
	 * Should a cron be activated to regenerate the expired caches?
	 *
	 * @return bool Whether or not a cron should be activated.
	 */
	public function should_regenerate() {
		return Problem_Log::get_instance()->setting_bool( 'wp_rest_cache_regenerate', false, 'WP_REST_CACHE_REGENERATE' );
	}

	/**
	 * Get the regeneration interval, default is twice daily.
	 *
	 * @return string The interval key.
	 */
	public function get_regenerate_interval() {
		$interval = Problem_Log::get_instance()->setting_string( 'wp_rest_cache_regenerate_interval', 'twicedaily', 'WP_REST_CACHE_REGENERATE_INTERVAL' );
		if ( 'twicedaily' !== $interval && ! isset( wp_get_schedules()[ $interval ] ) ) {
			$location = defined( 'WP_REST_CACHE_REGENERATE_INTERVAL' ) ? 'WP_REST_CACHE_REGENERATE_INTERVAL' : 'wp_rest_cache_regenerate_interval';
			Problem_Log::get_instance()->record( Problem_Log::SOURCE_SETTING, $location, 'schedule', $interval, Problem_Log::RESULT_DEFAULT );

			return 'twicedaily';
		}

		return $interval;
	}

	/**
	 * Get the maximum number of regenerated caches per cronjob, default is 10.
	 *
	 * @return int Maximum nuber of caches.
	 */
	public function get_regenerate_number() {
		return Problem_Log::get_instance()->setting_int( 'wp_rest_cache_regenerate_number', 10, 'WP_REST_CACHE_REGENERATE_NUMBER' );
	}

	/**
	 * Cronjob to automatically regenerate expired caches.
	 *
	 * @return void
	 */
	public function regenerate_expired_caches() {
		global $wpdb;

		$regenerate_number = (int) $this->get_regenerate_number();
		if ( $regenerate_number <= 0 ) {
			return;
		}

		$this->regenerate_started = microtime( true );

		// Both passes walk the caches in chunks with keyset pagination (no OFFSET), so a large caches table is neither
		// loaded into memory at once nor scanned again for every chunk.
		$chunk_size = 500;
		$flushed    = date_i18n( 'Y-m-d H:i:s', 1 );
		$now        = date_i18n( 'Y-m-d H:i:s', $this->get_expiration_now() );

		// Pass 1: flushed or expired caches, most hit first. Uses the `stale_caches` index, so only these rows are
		// sorted. Unlimited caches have an expiration of 1970-01-01 00:00:00, which is excluded by `expiration` >= flushed.
		$keyset = '';
		do {
			$sql =
				"SELECT *
				FROM `{$this->db_table_caches}`
				WHERE `cache_type` = 'endpoint'
				AND `expiration` >= %s
				AND `expiration` < %s
				{$keyset}
				ORDER BY `cache_hits` DESC, `cache_id` ASC
				LIMIT %d";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$results = $wpdb->get_results( $wpdb->prepare( $sql, $flushed, $now, $chunk_size ), ARRAY_A );

			if ( $this->regenerate_caches( $results, $regenerate_number ) ) {
				return;
			}

			if ( count( $results ) < $chunk_size ) {
				break;
			}

			$last   = end( $results );
			$keyset = $wpdb->prepare(
				'AND ( `cache_hits` < %d OR ( `cache_hits` = %d AND `cache_id` > %d ) )',
				$last['cache_hits'],
				$last['cache_hits'],
				$last['cache_id']
			);
		} while ( true );

		/**
		 * Filter whether to look for caches that haven't expired, but whose transient is gone.
		 *
		 * This takes a transient lookup for every cache in the table. Transients only disappear before their
		 * expiration when they are evicted from an external object cache, so by default this is only done when one
		 * is used.
		 *
		 * @since 2026.4.6
		 *
		 * @param bool $regenerate_missing Whether to look for caches with a missing transient.
		 */
		if ( ! Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/regenerate_missing_transients', wp_using_ext_object_cache() ) ) {
			return;
		}

		// Pass 2: caches that haven't expired, but whose transient is gone (e.g. evicted from an object cache). These
		// can only be found by checking every transient, so walk the rest of the table in primary key order.
		$last_cache_id = 0;
		do {
			$sql =
				"SELECT *
				FROM `{$this->db_table_caches}`
				WHERE `cache_id` > %d
				AND `cache_type` = 'endpoint'
				AND ( `expiration` < %s OR `expiration` >= %s )
				ORDER BY `cache_id` ASC
				LIMIT %d";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$results = $wpdb->get_results( $wpdb->prepare( $sql, $last_cache_id, $flushed, $now, $chunk_size ), ARRAY_A );

			if ( $this->regenerate_caches( $results, $regenerate_number ) ) {
				return;
			}

			if ( count( $results ) < $chunk_size ) {
				break;
			}

			$last          = end( $results );
			$last_cache_id = (int) $last['cache_id'];
		} while ( true );
	}

	/**
	 * Check whether the regenerate cron has used up its time. Each regenerated cache is a request to the site, so many
	 * of them could otherwise run into the PHP time limit and be killed halfway.
	 *
	 * @since 2026.4.6
	 *
	 * @return bool True if no more caches should be regenerated in this run.
	 */
	private function regenerate_time_is_up() {
		if ( null === $this->regenerate_started ) {
			return false;
		}

		/**
		 * Filter the number of seconds one run of the regenerate cron may spend regenerating caches.
		 *
		 * @since 2026.4.6
		 *
		 * @param int $time_budget The time in seconds. Default 60.
		 */
		$time_budget = Problem_Log::get_instance()->filter_int( 'wp_rest_cache/regenerate_time_budget', MINUTE_IN_SECONDS );

		return microtime( true ) - $this->regenerate_started >= $time_budget;
	}

	/**
	 * Get the current time as a timestamp in the same time base the `expiration` column is stored in: local time,
	 * unless Memcache(d) is used (see insert_cache_row()).
	 *
	 * @return int The current timestamp.
	 */
	private function get_expiration_now() {
		// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		return $this->get_memcache_used() ? time() : current_time( 'timestamp' );
	}

	/**
	 * Regenerate the expired caches from a chunk of caches.
	 *
	 * @param array<int,array<string,mixed>> $results The caches to check.
	 * @param int                            $regenerate_number The number of caches that may still be regenerated, decremented for each regenerated cache.
	 *
	 * @return bool Whether the maximum number of regenerated caches has been reached.
	 */
	private function regenerate_caches( $results, &$regenerate_number ) {
		// One lookup for the whole chunk, instead of loading every cached response.
		$transient_keys = [];
		foreach ( $results as $result ) {
			if ( 1 !== strtotime( $result['expiration'] ) ) {
				$transient_keys[] = $this->transient_key( $result['cache_key'] );
			}
		}
		$existing = $this->get_existing_transients( $transient_keys );

		foreach ( $results as $result ) {
			if ( 1 === strtotime( $result['expiration'] ) || ! isset( $existing[ $this->transient_key( $result['cache_key'] ) ] ) ) {
				// Only request URIs on this site.
				if ( ! str_starts_with( (string) $result['request_uri'], '/' ) || str_starts_with( (string) $result['request_uri'], '//' ) ) {
					continue;
				}

				/**
				 * Filter whether to skip regeneration for a specific cache.
				 *
				 * @since 2026.2.0
				 *
				 * @param bool                $skip   Whether to skip regeneration. Default false.
				 * @param array<string,mixed> $result The cache data.
				 */
				if ( Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/skip_cache_regeneration', false, $result ) ) {
					continue;
				}

				// Regenerate.
				$url = Util::get_home_url() . $result['request_uri'];
				wp_remote_get(
					$url,
					[
						'timeout'   => 10,
						'sslverify' => false,
						'headers'   => json_decode( $result['request_headers'], true ),
					]
				);

				--$regenerate_number;
				if ( $regenerate_number <= 0 || $this->regenerate_time_is_up() ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Get whether Memcache(d) is being used as external object cache.
	 *
	 * @return bool Whether Memcache(d) is being used.
	 */
	public function get_memcache_used() {
		return Problem_Log::get_instance()->setting_bool( 'wp_rest_cache_memcache_used', false, 'WP_REST_CACHE_MEMCACHE_USED' );
	}

	/**
	 * Get a list of global cacheable request headers, the list is comma separated.
	 *
	 * @return string The list of global cacheable request headers.
	 */
	public function get_global_cacheable_request_headers() {
		return Problem_Log::get_instance()->setting_string( 'wp_rest_cache_global_cacheable_request_headers', '', 'WP_REST_CACHE_GLOBAL_CACHEABLE_REQUEST_HEADERS' );
	}

	/**
	 * Get the cache key for the current ID.
	 *
	 * @param string|int $id The ID used for the cache key.
	 *
	 * @return string The cache key.
	 */
	public function transient_key( $id ) {
		return 'wp_rest_cache_' . $id;
	}

	/**
	 * Schedule a cron job to delete flushed or deleted caches from the transients API. This is done via a cronjob to
	 * have a better performance experience when updating / adding a new post / taxonomy item.
	 *
	 * @return void
	 */
	private function schedule_cleanup() {
		/**
		 * Should caches be deleted immediately instead of via a cron?
		 *
		 * This filter can be used to delete caches immediately instead of via a cron job, which is there for
		 * performance reasons.
		 *
		 * @since 2023.1.0
		 *
		 * @param boolean $immediate_deletion Whether the caches should be deleted immediately (true) or with a cron (false, default).
		 */
		$immediate_deletion = Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/delete_caches_immediately', false );

		if ( $immediate_deletion ) {
			$this->cleanup_deleted_caches();
		} elseif ( ! wp_next_scheduled( 'wp_rest_cache_cleanup_deleted_caches' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'wp_rest_cache_cleanup_deleted_caches' );
		}
	}

	/**
	 * Function called by a cron job to delete flushed or deleted caches from the transients API.
	 *
	 * @return void
	 */
	public function cleanup_deleted_caches() {
		global $wpdb;

		/**
		 * How many caches should be cleanup in each run?
		 *
		 * Allows to change the number of cleaned up caches per cron run.
		 *
		 * @since 2020.2.0
		 *
		 * @param int $limit The maximum number of cleaned up caches per cron run.
		 */
		$limit = Problem_Log::get_instance()->filter_int( 'wp_rest_cache/max_cleanup_caches', 1000 );

		$sql = "SELECT  `cache_id`, `cache_key`, `deleted`, `request_uri`, `request_headers`
                FROM    {$this->db_table_caches}
                WHERE   `expiration` = %s
                AND     ( `cleaned` = %d OR `deleted` = 1 )
                LIMIT   %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$caches = $wpdb->get_results( $wpdb->prepare( $sql, date_i18n( 'Y-m-d H:i:s', 1 ), 0, $limit ) );

		/**
		 * Fires when caches are deleted.
		 *
		 * @since 2023.1.0
		 *
		 * @param array $caches An array of caches that are deleted.
		 */
		do_action( 'wp_rest_cache/deleted_caches', $caches );

		foreach ( array_chunk( (array) $caches, self::BATCH_SIZE ) as $batch ) {
			$this->delete_caches_batch( $batch, false );
		}

		// Only check whether there is anything left, counting all remaining caches isn't needed.
		$sql = "SELECT  1
                FROM    {$this->db_table_caches}
                WHERE   `expiration` = %s
                AND     ( `cleaned` = %d OR `deleted` = 1 )
                LIMIT   1";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$remaining = $wpdb->get_var( $wpdb->prepare( $sql, date_i18n( 'Y-m-d H:i:s', 1 ), 0 ) );

		// Always continue through the cron: with immediate deletion, calling schedule_cleanup() here would recurse
		// until the whole backlog is cleaned up in this one request.
		if ( $remaining && ! wp_next_scheduled( 'wp_rest_cache_cleanup_deleted_caches' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'wp_rest_cache_cleanup_deleted_caches' );
		}
	}

	/**
	 * Schedule the daily cron job that purges stale caches from the database.
	 *
	 * @return void
	 */
	public function schedule_purge_stale_caches() {
		if ( ! wp_next_scheduled( 'wp_rest_cache_purge_stale_caches' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wp_rest_cache_purge_stale_caches' );
		}
	}

	/**
	 * Make sure the regenerate cron is scheduled with the right interval when regeneration is enabled (also through
	 * the WP_REST_CACHE_REGENERATE constant), and unscheduled when it is disabled.
	 *
	 * @since 2026.4.6
	 *
	 * @return void
	 */
	public function schedule_regenerate_cron() {
		$event = wp_get_scheduled_event( 'wp_rest_cache_regenerate_cron' );

		if ( ! $this->should_regenerate() ) {
			if ( $event ) {
				wp_clear_scheduled_hook( 'wp_rest_cache_regenerate_cron' );
			}

			return;
		}

		$interval = $this->get_regenerate_interval();
		if ( $event && $event->schedule === $interval ) {
			return;
		}

		if ( $event ) {
			wp_clear_scheduled_hook( 'wp_rest_cache_regenerate_cron' );
		}
		wp_schedule_event( time(), $interval, 'wp_rest_cache_regenerate_cron' );
	}

	/**
	 * Function called by a cron job to remove stale caches (and their relations) from the database.
	 *
	 * A cache is stale when it has expired naturally (longer ago than the grace period), or when it has been flushed
	 * and cleaned up. Neither is picked up by the cleanup cron, so without this purge the caches table keeps growing.
	 * Their transients have already expired or were deleted during cleanup, so only the database rows are removed.
	 *
	 * @return void
	 */
	public function purge_stale_caches() {
		global $wpdb;

		/**
		 * Should stale caches be purged from the database?
		 *
		 * The regenerate cron needs flushed and expired caches to know which caches to regenerate, so by default
		 * stale caches are only fully purged when regeneration is disabled. Without a callback on this filter, a
		 * site with regeneration enabled still purges caches that expired longer than 30 days ago, so caches that are
		 * no longer requested don't stay in the database forever.
		 *
		 * @since 2026.4.2
		 *
		 * @param bool $purge Whether stale caches should be purged.
		 */
		$purge = Problem_Log::get_instance()->filter_bool( 'wp_rest_cache/purge_stale_caches', ! $this->should_regenerate() );

		// Only expired caches, after a long grace period, while the flushed caches are kept for the regenerate cron.
		$regenerate = ! $purge && $this->should_regenerate() && ! has_filter( 'wp_rest_cache/purge_stale_caches' );
		if ( ! $purge && ! $regenerate ) {
			return;
		}

		/**
		 * How long after expiration should a cache be kept before it is purged?
		 *
		 * @since 2026.4.2
		 *
		 * @param int $grace_period The grace period in seconds. A day, or 30 days when regeneration is enabled.
		 */
		$grace_period = Problem_Log::get_instance()->filter_int( 'wp_rest_cache/stale_cache_grace_period', $regenerate ? 30 * DAY_IN_SECONDS : DAY_IN_SECONDS );

		/**
		 * How many stale caches should be purged in each run?
		 *
		 * @since 2026.4.2
		 *
		 * @param int $limit The maximum number of purged caches per cron run.
		 */
		$limit = Problem_Log::get_instance()->filter_int( 'wp_rest_cache/max_purge_caches', 1000 );

		$now     = $this->get_expiration_now();
		$flushed = date_i18n( 'Y-m-d H:i:s', 1 );

		// Unlimited caches have an expiration of 1970-01-01 00:00:00, which is excluded by `expiration` > flushed. The
		// regenerate cron needs the flushed caches, so they are only purged when it is disabled.
		$flushed_clause = $regenerate ? '' : '( `expiration` = %s AND `cleaned` = 1 ) OR';
		$sql            = "SELECT  `cache_id`
                FROM    {$this->db_table_caches}
                WHERE   {$flushed_clause}
                        ( `expiration` > %s AND `expiration` < %s )
                LIMIT   %d";
		$prepare_args   = $regenerate ? [] : [ $flushed ];
		$prepare_args   = array_merge( $prepare_args, [ $flushed, date_i18n( 'Y-m-d H:i:s', $now - $grace_period ), $limit ] );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$cache_ids = $wpdb->get_col( $wpdb->prepare( $sql, $prepare_args ) );

		if ( ! $cache_ids ) {
			return;
		}

		$number_of_caches = count( $cache_ids );
		$cache_ids        = implode( ',', array_map( 'intval', $cache_ids ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM `{$this->db_table_relations}` WHERE `cache_id` IN ( {$cache_ids} )" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DELETE FROM `{$this->db_table_caches}` WHERE `cache_id` IN ( {$cache_ids} )" );

		if ( $number_of_caches >= $limit ) {
			// There are probably more stale caches, continue shortly instead of waiting a day.
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'wp_rest_cache_purge_stale_caches' );
		}
	}

	/**
	 * Update the database structure needed for saving caches and their relations and statistics.
	 *
	 * @return void
	 */
	public function update_database_structure() {
		global $wpdb;

		$version = get_option( 'wp_rest_cache_database_version' );

		// Checking that the tables exist costs a query that no cache can save, so only do it on admin pages (e.g. after
		// a database restore without the tables). Elsewhere a missing table makes every lookup a cache miss.
		if ( self::DB_VERSION === $version && ( ! is_admin() || wp_doing_ajax() || $this->all_tables_exist() ) ) {
			return;
		}

		// This runs on `init`, so right after an update many requests arrive here at the same time. Only one of them
		// may run the (possibly heavy) upgrade, the others continue without waiting for it.
		if ( ! $this->acquire_upgrade_lock() ) {
			return;
		}

		$finished = false;
		try {
			// Another request may have finished the upgrade in the meantime, so don't trust a cached option value.
			$uncached_version = $this->get_database_version_uncached();
			if ( $uncached_version !== $version ) {
				// A stale persistent object cache would otherwise make every request take the lock again.
				wp_cache_delete( 'wp_rest_cache_database_version', 'options' );
			}

			// The version is only stored once every step has finished. If a step fails, or this request dies or loses
			// the lock before that, the upgrade runs again later (each step can safely run twice).
			$finished = $this->run_database_upgrade( $uncached_version );
			if ( ! $finished ) {
				$this->handle_failed_upgrade();
			} elseif ( self::DB_VERSION !== $uncached_version && $this->refresh_upgrade_lock() ) {
				update_option( 'wp_rest_cache_database_version', self::DB_VERSION, true );
			}
		} finally {
			if ( $finished ) {
				$this->release_upgrade_lock();
			} else {
				// Keep the lock: the next attempt then waits UPGRADE_LOCK_TIMEOUT seconds, instead of every request
				// running the failing upgrade again.
				$this->upgrade_lock_value = null;
			}
		}
	}

	/**
	 * Handle an upgrade that didn't finish: restart the wait for the next attempt and log the failure. If another
	 * request has taken over the lock, the upgrade didn't fail but is that request's job now.
	 *
	 * @return void
	 */
	private function handle_failed_upgrade() {
		if ( ! $this->refresh_upgrade_lock() ) {
			return;
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// translators: %d: The number of minutes until the upgrade is retried.
			$message = sprintf( __( 'WP REST Cache: The database upgrade failed, it will be retried in %d minutes.', 'wp-rest-cache' ), (int) ( self::UPGRADE_LOCK_TIMEOUT / MINUTE_IN_SECONDS ) );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( $message );
		}
	}

	/**
	 * Check whether both plugin tables exist.
	 *
	 * Both tables are checked with a single query.
	 *
	 * @since 2026.4.6 Public, to check a site of a network before its caches are flushed.
	 *
	 * @return bool True if both tables exist.
	 */
	public function tables_exist() {
		$tables = $this->get_plugin_tables();

		return in_array( $this->db_table_caches, $tables, true ) && in_array( $this->db_table_relations, $tables, true );
	}

	/**
	 * Check whether all tables of the plugin exist, the problem log table included, with a single query.
	 *
	 * @return bool True if all tables exist.
	 */
	private function all_tables_exist() {
		$tables = $this->get_plugin_tables();

		return in_array( $this->db_table_caches, $tables, true ) && in_array( $this->db_table_relations, $tables, true )
			&& in_array( Problem_Log::get_table_name(), $tables, true );
	}

	/**
	 * Get the names of the plugin's tables of the current site that exist.
	 *
	 * @return string[] The table names.
	 */
	private function get_plugin_tables() {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'wrc_' ) . '%' ) );
	}

	/**
	 * Get the database version straight from the database, bypassing the (possibly persistent) object cache.
	 *
	 * @return string|false The database version, or false if it isn't set.
	 */
	private function get_database_version_uncached() {
		global $wpdb;

		$version = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s LIMIT 1",
				'wp_rest_cache_database_version'
			)
		);

		return is_null( $version ) ? false : $version;
	}

	/**
	 * Acquire the database upgrade lock. Uses an INSERT IGNORE on the options table (like core's
	 * WP_Upgrader::create_lock()), which is atomic, unlike add_option(). A lock older than
	 * UPGRADE_LOCK_TIMEOUT seconds is considered stale (e.g. a request that died mid-upgrade) and is taken over.
	 *
	 * @return bool True if the lock was acquired.
	 */
	private function acquire_upgrade_lock() {
		global $wpdb;

		$now        = time();
		$lock_value = $this->new_upgrade_lock_value();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' )",
				self::UPGRADE_LOCK_OPTION,
				$lock_value
			)
		);
		if ( $inserted ) {
			$this->upgrade_lock_value = $lock_value;
			return true;
		}

		// get_col() rather than get_var(): get_var() returns null for an empty value too, which would block the upgrade
		// forever. An empty (or otherwise invalid) value counts as stale.
		$locked_at = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s LIMIT 1",
				self::UPGRADE_LOCK_OPTION
			)
		);
		if ( ! $locked_at ) {
			return false;
		}
		$locked_at = (string) $locked_at[0];
		if ( (int) $locked_at > $now - self::UPGRADE_LOCK_TIMEOUT ) {
			return false;
		}

		// Stale lock: take it over, only one request can win this conditional update.
		if ( ! $this->replace_upgrade_lock_value( $locked_at, $lock_value ) ) {
			return false;
		}
		$this->upgrade_lock_value = $lock_value;

		return true;
	}

	/**
	 * Get a new, unique value for the upgrade lock: the current time (used to detect a stale lock), followed by a random
	 * part, so the request that wrote it can tell the lock is still its own.
	 *
	 * @return string The lock value.
	 */
	private function new_upgrade_lock_value() {
		return time() . '|' . wp_generate_password( 12, false );
	}

	/**
	 * Replace the value of the upgrade lock, but only if it still has the expected value.
	 *
	 * @param string $expected The value the lock should have now.
	 * @param string $value    The new value.
	 *
	 * @return bool True if the lock had the expected value and was updated.
	 */
	private function replace_upgrade_lock_value( $expected, $value ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s",
				$value,
				self::UPGRADE_LOCK_OPTION,
				$expected
			)
		);
	}

	/**
	 * Refresh the upgrade lock this request holds, so it doesn't go stale during a long upgrade.
	 *
	 * @return bool True if this request still holds the lock, false if another request has taken it over.
	 */
	private function refresh_upgrade_lock() {
		if ( null === $this->upgrade_lock_value ) {
			return false;
		}

		// A new unique value is always a change, so a refresh within the same second doesn't look like a lost lock.
		$lock_value = $this->new_upgrade_lock_value();
		if ( ! $this->replace_upgrade_lock_value( $this->upgrade_lock_value, $lock_value ) ) {
			$this->upgrade_lock_value = null;
			return false;
		}
		$this->upgrade_lock_value = $lock_value;

		return true;
	}

	/**
	 * Release the database upgrade lock, but only if this request still holds it.
	 *
	 * @return void
	 */
	private function release_upgrade_lock() {
		global $wpdb;

		if ( null === $this->upgrade_lock_value ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			$wpdb->options,
			[
				'option_name'  => self::UPGRADE_LOCK_OPTION,
				'option_value' => $this->upgrade_lock_value,
			],
			[ '%s', '%s' ]
		);
		$this->upgrade_lock_value = null;
	}

	/**
	 * Create or update the database tables and run the version specific upgrades.
	 *
	 * Stops as soon as another request has taken over the upgrade lock, or a flush fails.
	 *
	 * @param string|false $version The database version before the upgrade, false on a fresh install.
	 *
	 * @return bool True if every step has finished.
	 */
	private function run_database_upgrade( $version ) {
		global $wpdb;

		// Flush first: it only needs the caches table, and must not wait for a later step that might keep failing.
		$flushed = $this->security_flush( $version );

		if ( version_compare( '2026.1.0', $version, '>' ) ) {
			$this->upgrade_2026_1_0();
		}

		$query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->db_table_caches ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( self::DB_VERSION !== $version || $this->db_table_caches !== $wpdb->get_var( $query ) ) {
			include_once ABSPATH . 'wp-admin/includes/upgrade.php';

			$sql_caches =
				"CREATE TABLE `{$this->db_table_caches}` (
					`cache_id` BIGINT(20) NOT NULL AUTO_INCREMENT,
					`cache_key` VARCHAR(181) NOT NULL,
					`cache_type` VARCHAR(10) NOT NULL,
					`request_uri` LONGTEXT NOT NULL,
					`request_headers` LONGTEXT NOT NULL,
					`request_method` VARCHAR(10) NOT NULL,
					`object_type` VARCHAR(50) NOT NULL,
					`cache_hits` BIGINT(20) NOT NULL,
					`is_single` TINYINT(1) NOT NULL,
					`expiration` DATETIME NOT NULL,
					`deleted` TINYINT(1) DEFAULT 0,
					`cleaned` TINYINT(1) DEFAULT 0,
					PRIMARY KEY (`cache_id`),
					UNIQUE INDEX `cache_key` (`cache_key`),
					KEY `cache_type` (`cache_type`),
					KEY `non_single_caches` (`cache_type`, `object_type`, `is_single`),
					KEY `stale_caches` (`expiration`, `cleaned`, `deleted`),
					KEY `cache_list` (`cache_type`, `deleted`),
					KEY `request_uri` (`request_uri`(191))
				)";

			dbDelta( $sql_caches );

			if ( ! $this->refresh_upgrade_lock() ) {
				return false;
			}
		}

		$query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->db_table_relations ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$current_db_version = $wpdb->get_var( $query );

		if ( self::DB_VERSION !== $version || $this->db_table_relations !== $current_db_version ) {
			include_once ABSPATH . 'wp-admin/includes/upgrade.php';

			if ( $this->db_table_relations === $current_db_version ) {
				if ( ! $this->has_primary_key( $this->db_table_relations ) ) {
					// If the rebuild fails, dbDelta() below can still add the PRIMARY KEY when there are no duplicates.
					// Whether the table has it in the end is checked after dbDelta().
					$this->rebuild_relations_table();
				} elseif ( ! $this->finish_relations_rebuild() ) {
					// A rebuild that was stopped between the swap and the end left the old table behind.
					return false;
				}

				if ( ! $this->refresh_upgrade_lock() ) {
					return false;
				}
			}

			dbDelta( $this->get_relations_table_sql( $this->db_table_relations ) );

			// dbDelta() doesn't report errors, e.g. a PRIMARY KEY it couldn't add because of duplicate relations.
			if ( ! $this->has_primary_key( $this->db_table_relations ) || ! $this->refresh_upgrade_lock() ) {
				return false;
			}
		}

		$log_table = Problem_Log::get_table_name();
		$query     = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $log_table ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared on the line above.
		if ( self::DB_VERSION !== $version || $log_table !== $wpdb->get_var( $query ) ) {
			include_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( Problem_Log::get_table_sql( $log_table ) );

			// dbDelta() doesn't report errors. A table that couldn't be created fails the upgrade, so the next attempt
			// waits UPGRADE_LOCK_TIMEOUT instead of running on every admin page load.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
			if ( $log_table !== $wpdb->get_var( $query ) || ! $this->refresh_upgrade_lock() ) {
				return false;
			}
		}
		Problem_Log::add_default_settings();

		if ( version_compare( '2019.4.0', $version, '>' ) ) {
			$this->upgrade_2019_4_0();
		}

		// A failed flush fails the upgrade, so it is retried with the rest of it.
		return $flushed;
	}

	/**
	 * Delete all caches when upgrading from a version before SECURITY_FLUSH_VERSION, once.
	 *
	 * Caches created before 2026.4.0 could contain responses generated for authenticated users (e.g. through
	 * Application Passwords), before 2026.4.3 responses generated for a request body or method override sent by a
	 * visitor, and before 2026.4.5 responses generated for a query string that differs from the one in the cache key.
	 * All of these were served to all visitors.
	 *
	 * @param string|false $version The database version before the upgrade, false on a fresh install.
	 *
	 * @return bool True if no flush is needed or it succeeded, false on a database error or when the lock was lost.
	 */
	private function security_flush( $version ) {
		if ( ! $version || version_compare( (string) $version, self::SECURITY_FLUSH_VERSION, '>=' ) ) {
			return true;
		}

		if ( version_compare( (string) get_option( self::SECURITY_FLUSH_OPTION, '0' ), self::SECURITY_FLUSH_VERSION, '>=' ) ) {
			return true;
		}

		if ( false === $this->delete_all_caches( true ) ) {
			return false;
		}

		update_option( self::SECURITY_FLUSH_OPTION, self::SECURITY_FLUSH_VERSION, false );

		return true;
	}

	/**
	 * Get the CREATE TABLE statement for the relations table.
	 *
	 * @param string $table_name The table name, the relations table or a temporary table with the same structure.
	 *
	 * @return string The CREATE TABLE statement.
	 */
	private function get_relations_table_sql( $table_name ) {
		return "CREATE TABLE `{$table_name}` (
					`cache_id` BIGINT(20) NOT NULL,
					`object_id` VARCHAR(100) NOT NULL,
					`object_type` VARCHAR(50) NOT NULL,
					PRIMARY KEY (`cache_id`, `object_id`, `object_type`),
					KEY `cache_id` (`cache_id`),
					KEY `object` (`object_id`, `object_type`)
				)";
	}

	/**
	 * Check whether a table has a PRIMARY KEY.
	 *
	 * @param string $table_name The table name.
	 *
	 * @return bool True if the table has a PRIMARY KEY.
	 */
	private function has_primary_key( $table_name ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_results( "SHOW KEYS FROM `{$table_name}` WHERE Key_name = 'PRIMARY'" );
	}

	/**
	 * Rebuild the relations table with its PRIMARY KEY, without duplicate relations.
	 *
	 * The 2026.1.0 upgrade drops the PRIMARY KEY of the relations table and lets dbDelta() add it again. That upgrade
	 * wasn't locked, so other requests could insert relations in between. Without a PRIMARY KEY `$wpdb->replace()`
	 * acts as a plain INSERT, so duplicates got in, the PRIMARY KEY could no longer be added ("Duplicate entry ... for
	 * key PRIMARY") and the duplicates kept growing. dbDelta() can't remove duplicates, so the relations are copied to
	 * a new table that has the PRIMARY KEY (INSERT IGNORE skips the duplicates), which then atomically replaces the old
	 * table. Relations inserted into the old table between the copy and the swap are copied once more after the swap.
	 *
	 * @return bool True if the relations table has been replaced, false on a database error or when the upgrade lock
	 *              was lost.
	 */
	private function rebuild_relations_table() {
		global $wpdb;

		$rebuild_table = $this->db_table_relations . '_rebuild';
		$old_table     = $this->db_table_relations . '_old';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange
		// Leftovers from an earlier attempt that didn't finish.
		$wpdb->query( "DROP TABLE IF EXISTS `{$rebuild_table}`, `{$old_table}`" );

		if ( false === $wpdb->query( $this->get_relations_table_sql( $rebuild_table ) ) ) {
			return false;
		}

		$copied = $wpdb->query(
			"INSERT IGNORE INTO `{$rebuild_table}` ( `cache_id`, `object_id`, `object_type` )
			SELECT `cache_id`, `object_id`, `object_type` FROM `{$this->db_table_relations}`"
		);

		// Don't swap the tables if the copy failed, or another request has taken over the upgrade during the copy.
		if ( false === $copied || ! $this->refresh_upgrade_lock() ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$rebuild_table}`" );
			return false;
		}

		if ( false === $wpdb->query( "RENAME TABLE `{$this->db_table_relations}` TO `{$old_table}`, `{$rebuild_table}` TO `{$this->db_table_relations}`" ) ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$rebuild_table}`" );
			return false;
		}
		// phpcs:enable

		return $this->finish_relations_rebuild();
	}

	/**
	 * Finish a rebuild of the relations table after the swap: copy the relations written to the old table between the
	 * copy and the swap (the others are skipped as duplicates), then drop the old table. Also finishes a rebuild that was
	 * stopped after the swap. Does nothing if there is no old table.
	 *
	 * @return bool True if there is no old table (anymore), false on a database error.
	 */
	private function finish_relations_rebuild() {
		global $wpdb;

		$rebuild_table = $this->db_table_relations . '_rebuild';
		$old_table     = $this->db_table_relations . '_old';

		if ( $old_table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old_table ) ) ) ) {
			return true;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange
		$copied = $wpdb->query(
			"INSERT IGNORE INTO `{$this->db_table_relations}` ( `cache_id`, `object_id`, `object_type` )
			SELECT `cache_id`, `object_id`, `object_type` FROM `{$old_table}`"
		);
		if ( false === $copied ) {
			return false;
		}

		$wpdb->query( "DROP TABLE IF EXISTS `{$old_table}`, `{$rebuild_table}`" );
		// phpcs:enable

		return true;
	}

	/**
	 * Delete deprecated item api caches.
	 *
	 * @return void
	 */
	private function upgrade_2019_4_0() {
		global $wpdb;

		// Each batch deletes the rows it selected, so always take the first batch (no offset, which would skip rows).
		$sql = "SELECT `cache_key` FROM `{$this->db_table_caches}` WHERE `cache_type` = %s LIMIT 100";
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$cache_keys = $wpdb->get_col( $wpdb->prepare( $sql, 'item' ) );
			foreach ( $cache_keys as $cache_key ) {
				$this->delete_cache( $cache_key, true );
			}
			$batch_size = count( $cache_keys );
		} while ( 100 === $batch_size );
	}

	/**
	 * Drop indexes that prevent shrinking `object_id` and `object_type` columns.
	 *
	 * The composite PRIMARY KEY added in 2025.1.0 combined with VARCHAR(191) columns produced a key
	 * larger than the 1000-byte MyISAM / 767-byte InnoDB-without-large-prefix limit. dbDelta cannot
	 * alter a column that is part of an index, so the affected indexes are dropped here; dbDelta
	 * then recreates them with the shrunk column sizes.
	 *
	 * @return void
	 */
	private function upgrade_2026_1_0() {
		global $wpdb;

		$query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->db_table_caches ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $this->db_table_caches === $wpdb->get_var( $query ) ) {
			$check_index_query = "SHOW KEYS FROM `{$this->db_table_caches}` WHERE Key_name = 'non_single_caches'";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( $wpdb->get_results( $check_index_query ) ) {
				$drop_query = "ALTER TABLE `{$this->db_table_caches}` DROP INDEX `non_single_caches`;";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( $drop_query );
			}
		}

		$query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->db_table_relations ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $this->db_table_relations === $wpdb->get_var( $query ) ) {
			$check_primary_query = "SHOW KEYS FROM `{$this->db_table_relations}` WHERE Key_name = 'PRIMARY'";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( $wpdb->get_results( $check_primary_query ) ) {
				$drop_query = "ALTER TABLE `{$this->db_table_relations}` DROP PRIMARY KEY;";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( $drop_query );
			}

			$check_object_query = "SHOW KEYS FROM `{$this->db_table_relations}` WHERE Key_name = 'object'";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( $wpdb->get_results( $check_object_query ) ) {
				$drop_query = "ALTER TABLE `{$this->db_table_relations}` DROP INDEX `object`;";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( $drop_query );
			}
		}
	}
}
