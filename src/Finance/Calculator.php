<?php
/**
 * Central, WordPress-free profit calculation engine.
 * Implements docs/FINANCIAL-CALCULATIONS.md §4–§11.
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Finance;

defined( 'ABSPATH' ) || exit;

final class Calculator {

	/** Component keys accepted by compute(); missing keys default to zero. */
	const COMPONENTS = array(
		'gross_product_sales',
		'discounts',
		'product_refunds',
		'shipping_income',
		'shipping_refunds',
		'other_income',
		'other_income_refunds',
		'cogs_gross',
		'cogs_reversed',
		'gateway_fees',
		'gateway_fees_refunded',
		'shipping_costs',
		'order_expenses',
		'variable_business_expenses',
		'operational_expenses',
	);

	/**
	 * @param array $c Components (strings/Decimals) plus optional counts:
	 *                 orders, orders_missing_costs, items_missing_costs, aov_net_revenue, aov_contribution.
	 * @return array Metrics as Decimal|null (null = not meaningful) and ints.
	 */
	public static function compute( array $c ): array {
		$d = array();
		foreach ( self::COMPONENTS as $k ) {
			$d[ $k ] = Decimal::of( $c[ $k ] ?? 0 );
		}

		$net_product_sales   = $d['gross_product_sales']->sub( $d['discounts'] )->sub( $d['product_refunds'] );
		$net_shipping_income = $d['shipping_income']->sub( $d['shipping_refunds'] );
		$other_income        = $d['other_income']->sub( $d['other_income_refunds'] );
		$net_revenue         = $net_product_sales->add( $net_shipping_income )->add( $other_income );
		$adjusted_cogs       = $d['cogs_gross']->sub( $d['cogs_reversed'] );
		$gross_profit        = $net_product_sales->sub( $adjusted_cogs );
		$gateway_fees        = $d['gateway_fees']->sub( $d['gateway_fees_refunded'] );
		$variable_order      = $gateway_fees->add( $d['shipping_costs'] )->add( $d['order_expenses'] );
		$contribution        = $net_revenue->sub( $adjusted_cogs )->sub( $variable_order )->sub( $d['variable_business_expenses'] );
		$net_profit          = $contribution->sub( $d['operational_expenses'] );

		$orders = (int) ( $c['orders'] ?? 0 );

		$aov_rev     = isset( $c['aov_net_revenue'] ) ? Decimal::of( $c['aov_net_revenue'] ) : $net_revenue;
		$aov_contrib = isset( $c['aov_contribution'] ) ? Decimal::of( $c['aov_contribution'] ) : $net_revenue->sub( $adjusted_cogs )->sub( $variable_order );

		return array(
			'gross_product_sales'        => $d['gross_product_sales'],
			'discounts'                  => $d['discounts'],
			'product_refunds'            => $d['product_refunds'],
			'net_product_sales'          => $net_product_sales,
			'net_shipping_income'        => $net_shipping_income,
			'other_income'               => $other_income,
			'net_revenue'                => $net_revenue,
			'cogs'                       => $adjusted_cogs,
			'gross_profit'               => $gross_profit,
			'gross_margin_pct'           => self::pct( $gross_profit, $net_product_sales ),
			'gateway_fees'               => $gateway_fees,
			'shipping_costs'             => $d['shipping_costs'],
			'order_expenses'             => $d['order_expenses'],
			'variable_business_expenses' => $d['variable_business_expenses'],
			'advertising_expenses'       => Decimal::of( $c['advertising_expenses'] ?? 0 ),
			'operational_expenses'       => $d['operational_expenses'],
			'contribution_profit'        => $contribution,
			'contribution_margin_pct'    => self::pct( $contribution, $net_revenue ),
			'net_profit'                 => $net_profit,
			'net_margin_pct'             => self::pct( $net_profit, $net_revenue ),
			'orders'                     => $orders,
			'average_order_value'        => $orders > 0 ? $aov_rev->div( $orders ) : null,
			'profit_per_order'           => $orders > 0 ? $aov_contrib->div( $orders ) : null,
			'orders_missing_costs'       => (int) ( $c['orders_missing_costs'] ?? 0 ),
			'items_missing_costs'        => (int) ( $c['items_missing_costs'] ?? 0 ),
		);
	}

	/** Percentage or null when the base is zero/negative. */
	public static function pct( Decimal $num, Decimal $base ): ?Decimal {
		if ( ! $base->is_positive() ) {
			return null;
		}
		return $num->mul( 100 )->div( $base );
	}

	/**
	 * Period comparison per FINANCIAL-CALCULATIONS §11.
	 *
	 * @return array{type:string,value:?Decimal}
	 */
	public static function change( ?Decimal $current, ?Decimal $previous, bool $is_pct_metric = false ): array {
		if ( null === $current || null === $previous ) {
			return array( 'type' => 'na', 'value' => null );
		}
		if ( $is_pct_metric ) {
			return array( 'type' => 'points', 'value' => $current->sub( $previous ) );
		}
		if ( $previous->is_zero() ) {
			return $current->is_zero() ? array( 'type' => 'none', 'value' => null ) : array( 'type' => 'new', 'value' => null );
		}
		if ( $previous->is_negative() ) {
			return array( 'type' => 'absolute', 'value' => $current->sub( $previous ) );
		}
		return array( 'type' => 'percent', 'value' => $current->sub( $previous )->mul( 100 )->div( $previous ) );
	}
}
