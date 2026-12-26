<?php
/**
 * "Profit" box on the WooCommerce order edit screen (HPOS and legacy).
 *
 * @package Marginly
 */

namespace Marginly\Admin;

use Marginly\Database\Schema;
use Marginly\Reports\ReportService;
use Marginly\Security\Capabilities as Caps;

defined( 'ABSPATH' ) || exit;

final class OrderMetaBox {

	public static function register(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add' ) );
	}

	public static function add(): void {
		if ( ! current_user_can( Caps::VIEW ) ) {
			return;
		}
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'marginly-profit', __( 'Profit', 'marginly-profit-analytics' ), array( __CLASS__, 'render' ), $screen, 'side', 'default' );
	}

	public static function render( $post_or_order ): void {
		global $wpdb;
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$snap = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', Schema::table( 'order_snapshots' ), $order->get_id() ), ARRAY_A );
		if ( ! $snap ) {
			echo '<p>' . esc_html__( 'Not analysed yet. It will appear shortly after the order is saved.', 'marginly-profit-analytics' ) . '</p>';
			return;
		}
		$m = ReportService::order_metrics( $snap );
		echo wp_kses( '<p>' . esc_html__( 'Net revenue', 'marginly-profit-analytics' ) . ': ' . View::money( $m['net_revenue'], $snap['currency'] ) . '<br>' . esc_html__( 'COGS', 'marginly-profit-analytics' ) . ': ' . View::money( $m['cogs'], $snap['currency'] ) . '<br><strong>' . esc_html__( 'Contribution', 'marginly-profit-analytics' ) . ': ' . View::money( $m['contribution_profit'], $snap['currency'] ) . '</strong> (' . View::pct( $m['contribution_margin_pct'] ) . ')<br>' . Admin::completeness_badge( $snap['cost_completeness'], (int) $snap['missing_cost_items'] ) . '</p>', View::allowed_html() );
		echo '<p><a href="' . esc_url( add_query_arg( array( 'page' => 'marginly-orders', 'order' => $order->get_id() ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Profit details', 'marginly-profit-analytics' ) . ' →</a></p>';
	}
}
