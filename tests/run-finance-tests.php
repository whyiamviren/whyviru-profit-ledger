<?php
/**
 * Dependency-free test runner for the finance engine (fixtures F1–F12, edge cases).
 * CLI:  php tests/run-finance-tests.php [--int]   (--int forces the integer backend)
 * Web (localhost only, via WordPress): Profit > Status > "Run engine tests".
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' ); // CLI run: lets the plugin's direct-access guard pass.
}
if ( ! defined( 'MARGINLY_TESTS' ) ) {
	define( 'MARGINLY_TESTS', true );
}
$marginly_base = file_exists( dirname( __DIR__ ) . '/src/Finance/Decimal.php' ) ? dirname( __DIR__ ) // Repository layout.
	: ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR . '/marginly-profit-analytics' : __DIR__ . '/../../marginly-profit-analytics' );
if ( ! class_exists( 'Marginly\\Finance\\Calculator' ) ) {
	require_once $marginly_base . '/src/Finance/Decimal.php';
	require_once $marginly_base . '/src/Finance/Calculator.php';
}

use Marginly\Finance\Decimal;
use Marginly\Finance\Calculator;

function marginly_run_finance_tests( ?bool $force_bc = null ): array {
	Decimal::$use_bc = $force_bc;
	$results = array();
	$check   = function ( string $name, $actual, $expected ) use ( &$results ) {
		$a         = null === $actual ? 'null' : (string) $actual;
		$results[] = array( $name, $a === $expected, $a, $expected );
	};
	$r2 = function ( $d ) {
		return null === $d ? 'null' : $d->round( 2 );
	};

	// F1: basic order with coupon.
	$f1 = array(
		'gross_product_sales' => '130', 'discounts' => '13', 'shipping_income' => '10',
		'cogs_gross' => '52', 'gateway_fees' => '4.3513', 'shipping_costs' => '7.50', 'orders' => 1,
	);
	$m = Calculator::compute( $f1 );
	$check( 'F1 net_product_sales', $m['net_product_sales'], '117.000000' );
	$check( 'F1 net_revenue', $m['net_revenue'], '127.000000' );
	$check( 'F1 gross_profit', $m['gross_profit'], '65.000000' );
	$check( 'F1 gross_margin', $r2( $m['gross_margin_pct'] ), '55.56' );
	$check( 'F1 contribution raw', $m['contribution_profit'], '63.148700' );
	$check( 'F1 contribution display', $r2( $m['contribution_profit'] ), '63.15' );
	$check( 'F1 contribution margin', $r2( $m['contribution_margin_pct'] ), '49.72' );

	// F1 gateway fee from rule: 2.9% of 139.70 + 0.30.
	$check( 'F1 fee rule', Decimal::of( '139.70' )->mul( '0.029' )->add( '0.30' ), '4.351300' );

	// F3: partial refund restocked.
	$m = Calculator::compute( $f1 + array( 'product_refunds' => '45', 'cogs_reversed' => '20' ) );
	$check( 'F3 net_product_sales', $m['net_product_sales'], '72.000000' );
	$check( 'F3 discounts unchanged', $m['discounts'], '13.000000' );
	$check( 'F3 cogs', $m['cogs'], '32.000000' );
	$check( 'F3 gross_profit', $m['gross_profit'], '40.000000' );
	$check( 'F3 contribution', $r2( $m['contribution_profit'] ), '38.15' );

	// F3b: not restocked.
	$m = Calculator::compute( $f1 + array( 'product_refunds' => '45' ) );
	$check( 'F3b contribution', $r2( $m['contribution_profit'] ), '18.15' );

	// F4: full refund, no restock.
	$m = Calculator::compute( $f1 + array( 'product_refunds' => '117', 'shipping_refunds' => '10' ) );
	$check( 'F4 net_revenue', $m['net_revenue'], '0.000000' );
	$check( 'F4 contribution', $r2( $m['contribution_profit'] ), '-63.85' );
	$check( 'F4 margin null', $m['net_margin_pct'], 'null' );
	$check( 'F4 gross margin null', $r2( $m['gross_margin_pct'] ), 'null' );

	// F5: missing cost of B (known COGS 40).
	$m = Calculator::compute( array_merge( $f1, array( 'cogs_gross' => '40', 'orders_missing_costs' => 1 ) ) );
	$check( 'F5 gross_profit', $m['gross_profit'], '77.000000' );
	$check( 'F5 missing flag', $m['orders_missing_costs'], '1' );

	// F9: fee lines.
	$m = Calculator::compute( array_merge( $f1, array( 'discounts' => '17', 'other_income' => '5' ) ) );
	$check( 'F9 net_product_sales', $m['net_product_sales'], '113.000000' );
	$check( 'F9 net_revenue', $m['net_revenue'], '128.000000' );

	// F10: refund in later period (refund-date mode).
	$march = Calculator::compute( $f1 );
	$april = Calculator::compute( array( 'product_refunds' => '45', 'cogs_reversed' => '20' ) );
	$check( 'F10 April net_revenue', $april['net_revenue'], '-45.000000' );
	$check( 'F10 April contribution', $april['contribution_profit'], '-25.000000' );
	$check( 'F10 sum both months', $march['contribution_profit']->add( $april['contribution_profit'] ), '38.148700' );

	// F11: amount-only refund ex-tax split.
	$check( 'F11 manual net', Decimal::of( '11' )->mul( '127' )->div( '139.70' ), '10.000000' );

	// F12: expenses.
	$m = Calculator::compute( array_merge( $f1, array( 'variable_business_expenses' => '100', 'operational_expenses' => '30' ) ) );
	$check( 'F12 contribution', $r2( $m['contribution_profit'] ), '-36.85' );
	$check( 'F12 net profit', $r2( $m['net_profit'] ), '-66.85' );
	$check( 'F12 net margin', $r2( $m['net_margin_pct'] ), '-52.64' );

	// Edge cases.
	$check( 'round 0.005 up', Decimal::of( '0.005' )->round( 2 ), '0.01' );
	$check( 'round -0.005 away', Decimal::of( '-0.005' )->round( 2 ), '-0.01' );
	$check( 'round 9.995', Decimal::of( '9.995' )->round( 2 ), '10.00' );
	$check( 'negative zero', Decimal::of( '-0.0000001' ), '0.000000' );
	$sum = Decimal::zero();
	for ( $i = 0; $i < 1000; $i++ ) {
		$sum = $sum->add( '0.333333' );
	}
	$check( 'sum 1000 x 0.333333', $sum, '333.333000' );
	$check( 'div by zero null', Decimal::of( 1 )->div( 0 ), 'null' );
	$check( 'float input', Decimal::of( 0.1 + 0.2 ), '0.300000' );
	$c = Calculator::change( Decimal::of( 10 ), Decimal::zero() );
	$check( 'change prev 0 -> new', $c['type'], 'new' );
	$c = Calculator::change( Decimal::zero(), Decimal::zero() );
	$check( 'change 0 -> 0 none', $c['type'], 'none' );
	$c = Calculator::change( Decimal::of( 5 ), Decimal::of( -10 ) );
	$check( 'change prev negative absolute', $c['type'] . ':' . $c['value'], 'absolute:15.000000' );
	$c = Calculator::change( Decimal::of( 150 ), Decimal::of( 100 ) );
	$check( 'change percent', $c['value'], '50.000000' );
	$c = Calculator::change( Decimal::of( '57.86' ), Decimal::of( '55.56' ), true );
	$check( 'margin change in points', $c['type'] . ':' . $c['value'], 'points:2.300000' );

	Decimal::$use_bc = null;
	return $results;
}

if ( PHP_SAPI === 'cli' && realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
	$force   = in_array( '--int', $argv, true ) ? false : null;
	$results = marginly_run_finance_tests( $force );
	$fail    = 0;
	foreach ( $results as $r ) {
		echo ( $r[1] ? 'PASS ' : 'FAIL ' ) . $r[0] . ( $r[1] ? '' : "  got {$r[2]} expected {$r[3]}" ) . PHP_EOL;
		$fail += $r[1] ? 0 : 1;
	}
	echo PHP_EOL . ( count( $results ) - $fail ) . '/' . count( $results ) . " passed\n";
	exit( $fail ? 1 : 0 );
}
