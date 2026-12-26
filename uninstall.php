<?php
/**
 * Uninstall: removes plugin-owned data ONLY when the merchant opted in (D-15).
 *
 * @package Labhly
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$labhly_settings = get_option( 'labhly_settings', array() );
if ( empty( $labhly_settings['remove_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;
foreach ( array( 'order_snapshots', 'order_item_snapshots', 'refund_snapshots', 'cost_history', 'expenses', 'expense_categories', 'audit_log' ) as $labhly_t ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'labhly_' . $labhly_t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
}
foreach ( array( 'labhly_settings', 'labhly_db_version', 'labhly_import_state', 'labhly_cache_generation', 'labhly_import_lock', 'labhly_migration_lock' ) as $labhly_o ) {
	delete_option( $labhly_o );
}
// Product meta (products are posts; this never touches orders).
foreach ( array( '_labhly_cost', '_labhly_cost_state', '_labhly_cost_inherit' ) as $labhly_k ) {
	delete_post_meta_by_key( $labhly_k );
}
// Order meta through CRUD so HPOS and legacy storage are both handled.
if ( function_exists( 'wc_get_orders' ) ) {
	$labhly_page = 1;
	do {
		$labhly_ids = wc_get_orders( array( 'limit' => 200, 'paged' => $labhly_page++, 'return' => 'ids', 'type' => 'shop_order' ) );
		foreach ( $labhly_ids as $labhly_id ) {
			$labhly_order = wc_get_order( $labhly_id );
			if ( $labhly_order && ( $labhly_order->meta_exists( '_labhly_gateway_fee_actual' ) || $labhly_order->meta_exists( '_labhly_shipping_cost_actual' ) || $labhly_order->meta_exists( '_labhly_cogs_overrides' ) ) ) {
				$labhly_order->delete_meta_data( '_labhly_gateway_fee_actual' );
				$labhly_order->delete_meta_data( '_labhly_shipping_cost_actual' );
				$labhly_order->delete_meta_data( '_labhly_cogs_overrides' );
				$labhly_order->save();
			}
		}
	} while ( count( $labhly_ids ) === 200 );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'labhly' );
}
foreach ( wp_roles()->role_objects as $labhly_role ) {
	foreach ( array( 'labhly_view_reports', 'labhly_export_reports', 'labhly_manage_costs', 'labhly_manage_expenses', 'labhly_manage_settings' ) as $labhly_cap ) {
		$labhly_role->remove_cap( $labhly_cap );
	}
}
