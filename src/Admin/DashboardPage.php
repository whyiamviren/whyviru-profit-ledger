<?php
/**
 * Profit dashboard: KPI cards, performance chart, cost breakdown, then products and the P&L statement.
 *
 * @package Labhly
 */

namespace Labhly\Admin;

use Labhly\Finance\Decimal;
use Labhly\Reports\ReportService;
use Labhly\Security\Capabilities as Caps;

defined( 'ABSPATH' ) || exit;

final class DashboardPage {

	private static function f( ?Decimal $d ): float {
		return null === $d ? 0.0 : (float) $d->round( 2 ); // Chart drawing only.
	}

	public static function render(): void {
		if ( ! current_user_can( Caps::VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to view profit reports.', 'labhly-profit-ledger' ) );
		}
		$f   = View::filters();
		$cur = $f['currency'];
		$opt = array( 'refund_mode' => $f['refund_mode'], 'complete_only' => $f['complete_only'] );
		$m   = ReportService::summary( $f['after'], $f['before'], $cur, $opt );
		$p   = ReportService::summary( $f['prev_after'], $f['prev_before'], $cur, $opt );

		$m['other_variable'] = $m['variable_business_expenses']->sub( $m['advertising_expenses'] );
		$p['other_variable'] = $p['variable_business_expenses']->sub( $p['advertising_expenses'] );
		$m['total_costs']    = $m['net_revenue']->sub( $m['net_profit'] );
		$p['total_costs']    = $p['net_revenue']->sub( $p['net_profit'] );

		echo '<div class="wrap labhly-app labhly-dash">';
		self::header( $f );

		if ( 0 === $m['orders'] && $m['net_revenue']->is_zero() ) {
			echo '<div class="labhly-d-empty"><h2>' . esc_html__( 'No eligible orders in this period', 'labhly-profit-ledger' ) . '</h2><p>' . esc_html__( 'Pick a longer period above, or check which order statuses count as sales in Settings.', 'labhly-profit-ledger' ) . '</p></div></div>';
			return;
		}

		self::context_line( $f, $m );
		self::kpis( $m, $p, $cur, $f );
		self::performance( $f, $cur, $opt );
		self::cost_breakdown( $m, $p, $cur );
		self::orders_strip( $m, $p, $cur, $f );

		$products = ReportService::products( $f + array( 'group' => 'variation' ) );
		$top      = array_slice( array_values( array_filter( $products, static fn( $r ) => 0 === (int) $r['missing_lines'] && ! $r['m']['gross_profit']->is_negative() ) ), 0, 8 );
		$loss     = array_slice( array_reverse( array_values( array_filter( $products, static fn( $r ) => $r['m']['gross_profit']->is_negative() ) ) ), 0, 8 );
		echo '<div class="labhly-d-row labhly-d-row-even">';
		self::product_list( __( 'Most profitable products', 'labhly-profit-ledger' ), $top, $cur, __( 'No products with complete costs sold in this period.', 'labhly-profit-ledger' ), false );
		self::product_list( __( 'Products losing money', 'labhly-profit-ledger' ), $loss, $cur, __( 'Nothing sold at a loss in this period.', 'labhly-profit-ledger' ), true );
		echo '</div>';

		self::statement( $m, $p, $cur, $f );
		echo '</div>';
	}

	/* -------------------------------------------------------------- Header: title, period and comparison menus */

	private static function url( array $f, array $over ): string {
		$args = array(
			'page'          => 'labhly',
			'range'         => $f['preset'],
			'after'         => 'custom' === $f['preset'] ? $f['after'] : null,
			'before'        => 'custom' === $f['preset'] ? $f['before'] : null,
			'compare'       => 'year' === $f['compare'] ? 'year' : null,
			'currency'      => $f['currency'],
			'refund_mode'   => $f['refund_mode'],
			'complete_only' => $f['complete_only'] ? 1 : null,
		);
		$args = array_merge( $args, $over );
		return add_query_arg( array_filter( $args, static fn( $v ) => null !== $v ), admin_url( 'admin.php' ) );
	}

	private static function header( array $f ): void {
		$presets = array(
			'today'        => __( 'Today', 'labhly-profit-ledger' ),
			'yesterday'    => __( 'Yesterday', 'labhly-profit-ledger' ),
			'last_7_days'  => __( 'Last 7 days', 'labhly-profit-ledger' ),
			'last_30_days' => __( 'Last 30 days', 'labhly-profit-ledger' ),
			'this_month'   => __( 'This month', 'labhly-profit-ledger' ),
			'last_month'   => __( 'Previous month', 'labhly-profit-ledger' ),
			'this_year'    => __( 'This year', 'labhly-profit-ledger' ),
			'last_year'    => __( 'Previous year', 'labhly-profit-ledger' ),
		);
		$compares = array(
			'previous' => __( 'Previous period', 'labhly-profit-ledger' ),
			'year'     => __( 'Same period last year', 'labhly-profit-ledger' ),
		);
		$current = $presets[ $f['preset'] ] ?? __( 'Custom range', 'labhly-profit-ledger' );
		$cal     = '<svg class="labhly-d-ico" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><rect x="2" y="3" width="12" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M2 7h12M5.5 1.5v3M10.5 1.5v3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>';

		echo '<header class="labhly-d-head"><h1>' . esc_html__( 'Dashboard', 'labhly-profit-ledger' ) . '</h1><div class="labhly-d-controls">';

		// Period menu: presets plus custom dates and report options.
		echo wp_kses( '<details class="labhly-d-menu"><summary>' . $cal . '<span>' . esc_html( $current ) . '</span></summary><div class="labhly-d-pop labhly-d-pop-period">', View::allowed_html() );
		echo '<ul class="labhly-d-pop-list" aria-label="' . esc_attr__( 'Reporting period', 'labhly-profit-ledger' ) . '">';
		foreach ( $presets as $k => $label ) {
			echo '<li><a href="' . esc_url( self::url( $f, array( 'range' => $k, 'after' => null, 'before' => null ) ) ) . '"' . ( $f['preset'] === $k ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul><form method="get" class="labhly-d-pop-form"><input type="hidden" name="page" value="labhly"><input type="hidden" name="range" value="custom">';
		if ( 'year' === $f['compare'] ) {
			echo '<input type="hidden" name="compare" value="year">';
		}
		echo '<p class="labhly-d-pop-title">' . esc_html__( 'Custom range and options', 'labhly-profit-ledger' ) . '</p>';
		echo '<div class="labhly-d-pop-dates"><label>' . esc_html__( 'From', 'labhly-profit-ledger' ) . '<input type="date" name="after" value="' . esc_attr( $f['after'] ) . '"></label><label>' . esc_html__( 'To', 'labhly-profit-ledger' ) . '<input type="date" name="before" value="' . esc_attr( $f['before'] ) . '"></label></div>';
		$currencies = ReportService::currencies();
		if ( count( $currencies ) > 1 ) {
			echo '<label>' . esc_html__( 'Currency', 'labhly-profit-ledger' ) . '<select name="currency">';
			foreach ( $currencies as $c ) {
				echo '<option' . selected( $f['currency'], $c, false ) . '>' . esc_html( $c ) . '</option>';
			}
			echo '</select></label>';
		} else {
			echo '<input type="hidden" name="currency" value="' . esc_attr( $f['currency'] ) . '">';
		}
		echo '<label>' . esc_html__( 'Count refunds on', 'labhly-profit-ledger' ) . '<select name="refund_mode"><option value="refund"' . selected( $f['refund_mode'], 'refund', false ) . '>' . esc_html__( 'the day they were refunded', 'labhly-profit-ledger' ) . '</option><option value="order"' . selected( $f['refund_mode'], 'order', false ) . '>' . esc_html__( 'the original order date', 'labhly-profit-ledger' ) . '</option></select></label>';
		echo '<label class="labhly-d-check"><input type="checkbox" name="complete_only" value="1"' . checked( $f['complete_only'], true, false ) . '> ' . esc_html__( 'Only orders where every product has a cost', 'labhly-profit-ledger' ) . '</label>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Show results', 'labhly-profit-ledger' ) . '</button></form></div></details>';

		// Comparison menu.
		/* translators: %s: comparison period name, e.g. "Previous period" */
		echo '<details class="labhly-d-menu"><summary><span>' . esc_html( sprintf( __( 'Compare to: %s', 'labhly-profit-ledger' ), $compares[ $f['compare'] ] ) ) . '</span></summary><div class="labhly-d-pop labhly-d-pop-end"><ul class="labhly-d-pop-list" aria-label="' . esc_attr__( 'Compare with', 'labhly-profit-ledger' ) . '">';
		foreach ( $compares as $k => $label ) {
			echo '<li><a href="' . esc_url( self::url( $f, array( 'compare' => 'year' === $k ? 'year' : null ) ) ) . '"' . ( $f['compare'] === $k ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		echo '</ul></div></details>';

		if ( count( ReportService::currencies() ) > 1 ) {
			echo '<span class="labhly-d-cur" title="' . esc_attr__( 'Each currency is reported separately; totals are never mixed.', 'labhly-profit-ledger' ) . '">' . esc_html( $f['currency'] ) . '</span>';
		}
		echo '</div></header>';
	}

	private static function context_line( array $f, array $m ): void {
		$fmt = get_option( 'date_format', 'd M Y' );
		$tz  = wp_timezone();
		$d   = static fn( string $ymd ) => wp_date( $fmt, ( new \DateTimeImmutable( $ymd, $tz ) )->getTimestamp() );
		/* translators: 1: start, 2: end, 3: order count, 4: comparison start, 5: comparison end */
		echo '<p class="labhly-d-context">' . esc_html( sprintf( _n( '%1$s to %2$s, %3$d order. Compared with %4$s to %5$s. All amounts exclude tax.', '%1$s to %2$s, %3$d orders. Compared with %4$s to %5$s. All amounts exclude tax.', $m['orders'], 'labhly-profit-ledger' ), $d( $f['after'] ), $d( $f['before'] ), $m['orders'], $d( $f['prev_after'] ), $d( $f['prev_before'] ) ) ) . '</p>';

		$notes = array();
		if ( $m['orders_missing_costs'] > 0 ) {
			$link = add_query_arg( array( 'page' => 'labhly-products', 'tab' => 'missing', 'range' => $f['preset'], 'after' => $f['after'], 'before' => $f['before'], 'currency' => $f['currency'] ), admin_url( 'admin.php' ) );
			/* translators: 1: line items, 2: orders */
			$notes[] = '<div class="labhly-d-note labhly-d-note-warn"><strong>' . esc_html( sprintf( __( '%1$d products in %2$d orders have no cost.', 'labhly-profit-ledger' ), $m['items_missing_costs'], $m['orders_missing_costs'] ) ) . '</strong> ' . esc_html__( 'Profit is overstated until you add them.', 'labhly-profit-ledger' ) . ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Add missing costs', 'labhly-profit-ledger' ) . '</a></div>';
		}
		if ( $m['has_estimated'] ) {
			$notes[] = '<div class="labhly-d-note labhly-d-note-est"><span class="labhly-d-est-swatch" aria-hidden="true"></span>' . esc_html__( 'Some payment fees and shipping costs are estimated from your rules. Enter actual amounts on an order to replace them.', 'labhly-profit-ledger' ) . '</div>';
		}
		if ( $notes ) {
			echo wp_kses( '<div class="labhly-d-notes">' . implode( '', $notes ) . '</div>', View::allowed_html() );
		}
	}

	/* -------------------------------------------------------------- KPI cards */

	private static function kpis( array $m, array $p, string $cur, array $f ): void {
		$vs    = 'year' === $f['compare'] ? __( 'vs last year', 'labhly-profit-ledger' ) : __( 'vs previous period', 'labhly-profit-ledger' );
		$cards = array(
			array( __( 'Revenue', 'labhly-profit-ledger' ), View::money( $m['net_revenue'], $cur ), View::change( $m['net_revenue'], $p['net_revenue'] ), __( 'Sales after discounts and refunds, plus shipping charged. Excludes tax.', 'labhly-profit-ledger' ), false ),
			array( __( 'Net profit', 'labhly-profit-ledger' ), View::money( $m['net_profit'], $cur ), View::change( $m['net_profit'], $p['net_profit'] ), __( 'Revenue minus every cost: products, fees, shipping, ads and running costs.', 'labhly-profit-ledger' ), $m['net_profit']->is_negative() ),
			array( __( 'Total costs', 'labhly-profit-ledger' ), View::money( $m['total_costs'], $cur ), View::change( $m['total_costs'], $p['total_costs'], false, true ), __( 'Product cost, payment fees, shipping costs, ads and running costs together.', 'labhly-profit-ledger' ), false ),
			array( __( 'Net profit margin', 'labhly-profit-ledger' ), View::pct( $m['net_margin_pct'] ), View::change( $m['net_margin_pct'], $p['net_margin_pct'], true ), __( 'Net profit as a share of revenue.', 'labhly-profit-ledger' ), null !== $m['net_margin_pct'] && $m['net_margin_pct']->is_negative() ),
			array( __( 'Orders', 'labhly-profit-ledger' ), esc_html( number_format_i18n( $m['orders'] ) ), View::change( Decimal::of( $m['orders'] ), Decimal::of( $p['orders'] ) ), __( 'Paid orders in this period with a status that counts as a sale.', 'labhly-profit-ledger' ), false ),
		);
		echo '<section class="labhly-d-kpis" aria-label="' . esc_attr__( 'Key figures', 'labhly-profit-ledger' ) . '">';
		foreach ( $cards as $c ) {
			echo wp_kses( '<div class="labhly-d-kpi' . ( $c[4] ? ' is-neg' : '' ) . '"><span class="labhly-d-kpi-label" title="' . esc_attr( $c[3] ) . '">' . esc_html( $c[0] ) . '</span><span class="labhly-d-kpi-value">' . $c[1] . '</span><span class="labhly-d-kpi-meta">' . $c[2] . ' <span>' . esc_html( $vs ) . '</span></span></div>', View::allowed_html() );
		}
		echo '</section>';
	}

	/* -------------------------------------------------------------- Performance chart */

	private static function performance( array $f, string $cur, array $opt ): void {
		$series = ReportService::timeseries( $f['after'], $f['before'], $cur, $opt );
		$days   = count( $series );
		$gran   = $days > 120 ? 'month' : ( $days > 45 ? 'week' : 'day' );
		echo '<section class="labhly-d-panel labhly-d-perf"><div class="labhly-d-panel-head"><h2>' . esc_html__( 'Performance', 'labhly-profit-ledger' ) . '</h2><div class="labhly-d-perf-tools"><span class="labhly-d-legend">';
		echo '<span><i class="k-np"></i>' . esc_html__( 'Net profit', 'labhly-profit-ledger' ) . '</span><span><i class="k-nm"></i>' . esc_html__( 'Net profit margin', 'labhly-profit-ledger' ) . '</span><span><i class="k-rev"></i>' . esc_html__( 'Revenue', 'labhly-profit-ledger' ) . '</span><span><i class="k-cost"></i>' . esc_html__( 'Total costs', 'labhly-profit-ledger' ) . '</span></span>';
		echo '<label class="screen-reader-text" for="labhly-gran">' . esc_html__( 'Group by', 'labhly-profit-ledger' ) . '</label><select id="labhly-gran" class="labhly-d-gran">';
		foreach ( array( 'day' => __( 'Daily', 'labhly-profit-ledger' ), 'week' => __( 'Weekly', 'labhly-profit-ledger' ), 'month' => __( 'Monthly', 'labhly-profit-ledger' ) ) as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $gran, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></div></div>';
		echo '<div class="labhly-d-perf-chart"><canvas id="labhly-perf" role="img" aria-label="' . esc_attr__( 'Revenue and total costs as bars, net profit and net profit margin as lines', 'labhly-profit-ledger' ) . '"></canvas></div>';
		echo '<details class="labhly-d-table-toggle"><summary>' . esc_html__( 'Show daily figures', 'labhly-profit-ledger' ) . '</summary><table class="labhly-d-table"><thead><tr><th>' . esc_html__( 'Date', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Revenue', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Total costs', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Net profit', 'labhly-profit-ledger' ) . '</th></tr></thead><tbody>';
		foreach ( $series as $s ) {
			echo '<tr><td>' . esc_html( $s['date'] ) . '</td><td class="num">' . esc_html( $s['net_revenue'] ) . '</td><td class="num">' . esc_html( $s['total_costs'] ) . '</td><td class="num">' . esc_html( $s['net_profit'] ) . '</td></tr>';
		}
		echo '</tbody></table></details></section>';
		$data = array(
			'currency' => $cur,
			'locale'   => str_replace( '_', '-', get_user_locale() ),
			'series'   => array_map( static fn( $s ) => array( $s['date'], $s['net_revenue'], $s['total_costs'], $s['net_profit'] ), $series ),
			'labels'   => array(
				'revenue'    => __( 'Revenue', 'labhly-profit-ledger' ),
				'costs'      => __( 'Total costs', 'labhly-profit-ledger' ),
				'net_profit' => __( 'Net profit', 'labhly-profit-ledger' ),
				'margin'     => __( 'Net profit margin', 'labhly-profit-ledger' ),
				/* translators: %s: date the week starts */
				'week_of'    => __( 'Week of %s', 'labhly-profit-ledger' ),
			),
		);
		wp_add_inline_script( 'labhly-admin', 'window.labhlyDashboard = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/* -------------------------------------------------------------- Cost breakdown */

	private static function cost_breakdown( array $m, array $p, string $cur ): void {
		$rows = array(
			array( __( 'Product cost (COGS)', 'labhly-profit-ledger' ), $m['cogs'], false ),
			array( __( 'Payment fees', 'labhly-profit-ledger' ), $m['gateway_fees'], true ),
			array( __( 'Shipping costs', 'labhly-profit-ledger' ), $m['shipping_costs']->add( $m['order_expenses'] ), true ),
		);
		foreach ( $m['expense_rows'] as $e ) {
			$rows[] = array( $e['name'], Decimal::of( $e['total'] ), false );
		}
		$rows = array_values( array_filter( $rows, static fn( $r ) => $r[1]->is_positive() ) );
		usort( $rows, static fn( $a, $b ) => $b[1]->cmp( $a[1] ) );
		if ( count( $rows ) > 8 ) {
			$rest = Decimal::zero();
			foreach ( array_slice( $rows, 7 ) as $r ) {
				$rest = $rest->add( $r[1] );
			}
			$rows   = array_slice( $rows, 0, 7 );
			$rows[] = array( __( 'Everything else', 'labhly-profit-ledger' ), $rest, false );
		}
		$total = Decimal::zero();
		foreach ( $rows as $r ) {
			$total = $total->add( $r[1] );
		}
		$colors = array( '#1e3a5f', '#2bb3a3', '#e8743b', '#f2c66d', '#5b7fa6', '#8fb996', '#b4535a', '#9aa6b4' );

		echo '<section class="labhly-d-panel labhly-d-costs"><div class="labhly-d-panel-head"><h2>' . esc_html__( 'Cost breakdown', 'labhly-profit-ledger' ) . '</h2></div>';
		if ( ! $rows ) {
			echo '<p class="labhly-d-sub">' . esc_html__( 'No costs recorded in this period.', 'labhly-profit-ledger' ) . '</p></section>';
			return;
		}
		echo '<div class="labhly-d-costs-body"><div class="labhly-d-donut"><canvas id="labhly-donut" role="img" aria-label="' . esc_attr__( 'Share of total cost by type', 'labhly-profit-ledger' ) . '"></canvas>';
		echo wp_kses( '<div class="labhly-d-donut-center"><span>' . esc_html__( 'Total cost', 'labhly-profit-ledger' ) . '</span><strong>' . View::money( $total, $cur ) . '</strong>' . View::change( $m['total_costs'], $p['total_costs'], false, true ) . '</div></div>', View::allowed_html() );
		echo '<ul class="labhly-d-costs-legend">';
		$slices = array();
		foreach ( $rows as $i => $r ) {
			$pct      = $r[1]->mul( 100 )->div( $total );
			$color    = $colors[ $i % count( $colors ) ];
			$slices[] = array( 'label' => $r[0], 'value' => self::f( $r[1] ), 'pct' => (float) $pct->round( 2 ), 'color' => $color );
			echo wp_kses( '<li><i style="background:' . esc_attr( $color ) . '" aria-hidden="true"></i><span class="labhly-d-costs-name">' . esc_html( $r[0] ) . ( $r[2] && $m['has_estimated'] ? ' <span class="labhly-d-est" title="' . esc_attr__( 'Includes estimates', 'labhly-profit-ledger' ) . '">' . esc_html__( 'est.', 'labhly-profit-ledger' ) . '</span>' : '' ) . '</span><span class="labhly-d-costs-amt">' . View::money( $r[1], $cur ) . ' <span>' . esc_html( number_format_i18n( (float) $pct->round( 1 ), 1 ) . '%' ) . '</span></span></li>', View::allowed_html() );
		}
		echo '</ul></div></section>';
		wp_add_inline_script( 'labhly-admin', 'window.labhlyCostBreakdown = ' . wp_json_encode( $slices ) . ';', 'before' );
	}

	/* -------------------------------------------------------------- Orders strip */

	private static function orders_strip( array $m, array $p, string $cur, array $f ): void {
		$items = array(
			array( __( 'Average order value', 'labhly-profit-ledger' ), View::money( $m['average_order_value'], $cur ), View::change( $m['average_order_value'], $p['average_order_value'] ) ),
			array( __( 'Profit per order', 'labhly-profit-ledger' ), View::money( $m['profit_per_order'], $cur ), View::change( $m['profit_per_order'], $p['profit_per_order'] ) ),
			array( __( 'Orders missing a cost', 'labhly-profit-ledger' ), esc_html( number_format_i18n( $m['orders_missing_costs'] ) ), View::change( Decimal::of( $m['orders_missing_costs'] ), Decimal::of( $p['orders_missing_costs'] ), false, true ) ),
		);
		echo '<section class="labhly-d-strip" aria-label="' . esc_attr__( 'Order figures', 'labhly-profit-ledger' ) . '">';
		foreach ( $items as $it ) {
			echo wp_kses( '<div><span class="labhly-d-strip-label">' . esc_html( $it[0] ) . '</span><span class="labhly-d-strip-value">' . $it[1] . '</span>' . $it[2] . '</div>', View::allowed_html() );
		}
		echo '<a class="labhly-d-strip-link" href="' . esc_url( add_query_arg( array( 'page' => 'labhly-orders', 'range' => $f['preset'], 'after' => $f['after'], 'before' => $f['before'], 'currency' => $f['currency'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'See profit per order', 'labhly-profit-ledger' ) . '</a></section>';
	}

	/* -------------------------------------------------------------- Products */

	private static function product_list( string $title, array $rows, string $cur, string $empty, bool $loss ): void {
		echo '<section class="labhly-d-panel"><div class="labhly-d-panel-head"><h2>' . esc_html( $title ) . '</h2></div>';
		if ( ! $rows ) {
			echo '<p class="labhly-d-sub">' . esc_html( $empty ) . '</p></section>';
			return;
		}
		$max = 0.0;
		foreach ( $rows as $r ) {
			$max = max( $max, abs( self::f( $r['m']['gross_profit'] ) ) );
		}
		echo '<table class="labhly-d-table labhly-d-products"><thead><tr><th>' . esc_html__( 'Product', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Sold', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Gross profit', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Margin', 'labhly-profit-ledger' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$gp = self::f( $r['m']['gross_profit'] );
			$w  = $max > 0 ? max( 2, abs( $gp ) / $max * 100 ) : 0;
			echo wp_kses( '<tr><td><span class="labhly-d-pname">' . esc_html( $r['product_name'] ) . '</span><span class="labhly-d-pbar' . ( $loss ? ' is-neg' : '' ) . '" aria-hidden="true"><span style="width:' . esc_attr( round( $w, 1 ) ) . '%"></span></span></td><td class="num">' . esc_html( wc_stock_amount( $r['qty'] ) ) . '</td><td class="num">' . View::money( $r['m']['gross_profit'], $cur ) . '</td><td class="num">' . View::pct( $r['m']['gross_margin_pct'] ) . '</td></tr>', View::allowed_html() );
		}
		echo '</tbody></table></section>';
	}

	/* -------------------------------------------------------------- P&L statement */

	private static function statement( array $m, array $p, string $cur, array $f ): void {
		// [label, key, type: line|less|sub|total, lower_is_better, margin_key].
		$rows = array(
			array( __( 'Product sales', 'labhly-profit-ledger' ), 'gross_product_sales', 'line' ),
			array( __( 'Discounts', 'labhly-profit-ledger' ), 'discounts', 'less', true ),
			array( __( 'Product refunds', 'labhly-profit-ledger' ), 'product_refunds', 'less', true ),
			array( __( 'Net product sales', 'labhly-profit-ledger' ), 'net_product_sales', 'sub' ),
			array( __( 'Shipping charged to customers', 'labhly-profit-ledger' ), 'net_shipping_income', 'line' ),
			array( __( 'Other charges (e.g. gift wrap)', 'labhly-profit-ledger' ), 'other_income', 'line' ),
			array( __( 'Net revenue', 'labhly-profit-ledger' ), 'net_revenue', 'sub' ),
			array( __( 'Cost of goods sold', 'labhly-profit-ledger' ), 'cogs', 'less', true ),
			array( __( 'Gross profit', 'labhly-profit-ledger' ), 'gross_profit', 'sub', false, 'gross_margin_pct' ),
			array( __( 'Payment gateway fees', 'labhly-profit-ledger' ), 'gateway_fees', 'less', true ),
			array( __( 'Shipping costs', 'labhly-profit-ledger' ), 'shipping_costs', 'less', true ),
			array( __( 'Costs linked to orders', 'labhly-profit-ledger' ), 'order_expenses', 'less', true ),
			array( __( 'Advertising', 'labhly-profit-ledger' ), 'advertising_expenses', 'less', true ),
			array( __( 'Other variable expenses', 'labhly-profit-ledger' ), 'other_variable', 'less', true ),
			array( __( 'Contribution profit', 'labhly-profit-ledger' ), 'contribution_profit', 'sub', false, 'contribution_margin_pct' ),
			array( __( 'Running costs (salaries, rent, software…)', 'labhly-profit-ledger' ), 'operational_expenses', 'less', true ),
			array( __( 'Estimated net profit', 'labhly-profit-ledger' ), 'net_profit', 'total', false, 'net_margin_pct' ),
		);
		$base = $m['net_revenue'];
		echo '<section class="labhly-d-panel labhly-d-statement"><div class="labhly-d-panel-head"><h2>' . esc_html__( 'Profit statement', 'labhly-profit-ledger' ) . '</h2><a class="button" href="' . esc_url( View::export_url( 'summary', $f ) ) . '">' . esc_html__( 'Download CSV', 'labhly-profit-ledger' ) . '</a></div>';
		echo '<table class="labhly-d-table labhly-d-pl"><thead><tr><th>' . esc_html__( 'Line', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'This period', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( '% of revenue', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Previous period', 'labhly-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Change', 'labhly-profit-ledger' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$v = $m[ $r[1] ];
			if ( 'less' === $r[2] && $v->is_zero() && $p[ $r[1] ]->is_zero() ) {
				continue;
			}
			$shown  = 'less' === $r[2] ? $v->neg() : $v;
			$pshown = 'less' === $r[2] ? $p[ $r[1] ]->neg() : $p[ $r[1] ];
			$share  = $base->is_positive() ? $v->mul( 100 )->div( $base ) : null;
			echo '<tr class="is-' . esc_attr( $r[2] ) . '"><th scope="row">' . esc_html( $r[0] );
			if ( ! empty( $r[4] ) ) {
				echo wp_kses( ' <span class="labhly-d-pl-margin">' . View::pct( $m[ $r[4] ] ) . '</span>', View::allowed_html() );
			}
			echo wp_kses( '</th><td class="num">' . View::money( $shown, $cur ) . '</td><td class="num labhly-d-muted">' . ( null === $share ? esc_html__( 'n/a', 'labhly-profit-ledger' ) : esc_html( number_format_i18n( (float) $share->round( 1 ), 1 ) . '%' ) ) . '</td><td class="num labhly-d-muted">' . View::money( $pshown, $cur ) . '</td><td class="num">' . View::change( $v, $p[ $r[1] ], false, ! empty( $r[3] ) ) . '</td></tr>', View::allowed_html() );
		}
		echo '</tbody></table><p class="labhly-d-foot">' . esc_html__( 'Gross profit is product sales minus product cost. Contribution also subtracts payment fees, shipping costs and variable expenses such as ads. Net profit subtracts running costs too. Average order value and profit per order count refunds against the original order.', 'labhly-profit-ledger' ) . '</p></section>';
	}
}
