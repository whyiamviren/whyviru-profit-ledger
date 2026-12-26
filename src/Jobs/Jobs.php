<?php
/**
 * Historical import / rebuild: resumable, idempotent batches on Action Scheduler.
 *
 * @package Marginly
 */

namespace Marginly\Jobs;

use Marginly\Orders\Snapshotter;

defined( 'ABSPATH' ) || exit;

final class Jobs {

	const STATE = 'marginly_import_state';

	public static function register(): void {
		add_action( 'marginly_import_batch', array( __CLASS__, 'scheduled_batch' ) );
	}

	public static function state(): array {
		$s = get_option( self::STATE, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'status'    => 'idle',
				'page'      => 1,
				'processed' => 0,
				'saved'     => 0,
				'total'     => 0,
				'force'     => false,
				'errors'    => 0,
				'started'   => '',
				'finished'  => '',
			)
		);
	}

	public static function start( bool $force = false, int $batch = 100 ): void {
		$total = wc_get_orders(
			array(
				'type'     => 'shop_order',
				'limit'    => 1,
				'paginate' => true,
				'return'   => 'ids',
				'status'   => array_keys( wc_get_order_statuses() ),
			)
		);
		update_option(
			self::STATE,
			array(
				'status'    => 'running',
				'page'      => 1,
				'processed' => 0,
				'saved'     => 0,
				'total'     => (int) $total->total,
				'force'     => $force,
				'batch'     => max( 10, min( 500, $batch ) ),
				'errors'    => 0,
				'started'   => gmdate( 'Y-m-d H:i:s' ),
				'finished'  => '',
			),
			false
		);
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'marginly_import_batch', array(), 'marginly', true );
		}
	}

	public static function scheduled_batch(): void {
		if ( self::run_batch() && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'marginly_import_batch', array(), 'marginly', true );
		}
	}

	/**
	 * Process one batch. Returns true if more remain.
	 */
	public static function run_batch(): bool {
		$s = self::state();
		if ( 'running' !== $s['status'] ) {
			return false;
		}
		if ( ! add_option( 'marginly_import_lock', time(), '', false ) ) {
			if ( time() - (int) get_option( 'marginly_import_lock' ) < 300 ) {
				return true; // Another batch is running.
			}
			update_option( 'marginly_import_lock', time(), false );
		}
		try {
			$ids = wc_get_orders(
				array(
					'type'    => 'shop_order',
					'limit'   => (int) ( $s['batch'] ?? 100 ),
					'paged'   => (int) $s['page'],
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'ids',
					'status'  => array_keys( wc_get_order_statuses() ),
				)
			);
			foreach ( $ids as $id ) {
				try {
					if ( 'saved' === Snapshotter::sync( (int) $id, (bool) $s['force'] ) ) {
						$s['saved']++;
					}
				} catch ( \Throwable $e ) {
					$s['errors']++;
					wc_get_logger()->error( 'Sync failed for order ' . (int) $id . ': ' . $e->getMessage(), array( 'source' => 'marginly-profit-analytics' ) );
				}
				$s['processed']++;
			}
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
			$s['page']++;
			if ( count( $ids ) < (int) ( $s['batch'] ?? 100 ) ) {
				$s['status']   = 'done';
				$s['finished'] = gmdate( 'Y-m-d H:i:s' );
			}
			update_option( self::STATE, $s, false );
			return 'running' === $s['status'];
		} finally {
			delete_option( 'marginly_import_lock' );
		}
	}
}
