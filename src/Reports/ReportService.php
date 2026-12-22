<?php
/**
 * Single query service used by the dashboard, tables and CSV exports
 * (guarantees exported values equal on-screen values).
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Reports;

use WhyviruProfitLedger\Database\Schema;
use WhyviruProfitLedger\Finance\Calculator;
use WhyviruProfitLedger\Finance\Decimal;
use WhyviruProfitLedger\Support\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

final class ReportService {

	/** Resolve a preset or custom range to inclusive local dates + previous period. */
	public static function period( string $preset, string $after = '', string $before = '' ): array {
		$tz    = Settings::tz();
		$today = new \DateTimeImmutable( 'today', $tz );
		switch ( $preset ) {
			case 'today':
				$a = $today;
				$b = $today;
				break;
			case 'yesterday':
				$a = $today->modify( '-1 day' );
				$b = $a;
				break;
			case 'last_7_days':
				$a = $today->modify( '-6 days' );
				$b = $today;
				break;
			case 'this_month':
				$a = $today->modify( 'first day of this month' );
				$b = $today;
				break;
			case 'last_month':
				$a = $today->modify( 'first day of last month' );
				$b = $today->modify( 'last day of last month' );
				break;
			case 'this_year':
				$a = $today->setDate( (int) $today->format( 'Y' ), 1, 1 );
				$b = $today;
				break;
			case 'last_year':
				$y = (int) $today->format( 'Y' ) - 1;
				$a = $today->setDate( $y, 1, 1 );
				$b = $today->setDate( $y, 12, 31 );
				break;
			case 'custom':
				$a = \DateTimeImmutable::createFromFormat( '!Y-m-d', $after, $tz ) ?: $today->modify( '-29 days' );
				$b = \DateTimeImmutable::createFromFormat( '!Y-m-d', $before, $tz ) ?: $today;
				if ( $b < $a ) {
					list( $a, $b ) = array( $b, $a );
				}
				break;
			case 'last_30_days':
			default:
				$preset = 'last_30_days';
				$a      = $today->modify( '-29 days' );
				$b      = $today;
		}
		$days = (int) $a->diff( $b )->days + 1;
		if ( 'last_month' === $preset || 'this_month' === $preset ) {
			$pa = $a->modify( 'first day of last month' );
			$pb = 'this_month' === $preset ? $pa->modify( '+' . ( $days - 1 ) . ' days' ) : $pa->modify( 'last day of this month' );
		} elseif ( 'this_year' === $preset || 'last_year' === $preset ) {
			$pa = $a->modify( '-1 year' );
			$pb = $b->modify( '-1 year' );
		} else {
			$pb = $a->modify( '-1 day' );
			$pa = $pb->modify( '-' . ( $days - 1 ) . ' days' );
		}
		return array(
			'preset'      => $preset,
			'after'       => $a->format( 'Y-m-d' ),
			'before'      => $b->format( 'Y-m-d' ),
			'prev_after'  => $pa->format( 'Y-m-d' ),
			'prev_before' => $pb->format( 'Y-m-d' ),
		);
	}

	public static function currencies(): array {
		global $wpdb;
		$t    = Schema::table( 'order_snapshots' );
		$list = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT currency FROM %i WHERE is_eligible = 1 ORDER BY currency', $t ) );
		$list = $list ?: array();
		if ( ! in_array( get_woocommerce_currency(), $list, true ) ) {
			array_unshift( $list, get_woocommerce_currency() );
		}
		return $list;
	}


	/** Components + metrics for one period and currency. */
	public static function summary( string $after, string $before, string $currency, array $opt = array() ): array {
		global $wpdb;
		$complete = ! empty( $opt['complete_only'] );
		$mode     = $opt['refund_mode'] ?? Settings::get( 'refund_mode' );
		$to       = Schema::table( 'order_snapshots' );
		$tr       = Schema::table( 'refund_snapshots' );
		$te       = Schema::table( 'expenses' );
		$tc       = Schema::table( 'expense_categories' );

		$o = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) orders, SUM(gross_product_sales) gross_product_sales, SUM(discounts) discounts,
				SUM(shipping_income) shipping_income, SUM(other_income) other_income, SUM(cogs_gross) cogs_gross,
				SUM(gateway_fee) gateway_fees, SUM(shipping_cost) shipping_costs, SUM(order_expenses) order_expenses,
				SUM(product_refunds) o_product_refunds, SUM(shipping_refunds) o_shipping_refunds, SUM(other_income_refunds) o_other_refunds,
				SUM(cogs_reversed) o_cogs_reversed, SUM(gateway_fee_refunded) o_fee_refunded,
				SUM(cost_completeness <> 'complete') orders_missing_costs, SUM(missing_cost_items) items_missing_costs,
				MAX(has_estimated) has_estimated, SUM(tax_collected) tax_collected
				FROM %i WHERE is_eligible = 1 AND currency = %s AND report_date_local BETWEEN %s AND %s AND ( %d = 0 OR cost_completeness = 'complete' )",
				$to,
				$currency,
				$after,
				$before,
				$complete ? 1 : 0
			),
			ARRAY_A
		);

		$c = array(
			'gross_product_sales' => $o['gross_product_sales'] ?? 0,
			'discounts'           => $o['discounts'] ?? 0,
			'shipping_income'     => $o['shipping_income'] ?? 0,
			'other_income'        => $o['other_income'] ?? 0,
			'cogs_gross'          => $o['cogs_gross'] ?? 0,
			'gateway_fees'        => $o['gateway_fees'] ?? 0,
			'shipping_costs'      => $o['shipping_costs'] ?? 0,
			'order_expenses'      => $o['order_expenses'] ?? 0,
			'orders'              => (int) $o['orders'],
			'orders_missing_costs' => (int) $o['orders_missing_costs'],
			'items_missing_costs' => (int) $o['items_missing_costs'],
		);

		// Order-dated view (used for AOV/profit per order regardless of mode).
		$order_dated = Calculator::compute(
			$c + array(
				'product_refunds'       => $o['o_product_refunds'] ?? 0,
				'shipping_refunds'      => $o['o_shipping_refunds'] ?? 0,
				'other_income_refunds'  => $o['o_other_refunds'] ?? 0,
				'cogs_reversed'         => $o['o_cogs_reversed'] ?? 0,
				'gateway_fees_refunded' => $o['o_fee_refunded'] ?? 0,
			)
		);
		$c['aov_net_revenue']  = $order_dated['net_revenue'];
		$c['aov_contribution'] = $order_dated['contribution_profit'];

		if ( 'order' === $mode ) {
			$c['product_refunds']       = $o['o_product_refunds'] ?? 0;
			$c['shipping_refunds']      = $o['o_shipping_refunds'] ?? 0;
			$c['other_income_refunds']  = $o['o_other_refunds'] ?? 0;
			$c['cogs_reversed']         = $o['o_cogs_reversed'] ?? 0;
			$c['gateway_fees_refunded'] = $o['o_fee_refunded'] ?? 0;
		} else {
			$r = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT SUM(r.product_amount + r.manual_amount_net) product_refunds, SUM(r.shipping_amount) shipping_refunds,
					SUM(r.other_amount) other_refunds, SUM(r.cogs_reversed) cogs_reversed, SUM(r.gateway_fee_refunded) fee_refunded, COUNT(*) refunds
					FROM %i r INNER JOIN %i o ON o.order_id = r.order_id
					WHERE o.is_eligible = 1 AND r.currency = %s AND r.refund_date_local BETWEEN %s AND %s AND ( %d = 0 OR o.cost_completeness = 'complete' )",
					$tr,
					$to,
					$currency,
					$after,
					$before,
					$complete ? 1 : 0
				),
				ARRAY_A
			);
			$c['product_refunds']       = $r['product_refunds'] ?? 0;
			$c['shipping_refunds']      = $r['shipping_refunds'] ?? 0;
			$c['other_income_refunds']  = $r['other_refunds'] ?? 0;
			$c['cogs_reversed']         = $r['cogs_reversed'] ?? 0;
			$c['gateway_fees_refunded'] = $r['fee_refunded'] ?? 0;
		}

		// Business-level expenses by category type (D-10).
		$exp = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.type, c.slug, c.name, SUM(e.amount) total FROM %i e INNER JOIN %i c ON c.id = e.category_id
				WHERE e.scope = 'business' AND e.deleted_at_gmt IS NULL AND e.currency = %s AND e.expense_date BETWEEN %s AND %s
				GROUP BY c.id ORDER BY total DESC",
				$te,
				$tc,
				$currency,
				$after,
				$before
			),
			ARRAY_A
		);
		$var = Decimal::zero();
		$ops = Decimal::zero();
		$ads = Decimal::zero();
		foreach ( $exp as $row ) {
			if ( 'variable' === $row['type'] ) {
				$var = $var->add( $row['total'] );
			} else {
				$ops = $ops->add( $row['total'] );
			}
			if ( 'advertising' === $row['slug'] ) {
				$ads = $ads->add( $row['total'] );
			}
		}
		$c['variable_business_expenses'] = $var;
		$c['operational_expenses']       = $ops;
		$c['advertising_expenses']       = $ads;

		$m                    = Calculator::compute( $c );
		$m['has_estimated']   = (bool) ( $o['has_estimated'] ?? false );
		$m['expense_rows']    = $exp;
		$m['tax_collected']   = Decimal::of( $o['tax_collected'] ?? 0 );
		return $m;
	}

	/** Daily series: net revenue, gross profit and order contribution (before business expenses). */
	public static function timeseries( string $after, string $before, string $currency, array $opt = array() ): array {
		global $wpdb;
		$complete = ! empty( $opt['complete_only'] );
		$mode     = $opt['refund_mode'] ?? Settings::get( 'refund_mode' );
		$to       = Schema::table( 'order_snapshots' );
		$tr       = Schema::table( 'refund_snapshots' );
		$days     = array();
		$d        = new \DateTimeImmutable( $after );
		$end      = new \DateTimeImmutable( $before );
		while ( $d <= $end ) {
			$days[ $d->format( 'Y-m-d' ) ] = array();
			$d                             = $d->modify( '+1 day' );
		}
		$rows        = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT report_date_local d, SUM(gross_product_sales) g, SUM(discounts) di, SUM(shipping_income) si, SUM(other_income) oi,
				SUM(cogs_gross) cg, SUM(gateway_fee) gf, SUM(shipping_cost) sc, SUM(order_expenses) oe,
				SUM(product_refunds) pr, SUM(shipping_refunds) sr, SUM(other_income_refunds) orf, SUM(cogs_reversed) cr, SUM(gateway_fee_refunded) fr
				FROM %i WHERE is_eligible = 1 AND currency = %s AND report_date_local BETWEEN %s AND %s AND ( %d = 0 OR cost_completeness = 'complete' )
				GROUP BY report_date_local",
				$to,
				$currency,
				$after,
				$before,
				$complete ? 1 : 0
			),
			ARRAY_A
		);
		foreach ( $rows as $r ) {
			$days[ $r['d'] ] = array(
				'gross_product_sales' => $r['g'],
				'discounts'           => $r['di'],
				'shipping_income'     => $r['si'],
				'other_income'        => $r['oi'],
				'cogs_gross'          => $r['cg'],
				'gateway_fees'        => $r['gf'],
				'shipping_costs'      => $r['sc'],
				'order_expenses'      => $r['oe'],
			);
			if ( 'order' === $mode ) {
				$days[ $r['d'] ] += array(
					'product_refunds'       => $r['pr'],
					'shipping_refunds'      => $r['sr'],
					'other_income_refunds'  => $r['orf'],
					'cogs_reversed'         => $r['cr'],
					'gateway_fees_refunded' => $r['fr'],
				);
			}
		}
		if ( 'order' !== $mode ) {
			$rrows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT r.refund_date_local d, SUM(r.product_amount + r.manual_amount_net) pr, SUM(r.shipping_amount) sr, SUM(r.other_amount) orf,
					SUM(r.cogs_reversed) cr, SUM(r.gateway_fee_refunded) fr FROM %i r INNER JOIN %i o ON o.order_id = r.order_id
					WHERE o.is_eligible = 1 AND r.currency = %s AND r.refund_date_local BETWEEN %s AND %s AND ( %d = 0 OR o.cost_completeness = 'complete' )
					GROUP BY r.refund_date_local",
					$tr,
					$to,
					$currency,
					$after,
					$before,
					$complete ? 1 : 0
				),
				ARRAY_A
			);
			foreach ( $rrows as $r ) {
				$days[ $r['d'] ] = array_merge(
					$days[ $r['d'] ],
					array(
						'product_refunds'       => $r['pr'],
						'shipping_refunds'      => $r['sr'],
						'other_income_refunds'  => $r['orf'],
						'cogs_reversed'         => $r['cr'],
						'gateway_fees_refunded' => $r['fr'],
					)
				);
			}
		}
		// Business-level expenses on the day they are dated (variable vs running costs, D-10).
		$erows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.expense_date d, c.type, SUM(e.amount) total FROM %i e INNER JOIN %i c ON c.id = e.category_id
				WHERE e.scope = 'business' AND e.deleted_at_gmt IS NULL AND e.currency = %s AND e.expense_date BETWEEN %s AND %s
				GROUP BY e.expense_date, c.type",
				Schema::table( 'expenses' ),
				Schema::table( 'expense_categories' ),
				$currency,
				$after,
				$before
			),
			ARRAY_A
		);
		foreach ( $erows as $r ) {
			if ( ! isset( $days[ $r['d'] ] ) ) {
				continue;
			}
			$key                    = 'variable' === $r['type'] ? 'variable_business_expenses' : 'operational_expenses';
			$days[ $r['d'] ][ $key ] = Decimal::of( $days[ $r['d'] ][ $key ] ?? 0 )->add( $r['total'] );
		}

		$out = array();
		foreach ( $days as $day => $comp ) {
			$m     = Calculator::compute( $comp );
			$out[] = array(
				'date'         => $day,
				'net_revenue'  => $m['net_revenue']->round( 2 ),
				'gross_profit' => $m['gross_profit']->round( 2 ),
				'contribution' => $m['contribution_profit']->round( 2 ),
				'net_profit'   => $m['net_profit']->round( 2 ),
				'total_costs'  => $m['net_revenue']->sub( $m['net_profit'] )->round( 2 ),
			);
		}
		return $out;
	}

	/** Order table rows with computed metrics (order-dated refunds). */
	public static function orders( array $f ): array {
		global $wpdb;
		$to    = Schema::table( 'order_snapshots' );
		$search       = (string) ( $f['search'] ?? '' );
		$completeness = in_array( $f['completeness'] ?? '', array( 'complete', 'partial', 'none' ), true ) ? $f['completeness'] : '';
		$sort         = in_array( $f['orderby'] ?? '', array( 'date', 'contribution', 'revenue', 'number' ), true ) ? $f['orderby'] : 'date';
		$dir          = ( 'asc' === strtolower( $f['order'] ?? 'desc' ) ) ? 'asc' : 'desc';
		$limit        = isset( $f['per_page'] ) ? max( 1, min( 500, (int) $f['per_page'] ) ) : 100000;
		$offset       = ( max( 1, (int) ( $f['page'] ?? 1 ) ) - 1 ) * ( isset( $f['per_page'] ) ? $limit : 0 );
		// Sort column and direction are chosen with placeholders inside CASE, so no SQL is assembled from variables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE is_eligible = 1 AND currency = %s AND report_date_local BETWEEN %s AND %s AND ( %s = '' OR order_number LIKE %s ) AND ( %s = '' OR cost_completeness = %s ) AND ( %d = 0 OR cost_completeness = 'complete' ) ORDER BY ( CASE WHEN %s = 'asc' THEN CASE %s WHEN 'contribution' THEN (gross_product_sales - discounts - product_refunds + shipping_income - shipping_refunds + other_income - other_income_refunds - cogs_gross + cogs_reversed - gateway_fee + gateway_fee_refunded - shipping_cost - order_expenses) WHEN 'revenue' THEN (gross_product_sales - discounts - product_refunds + shipping_income - shipping_refunds + other_income - other_income_refunds) WHEN 'number' THEN order_id ELSE UNIX_TIMESTAMP(report_date_gmt) END END ) ASC, ( CASE WHEN %s = 'desc' THEN CASE %s WHEN 'contribution' THEN (gross_product_sales - discounts - product_refunds + shipping_income - shipping_refunds + other_income - other_income_refunds - cogs_gross + cogs_reversed - gateway_fee + gateway_fee_refunded - shipping_cost - order_expenses) WHEN 'revenue' THEN (gross_product_sales - discounts - product_refunds + shipping_income - shipping_refunds + other_income - other_income_refunds) WHEN 'number' THEN order_id ELSE UNIX_TIMESTAMP(report_date_gmt) END END ) DESC, order_id DESC LIMIT %d OFFSET %d",
				$to,
				$f['currency'],
				$f['after'],
				$f['before'],
				$search,
				'%' . $wpdb->esc_like( $search ) . '%',
				$completeness,
				$completeness,
				empty( $f['complete_only'] ) ? 0 : 1,
				$dir,
				$sort,
				$dir,
				$sort,
				$limit,
				$offset
			),
			ARRAY_A
		);
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE is_eligible = 1 AND currency = %s AND report_date_local BETWEEN %s AND %s AND ( %s = '' OR order_number LIKE %s ) AND ( %s = '' OR cost_completeness = %s ) AND ( %d = 0 OR cost_completeness = 'complete' )",
				$to,
				$f['currency'],
				$f['after'],
				$f['before'],
				$search,
				'%' . $wpdb->esc_like( $search ) . '%',
				$completeness,
				$completeness,
				empty( $f['complete_only'] ) ? 0 : 1
			)
		);
		$out   = array();
		foreach ( $rows as $r ) {
			$out[] = $r + array( 'm' => self::order_metrics( $r ) );
		}
		return array( 'rows' => $out, 'total' => $total );
	}

	public static function order_metrics( array $r ): array {
		return Calculator::compute(
			array(
				'gross_product_sales'   => $r['gross_product_sales'],
				'discounts'             => $r['discounts'],
				'product_refunds'       => $r['product_refunds'],
				'shipping_income'       => $r['shipping_income'],
				'shipping_refunds'      => $r['shipping_refunds'],
				'other_income'          => $r['other_income'],
				'other_income_refunds'  => $r['other_income_refunds'],
				'cogs_gross'            => $r['cogs_gross'],
				'cogs_reversed'         => $r['cogs_reversed'],
				'gateway_fees'          => $r['gateway_fee'],
				'gateway_fees_refunded' => $r['gateway_fee_refunded'],
				'shipping_costs'        => $r['shipping_cost'],
				'order_expenses'        => $r['order_expenses'],
				'orders'                => 1,
			)
		);
	}

	/** Product / variation profitability (gross profit level, order-dated). */
	public static function products( array $f ): array {
		global $wpdb;
		$ti    = Schema::table( 'order_item_snapshots' );
		$to    = Schema::table( 'order_snapshots' );
		$complete = empty( $f['complete_only'] ) ? 0 : 1;
		if ( 'product' === ( $f['group'] ?? 'variation' ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT i.product_id, 0 variation_id, MAX(i.product_name) product_name, MAX(i.sku) sku, SUM(i.qty) qty, SUM(i.refunded_qty) refunded_qty, SUM(i.line_subtotal) gross, SUM(i.line_subtotal - i.line_total) discounts, SUM(i.refunded_amount) refunds, SUM(COALESCE(i.cogs_total,0)) cogs_gross, SUM(COALESCE(i.unit_cost,0) * i.reversible_qty) cogs_reversed, SUM(i.cost_state = 'missing') missing_lines, SUM(i.cost_state = 'estimated') estimated_lines FROM %i i INNER JOIN %i o ON o.order_id = i.order_id WHERE i.is_eligible = 1 AND i.currency = %s AND i.report_date_local BETWEEN %s AND %s AND ( %d = 0 OR o.cost_completeness = 'complete' ) GROUP BY i.product_id", $ti, $to, $f['currency'], $f['after'], $f['before'], $complete ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT i.product_id, i.variation_id, MAX(i.product_name) product_name, MAX(i.sku) sku, SUM(i.qty) qty, SUM(i.refunded_qty) refunded_qty, SUM(i.line_subtotal) gross, SUM(i.line_subtotal - i.line_total) discounts, SUM(i.refunded_amount) refunds, SUM(COALESCE(i.cogs_total,0)) cogs_gross, SUM(COALESCE(i.unit_cost,0) * i.reversible_qty) cogs_reversed, SUM(i.cost_state = 'missing') missing_lines, SUM(i.cost_state = 'estimated') estimated_lines FROM %i i INNER JOIN %i o ON o.order_id = i.order_id WHERE i.is_eligible = 1 AND i.currency = %s AND i.report_date_local BETWEEN %s AND %s AND ( %d = 0 OR o.cost_completeness = 'complete' ) GROUP BY i.product_id, i.variation_id", $ti, $to, $f['currency'], $f['after'], $f['before'], $complete ),
				ARRAY_A
			);
		}		$out = array();
		foreach ( $rows as $r ) {
			$m             = Calculator::compute(
				array(
					'gross_product_sales' => $r['gross'],
					'discounts'           => $r['discounts'],
					'product_refunds'     => $r['refunds'],
					'cogs_gross'          => $r['cogs_gross'],
					'cogs_reversed'       => Decimal::of( $r['cogs_reversed'] ),
				)
			);
			if ( (int) $r['missing_lines'] > 0 ) {
				$m['gross_margin_pct'] = null; // Margin is not meaningful while some costs are unknown.
			}
			$r['m']        = $m;
			$r['deleted']  = ! wc_get_product( (int) ( $r['variation_id'] ?: $r['product_id'] ) );
			$r['sort_gp']  = (float) (string) $m['gross_profit']; // sorting only, never arithmetic.
			$out[]         = $r;
		}
		$by = $f['orderby'] ?? 'profit';
		usort(
			$out,
			static function ( $a, $b ) use ( $by ) {
				if ( 'revenue' === $by ) {
					return (float) (string) $b['m']['net_product_sales'] <=> (float) (string) $a['m']['net_product_sales'];
				}
				if ( 'qty' === $by ) {
					return (float) $b['qty'] <=> (float) $a['qty'];
				}
				if ( 'loss' === $by ) {
					return $a['sort_gp'] <=> $b['sort_gp'];
				}
				return $b['sort_gp'] <=> $a['sort_gp'];
			}
		);
		if ( ! empty( $f['loss_only'] ) ) {
			$out = array_values(
				array_filter(
					$out,
					static function ( $r ) {
						return $r['m']['gross_profit']->is_negative();
					}
				)
			);
		}
		return $out;
	}

	/** Products currently without a cost, with sales impact in the period. */
	public static function missing_costs( array $f ): array {
		global $wpdb;
		$ti = Schema::table( 'order_item_snapshots' );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, variation_id, MAX(product_name) product_name, MAX(sku) sku, COUNT(DISTINCT order_id) orders, SUM(qty) qty, SUM(line_total) revenue
				FROM %i WHERE is_eligible = 1 AND cost_state = 'missing' AND currency = %s AND report_date_local BETWEEN %s AND %s
				GROUP BY product_id, variation_id ORDER BY revenue DESC",
				$ti,
				$f['currency'],
				$f['after'],
				$f['before']
			),
			ARRAY_A
		);
	}
}
// phpcs:enable
