<?php
/**
 * Keeps cost and profit data out of WooCommerce REST responses (wc/v3 meta_data).
 * Store API and storefront never receive this data; this covers authenticated API keys
 * that may have read access to products/orders but not to profit reports.
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Security;

defined( 'ABSPATH' ) || exit;

final class RestGuard {

	public static function register(): void {
		foreach ( array( 'woocommerce_rest_prepare_product_object', 'woocommerce_rest_prepare_product_variation_object', 'woocommerce_rest_prepare_shop_order_object' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'strip' ), 99 );
		}
		add_filter( 'is_protected_meta', array( __CLASS__, 'protect' ), 10, 2 );
	}

	/**
	 * @param \WP_REST_Response $response Response.
	 */
	public static function strip( $response ) {
		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}
		$data = $response->get_data();
		if ( isset( $data['meta_data'] ) && is_array( $data['meta_data'] ) ) {
			$data['meta_data'] = array_values(
				array_filter(
					$data['meta_data'],
					static function ( $m ) {
						$key = is_object( $m ) ? ( $m->key ?? '' ) : ( $m['key'] ?? '' );
						return 0 !== strpos( (string) $key, '_wvpl_' );
					}
				)
			);
			$response->set_data( $data );
		}
		return $response;
	}

	public static function protect( $protected, $meta_key ) {
		return 0 === strpos( (string) $meta_key, '_wvpl_' ) ? true : $protected;
	}
}
