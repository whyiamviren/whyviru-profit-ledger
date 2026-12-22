<?php
/**
 * Uninstall: removes plugin-owned data ONLY when the merchant opted in (D-15).
 *
 * @package WhyviruProfitLedger
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$wvpl_settings = get_option( 'wvpl_settings', array() );
if ( empty( $wvpl_settings['remove_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;
foreach ( array( 'order_snapshots', 'order_item_snapshots', 'refund_snapshots', 'cost_history', 'expenses', 'expense_categories', 'audit_log' ) as $wvpl_t ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wvpl_' . $wvpl_t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
}
foreach ( array( 'wvpl_settings', 'wvpl_db_version', 'wvpl_import_state', 'wvpl_cache_generation', 'wvpl_import_lock', 'wvpl_migration_lock' ) as $wvpl_o ) {
	delete_option( $wvpl_o );
}
// Product meta (products are posts; this never touches orders).
foreach ( array( '_wvpl_cost', '_wvpl_cost_state', '_wvpl_cost_inherit' ) as $wvpl_k ) {
	delete_post_meta_by_key( $wvpl_k );
}
// Order meta through CRUD so HPOS and legacy storage are both handled.
if ( function_exists( 'wc_get_orders' ) ) {
	$wvpl_page = 1;
	do {
		$wvpl_ids = wc_get_orders( array( 'limit' => 200, 'paged' => $wvpl_page++, 'return' => 'ids', 'type' => 'shop_order' ) );
		foreach ( $wvpl_ids as $wvpl_id ) {
			$wvpl_order = wc_get_order( $wvpl_id );
			if ( $wvpl_order && ( $wvpl_order->meta_exists( '_wvpl_gateway_fee_actual' ) || $wvpl_order->meta_exists( '_wvpl_shipping_cost_actual' ) || $wvpl_order->meta_exists( '_wvpl_cogs_overrides' ) ) ) {
				$wvpl_order->delete_meta_data( '_wvpl_gateway_fee_actual' );
				$wvpl_order->delete_meta_data( '_wvpl_shipping_cost_actual' );
				$wvpl_order->delete_meta_data( '_wvpl_cogs_overrides' );
				$wvpl_order->save();
			}
		}
	} while ( count( $wvpl_ids ) === 200 );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'wvpl' );
}
foreach ( wp_roles()->role_objects as $wvpl_role ) {
	foreach ( array( 'wvpl_view_reports', 'wvpl_export_reports', 'wvpl_manage_costs', 'wvpl_manage_expenses', 'wvpl_manage_settings' ) as $wvpl_cap ) {
		$wvpl_role->remove_cap( $wvpl_cap );
	}
}
