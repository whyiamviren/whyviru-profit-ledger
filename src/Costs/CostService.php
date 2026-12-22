<?php
/**
 * Current product costs, cost history and cost-as-of resolution (D-03).
 *
 * Unknown cost is never zero: state "missing" carries a NULL cost.
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Costs;

use WhyviruProfitLedger\Database\Schema;
use WhyviruProfitLedger\Finance\Decimal;
use WhyviruProfitLedger\Support\Audit;
use WhyviruProfitLedger\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class CostService {

	const META_COST    = '_wvpl_cost';
	const META_STATE   = '_wvpl_cost_state';
	const META_INHERIT = '_wvpl_cost_inherit';

	/** @return array{cost:?string,state:string} */
	public static function current( \WC_Product $product ): array {
		$state = (string) $product->get_meta( self::META_STATE );
		$cost  = $product->get_meta( self::META_COST );
		if ( 'known' === $state || 'zero_explicit' === $state ) {
			return array( 'cost' => (string) Decimal::of( $cost ), 'state' => $state );
		}
		return array( 'cost' => null, 'state' => 'missing' );
	}

	/**
	 * Parse merchant input: '' => missing, '0' => explicit zero, number => known.
	 *
	 * @return array{cost:?string,state:string}|\WP_Error
	 */
	public static function parse_input( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return array( 'cost' => null, 'state' => 'missing' );
		}
		$norm = wc_format_decimal( $raw );
		if ( '' === $norm || ! is_numeric( $norm ) ) {
			return new \WP_Error( 'wvpl_invalid_cost', __( 'Cost must be a number.', 'whyviru-profit-ledger' ) );
		}
		$d = Decimal::of( $norm );
		if ( $d->is_negative() ) {
			return new \WP_Error( 'wvpl_negative_cost', __( 'Cost cannot be negative.', 'whyviru-profit-ledger' ) );
		}
		return array(
			'cost'  => (string) $d,
			'state' => $d->is_zero() ? 'zero_explicit' : 'known',
		);
	}

	/**
	 * Set a product's current cost and write history. Does nothing if unchanged.
	 *
	 * @param \WC_Product $product        Product (meta set on this object).
	 * @param array       $parsed         From parse_input().
	 * @param bool        $save           Whether to call $product->save().
	 * @param string|null $effective_from GMT 'Y-m-d H:i:s'; default now.
	 */
	public static function set( \WC_Product $product, array $parsed, string $source, bool $save = true, ?string $effective_from = null, string $note = '' ): bool {
		$before = self::current( $product );
		if ( $before['state'] === $parsed['state'] && $before['cost'] === $parsed['cost'] ) {
			return false;
		}
		if ( null === $parsed['cost'] ) {
			$product->delete_meta_data( self::META_COST );
			$product->delete_meta_data( self::META_STATE );
		} else {
			$product->update_meta_data( self::META_COST, $parsed['cost'] );
			$product->update_meta_data( self::META_STATE, $parsed['state'] );
		}
		if ( $save ) {
			$product->save();
		}
		self::record_history( $product, $parsed, $source, $effective_from ?? gmdate( 'Y-m-d H:i:s' ), $note );
		Audit::log( 'cost_changed', 'product', $product->get_id(), $before, $parsed );
		return true;
	}

	private static function record_history( \WC_Product $product, array $parsed, string $source, string $from, string $note ): void {
		global $wpdb;
		$table = Schema::table( 'cost_history' );
		$id    = $product->get_id();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET effective_to_gmt = %s WHERE product_id = %d AND effective_to_gmt IS NULL', $table, $from, $id ) );
		$wpdb->insert(
			$table,
			array(
				'product_id'         => $id,
				'parent_id'          => $product->get_parent_id(),
				'cost'               => $parsed['cost'],
				'cost_state'         => $parsed['state'],
				'currency'           => get_woocommerce_currency(),
				'effective_from_gmt' => $from,
				'effective_to_gmt'   => null,
				'source'             => $source,
				'user_id'            => get_current_user_id(),
				'note'               => substr( $note, 0, 255 ),
				'created_at_gmt'     => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$wpdb->query( 'COMMIT' );
		// phpcs:enable
	}

	public static function history( int $product_id ): array {
		global $wpdb;
		$table = Schema::table( 'cost_history' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE product_id = %d ORDER BY effective_from_gmt DESC, id DESC', $table, $product_id ), ARRAY_A );
	}

	/** Cost of one product id effective at $gmt from history. */
	private static function as_of( int $product_id, string $gmt ): ?array {
		global $wpdb;
		$table = Schema::table( 'cost_history' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT cost, cost_state FROM %i WHERE product_id = %d AND effective_from_gmt <= %s AND (effective_to_gmt IS NULL OR effective_to_gmt > %s) ORDER BY effective_from_gmt DESC, id DESC LIMIT 1', $table, $product_id, $gmt, $gmt ), ARRAY_A );
		return $row ?: null;
	}

	public static function native_cogs_enabled(): bool {
		if ( 'never' === Settings::get( 'use_native_cogs' ) ) {
			return false;
		}
		return class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class )
			&& \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' );
	}

	/**
	 * Resolve the cost for an order line at order time (FINANCIAL-CALCULATIONS §5).
	 *
	 * @return array{unit_cost:?Decimal,line_cost:?Decimal,state:string,source:string}
	 */
	public static function resolve_item( \WC_Order_Item_Product $item, string $order_created_gmt, string $currency ): array {
		$qty = Decimal::of( $item->get_quantity() );

		// Costs are entered in store currency; no conversion in the free version (D-18).
		if ( $currency !== get_woocommerce_currency() ) {
			return array( 'unit_cost' => null, 'line_cost' => null, 'state' => 'missing', 'source' => 'currency_mismatch' );
		}

		// 1. Native WooCommerce COGS captured on the order item.
		if ( self::native_cogs_enabled() && method_exists( $item, 'get_cogs_value' ) ) {
			$v = $item->get_cogs_value();
			if ( null !== $v && Decimal::of( $v )->is_positive() ) {
				$line = Decimal::of( $v );
				return array(
					'unit_cost' => $qty->is_positive() ? $line->div( $qty ) : null,
					'line_cost' => $line,
					'state'     => 'known',
					'source'    => 'native',
				);
			}
		}

		// 2. Our cost history as of the order date (variation first, then parent if inheriting).
		$ids = array();
		if ( $item->get_variation_id() ) {
			$ids[] = $item->get_variation_id();
			$parent = wc_get_product( $item->get_product_id() );
			if ( $parent && 'yes' === $parent->get_meta( self::META_INHERIT ) ) {
				$ids[] = $item->get_product_id();
			}
		} else {
			$ids[] = $item->get_product_id();
		}
		foreach ( $ids as $pid ) {
			$row = $pid ? self::as_of( (int) $pid, $order_created_gmt ) : null;
			if ( $row && in_array( $row['cost_state'], array( 'known', 'zero_explicit', 'estimated' ), true ) && null !== $row['cost'] ) {
				$unit = Decimal::of( $row['cost'] );
				return array(
					'unit_cost' => $unit,
					'line_cost' => $unit->mul( $qty ),
					'state'     => $row['cost_state'],
					'source'    => 'plugin',
				);
			}
		}

		return array( 'unit_cost' => null, 'line_cost' => null, 'state' => 'missing', 'source' => '' );
	}
}
