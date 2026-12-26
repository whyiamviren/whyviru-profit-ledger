<?php
/**
 * Order lifecycle hooks: only enqueue unique background jobs (no work at checkout).
 *
 * @package Marginly
 */

namespace Marginly\Orders;

defined( 'ABSPATH' ) || exit;

final class SyncListener {

	public static function register(): void {
		add_action( 'woocommerce_new_order', array( __CLASS__, 'enqueue' ), 20, 1 );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'enqueue' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'enqueue' ), 20, 1 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'enqueue' ), 20, 1 );
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'refund_deleted' ), 20, 2 );
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'enqueue' ), 20, 1 );
		add_action( 'woocommerce_untrash_order', array( __CLASS__, 'enqueue' ), 20, 1 );
		add_action( 'woocommerce_delete_order', array( __CLASS__, 'deleted' ), 20, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'legacy_delete' ), 20, 1 );
		add_action( 'marginly_sync_order', array( __CLASS__, 'handle' ), 10, 1 );
	}

	public static function enqueue( $order_id ): void {
		$order_id = absint( $order_id );
		if ( ! $order_id || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		as_enqueue_async_action( 'marginly_sync_order', array( $order_id ), 'marginly', true );
	}

	public static function refund_deleted( $refund_id, $order_id ): void {
		self::enqueue( $order_id );
	}

	public static function deleted( $order_id ): void {
		Snapshotter::delete( absint( $order_id ) );
	}

	public static function legacy_delete( $post_id ): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::is_order( $post_id, wc_get_order_types() ) ) {
			Snapshotter::delete( absint( $post_id ) );
		}
	}

	public static function handle( $order_id ): void {
		global $wpdb;
		$order_id = absint( $order_id );
		$lock     = 'marginly_order_' . $order_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			as_schedule_single_action( time() + 30, 'marginly_sync_order', array( $order_id ), 'marginly', true );
			return;
		}
		try {
			Snapshotter::sync( $order_id );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
