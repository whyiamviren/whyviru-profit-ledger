<?php
/**
 * Integration tests against a real WordPress + WooCommerce install (dev only, excluded from release ZIP).
 * Creates isolated products/orders dated March 2025, asserts exact figures, then deletes them.
 *
 * Usage: require after wp-load.php, call marginly_integration_tests(): array of [name, pass, detail].
 */

defined( 'ABSPATH' ) || exit;

use Marginly\Costs\CostService;
use Marginly\Database\Schema;
use Marginly\Expenses\ExpenseRepository;
use Marginly\Orders\Snapshotter;
use Marginly\Orders\SyncListener;
use Marginly\Reports\ReportService;
use Marginly\Security\CsvEscaper;
use Marginly\Finance\Decimal;

function marginly_integration_tests(): array {
	global $wpdb;
	$R = array();
	$ok = static function ( string $name, bool $pass, string $detail = '' ) use ( &$R ) {
		$R[] = array( $name, $pass, $detail );
	};
	$eq = static function ( string $name, $actual, $expected ) use ( $ok ) {
		$a = null === $actual ? 'null' : (string) $actual;
		$ok( $name, $a === (string) $expected, 'got ' . $a . ', expected ' . $expected );
	};
	add_filter( 'pre_wp_mail', '__return_false' );
	wp_set_current_user( 1 );

	$created = array( 'orders' => array(), 'products' => array(), 'coupons' => array() );
	$settings_backup = get_option( 'marginly_settings' );

	try {
		// ---------------------------------------------------------- Setup.
		$s = get_option( 'marginly_settings', array() );
		$s['gateway_fee_rules']['marginlytest'] = array( 'fixed' => '0.30', 'rate' => '2.9', 'base' => 'incl', 'refund' => 'none' );
		$s['cogs_reversal_mode'] = 'restocked';
		$s['eligible_statuses']  = array( 'processing', 'completed' );
		update_option( 'marginly_settings', $s, false );

		$from = '2024-01-01 00:00:00';
		$mk   = static function ( string $sku, string $price, ?string $cost ) use ( &$created, $from ) {
			$id = wc_get_product_id_by_sku( $sku );
			if ( $id ) {
				wp_delete_post( $id, true );
			}
			$p = new WC_Product_Simple();
			$p->set_name( 'Test ' . $sku );
			$p->set_sku( $sku );
			$p->set_regular_price( $price );
			$p->set_manage_stock( true );
			$p->set_stock_quantity( 100 );
			$p->set_status( 'publish' );
			$p->save();
			if ( null !== $cost ) {
				CostService::set( $p, CostService::parse_input( $cost ), 'test', true, $from );
			}
			$created['products'][] = $p->get_id();
			return $p;
		};
		$A = $mk( 'MARGINLYT-A', '50', '20' );
		$B = $mk( 'MARGINLYT-B', '30', '12' );
		$C = $mk( 'MARGINLYT-C', '30', null );
		$D = $mk( 'MARGINLYT-D', '30', '0' );

		if ( ! wc_get_coupon_id_by_code( 'marginlytest10' ) ) {
			$c = new WC_Coupon();
			$c->set_code( 'marginlytest10' );
			$c->set_discount_type( 'percent' );
			$c->set_amount( '10' );
			$c->save();
			$created['coupons'][] = $c->get_id();
		}

		$order = static function ( array $lines, array $o = array() ) use ( &$created ) {
			$order = wc_create_order( array( 'created_via' => 'admin' ) );
			$addr  = array( 'first_name' => 'Test', 'last_name' => 'Buyer', 'email' => 'marginlytest@example.test', 'country' => 'IN', 'state' => 'UP', 'city' => 'Lucknow', 'postcode' => '226001', 'address_1' => '1 Test Rd' );
			$order->set_address( $addr, 'billing' );
			$order->set_address( $addr, 'shipping' );
			if ( isset( $o['currency'] ) ) {
				$order->set_currency( $o['currency'] );
			}
			foreach ( $lines as $l ) {
				$order->add_product( $l[0], $l[1] );
			}
			foreach ( $o['fees'] ?? array() as $amt ) {
				$fee = new WC_Order_Item_Fee();
				$fee->set_name( 'Fee ' . $amt );
				$fee->set_amount( $amt );
				$fee->set_total( $amt );
				$fee->set_tax_status( 'none' );
				$order->add_item( $fee );
			}
			$ship = new WC_Order_Item_Shipping();
			$ship->set_method_title( 'Flat rate' );
			$ship->set_method_id( 'flat_rate' );
			$ship->set_total( '10' );
			$order->add_item( $ship );
			$order->calculate_totals( true );
			if ( ! empty( $o['coupon'] ) ) {
				$order->apply_coupon( 'marginlytest10' );
			}
			$order->set_payment_method( 'marginlytest' );
			$order->set_payment_method_title( 'Test gateway' );
			$paid = $o['paid'] ?? strtotime( '2025-03-15 10:00:00 UTC' );
			$order->set_date_created( $paid - 60 );
			$order->set_date_paid( $paid );
			if ( isset( $o['ship_actual'] ) ) {
				$order->update_meta_data( Snapshotter::META_SHIP_ACTUAL, $o['ship_actual'] );
			}
			$order->set_status( $o['status'] ?? 'completed' );
			$order->save();
			$order->update_meta_data( '_marginly_test', 1 );
			$order->save();
			$created['orders'][] = $order->get_id();
			return wc_get_order( $order->get_id() );
		};
		$refund = static function ( WC_Order $o, array $items, bool $restock, ?string $amount = null, int $days = 3 ) {
			$lines = array();
			$amt   = 0.0;
			foreach ( $o->get_items( array( 'line_item', 'shipping' ) ) as $iid => $it ) {
				foreach ( $items as $spec ) {
					if ( ( 'shipping' === $spec[0] && $it->is_type( 'shipping' ) ) || ( $it->is_type( 'line_item' ) && $spec[0] instanceof WC_Product && $it->get_product_id() === $spec[0]->get_id() ) ) {
						$q     = $it->is_type( 'line_item' ) ? (int) $spec[1] : 0;
						$ratio = $it->is_type( 'line_item' ) ? $q / max( 1, $it->get_quantity() ) : 1;
						$tax   = array();
						foreach ( ( $it->get_taxes()['total'] ?? array() ) as $rid => $t ) {
							$tax[ $rid ] = wc_format_decimal( (float) $t * $ratio, 2 );
						}
						$tot           = wc_format_decimal( (float) $it->get_total() * $ratio, 2 );
						$lines[ $iid ] = array( 'qty' => $q, 'refund_total' => $tot, 'refund_tax' => $tax );
						$amt          += (float) $tot + array_sum( array_map( 'floatval', $tax ) );
					}
				}
			}
			$r = wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => $amount ?? wc_format_decimal( $amt, 2 ), 'line_items' => $lines, 'restock_items' => $restock, 'refund_payment' => false ) );
			if ( is_wp_error( $r ) ) {
				throw new RuntimeException( 'refund: ' . $r->get_error_message() );
			}
			$r->set_date_created( $o->get_date_paid()->getTimestamp() + $days * DAY_IN_SECONDS );
			$r->save();
			return $r;
		};
		$snap = static function ( int $id ): array {
			global $wpdb;
			Snapshotter::sync( $id, true );
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'order_snapshots' ) . ' WHERE order_id = %d', $id ), ARRAY_A ); // phpcs:ignore
			return $row ? $row + array( 'm' => ReportService::order_metrics( $row ) ) : array();
		};
		$r2 = static fn( $d ) => null === $d ? 'null' : $d->round( 2 );

		// ---------------------------------------------------------- F1 basic order with coupon, tax 18%.
		$o1 = $order( array( array( $A, 2 ), array( $B, 1 ) ), array( 'coupon' => true, 'ship_actual' => '7.50' ) );
		$eq( 'F1 WooCommerce order total (sanity)', wc_format_decimal( $o1->get_total(), 2 ), '149.86' );
		$x = $snap( $o1->get_id() );
		$eq( 'F1 gross product sales', $x['m']['gross_product_sales'], '130.000000' );
		$eq( 'F1 discounts', $x['m']['discounts'], '13.000000' );
		$eq( 'F1 net revenue (tax excluded)', $x['m']['net_revenue'], '127.000000' );
		$eq( 'F1 COGS', $x['m']['cogs'], '52.000000' );
		$eq( 'F1 gross profit', $x['m']['gross_profit'], '65.000000' );
		$eq( 'F1 gateway fee (2.9% + 0.30 of 149.86)', $x['m']['gateway_fees'], '4.645940' );
		$eq( 'F1 gateway fee source', $x['gateway_fee_source'], 'estimated' );
		$eq( 'F1 shipping cost actual', $x['shipping_cost'] . '/' . $x['shipping_cost_source'], '7.500000/actual' );
		$eq( 'F1 contribution', $x['m']['contribution_profit'], '62.854060' );
		$eq( 'F1 tax collected stored separately', $x['tax_collected'], '22.860000' );
		$eq( 'F1 completeness', $x['cost_completeness'], 'complete' );

		// Idempotency.
		$eq( 'Idempotent: second sync is skipped', Snapshotter::sync( $o1->get_id() ), 'skipped' );
		$items_before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'order_item_snapshots' ) . ' WHERE order_id = %d', $o1->get_id() ) ); // phpcs:ignore
		Snapshotter::sync( $o1->get_id(), true );
		Snapshotter::sync( $o1->get_id(), true );
		$items_after = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'order_item_snapshots' ) . ' WHERE order_id = %d', $o1->get_id() ) ); // phpcs:ignore
		$eq( 'Idempotent: forced re-sync creates no duplicate rows', $items_after, (string) $items_before );
		as_unschedule_all_actions( 'marginly_sync_order', array( $o1->get_id() ), 'marginly' );
		SyncListener::enqueue( $o1->get_id() );
		SyncListener::enqueue( $o1->get_id() );
		SyncListener::enqueue( $o1->get_id() );
		$eq( 'Duplicate jobs: 3 enqueues create 1 pending job', count( as_get_scheduled_actions( array( 'hook' => 'marginly_sync_order', 'args' => array( $o1->get_id() ), 'status' => ActionScheduler_Store::STATUS_PENDING ), 'ids' ) ), '1' );
		SyncListener::handle( $o1->get_id() );

		// Historical cost snapshot: change A's cost now; the March 2025 order keeps 20.
		CostService::set( wc_get_product( $A->get_id() ), CostService::parse_input( '25' ), 'test' );
		$x = $snap( $o1->get_id() );
		$eq( 'Cost change does not alter past order COGS', $x['m']['cogs'], '52.000000' );
		$eq( 'Cost history has 2 rows for product A', count( CostService::history( $A->get_id() ) ), '2' );

		// Fee rule change does not alter captured fee.
		$s2 = get_option( 'marginly_settings' );
		$s2['gateway_fee_rules']['marginlytest']['rate'] = '5';
		update_option( 'marginly_settings', $s2, false );
		$x = $snap( $o1->get_id() );
		$eq( 'Fee rule change keeps the fee captured earlier', $x['m']['gateway_fees'], '4.645940' );
		$x2 = Snapshotter::sync( $o1->get_id(), true, true );
		$x  = $snap( $o1->get_id() );
		$ok( 'Re-apply rules uses the new rule (5% + 0.30)', '7.793000' === (string) $x['m']['gateway_fees'] || 0 === Decimal::of( '7.7930' )->cmp( $x['m']['gateway_fees'] ), 'got ' . $x['m']['gateway_fees'] );
		$s2['gateway_fee_rules']['marginlytest']['rate'] = '2.9';
		update_option( 'marginly_settings', $s2, false );
		Snapshotter::sync( $o1->get_id(), true, true );

		// ---------------------------------------------------------- F3 partial refund restocked.
		$o3 = $order( array( array( $A, 2 ), array( $B, 1 ) ), array( 'coupon' => true, 'ship_actual' => '7.50' ) );
		$refund( $o3, array( array( $A, 1 ) ), true );
		$x = $snap( $o3->get_id() );
		$eq( 'F3 product refunds', $x['m']['product_refunds'], '45.000000' );
		$eq( 'F3 discounts not double counted', $x['m']['discounts'], '13.000000' );
		$eq( 'F3 COGS reversed for restocked item', $x['cogs_reversed'], '20.000000' );
		$eq( 'F3 gross profit', $x['m']['gross_profit'], '40.000000' );
		$eq( 'F3 contribution', $x['m']['contribution_profit'], '37.854060' );
		$eq( 'F3 gateway fee not refunded', $x['m']['gateway_fees'], '4.645940' );

		// F3b not restocked.
		$o3b = $order( array( array( $A, 2 ), array( $B, 1 ) ), array( 'coupon' => true, 'ship_actual' => '7.50' ) );
		$refund( $o3b, array( array( $A, 1 ) ), false );
		$x = $snap( $o3b->get_id() );
		$eq( 'F3b no restock: COGS kept', $x['m']['cogs'], '52.000000' );
		$eq( 'F3b contribution', $x['m']['contribution_profit'], '17.854060' );

		// F4 full refund, no restock.
		$o4 = $order( array( array( $A, 2 ), array( $B, 1 ) ), array( 'coupon' => true, 'ship_actual' => '7.50' ) );
		$refund( $o4, array( array( $A, 2 ), array( $B, 1 ), array( 'shipping', 0 ) ), false );
		$x = $snap( $o4->get_id() );
		$eq( 'F4 status refunded', $x['status'], 'refunded' );
		$eq( 'F4 refunded order still eligible', $x['is_eligible'], '1' );
		$eq( 'F4 net revenue zero', $x['m']['net_revenue'], '0.000000' );
		$eq( 'F4 contribution', $x['m']['contribution_profit'], '-64.145940' );
		$eq( 'F4 margin not meaningful', $r2( $x['m']['contribution_margin_pct'] ), 'null' );

		// F5 missing cost / F6 explicit zero.
		$o5 = $order( array( array( $A, 2 ), array( $C, 1 ) ), array( 'coupon' => true ) );
		$x  = $snap( $o5->get_id() );
		$eq( 'F5 missing cost not treated as zero (COGS known only)', $x['m']['cogs'], '40.000000' );
		$eq( 'F5 completeness partial', $x['cost_completeness'] . '/' . $x['missing_cost_items'], 'partial/1' );
		$item_c = $wpdb->get_row( $wpdb->prepare( 'SELECT unit_cost, cost_state FROM ' . Schema::table( 'order_item_snapshots' ) . ' WHERE order_id = %d AND product_id = %d', $o5->get_id(), $C->get_id() ), ARRAY_A ); // phpcs:ignore
		$eq( 'F5 missing unit cost stored as NULL', ( null === $item_c['unit_cost'] ? 'NULL' : $item_c['unit_cost'] ) . '/' . $item_c['cost_state'], 'NULL/missing' );
		$o6 = $order( array( array( $A, 2 ), array( $D, 1 ) ), array( 'coupon' => true ) );
		$x  = $snap( $o6->get_id() );
		$eq( 'F6 explicit zero cost counts as complete', $x['cost_completeness'] . '/' . $x['m']['cogs'], 'complete/40.000000' );

		// F9 fee lines.
		$o9 = $order( array( array( $A, 2 ), array( $B, 1 ) ), array( 'coupon' => true, 'fees' => array( '5', '-4' ) ) );
		$x  = $snap( $o9->get_id() );
		$eq( 'F9 positive fee = other income', $x['m']['other_income'], '5.000000' );
		$eq( 'F9 negative fee = discount', $x['m']['discounts'], '17.000000' );
		$eq( 'F9 net revenue', $x['m']['net_revenue'], '128.000000' );

		// F11 amount-only refund (tax split estimated).
		$o11 = $order( array( array( $A, 2 ), array( $B, 1 ) ), array( 'coupon' => true ) );
		$refund( $o11, array(), false, '11.80' );
		$x = $snap( $o11->get_id() );
		$eq( 'F11 amount-only refund ex-tax (11.80 × 127 / 149.86)', $x['m']['product_refunds'], '10.000000' );
		$ok( 'F11 flagged as estimated tax split', false !== strpos( $x['flags'], 'refund_estimated_tax_split' ), $x['flags'] );
		$eq( 'F11 no COGS reversal', $x['cogs_reversed'], '0.000000' );

		// F8 timezone boundaries (Asia/Kolkata = UTC+5:30).
		$tz_before = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Asia/Kolkata' );
		$o8a = $order( array( array( $A, 1 ) ), array( 'paid' => strtotime( '2025-03-31 18:29:59 UTC' ) ) );
		$o8b = $order( array( array( $A, 1 ) ), array( 'paid' => strtotime( '2025-03-31 18:30:00 UTC' ) ) );
		$eq( 'F8 18:29:59 UTC → 31 March local', $snap( $o8a->get_id() )['report_date_local'], '2025-03-31' );
		$eq( 'F8 18:30:00 UTC → 1 April local', $snap( $o8b->get_id() )['report_date_local'], '2025-04-01' );
		update_option( 'timezone_string', $tz_before );

		// Eligibility.
		$oc = $order( array( array( $A, 1 ) ), array( 'status' => 'cancelled' ) );
		$eq( 'Cancelled order excluded', $snap( $oc->get_id() )['is_eligible'], '0' );
		$op = $order( array( array( $A, 1 ) ), array( 'status' => 'pending' ) );
		$eq( 'Pending order excluded', $snap( $op->get_id() )['is_eligible'], '0' );
		$oh = $order( array( array( $A, 1 ) ), array( 'status' => 'on-hold' ) );
		$eq( 'On-hold order excluded by default', $snap( $oh->get_id() )['is_eligible'], '0' );

		// Multi-currency.
		$ou = $order( array( array( $A, 1 ) ), array( 'currency' => 'USD' ) );
		$x  = $snap( $ou->get_id() );
		$eq( 'Other-currency order costs reported missing, not converted', $x['currency'] . '/' . $x['cost_completeness'], 'USD/none' );
		$sum_inr = ReportService::summary( '2025-03-01', '2025-04-30', 'INR', array( 'refund_mode' => 'order' ) );
		$sum_usd = ReportService::summary( '2025-03-01', '2025-04-30', 'USD', array( 'refund_mode' => 'order' ) );
		$eq( 'USD order not included in INR totals', $sum_usd['orders'], '1' );

		// Dashboard totals == order table totals == CSV (same service), and refund-date vs order-date totals.
		$rows = ReportService::orders( array( 'currency' => 'INR', 'after' => '2025-03-01', 'before' => '2025-04-30' ) );
		$nr   = Decimal::zero();
		$ct   = Decimal::zero();
		foreach ( $rows['rows'] as $row ) {
			$nr = $nr->add( $row['m']['net_revenue'] );
			$ct = $ct->add( $row['m']['contribution_profit'] );
		}
		$eq( 'Dashboard net revenue = sum of order rows', $sum_inr['net_revenue'], (string) $nr );
		$eq( 'Dashboard contribution = sum of order rows', $sum_inr['contribution_profit'], (string) $ct );
		$sum_refund_mode = ReportService::summary( '2025-01-01', '2025-12-31', 'INR', array( 'refund_mode' => 'refund' ) );
		$sum_order_mode  = ReportService::summary( '2025-01-01', '2025-12-31', 'INR', array( 'refund_mode' => 'order' ) );
		$eq( 'Refund-date and order-date modes give equal yearly net revenue', $sum_refund_mode['net_revenue'], (string) $sum_order_mode['net_revenue'] );
		$eq( 'Refund-date and order-date modes give equal yearly contribution', $sum_refund_mode['contribution_profit'], (string) $sum_order_mode['contribution_profit'] );

		// Expenses: double-counting guard.
		$cats = array();
		foreach ( ExpenseRepository::categories() as $c ) {
			$cats[ $c['slug'] ] = (int) $c['id'];
		}
		$e1 = ExpenseRepository::create( array( 'title' => 'Courier invoice', 'category_id' => $cats['shipping'], 'amount' => '100', 'currency' => 'INR', 'expense_date' => '2025-03-20' ) );
		$eq( 'Shipping business expense blocked without confirmation', is_wp_error( $e1 ) ? $e1->get_error_code() : 'created', 'marginly_expense_overlap' );
		$e2 = ExpenseRepository::create( array( 'title' => 'Courier invoice', 'category_id' => $cats['shipping'], 'amount' => '100', 'currency' => 'INR', 'expense_date' => '2025-03-20', 'confirmed' => 1 ) );
		$ok( 'Shipping business expense allowed with confirmation', is_int( $e2 ) );
		$e3 = ExpenseRepository::create( array( 'title' => 'Bad', 'category_id' => $cats['rent'], 'amount' => '-5', 'currency' => 'INR', 'expense_date' => '2025-03-20' ) );
		$eq( 'Negative expense rejected', is_wp_error( $e3 ) ? $e3->get_error_code() : 'created', 'marginly_amount' );
		$s_exp = ReportService::summary( '2025-03-01', '2025-03-31', 'INR', array( 'refund_mode' => 'order' ) );
		$eq( 'Confirmed variable expense reduces contribution', $s_exp['variable_business_expenses'], '100.000000' );
		// Performance chart: daily net profit (with business expenses) adds up to the period figure.
		$series = ReportService::timeseries( '2025-03-01', '2025-03-31', 'INR', array( 'refund_mode' => 'order' ) );
		$np_sum = Decimal::zero();
		$tc_sum = Decimal::zero();
		foreach ( $series as $day ) {
			$np_sum = $np_sum->add( $day['net_profit'] );
			$tc_sum = $tc_sum->add( $day['total_costs'] );
		}
		$tol = Decimal::of( '0.005' )->mul( count( $series ) );
		$ok( 'Daily net profit adds up to period net profit (2dp rounding only)', ! $np_sum->sub( $s_exp['net_profit'] )->abs()->sub( $tol )->is_positive() );
		$ok( 'Daily total costs add up to revenue minus net profit (2dp rounding only)', ! $tc_sum->sub( $s_exp['net_revenue']->sub( $s_exp['net_profit'] ) )->abs()->sub( $tol )->is_positive() );
		if ( is_int( $e2 ) ) {
			ExpenseRepository::soft_delete( $e2 );
		}

		// Cost input parsing.
		$eq( 'Cost input "" = missing', CostService::parse_input( '' )['state'], 'missing' );
		$eq( 'Cost input "0" = explicit zero', CostService::parse_input( '0' )['state'], 'zero_explicit' );
		$eq( 'Cost input "-3" rejected', is_wp_error( CostService::parse_input( '-3' ) ) ? 'error' : 'ok', 'error' );
		$eq( 'Cost input "abc" rejected', is_wp_error( CostService::parse_input( 'abc' ) ) ? 'error' : 'ok', 'error' );

		// Permissions.
		$caps = array( 'marginly_view_reports', 'marginly_export_reports', 'marginly_manage_costs', 'marginly_manage_expenses', 'marginly_manage_settings' );
		$has  = static function ( string $role ) use ( $caps ) {
			$r = get_role( $role );
			return implode( ',', array_map( static fn( $c ) => $r && $r->has_cap( $c ) ? '1' : '0', $caps ) );
		};
		$eq( 'Administrator has all capabilities', $has( 'administrator' ), '1,1,1,1,1' );
		$eq( 'Shop manager: everything except settings', $has( 'shop_manager' ), '1,1,1,1,0' );
		$eq( 'Customer has no profit access', $has( 'customer' ), '0,0,0,0,0' );
		$eq( 'Subscriber has no profit access', $has( 'subscriber' ), '0,0,0,0,0' );
		$eq( 'Editor has no profit access', $has( 'editor' ), '0,0,0,0,0' );

		// REST / storefront leakage.
		$req  = new WP_REST_Request( 'GET', '/wc/v3/products/' . $A->get_id() );
		$res  = rest_do_request( $req );
		$json = wp_json_encode( rest_get_server()->response_to_data( $res, false ) );
		$ok( 'wc/v3 product response has no cost meta', $res->get_status() === 200 && false === strpos( $json, '_marginly' ), 'status ' . $res->get_status() );
		$req  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $o1->get_id() );
		$res  = rest_do_request( $req );
		$json = wp_json_encode( rest_get_server()->response_to_data( $res, false ) );
		$ok( 'wc/v3 order response has no profit meta', $res->get_status() === 200 && false === strpos( $json, '_marginly' ), 'status ' . $res->get_status() );
		wp_set_current_user( 0 );
		$req  = new WP_REST_Request( 'GET', '/wc/store/v1/products/' . $A->get_id() );
		$res  = rest_do_request( $req );
		$json = wp_json_encode( rest_get_server()->response_to_data( $res, false ) );
		$ok( 'Store API product (public) has no cost data', $res->get_status() === 200 && false === strpos( $json, '_marginly' ) && false === strpos( $json, '25.000000' ), 'status ' . $res->get_status() );
		$ok( 'Logged-out user cannot view reports', ! current_user_can( 'marginly_view_reports' ) );
		wp_set_current_user( 1 );
		$page = wp_remote_get( get_permalink( $A->get_id() ), array( 'timeout' => 20, 'sslverify' => false ) );
		if ( is_wp_error( $page ) ) {
			$ok( 'Storefront product page has no cost data (SKIPPED: loopback request failed)', true, $page->get_error_message() );
		} else {
			$body = wp_remote_retrieve_body( $page );
			$leak = array();
			foreach ( array( '_marginly_', 'marginly-cost', 'marginly_cost', '25.000000' ) as $needle ) {
				if ( false !== strpos( $body, $needle ) ) {
					$leak[] = $needle;
				}
			}
			$ok( 'Storefront product page has no cost data', ! $leak, 'HTTP ' . wp_remote_retrieve_response_code( $page ) . ( $leak ? ' found: ' . implode( ',', $leak ) : '' ) );
		}

		// CSV formula injection.
		$eq( 'CSV: =HYPERLINK escaped', CsvEscaper::text( '=HYPERLINK("http://x")' ), "'=HYPERLINK(\"http://x\")" );
		$eq( 'CSV: @SUM escaped', CsvEscaper::text( '@SUM(1)' ), "'@SUM(1)" );
		$eq( 'CSV: +cmd escaped', CsvEscaper::text( "+cmd|' /C calc'!A0" ), "'+cmd|' /C calc'!A0" );
		$eq( 'CSV: tab-prefixed escaped', CsvEscaper::text( "\t=1" ), "'\t=1" );
		$eq( 'CSV: negative number cell not escaped', trim( CsvEscaper::line( array( array( 'num', '-45.00' ) ) ) ), '"-45.00"' );
		$eq( 'CSV: quotes/commas/newlines quoted', trim( CsvEscaper::line( array( array( 'text', "A, \"B\"\nC" ) ) ) ), "\"A, \"\"B\"\"\nC\"" );

		// Deletion removes snapshots.
		$del_id = $op->get_id();
		$op->delete( true );
		$created['orders'] = array_diff( $created['orders'], array( $del_id ) );
		$eq( 'Permanently deleted order removes its snapshot', (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'order_snapshots' ) . ' WHERE order_id = %d', $del_id ) ), '0' ); // phpcs:ignore

		// Storage mode info.
		$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$ok( 'Ran on order storage: ' . ( $hpos ? 'HPOS' : 'legacy posts' ), true );
	} catch ( Throwable $e ) {
		$ok( 'Unexpected exception', false, $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
	} finally {
		// ---------------------------------------------------------- Cleanup.
		foreach ( $created['orders'] as $id ) {
			$o = wc_get_order( $id );
			if ( $o ) {
				foreach ( $o->get_refunds() as $r ) {
					$r->delete( true );
				}
				$o->delete( true );
			}
			Snapshotter::delete( (int) $id );
		}
		foreach ( $created['products'] as $id ) {
			$wpdb->delete( Schema::table( 'cost_history' ), array( 'product_id' => $id ) ); // phpcs:ignore
			wp_delete_post( $id, true );
		}
		foreach ( $created['coupons'] as $id ) {
			wp_delete_post( $id, true );
		}
		$wpdb->query( 'DELETE FROM ' . Schema::table( 'expenses' ) . " WHERE title IN ('Courier invoice','Bad') AND expense_date = '2025-03-20'" ); // phpcs:ignore
		update_option( 'marginly_settings', $settings_backup, false );
	}
	return $R;
}
