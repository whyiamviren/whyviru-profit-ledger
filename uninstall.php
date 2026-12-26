<?php
/**
 * Uninstall: removes plugin-owned data ONLY when the merchant opted in (D-15).
 *
 * @package Marginly
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$marginly_settings = get_option( 'marginly_settings', array() );
if ( empty( $marginly_settings['remove_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;
foreach ( array( 'order_snapshots', 'order_item_snapshots', 'refund_snapshots', 'cost_history', 'expenses', 'expense_categories', 'audit_log' ) as $marginly_t ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'marginly_' . $marginly_t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
}
foreach ( array( 'marginly_settings', 'marginly_db_version', 'marginly_import_state', 'marginly_cache_generation', 'marginly_import_lock', 'marginly_migration_lock' ) as $marginly_o ) {
	delete_option( $marginly_o );
}
// Product meta (products are posts; this never touches orders).
foreach ( array( '_marginly_cost', '_marginly_cost_state', '_marginly_cost_inherit' ) as $marginly_k ) {
	delete_post_meta_by_key( $marginly_k );
}
// Order meta through CRUD so HPOS and legacy storage are both handled.
if ( function_exists( 'wc_get_orders' ) ) {
	$marginly_page = 1;
	do {
		$marginly_ids = wc_get_orders( array( 'limit' => 200, 'paged' => $marginly_page++, 'return' => 'ids', 'type' => 'shop_order' ) );
		foreach ( $marginly_ids as $marginly_id ) {
			$marginly_order = wc_get_order( $marginly_id );
			if ( $marginly_order && ( $marginly_order->meta_exists( '_marginly_gateway_fee_actual' ) || $marginly_order->meta_exists( '_marginly_shipping_cost_actual' ) || $marginly_order->meta_exists( '_marginly_cogs_overrides' ) ) ) {
				$marginly_order->delete_meta_data( '_marginly_gateway_fee_actual' );
				$marginly_order->delete_meta_data( '_marginly_shipping_cost_actual' );
				$marginly_order->delete_meta_data( '_marginly_cogs_overrides' );
				$marginly_order->save();
			}
		}
	} while ( count( $marginly_ids ) === 200 );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'marginly' );
}
foreach ( wp_roles()->role_objects as $marginly_role ) {
	foreach ( array( 'marginly_view_reports', 'marginly_export_reports', 'marginly_manage_costs', 'marginly_manage_expenses', 'marginly_manage_settings' ) as $marginly_cap ) {
		$marginly_role->remove_cap( $marginly_cap );
	}
}
