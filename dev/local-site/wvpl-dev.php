<?php
/* In the repository this file lives in dev/local-site/. To use it, copy it with the tests/ folder into <wordpress-root>/wvpl-dev/. */
/**
 * Local developer helper (LOCALHOST ONLY, delete after use).
 * ?do=install&slug=plugin-check  – install + activate a WordPress.org plugin
 * ?do=tests                        – run Whyviru Profit Ledger integration + engine tests (JSON)
 * ?do=hpos                         – migrate orders to HPOS, switch storage, rebuild, compare totals
 * ?do=state                        – order storage + counts
 */
if ( ! in_array( $_SERVER['REMOTE_ADDR'] ?? '', array( '127.0.0.1', '::1' ), true ) ) {
	http_response_code( 403 );
	exit;
}
@set_time_limit( 600 );
require dirname( __DIR__ ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( 1 );
header( 'Content-Type: application/json' );
$do = isset( $_GET['do'] ) ? preg_replace( '/[^a-z_]/', '', $_GET['do'] ) : '';

try {
	switch ( $do ) {
		case 'install':
			$slug = preg_replace( '/[^a-z0-9-]/', '', $_GET['slug'] ?? '' );
			if ( ! file_exists( WP_PLUGIN_DIR . "/{$slug}" ) ) {
				WP_Filesystem();
				$tmp = download_url( "https://downloads.wordpress.org/plugin/{$slug}.latest-stable.zip", 300 );
				if ( is_wp_error( $tmp ) ) {
					throw new RuntimeException( $tmp->get_error_message() );
				}
				$r = unzip_file( $tmp, WP_PLUGIN_DIR );
				@unlink( $tmp );
				if ( is_wp_error( $r ) ) {
					throw new RuntimeException( $r->get_error_message() );
				}
			}
			$main = array_keys( get_plugins( "/{$slug}" ) )[0] ?? '';
			$r    = activate_plugin( "{$slug}/{$main}" );
			echo wp_json_encode( array( 'ok' => ! is_wp_error( $r ), 'plugin' => "{$slug}/{$main}" ) );
			break;

		case 'tests':
			define( 'WVPL_TESTS', true );
			require_once __DIR__ . '/tests/run-finance-tests.php';
			require_once __DIR__ . '/tests/integration-tests.php';
			$unit  = wvpl_run_finance_tests();
			$integ = wvpl_integration_tests();
			$fail  = array_values( array_filter( array_merge( $unit, $integ ), static fn( $r ) => ! $r[1] ) );
			echo wp_json_encode(
				array(
					'unit'        => count( $unit ),
					'integration' => count( $integ ),
					'failed'      => $fail,
					'results'     => array_map( static fn( $r ) => ( $r[1] ? 'PASS ' : 'FAIL ' ) . $r[0] . ( $r[1] ? '' : ': ' . ( $r[2] ?? '' ) ), $integ ),
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
			);
			break;

		case 'hpos':
			$before = \WhyviruProfitLedger\Reports\ReportService::summary( '2026-01-01', '2026-12-31', 'INR', array( 'refund_mode' => 'refund' ) );
			$sync   = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
			if ( ! $sync->check_orders_table_exists() ) {
				$sync->create_database_tables();
			}
			$batches = 0;
			while ( $batches < 200 ) {
				$ids = $sync->get_next_batch_to_process( 100 );
				if ( empty( $ids ) ) {
					break;
				}
				$sync->process_batch( $ids );
				$batches++;
			}
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
			wp_cache_flush();
			echo wp_json_encode( array( 'ok' => true, 'batches' => $batches, 'before' => array( (string) $before['net_revenue'], (string) $before['contribution_profit'], $before['orders'] ) ) );
			break;

		case 'rebuild':
			\WhyviruProfitLedger\Jobs\Jobs::start( true, 100 );
			$g = 0;
			while ( \WhyviruProfitLedger\Jobs\Jobs::run_batch() && $g++ < 60 ) {
				// continue.
			}
			$after = \WhyviruProfitLedger\Reports\ReportService::summary( '2026-01-01', '2026-12-31', 'INR', array( 'refund_mode' => 'refund' ) );
			echo wp_json_encode( array( 'state' => \WhyviruProfitLedger\Jobs\Jobs::state(), 'hpos' => \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'after' => array( (string) $after['net_revenue'], (string) $after['contribution_profit'], $after['orders'] ) ) );
			break;

		case 'migrate_rename':
			// One-off local migration of the dev site's data from an earlier working name.
			// Usage: ?do=migrate_rename&from=<old prefix>&old=<old-folder/old-file.php>
			global $wpdb;
			$from = sanitize_key( wp_unslash( $_GET['from'] ?? 'wpiq' ) );
			$oldp = sanitize_text_field( wp_unslash( $_GET['old'] ?? '' ) );
			if ( $oldp ) {
				deactivate_plugins( $oldp, true );
			}
			$done = array();
			foreach ( array( 'order_snapshots', 'order_item_snapshots', 'refund_snapshots', 'cost_history', 'expenses', 'expense_categories', 'audit_log' ) as $t ) {
				$old = $wpdb->prefix . $from . '_' . $t;
				$new = $wpdb->prefix . 'wvpl_' . $t;
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) ) && ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new ) ) ) {
					$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
					$done[] = $t;
				}
			}
			$like = $wpdb->esc_like( $from . '_' ) . '%';
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_name = REPLACE(option_name, %s, 'wvpl_') WHERE option_name LIKE %s", $from . '_', $like ) );
			$mlike = $wpdb->esc_like( '_' . $from . '_' ) . '%';
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = REPLACE(meta_key, %s, '_wvpl_') WHERE meta_key LIKE %s", '_' . $from . '_', $mlike ) );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'wc_orders_meta' ) ) ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_orders_meta SET meta_key = REPLACE(meta_key, %s, '_wvpl_') WHERE meta_key LIKE %s", '_' . $from . '_', $mlike ) );
			}
			foreach ( wp_roles()->role_objects as $role ) {
				foreach ( array( 'view_reports', 'export_reports', 'manage_costs', 'manage_expenses', 'manage_settings' ) as $c ) {
					$role->remove_cap( $from . '_' . $c );
				}
			}
			as_unschedule_all_actions( '', array(), $from );
			$r = activate_plugin( 'whyviru-profit-ledger/whyviru-profit-ledger.php' );
			echo wp_json_encode( array( 'ok' => ! is_wp_error( $r ), 'tables' => $done, 'err' => is_wp_error( $r ) ? $r->get_error_message() : '' ) );
			break;

		case 'use_storage':
			$hpos = 'hpos' === ( $_GET['mode'] ?? '' );
			update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
			wp_cache_flush();
			echo wp_json_encode( array( 'ok' => true, 'hpos' => $hpos ) );
			break;

		case 'state':
			global $wpdb;
			echo wp_json_encode(
				array(
					'hpos'      => \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),
					'sync'      => get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ),
					'snapshots' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wvpl_order_snapshots" ),
					'last'      => $wpdb->get_results( "SELECT order_id, status, created_via, report_date_local, cost_completeness, synced_at_gmt FROM {$wpdb->prefix}wvpl_order_snapshots ORDER BY order_id DESC LIMIT 3", ARRAY_A ),
					'pending'   => count( as_get_scheduled_actions( array( 'group' => 'wvpl', 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) ),
				)
			);
			break;

		default:
			echo wp_json_encode( array( 'ok' => false, 'msg' => 'unknown action' ) );
	}
} catch ( Throwable $e ) {
	http_response_code( 500 );
	echo wp_json_encode( array( 'ok' => false, 'msg' => $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() ) );
}
