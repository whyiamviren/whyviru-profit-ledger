<?php
/**
 * Cost fields on the product and variation edit screens.
 *
 * Empty = cost unknown (missing). 0 = product genuinely costs nothing.
 *
 * @package Marginly
 */

namespace Marginly\Costs;

use Marginly\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class ProductFields {

	public static function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'simple_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_simple' ) );
		add_action( 'woocommerce_variation_options_pricing', array( __CLASS__, 'variation_field' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'save_variation' ), 10, 2 );
	}

	private static function help(): string {
		return __( 'Leave empty if unknown (reported as missing). Enter 0 only if the item truly costs nothing. Used by Marginly profit reports; never shown to customers.', 'marginly-profit-analytics' );
	}

	public static function simple_field(): void {
		global $product_object;
		if ( ! current_user_can( Capabilities::COSTS ) || ! $product_object instanceof \WC_Product ) {
			return;
		}
		$cur = CostService::current( $product_object );
		echo '<div class="options_group marginly-cost-group">';
		woocommerce_wp_text_input(
			array(
				'id'          => 'marginly_cost',
				'label'       => sprintf( /* translators: %s currency symbol */ __( 'Product cost (%s)', 'marginly-profit-analytics' ), get_woocommerce_currency_symbol() ),
				'value'       => null === $cur['cost'] ? '' : wc_format_localized_price( rtrim( rtrim( $cur['cost'], '0' ), '.' ) ),
				'data_type'   => 'price',
				'desc_tip'    => true,
				'description' => self::help(),
				'wrapper_class' => 'show_if_simple show_if_external show_if_variable',
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'            => 'marginly_cost_inherit',
				'label'         => __( 'Variations inherit cost', 'marginly-profit-analytics' ),
				'description'   => __( 'Use the cost above for variations that have no cost of their own.', 'marginly-profit-analytics' ),
				'value'         => $product_object->get_meta( CostService::META_INHERIT ) === 'yes' ? 'yes' : 'no',
				'wrapper_class' => 'show_if_variable',
			)
		);
		echo '</div>';
	}

	public static function save_simple( \WC_Product $product ): void {
		if ( ! current_user_can( Capabilities::COSTS ) ) {
			return;
		}
		// Nonce verified by WooCommerce before this hook (woocommerce_meta_nonce).
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['marginly_cost'] ) ) {
			$parsed = CostService::parse_input( sanitize_text_field( wp_unslash( $_POST['marginly_cost'] ) ) );
			if ( ! is_wp_error( $parsed ) ) {
				CostService::set( $product, $parsed, 'editor', false );
			} else {
				\WC_Admin_Meta_Boxes::add_error( $parsed->get_error_message() );
			}
		}
		$product->update_meta_data( CostService::META_INHERIT, isset( $_POST['marginly_cost_inherit'] ) ? 'yes' : 'no' );
		// phpcs:enable
	}

	public static function variation_field( $loop, $variation_data, $variation ): void {
		if ( ! current_user_can( Capabilities::COSTS ) ) {
			return;
		}
		$v = wc_get_product( $variation->ID );
		if ( ! $v ) {
			return;
		}
		$cur = CostService::current( $v );
		woocommerce_wp_text_input(
			array(
				'id'            => "marginly_variation_cost_{$loop}",
				'name'          => "marginly_variation_cost[{$loop}]",
				'label'         => sprintf( /* translators: %s currency symbol */ __( 'Cost (%s)', 'marginly-profit-analytics' ), get_woocommerce_currency_symbol() ),
				'value'         => null === $cur['cost'] ? '' : wc_format_localized_price( rtrim( rtrim( $cur['cost'], '0' ), '.' ) ),
				'data_type'     => 'price',
				'desc_tip'      => true,
				'description'   => self::help(),
				'wrapper_class' => 'form-row form-row-first',
			)
		);
	}

	public static function save_variation( $variation_id, $i ): void {
		if ( ! current_user_can( Capabilities::COSTS ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by WooCommerce variation save handler.
		if ( ! isset( $_POST['marginly_variation_cost'][ $i ] ) ) {
			return;
		}
		$v = wc_get_product( $variation_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$parsed = CostService::parse_input( sanitize_text_field( wp_unslash( $_POST['marginly_variation_cost'][ $i ] ) ) );
		if ( $v && ! is_wp_error( $parsed ) ) {
			CostService::set( $v, $parsed, 'editor', true );
		}
	}
}
