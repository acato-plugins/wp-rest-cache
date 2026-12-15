<?php
/**
 * Tests for the invalidation hooks added for comment status changes, added/deleted meta, the per-object hook on term
 * changes and the regenerate cron schedule.
 *
 * @package WP_Rest_Cache_Plugin
 */

use WP_Rest_Cache_Plugin\Includes\Caching\Caching;

/**
 * @covers \WP_Rest_Cache_Plugin\Includes\Caching\Caching
 */
class Test_Caching_Invalidation_Hooks extends Caching_Test_Case {

	const REGENERATE_HOOK = 'wp_rest_cache_regenerate_cron';

	public function tear_down() {
		wp_clear_scheduled_hook( self::REGENERATE_HOOK );
		parent::tear_down();
	}

	public function test_approving_a_comment_flushes_comment_collections_and_the_comment() {
		$post_id    = self::factory()->post->create();
		$comment_id = self::factory()->comment->create(
			[
				'comment_post_ID'  => $post_id,
				'comment_approved' => '0',
			]
		);

		$collection = $this->insert_cache( [ 'object_type' => 'comment', 'is_single' => 0 ] );
		$single     = $this->insert_cache( [ 'object_type' => 'comment', 'is_single' => 1 ] );
		$this->insert_relation( $single, $comment_id, 'comment' );

		wp_set_comment_status( $comment_id, 'approve' );

		$this->assertExpired( $collection );
		$this->assertExpired( $single );
	}

	public function test_unapproving_a_comment_flushes_comment_collections() {
		$post_id    = self::factory()->post->create();
		$comment_id = self::factory()->comment->create(
			[
				'comment_post_ID'  => $post_id,
				'comment_approved' => '1',
			]
		);

		$collection = $this->insert_cache( [ 'object_type' => 'comment', 'is_single' => 0 ] );

		wp_set_comment_status( $comment_id, 'hold' );

		$this->assertExpired( $collection );
	}

	public function test_transition_to_spam_is_left_to_the_dedicated_hook() {
		$comment = self::factory()->comment->create_and_get();
		$calls   = 0;
		add_action(
			'wp_rest_cache/pre_delete_object_type_caches',
			function () use ( &$calls ) {
				++$calls;
			}
		);

		Caching::get_instance()->transition_comment_status( 'spam', 'approved', $comment );

		$this->assertSame( 0, $calls );
	}

	public function test_adding_post_meta_flushes_when_enabled() {
		$post_id = self::factory()->post->create();
		$cache   = $this->insert_cache( [ 'object_type' => 'post', 'is_single' => 1 ] );
		$this->insert_relation( $cache, $post_id, 'post' );
		add_filter( 'wp_rest_cache/flush_on_meta_update', '__return_true' );

		add_post_meta( $post_id, 'new_key', 'value' );

		$this->assertExpired( $cache );
	}

	public function test_deleting_post_meta_flushes_when_enabled() {
		$post_id = self::factory()->post->create();
		add_post_meta( $post_id, 'old_key', 'value' );
		$cache = $this->insert_cache( [ 'object_type' => 'post', 'is_single' => 1 ] );
		$this->insert_relation( $cache, $post_id, 'post' );
		add_filter( 'wp_rest_cache/flush_on_meta_update', '__return_true' );

		delete_post_meta( $post_id, 'old_key' );

		$this->assertExpired( $cache );
	}

	public function test_deleted_meta_passes_a_single_meta_id_to_the_filter() {
		$post_id  = self::factory()->post->create();
		$meta_id  = add_post_meta( $post_id, 'old_key', 'value' );
		$captured = null;
		add_filter(
			'wp_rest_cache/flush_on_meta_update',
			function ( $flush, $meta_type, $id ) use ( &$captured ) {
				$captured = [ $meta_type, $id ];
				return $flush;
			},
			10,
			3
		);

		delete_post_meta( $post_id, 'old_key' );

		$this->assertSame( [ 'post', $meta_id ], $captured );
	}

	public function test_adding_meta_does_not_flush_by_default() {
		$post_id = self::factory()->post->create();
		$cache   = $this->insert_cache( [ 'object_type' => 'post', 'is_single' => 1 ] );
		$this->insert_relation( $cache, $post_id, 'post' );

		add_post_meta( $post_id, 'new_key', 'value' );

		$this->assertSame( self::FAR_FUTURE, $this->column_value( $cache, 'expiration' ) );
	}

	public function test_term_change_fires_the_per_object_pre_delete_hook() {
		$post_id = self::factory()->post->create();
		$term_id = self::factory()->category->create();
		$cache   = $this->insert_cache();
		$this->insert_relation( $cache, $term_id, 'category' );
		$calls = [];
		add_action(
			'wp_rest_cache/pre_delete_related_caches',
			function ( $id, $object_type ) use ( &$calls ) {
				$calls[] = [ $id, $object_type ];
			},
			10,
			2
		);

		wp_set_object_terms( $post_id, [ $term_id ], 'category' );

		$this->assertContains( [ $term_id, 'category' ], $calls );
	}

	public function test_regenerate_cron_is_scheduled_when_enabled() {
		update_option( 'wp_rest_cache_regenerate', '1' );
		update_option( 'wp_rest_cache_regenerate_interval', 'hourly' );
		wp_clear_scheduled_hook( self::REGENERATE_HOOK );

		Caching::get_instance()->schedule_regenerate_cron();

		$event = wp_get_scheduled_event( self::REGENERATE_HOOK );
		$this->assertNotFalse( $event );
		$this->assertSame( 'hourly', $event->schedule );
	}

	public function test_regenerate_cron_is_rescheduled_when_the_interval_changes() {
		update_option( 'wp_rest_cache_regenerate', '1' );
		wp_schedule_event( time(), 'daily', self::REGENERATE_HOOK );
		update_option( 'wp_rest_cache_regenerate_interval', 'hourly' );

		Caching::get_instance()->schedule_regenerate_cron();

		$this->assertSame( 'hourly', wp_get_scheduled_event( self::REGENERATE_HOOK )->schedule );
	}

	public function test_regenerate_cron_is_not_scheduled_twice() {
		update_option( 'wp_rest_cache_regenerate', '1' );
		update_option( 'wp_rest_cache_regenerate_interval', 'hourly' );
		wp_clear_scheduled_hook( self::REGENERATE_HOOK );

		Caching::get_instance()->schedule_regenerate_cron();
		Caching::get_instance()->schedule_regenerate_cron();

		$count = 0;
		foreach ( _get_cron_array() as $hooks ) {
			if ( isset( $hooks[ self::REGENERATE_HOOK ] ) ) {
				$count += count( $hooks[ self::REGENERATE_HOOK ] );
			}
		}
		$this->assertSame( 1, $count );
	}

	public function test_regenerate_cron_is_cleared_when_disabled() {
		update_option( 'wp_rest_cache_regenerate', '0' );
		wp_schedule_event( time(), 'hourly', self::REGENERATE_HOOK );

		Caching::get_instance()->schedule_regenerate_cron();

		$this->assertFalse( wp_next_scheduled( self::REGENERATE_HOOK ) );
	}
}
