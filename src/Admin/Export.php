<?php
/**
 * CSV exports: same ReportService as the screens, formula-safe, capability + nonce protected.
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Admin;

use WhyviruProfitLedger\Expenses\ExpenseRepository;
use WhyviruProfitLedger\Finance\Decimal;
use WhyviruProfitLedger\Reports\ReportService;
use WhyviruProfitLedger\Security\Capabilities as Caps;
use WhyviruProfitLedger\Security\CsvEscaper as Csv;

defined( 'ABSPATH' ) || exit;

final class Export {

	private static function n( $d, int $dp = 2 ): array {
		return array( 'num', null === $d ? '' : Decimal::of( $d )->round( $dp ) );
	}

	private static function t( $v ): array {
		return array( 'text', (string) $v );
	}

	public static function handle(): void {
		check_admin_referer( 'wvpl_export' );
		if ( ! current_user_can( Caps::EXPORT ) ) {
			wp_die( esc_html__( 'You do not have permission to export reports.', 'whyviru-profit-ledger' ), 403 );
		}
		$report = isset( $_GET['report'] ) ? sanitize_key( $_GET['report'] ) : '';
		$f      = View::filters();
		$name   = sprintf( 'profit-%s-%s-%s-to-%s.csv', $report, $f['currency'], $f['after'], $f['before'] );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM for Excel.

		switch ( $report ) {
			case 'orders':
				$res = ReportService::orders( $f );
				self::w( $out, array( 'Order', 'Date', 'Status', 'Currency', 'Gross product sales', 'Discounts', 'Product refunds', 'Net product sales', 'Shipping income', 'Net revenue', 'COGS', 'Gross profit', 'Gateway fee', 'Gateway fee source', 'Shipping cost', 'Shipping cost source', 'Order expenses', 'Contribution profit', 'Contribution margin %', 'Cost completeness', 'Missing cost items' ) );
				foreach ( $res['rows'] as $r ) {
					$m = $r['m'];
					fwrite( $out, Csv::line( array( self::t( $r['order_number'] ), self::t( $r['report_date_local'] ), self::t( $r['status'] ), self::t( $r['currency'] ), self::n( $m['gross_product_sales'] ), self::n( $m['discounts'] ), self::n( $m['product_refunds'] ), self::n( $m['net_product_sales'] ), self::n( $m['net_shipping_income'] ), self::n( $m['net_revenue'] ), self::n( $m['cogs'] ), self::n( $m['gross_profit'] ), self::n( $m['gateway_fees'] ), self::t( $r['gateway_fee_source'] ), self::n( $m['shipping_costs'] ), self::t( $r['shipping_cost_source'] ), self::n( $m['order_expenses'] ), self::n( $m['contribution_profit'] ), self::n( $m['contribution_margin_pct'] ), self::t( $r['cost_completeness'] ), array( 'num', (int) $r['missing_cost_items'] ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
				break;
			case 'products':
				$rows = ReportService::products( $f + array( 'group' => 'variation' ) );
				self::w( $out, array( 'Product ID', 'Variation ID', 'Product', 'SKU', 'Qty sold', 'Refunded qty', 'Gross sales', 'Discounts', 'Refunds', 'Net product sales', 'COGS', 'Gross profit', 'Gross margin %', 'Lines missing cost' ) );
				foreach ( $rows as $r ) {
					$m = $r['m'];
					fwrite( $out, Csv::line( array( array( 'num', (int) $r['product_id'] ), array( 'num', (int) $r['variation_id'] ), self::t( $r['product_name'] ), self::t( $r['sku'] ), self::n( $r['qty'], 4 ), self::n( $r['refunded_qty'], 4 ), self::n( $m['gross_product_sales'] ), self::n( $m['discounts'] ), self::n( $m['product_refunds'] ), self::n( $m['net_product_sales'] ), self::n( $m['cogs'] ), self::n( $m['gross_profit'] ), self::n( $m['gross_margin_pct'] ), array( 'num', (int) $r['missing_lines'] ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
				break;
			case 'expenses':
				self::w( $out, array( 'Date', 'Title', 'Category', 'Type', 'Scope', 'Order ID', 'Amount', 'Currency', 'Description' ) );
				foreach ( ExpenseRepository::query( $f ) as $r ) {
					fwrite( $out, Csv::line( array( self::t( $r['expense_date'] ), self::t( $r['title'] ), self::t( $r['category'] ), self::t( $r['category_type'] ), self::t( $r['scope'] ), array( 'num', (int) $r['order_id'] ), self::n( $r['amount'] ), self::t( $r['currency'] ), self::t( $r['description'] ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
				break;
			default:
				$m = ReportService::summary( $f['after'], $f['before'], $f['currency'], $f );
				self::w( $out, array( 'Metric', 'Value', 'Currency' ) );
				foreach ( $m as $k => $v ) {
					if ( $v instanceof Decimal || null === $v ) {
						fwrite( $out, Csv::line( array( self::t( $k ), self::n( $v ), self::t( $f['currency'] ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					} elseif ( is_int( $v ) ) {
						fwrite( $out, Csv::line( array( self::t( $k ), array( 'num', $v ), self::t( '' ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					}
				}
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	private static function w( $out, array $headers ): void {
		fwrite( $out, Csv::line( array_map( static fn( $h ) => array( 'text', $h ), $headers ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}
