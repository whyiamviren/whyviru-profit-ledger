<?php
/**
 * Admin menus and screens.
 *
 * @package Marginly
 */

namespace Marginly\Admin;

use Marginly\Costs\CostService;
use Marginly\Database\Schema;
use Marginly\Expenses\ExpenseRepository;
use Marginly\Finance\Decimal;
use Marginly\Jobs\Jobs;
use Marginly\Orders\Snapshotter;
use Marginly\Reports\ReportService;
use Marginly\Security\Capabilities as Caps;
use Marginly\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class Admin {

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_marginly_export', array( Export::class, 'handle' ) );
		add_action( 'admin_post_marginly_save_costs', array( __CLASS__, 'save_costs' ) );
		add_action( 'admin_post_marginly_expense', array( __CLASS__, 'save_expense' ) );
		add_action( 'admin_post_marginly_delete_expense', array( __CLASS__, 'delete_expense' ) );
		add_action( 'admin_post_marginly_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_marginly_order_costs', array( __CLASS__, 'save_order_costs' ) );
		add_action( 'admin_post_marginly_job', array( __CLASS__, 'job_action' ) );
	}

	public static function menu(): void {
		add_menu_page( __( 'Profit', 'marginly-profit-analytics' ), __( 'Profit', 'marginly-profit-analytics' ), Caps::VIEW, 'marginly', array( __CLASS__, 'dashboard' ), 'dashicons-chart-area', 56 );
		add_submenu_page( 'marginly', __( 'Profit dashboard', 'marginly-profit-analytics' ), __( 'Dashboard', 'marginly-profit-analytics' ), Caps::VIEW, 'marginly', array( __CLASS__, 'dashboard' ) );
		add_submenu_page( 'marginly', __( 'Order profitability', 'marginly-profit-analytics' ), __( 'Orders', 'marginly-profit-analytics' ), Caps::VIEW, 'marginly-orders', array( __CLASS__, 'orders' ) );
		add_submenu_page( 'marginly', __( 'Product profitability', 'marginly-profit-analytics' ), __( 'Products', 'marginly-profit-analytics' ), Caps::VIEW, 'marginly-products', array( __CLASS__, 'products' ) );
		add_submenu_page( 'marginly', __( 'Product costs', 'marginly-profit-analytics' ), __( 'Costs', 'marginly-profit-analytics' ), Caps::COSTS, 'marginly-costs', array( __CLASS__, 'costs' ) );
		add_submenu_page( 'marginly', __( 'Expenses', 'marginly-profit-analytics' ), __( 'Expenses', 'marginly-profit-analytics' ), Caps::EXPENSES, 'marginly-expenses', array( __CLASS__, 'expenses' ) );
		add_submenu_page( 'marginly', __( 'Settings', 'marginly-profit-analytics' ), __( 'Settings', 'marginly-profit-analytics' ), Caps::SETTINGS, 'marginly-settings', array( __CLASS__, 'settings' ) );
		add_submenu_page( 'marginly', __( 'Status', 'marginly-profit-analytics' ), __( 'Status', 'marginly-profit-analytics' ), Caps::VIEW, 'marginly-status', array( __CLASS__, 'status' ) );
	}

	public static function assets( $hook ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
		if ( 0 !== strpos( $page, 'marginly' ) ) {
			return;
		}
		wp_enqueue_style( 'marginly-admin', MARGINLY_URL . 'assets/admin.css', array(), MARGINLY_VERSION );
		wp_style_add_data( 'marginly-admin', 'rtl', 'replace' );
		wp_enqueue_script( 'marginly-chart', MARGINLY_URL . 'assets/vendor/chart.umd.js', array(), '4.6.3', true );
		wp_enqueue_script( 'marginly-admin', MARGINLY_URL . 'assets/admin.js', array( 'marginly-chart' ), MARGINLY_VERSION, true );
	}

	private static function header( string $title, string $subtitle = '' ): void {
		echo '<div class="wrap marginly-app"><header class="marginly-page-head"><h1>' . esc_html( $title ) . '</h1>' . ( $subtitle ? '<p>' . esc_html( $subtitle ) . '</p>' : '' ) . '</header><hr class="wp-header-end">';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['marginly_msg'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$msg = sanitize_text_field( wp_unslash( $_GET['marginly_msg'] ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$type = isset( $_GET['marginly_err'] ) ? 'error' : 'success';
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
		$st = Jobs::state();
		if ( 'running' === $st['status'] ) {
			/* translators: 1: processed, 2: total */
			echo '<div class="notice notice-info"><p>' . esc_html( sprintf( __( 'Analysing historical orders: %1$d of %2$d processed. Figures may be incomplete until this finishes.', 'marginly-profit-analytics' ), $st['processed'], $st['total'] ) ) . '</p></div>';
		}
	}

	private static function redirect( string $page, string $msg, bool $error = false, array $args = array() ): void {
		$args = array_merge( array( 'page' => $page, 'marginly_msg' => rawurlencode( $msg ) ), $args );
		if ( $error ) {
			$args['marginly_err'] = 1;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ---------------------------------------------------------------- Dashboard */

	public static function dashboard(): void {
		DashboardPage::render();
	}

	private static function product_mini_table( string $title, array $rows, string $cur, string $empty = '' ): void {
		echo '<div class="marginly-card"><h2>' . esc_html( $title ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html( $empty ?: __( 'No data.', 'marginly-profit-analytics' ) ) . '</p></div>';
			return;
		}
		echo '<table class="marginly-table"><thead><tr><th>' . esc_html__( 'Product', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Qty', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Gross profit', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Margin', 'marginly-profit-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo wp_kses( '<tr><td>' . esc_html( $r['product_name'] ) . ( $r['missing_lines'] ? ' <span class="marginly-badge marginly-badge-warn">' . esc_html__( 'cost missing', 'marginly-profit-analytics' ) . '</span>' : '' ) . '</td><td class="num">' . esc_html( wc_stock_amount( $r['qty'] ) ) . '</td><td class="num">' . View::money( $r['m']['gross_profit'], $cur ) . '</td><td class="num">' . View::pct( $r['m']['gross_margin_pct'] ) . '</td></tr>', View::allowed_html() );
		}
		echo '</tbody></table></div>';
	}

	/* ---------------------------------------------------------------- Orders */

	public static function orders(): void {
		if ( ! current_user_can( Caps::VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to view profit reports.', 'marginly-profit-analytics' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		if ( $order_id ) {
			self::order_detail( $order_id );
			return;
		}
		$f = View::filters();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$f['search']       = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$f['completeness'] = isset( $_GET['completeness'] ) ? sanitize_key( $_GET['completeness'] ) : '';
		$f['orderby']      = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'date';
		$f['order']        = isset( $_GET['order_dir'] ) ? sanitize_key( $_GET['order_dir'] ) : 'desc';
		$f['page']         = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$f['per_page'] = 25;
		$res           = ReportService::orders( $f );
		$cur           = $f['currency'];

		self::header( __( 'Order profitability', 'marginly-profit-analytics' ), __( 'Profit on every order after product cost, payment fees and shipping. Open an order to see how it was calculated.', 'marginly-profit-analytics' ) );
		View::filter_bar( 'marginly-orders', $f );
		echo '<form method="get" class="marginly-toolbar"><input type="hidden" name="page" value="marginly-orders">';
		foreach ( array( 'range', 'after', 'before', 'currency' ) as $k ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( 'range' === $k ? $f['preset'] : $f[ $k ] ) . '">';
		}
		echo '<input type="search" name="s" value="' . esc_attr( $f['search'] ) . '" placeholder="' . esc_attr__( 'Order number', 'marginly-profit-analytics' ) . '"> <select name="completeness"><option value="">' . esc_html__( 'All cost states', 'marginly-profit-analytics' ) . '</option>';
		foreach ( array( 'complete' => __( 'Complete costs', 'marginly-profit-analytics' ), 'partial' => __( 'Partially missing', 'marginly-profit-analytics' ), 'none' => __( 'All costs missing', 'marginly-profit-analytics' ) ) as $k => $v ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['completeness'], $k, false ) . '>' . esc_html( $v ) . '</option>';
		}
		echo '</select> <select name="orderby">';
		foreach ( array( 'date' => __( 'Newest', 'marginly-profit-analytics' ), 'contribution' => __( 'Contribution', 'marginly-profit-analytics' ), 'revenue' => __( 'Revenue', 'marginly-profit-analytics' ) ) as $k => $v ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['orderby'], $k, false ) . '>' . esc_html( $v ) . '</option>';
		}
		echo '</select> <select name="order_dir"><option value="desc"' . selected( $f['order'], 'desc', false ) . '>↓</option><option value="asc"' . selected( $f['order'], 'asc', false ) . '>↑</option></select> ';
		submit_button( __( 'Search', 'marginly-profit-analytics' ), 'secondary', '', false );
		echo ' <a class="button" href="' . esc_url( View::export_url( 'orders', $f ) ) . '">' . esc_html__( 'Export CSV', 'marginly-profit-analytics' ) . '</a></form>';

		$cols = array( __( 'Order', 'marginly-profit-analytics' ), __( 'Date', 'marginly-profit-analytics' ), __( 'Status', 'marginly-profit-analytics' ), __( 'Revenue', 'marginly-profit-analytics' ), __( 'Discounts', 'marginly-profit-analytics' ), __( 'Refunds', 'marginly-profit-analytics' ), __( 'Product cost', 'marginly-profit-analytics' ), __( 'Shipping income', 'marginly-profit-analytics' ), __( 'Shipping cost', 'marginly-profit-analytics' ), __( 'Gateway fee', 'marginly-profit-analytics' ), __( 'Contribution', 'marginly-profit-analytics' ), __( 'Margin', 'marginly-profit-analytics' ), __( 'Costs', 'marginly-profit-analytics' ) );
		echo '<table class="marginly-table"><thead><tr>';
		foreach ( $cols as $i => $c ) {
			echo '<th' . ( $i > 2 && $i < 12 ? ' class="num"' : '' ) . '>' . esc_html( $c ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $res['rows'] ) {
			echo '<tr><td colspan="13">' . esc_html__( 'No orders match these filters.', 'marginly-profit-analytics' ) . '</td></tr>';
		}
		foreach ( $res['rows'] as $r ) {
			$mm   = $r['m'];
			$link = add_query_arg( array( 'page' => 'marginly-orders', 'order' => $r['order_id'] ), admin_url( 'admin.php' ) );
			$refunds = Decimal::of( $r['product_refunds'] )->add( $r['shipping_refunds'] )->add( $r['other_income_refunds'] );
			echo '<tr>';
			echo '<td><a href="' . esc_url( $link ) . '">#' . esc_html( $r['order_number'] ) . '</a></td>';
			echo '<td>' . esc_html( $r['report_date_local'] ) . '</td>';
			echo '<td>' . esc_html( wc_get_order_status_name( $r['status'] ) ) . '</td>';
			echo wp_kses( '<td class="num">' . View::money( $mm['net_revenue'], $r['currency'] ) . '</td>', View::allowed_html() );
			echo wp_kses( '<td class="num">' . View::money( $mm['discounts'], $r['currency'] ) . '</td>', View::allowed_html() );
			echo wp_kses( '<td class="num">' . View::money( $refunds, $r['currency'] ) . '</td>', View::allowed_html() );
			echo wp_kses( '<td class="num">' . View::money( $mm['cogs'], $r['currency'] ) . '</td>', View::allowed_html() );
			echo wp_kses( '<td class="num">' . View::money( $mm['net_shipping_income'], $r['currency'] ) . '</td>', View::allowed_html() );
			echo wp_kses( '<td class="num">' . View::money( $mm['shipping_costs'], $r['currency'] ) . self::source_badge( $r['shipping_cost_source'] ) . '</td>', View::allowed_html() );
			echo wp_kses( '<td class="num">' . View::money( $mm['gateway_fees'], $r['currency'] ) . self::source_badge( $r['gateway_fee_source'] ) . '</td>', View::allowed_html() );
			echo wp_kses( '<td class="num"><strong>' . View::money( $mm['contribution_profit'], $r['currency'] ) . '</strong></td>', View::allowed_html() );
			echo wp_kses( '<td class="num">' . View::pct( $mm['contribution_margin_pct'] ) . '</td>', View::allowed_html() );
			echo wp_kses( '<td>' . self::completeness_badge( $r['cost_completeness'], (int) $r['missing_cost_items'] ) . '</td>', View::allowed_html() );
			echo '</tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $res['total'] / 25 );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $f['page'],
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}
		/* translators: %d orders */
		echo '<p class="description">' . esc_html( sprintf( _n( '%d order', '%d orders', $res['total'], 'marginly-profit-analytics' ), $res['total'] ) ) . '. ' . esc_html__( 'Per-order figures include all refunds on that order regardless of the refund date setting.', 'marginly-profit-analytics' ) . '</p></div>';
	}

	public static function source_badge( string $source ): string {
		if ( 'estimated' === $source ) {
			return ' <span class="marginly-badge" title="' . esc_attr__( 'Estimated from your rules', 'marginly-profit-analytics' ) . '">' . esc_html__( 'est.', 'marginly-profit-analytics' ) . '</span>';
		}
		if ( 'actual' === $source ) {
			return ' <span class="marginly-badge marginly-badge-ok">' . esc_html__( 'actual', 'marginly-profit-analytics' ) . '</span>';
		}
		return ' <span class="marginly-badge marginly-badge-muted" title="' . esc_attr__( 'No rule or actual amount', 'marginly-profit-analytics' ) . '">' . esc_html__( 'none', 'marginly-profit-analytics' ) . '</span>';
	}

	public static function completeness_badge( string $state, int $missing ): string {
		if ( 'complete' === $state ) {
			return '<span class="marginly-badge marginly-badge-ok">' . esc_html__( 'Complete', 'marginly-profit-analytics' ) . '</span>';
		}
		/* translators: %d items */
		return '<span class="marginly-badge marginly-badge-warn">' . esc_html( sprintf( _n( '%d missing', '%d missing', $missing, 'marginly-profit-analytics' ), $missing ) ) . '</span>';
	}

	private static function order_detail( int $order_id ): void {
		global $wpdb;
		$order = wc_get_order( $order_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$snap = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', Schema::table( 'order_snapshots' ), $order_id ), ARRAY_A );
		self::header( sprintf( /* translators: %s order number */ __( 'Profit for order #%s', 'marginly-profit-analytics' ), $order ? $order->get_order_number() : $order_id ) );
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=marginly-orders' ) ) . '">← ' . esc_html__( 'All orders', 'marginly-profit-analytics' ) . '</a>';
		if ( $order ) {
			echo ' · <a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open in WooCommerce', 'marginly-profit-analytics' ) . '</a>';
		}
		echo '</p>';
		if ( ! $snap || ! $order ) {
			echo '<p>' . esc_html__( 'This order has not been analysed yet.', 'marginly-profit-analytics' ) . '</p></div>';
			return;
		}
		$cur = $snap['currency'];
		$m   = ReportService::order_metrics( $snap );
		echo '<div class="marginly-charts"><div class="marginly-card"><h2>' . esc_html__( 'Summary', 'marginly-profit-analytics' ) . '</h2><table class="marginly-table"><tbody>';
		$rows = array(
			array( __( 'Gross product sales', 'marginly-profit-analytics' ), $m['gross_product_sales'] ),
			array( __( 'Discounts', 'marginly-profit-analytics' ), $m['discounts']->neg() ),
			array( __( 'Product refunds', 'marginly-profit-analytics' ), $m['product_refunds']->neg() ),
			array( __( 'Net product sales', 'marginly-profit-analytics' ), $m['net_product_sales'] ),
			array( __( 'Shipping income (net of refunds)', 'marginly-profit-analytics' ), $m['net_shipping_income'] ),
			array( __( 'Other income (fees)', 'marginly-profit-analytics' ), $m['other_income'] ),
			array( __( 'Net revenue', 'marginly-profit-analytics' ), $m['net_revenue'] ),
			array( __( 'Cost of goods sold (after reversals)', 'marginly-profit-analytics' ), $m['cogs']->neg() ),
			array( __( 'Gross profit', 'marginly-profit-analytics' ), $m['gross_profit'] ),
			array( __( 'Payment gateway fee', 'marginly-profit-analytics' ) . self::source_badge( $snap['gateway_fee_source'] ), $m['gateway_fees']->neg() ),
			array( __( 'Shipping cost', 'marginly-profit-analytics' ) . self::source_badge( $snap['shipping_cost_source'] ), $m['shipping_costs']->neg() ),
			array( __( 'Order-linked expenses', 'marginly-profit-analytics' ), $m['order_expenses']->neg() ),
			array( '<strong>' . esc_html__( 'Contribution profit', 'marginly-profit-analytics' ) . '</strong>', $m['contribution_profit'] ),
		);
		foreach ( $rows as $r ) {
			echo wp_kses( '<tr><td>' . wp_kses_post( $r[0] ) . '</td><td class="num">' . View::money( $r[1], $cur ) . '</td></tr>', View::allowed_html() );
		}
		echo wp_kses( '<tr><td>' . esc_html__( 'Contribution margin', 'marginly-profit-analytics' ) . '</td><td class="num">' . View::pct( $m['contribution_margin_pct'], 2 ) . '</td></tr>', View::allowed_html() );
		echo wp_kses( '<tr><td>' . esc_html__( 'Tax collected (not revenue)', 'marginly-profit-analytics' ) . '</td><td class="num">' . View::money( Decimal::of( $snap['tax_collected'] ), $cur ) . '</td></tr>', View::allowed_html() );
		echo '</tbody></table>';
		if ( $snap['flags'] ) {
			echo '<p class="description">' . esc_html__( 'Flags:', 'marginly-profit-analytics' ) . ' ' . esc_html( $snap['flags'] ) . '</p>';
		}
		echo '</div>';

		// Editable actual costs.
		if ( current_user_can( Caps::COSTS ) ) {
			echo '<div class="marginly-card"><h2>' . esc_html__( 'Actual costs for this order', 'marginly-profit-analytics' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="marginly-form">';
			wp_nonce_field( 'marginly_order_costs_' . $order_id );
			echo '<input type="hidden" name="action" value="marginly_order_costs"><input type="hidden" name="order_id" value="' . esc_attr( $order_id ) . '">';
			$sym = html_entity_decode( get_woocommerce_currency_symbol( $order->get_currency() ) );
			echo '<p class="marginly-help">' . esc_html__( 'Replace the estimates with the amounts on your payment and courier statements. Leave a field empty to keep using the estimate.', 'marginly-profit-analytics' ) . '</p>';
			echo '<div class="marginly-field"><label class="marginly-field-label" for="marginly-od-fee">' . esc_html__( 'Payment gateway fee', 'marginly-profit-analytics' ) . '</label><span class="marginly-adorn"><span class="marginly-adorn-pre" aria-hidden="true">' . esc_html( $sym ) . '</span><input type="text" inputmode="decimal" id="marginly-od-fee" name="fee" value="' . esc_attr( $order->get_meta( Snapshotter::META_FEE_ACTUAL ) ) . '" placeholder="' . esc_attr( Decimal::of( $snap['gateway_fee'] )->round( 2 ) ) . '"></span></div>';
			echo '<div class="marginly-field"><label class="marginly-field-label" for="marginly-od-ship">' . esc_html__( 'Shipping cost', 'marginly-profit-analytics' ) . '</label><span class="marginly-adorn"><span class="marginly-adorn-pre" aria-hidden="true">' . esc_html( $sym ) . '</span><input type="text" inputmode="decimal" id="marginly-od-ship" name="ship" value="' . esc_attr( $order->get_meta( Snapshotter::META_SHIP_ACTUAL ) ) . '" placeholder="' . esc_attr( Decimal::of( $snap['shipping_cost'] )->round( 2 ) ) . '"></span></div>';
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Save and recalculate', 'marginly-profit-analytics' ) . '</button>';
			echo '</form></div>';
		}
		echo '</div>';

		// Items.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', Schema::table( 'order_item_snapshots' ), $order_id ), ARRAY_A );
		echo '<h2>' . esc_html__( 'Line items', 'marginly-profit-analytics' ) . '</h2><table class="marginly-table"><thead><tr><th>' . esc_html__( 'Product', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Qty', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Before discount', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'After discount', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Refunded qty / amount', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Unit cost', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'COGS', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Cost reversed qty', 'marginly-profit-analytics' ) . '</th><th>' . esc_html__( 'Cost source', 'marginly-profit-analytics' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $it ) {
			echo wp_kses( '<tr><td>' . esc_html( $it['product_name'] ) . ( $it['sku'] ? ' <code>' . esc_html( $it['sku'] ) . '</code>' : '' ) . '</td><td class="num">' . esc_html( wc_stock_amount( $it['qty'] ) ) . '</td><td class="num">' . View::money( Decimal::of( $it['line_subtotal'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $it['line_total'] ), $cur ) . '</td><td class="num">' . esc_html( wc_stock_amount( $it['refunded_qty'] ) ) . ' / ' . View::money( Decimal::of( $it['refunded_amount'] ), $cur ) . '</td><td class="num">' . ( null === $it['unit_cost'] ? '<span class="marginly-badge marginly-badge-warn">' . esc_html__( 'missing', 'marginly-profit-analytics' ) . '</span>' : View::money( Decimal::of( $it['unit_cost'] ), $cur ) ) . '</td><td class="num">' . ( null === $it['cogs_total'] ? esc_html__( 'missing', 'marginly-profit-analytics' ) : View::money( Decimal::of( $it['cogs_total'] ), $cur ) ) . '</td><td class="num">' . esc_html( wc_stock_amount( $it['reversible_qty'] ) ) . '</td><td>' . esc_html( $it['cost_state'] . ( $it['cost_source'] ? ' · ' . $it['cost_source'] : '' ) ) . '</td></tr>', View::allowed_html() );
		}
		echo '</tbody></table>';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$refunds = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY refund_date_gmt', Schema::table( 'refund_snapshots' ), $order_id ), ARRAY_A );
		if ( $refunds ) {
			echo '<h2>' . esc_html__( 'Refunds', 'marginly-profit-analytics' ) . '</h2><table class="marginly-table"><thead><tr><th>' . esc_html__( 'Date', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Amount (incl. tax)', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Products', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Amount-only (ex tax)', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Shipping', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Tax', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'COGS reversed', 'marginly-profit-analytics' ) . '</th></tr></thead><tbody>';
			foreach ( $refunds as $rf ) {
				echo wp_kses( '<tr><td>' . esc_html( $rf['refund_date_local'] ) . '</td><td class="num">' . View::money( Decimal::of( $rf['amount_gross'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $rf['product_amount'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $rf['manual_amount_net'] ), $cur ) . ( $rf['estimated_tax_split'] ? ' <span class="marginly-badge">' . esc_html__( 'est. tax split', 'marginly-profit-analytics' ) . '</span>' : '' ) . '</td><td class="num">' . View::money( Decimal::of( $rf['shipping_amount'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $rf['tax_amount'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $rf['cogs_reversed'] ), $cur ) . '</td></tr>', View::allowed_html() );
			}
			echo '</tbody></table><p class="description">' . esc_html__( 'COGS is only reversed for quantities WooCommerce restocked (setting: COGS reversal mode).', 'marginly-profit-analytics' ) . '</p>';
		}
		echo '</div>';
	}

	public static function save_order_costs(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		check_admin_referer( 'marginly_order_costs_' . $order_id );
		if ( ! current_user_can( Caps::COSTS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'marginly-profit-analytics' ), 403 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			self::redirect( 'marginly-orders', __( 'Order not found.', 'marginly-profit-analytics' ), true );
		}
		$before = array( $order->get_meta( Snapshotter::META_FEE_ACTUAL ), $order->get_meta( Snapshotter::META_SHIP_ACTUAL ) );
		foreach ( array( 'fee' => Snapshotter::META_FEE_ACTUAL, 'ship' => Snapshotter::META_SHIP_ACTUAL ) as $field => $key ) {
			$raw = isset( $_POST[ $field ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ) : '';
			if ( '' === $raw ) {
				$order->delete_meta_data( $key );
				continue;
			}
			$v = wc_format_decimal( $raw );
			if ( ! is_numeric( $v ) || Decimal::of( $v )->is_negative() ) {
				self::redirect( 'marginly-orders', __( 'Amounts must be zero or positive numbers.', 'marginly-profit-analytics' ), true, array( 'order' => $order_id ) );
			}
			$order->update_meta_data( $key, (string) Decimal::of( $v ) );
		}
		$order->save();
		\Marginly\Support\Audit::log( 'order_costs_changed', 'order', $order_id, $before, array( $order->get_meta( Snapshotter::META_FEE_ACTUAL ), $order->get_meta( Snapshotter::META_SHIP_ACTUAL ) ) );
		Snapshotter::sync( $order_id, true );
		self::redirect( 'marginly-orders', __( 'Saved. Profit recalculated.', 'marginly-profit-analytics' ), false, array( 'order' => $order_id ) );
	}

	/* ---------------------------------------------------------------- Products */

	public static function products(): void {
		if ( ! current_user_can( Caps::VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to view profit reports.', 'marginly-profit-analytics' ) );
		}
		$f = View::filters();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab          = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'profit';
		$f['group']   = isset( $_GET['group'] ) && 'product' === $_GET['group'] ? 'product' : 'variation';
		$f['orderby'] = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'profit';
		$f['loss_only'] = ! empty( $_GET['loss_only'] );
		// phpcs:enable
		$cur = $f['currency'];
		self::header( __( 'Product profitability', 'marginly-profit-analytics' ), __( 'Which products make money and which lose it, after discounts, refunds and product cost.', 'marginly-profit-analytics' ) );
		$base = array( 'page' => 'marginly-products', 'range' => $f['preset'], 'after' => $f['after'], 'before' => $f['before'], 'currency' => $cur );
		echo '<nav class="nav-tab-wrapper"><a class="nav-tab ' . ( 'profit' === $tab ? 'nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( $base + array( 'tab' => 'profit' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Profitability', 'marginly-profit-analytics' ) . '</a><a class="nav-tab ' . ( 'missing' === $tab ? 'nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( $base + array( 'tab' => 'missing' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Missing costs', 'marginly-profit-analytics' ) . '</a></nav>';
		View::filter_bar( 'marginly-products', $f, array( 'tab' => $tab ) );

		if ( 'missing' === $tab ) {
			$rows = ReportService::missing_costs( $f );
			echo '<p>' . esc_html__( 'Products sold in this period without a known cost at the time of the order. Add the cost on the Costs page; past orders keep their missing state unless you run a historical backfill.', 'marginly-profit-analytics' ) . '</p>';
			echo '<table class="marginly-table"><thead><tr><th>' . esc_html__( 'Product', 'marginly-profit-analytics' ) . '</th><th>SKU</th><th class="num">' . esc_html__( 'Orders', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Qty', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Revenue without cost', 'marginly-profit-analytics' ) . '</th><th></th></tr></thead><tbody>';
			if ( ! $rows ) {
				echo '<tr><td colspan="6">' . esc_html__( 'No missing costs in this period.', 'marginly-profit-analytics' ) . '</td></tr>';
			}
			foreach ( $rows as $r ) {
				$pid = (int) ( $r['variation_id'] ?: $r['product_id'] );
				echo wp_kses( '<tr><td>' . esc_html( $r['product_name'] ) . '</td><td>' . esc_html( $r['sku'] ) . '</td><td class="num">' . esc_html( $r['orders'] ) . '</td><td class="num">' . esc_html( wc_stock_amount( $r['qty'] ) ) . '</td><td class="num">' . View::money( Decimal::of( $r['revenue'] ), $cur ) . '</td><td><a href="' . esc_url( add_query_arg( array( 'page' => 'marginly-costs', 's' => $r['sku'] ?: $r['product_name'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Set cost', 'marginly-profit-analytics' ) . '</a> (#' . esc_html( $pid ) . ')</td></tr>', View::allowed_html() );
			}
			echo '</tbody></table></div>';
			return;
		}

		$rows = ReportService::products( $f );
		echo '<form method="get" class="marginly-toolbar">';
		foreach ( $base as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		echo '<select name="group"><option value="variation"' . selected( $f['group'], 'variation', false ) . '>' . esc_html__( 'Products and variations', 'marginly-profit-analytics' ) . '</option><option value="product"' . selected( $f['group'], 'product', false ) . '>' . esc_html__( 'Parent products only', 'marginly-profit-analytics' ) . '</option></select> <select name="orderby">';
		foreach ( array( 'profit' => __( 'Most profitable', 'marginly-profit-analytics' ), 'loss' => __( 'Least profitable', 'marginly-profit-analytics' ), 'revenue' => __( 'Revenue', 'marginly-profit-analytics' ), 'qty' => __( 'Quantity', 'marginly-profit-analytics' ) ) as $k => $v ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['orderby'], $k, false ) . '>' . esc_html( $v ) . '</option>';
		}
		echo '</select> <label><input type="checkbox" name="loss_only" value="1"' . checked( $f['loss_only'], true, false ) . '> ' . esc_html__( 'Loss-making only', 'marginly-profit-analytics' ) . '</label> ';
		submit_button( __( 'Apply', 'marginly-profit-analytics' ), 'secondary', '', false );
		echo ' <a class="button" href="' . esc_url( View::export_url( 'products', $f ) ) . '">' . esc_html__( 'Export CSV', 'marginly-profit-analytics' ) . '</a></form>';
		echo '<table class="marginly-table"><thead><tr><th>' . esc_html__( 'Product', 'marginly-profit-analytics' ) . '</th><th>SKU</th><th class="num">' . esc_html__( 'Qty sold', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Refunded qty', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Discounts', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Net sales', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'COGS', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Gross profit', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Margin', 'marginly-profit-analytics' ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="9">' . esc_html__( 'No products sold in this period.', 'marginly-profit-analytics' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo wp_kses( '<tr><td>' . esc_html( $r['product_name'] ) . ( $r['deleted'] ? ' <em>(' . esc_html__( 'deleted', 'marginly-profit-analytics' ) . ')</em>' : '' ) . ( $r['missing_lines'] ? ' <span class="marginly-badge marginly-badge-warn">' . esc_html__( 'cost missing', 'marginly-profit-analytics' ) . '</span>' : '' ) . '</td><td>' . esc_html( $r['sku'] ) . '</td><td class="num">' . esc_html( wc_stock_amount( $r['qty'] ) ) . '</td><td class="num">' . esc_html( wc_stock_amount( $r['refunded_qty'] ) ) . '</td><td class="num">' . View::money( $r['m']['discounts'], $cur ) . '</td><td class="num">' . View::money( $r['m']['net_product_sales'], $cur ) . '</td><td class="num">' . View::money( $r['m']['cogs'], $cur ) . '</td><td class="num"><strong>' . View::money( $r['m']['gross_profit'], $cur ) . '</strong></td><td class="num">' . View::pct( $r['m']['gross_margin_pct'] ) . '</td></tr>', View::allowed_html() );
		}
		echo '</tbody></table><p class="description">' . esc_html__( 'Product reports stop at gross profit: shipping, gateway fees and business expenses are not allocated to products.', 'marginly-profit-analytics' ) . '</p></div>';
	}

	/* ---------------------------------------------------------------- Costs */

	public static function costs(): void {
		if ( ! current_user_can( Caps::COSTS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage costs.', 'marginly-profit-analytics' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$history = isset( $_GET['history'] ) ? absint( $_GET['history'] ) : 0;
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$missing = ! empty( $_GET['missing'] );
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		self::header( __( 'Product costs', 'marginly-profit-analytics' ), __( 'What each product or variation costs you to buy or make, excluding recoverable tax.', 'marginly-profit-analytics' ) );

		if ( $history ) {
			$p = wc_get_product( $history );
			/* translators: %s product name */
			echo '<h2>' . esc_html( sprintf( __( 'Cost history: %s', 'marginly-profit-analytics' ), $p ? $p->get_name() : '#' . $history ) ) . '</h2><p><a href="' . esc_url( admin_url( 'admin.php?page=marginly-costs' ) ) . '">← ' . esc_html__( 'Back to costs', 'marginly-profit-analytics' ) . '</a></p><table class="marginly-table"><thead><tr><th>' . esc_html__( 'Effective from (UTC)', 'marginly-profit-analytics' ) . '</th><th>' . esc_html__( 'Until', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Cost', 'marginly-profit-analytics' ) . '</th><th>' . esc_html__( 'State', 'marginly-profit-analytics' ) . '</th><th>' . esc_html__( 'Source', 'marginly-profit-analytics' ) . '</th><th>' . esc_html__( 'User', 'marginly-profit-analytics' ) . '</th></tr></thead><tbody>';
			foreach ( CostService::history( $history ) as $h ) {
				$u = $h['user_id'] ? get_userdata( (int) $h['user_id'] ) : null;
				echo wp_kses( '<tr><td>' . esc_html( $h['effective_from_gmt'] ) . '</td><td>' . esc_html( $h['effective_to_gmt'] ?: __( 'current', 'marginly-profit-analytics' ) ) . '</td><td class="num">' . ( null === $h['cost'] ? esc_html__( 'unknown', 'marginly-profit-analytics' ) : View::money( Decimal::of( $h['cost'] ), $h['currency'] ) ) . '</td><td>' . esc_html( $h['cost_state'] ) . '</td><td>' . esc_html( $h['source'] ) . '</td><td>' . esc_html( $u ? $u->display_name : __( 'n/a', 'marginly-profit-analytics' ) ) . '</td></tr>', View::allowed_html() );
			}
			echo '</tbody></table></div>';
			return;
		}

		$args = array(
			'post_type'      => array( 'product', 'product_variation' ),
			'post_status'    => array( 'publish', 'private', 'draft' ),
			'posts_per_page' => 40,
			'paged'          => $paged,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'fields'         => 'ids',
		);
		if ( $search ) {
			$args['s'] = $search;
			$by_sku    = wc_get_product_id_by_sku( $search );
			if ( $by_sku ) {
				unset( $args['s'] );
				$args['post__in'] = array( $by_sku );
			}
		}
		if ( $missing ) {
			$args['meta_query'] = array( array( 'key' => CostService::META_STATE, 'compare' => 'NOT EXISTS' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$q = new \WP_Query( $args );

		echo '<form method="get" class="marginly-toolbar"><input type="hidden" name="page" value="marginly-costs"><input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Name or SKU', 'marginly-profit-analytics' ) . '"> <label><input type="checkbox" name="missing" value="1"' . checked( $missing, true, false ) . '> ' . esc_html__( 'Missing costs only', 'marginly-profit-analytics' ) . '</label> ';
		submit_button( __( 'Filter', 'marginly-profit-analytics' ), 'secondary', '', false );
		echo '</form><p class="marginly-help">' . esc_html__( 'Leave a cost empty if unknown. It will be reported as missing, never treated as zero. Enter 0 only for items that genuinely cost nothing. Changing a cost affects orders from now on; past orders keep the cost that applied when they were placed.', 'marginly-profit-analytics' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="marginly-card marginly-card-flush marginly-costs-form">';
		wp_nonce_field( 'marginly_save_costs' );
		echo '<input type="hidden" name="action" value="marginly_save_costs"><table class="marginly-table"><thead><tr><th>' . esc_html__( 'Product', 'marginly-profit-analytics' ) . '</th><th>SKU</th><th>' . esc_html__( 'Type', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Price', 'marginly-profit-analytics' ) . '</th><th>' . esc_html__( 'Cost', 'marginly-profit-analytics' ) . ' (' . esc_html( get_woocommerce_currency_symbol() ) . ')</th><th class="num">' . esc_html__( 'Margin at price', 'marginly-profit-analytics' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $q->posts as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				continue;
			}
			$cur   = CostService::current( $p );
			$price = $p->get_price();
			$margin = null;
			if ( null !== $cur['cost'] && '' !== $price && Decimal::of( $price )->is_positive() ) {
				$margin = Decimal::of( $price )->sub( $cur['cost'] )->mul( 100 )->div( $price );
			}
			$val = null === $cur['cost'] ? '' : wc_format_localized_price( rtrim( rtrim( $cur['cost'], '0' ), '.' ) );
			echo wp_kses( '<tr><td>' . esc_html( $p->get_name() ) . '</td><td>' . esc_html( $p->get_sku() ) . '</td><td>' . esc_html( $p->get_type() ) . '</td><td class="num">' . ( '' === $price ? esc_html__( 'n/a', 'marginly-profit-analytics' ) : wp_kses_post( wc_price( $price ) ) ) . '</td><td><span class="marginly-adorn marginly-adorn-sm"><span class="marginly-adorn-pre" aria-hidden="true">' . esc_html( html_entity_decode( get_woocommerce_currency_symbol() ) ) . '</span><input type="text" inputmode="decimal" class="marginly-cost-input" name="costs[' . esc_attr( $id ) . ']" value="' . esc_attr( $val ) . '" data-original="' . esc_attr( $val ) . '" placeholder="' . esc_attr__( 'unknown', 'marginly-profit-analytics' ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s product */ __( 'Cost for %s', 'marginly-profit-analytics' ), $p->get_name() ) ) . '"></span> ' . ( $p->is_type( 'variable' ) ? '<span class="marginly-badge marginly-badge-muted" title="' . esc_attr__( 'Used for variations without their own cost, if “Variations inherit cost” is ticked on the product.', 'marginly-profit-analytics' ) . '">' . esc_html__( 'optional default', 'marginly-profit-analytics' ) . '</span>' : ( 'missing' === $cur['state'] ? '<span class="marginly-badge marginly-badge-warn">' . esc_html__( 'missing', 'marginly-profit-analytics' ) . '</span>' : ( 'zero_explicit' === $cur['state'] ? '<span class="marginly-badge">' . esc_html__( 'zero cost', 'marginly-profit-analytics' ) . '</span>' : '' ) ) ) . '</td><td class="num">' . View::pct( $margin ) . '</td><td><a href="' . esc_url( add_query_arg( array( 'page' => 'marginly-costs', 'history' => $id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'History', 'marginly-profit-analytics' ) . '</a></td></tr>', View::allowed_html() );
		}
		echo '</tbody></table>';
		echo '<div class="marginly-savebar"><span class="marginly-savebar-count" data-none="' . esc_attr__( 'No changes yet', 'marginly-profit-analytics' ) . '" data-some="' . /* translators: %d: number of products whose cost was changed */ esc_attr__( '%d costs changed', 'marginly-profit-analytics' ) . '">' . esc_html__( 'No changes yet', 'marginly-profit-analytics' ) . '</span><button type="submit" class="button button-primary button-large">' . esc_html__( 'Save changed costs', 'marginly-profit-analytics' ) . '</button></div>';
		echo '</form>';
		if ( $q->max_num_pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $q->max_num_pages ) ) ) . '</div></div>';
		}
		echo '</div>';
	}

	public static function save_costs(): void {
		check_admin_referer( 'marginly_save_costs' );
		if ( ! current_user_can( Caps::COSTS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'marginly-profit-analytics' ), 403 );
		}
		$costs   = isset( $_POST['costs'] ) && is_array( $_POST['costs'] ) ? wp_unslash( $_POST['costs'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value parsed below.
		$changed = 0;
		$errors  = 0;
		foreach ( $costs as $id => $raw ) {
			$p = wc_get_product( absint( $id ) );
			if ( ! $p ) {
				continue;
			}
			$parsed = CostService::parse_input( wc_clean( $raw ) );
			if ( is_wp_error( $parsed ) ) {
				$errors++;
				continue;
			}
			if ( CostService::set( $p, $parsed, 'bulk' ) ) {
				$changed++;
			}
		}
		/* translators: 1: changed, 2: errors */
		self::redirect( 'marginly-costs', sprintf( __( '%1$d costs updated, %2$d invalid values skipped.', 'marginly-profit-analytics' ), $changed, $errors ), $errors > 0 );
	}

	/* ---------------------------------------------------------------- Expenses */

	public static function expenses(): void {
		if ( ! current_user_can( Caps::EXPENSES ) ) {
			wp_die( esc_html__( 'You do not have permission to manage expenses.', 'marginly-profit-analytics' ) );
		}
		$f    = View::filters();
		$cats = ExpenseRepository::categories();
		$sym  = html_entity_decode( get_woocommerce_currency_symbol() );
		self::header( __( 'Expenses', 'marginly-profit-analytics' ), __( 'Costs of running the business that are not tied to a product: ads, salaries, rent, software and more.', 'marginly-profit-analytics' ) );
		echo '<div class="marginly-split"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="marginly-card marginly-form marginly-expense-form" novalidate>';
		wp_nonce_field( 'marginly_expense' );
		echo '<input type="hidden" name="action" value="marginly_expense"><input type="hidden" name="currency" value="' . esc_attr( get_woocommerce_currency() ) . '">';
		echo '<h2>' . esc_html__( 'Add an expense', 'marginly-profit-analytics' ) . '</h2>';
		echo '<div class="marginly-field"><label for="marginly-exp-title" class="marginly-field-label">' . esc_html__( 'What was it for?', 'marginly-profit-analytics' ) . '</label><input type="text" id="marginly-exp-title" name="title" required maxlength="200" placeholder="' . esc_attr__( 'e.g. Meta ads, December', 'marginly-profit-analytics' ) . '"></div>';
		echo '<div class="marginly-field-row"><div class="marginly-field"><label for="marginly-exp-amount" class="marginly-field-label">' . esc_html__( 'Amount', 'marginly-profit-analytics' ) . '</label><span class="marginly-adorn"><span class="marginly-adorn-pre" aria-hidden="true">' . esc_html( $sym ) . '</span><input type="text" inputmode="decimal" id="marginly-exp-amount" name="amount" required placeholder="0.00"></span></div>';
		echo '<div class="marginly-field"><label for="marginly-exp-date" class="marginly-field-label">' . esc_html__( 'Date', 'marginly-profit-analytics' ) . '</label><input type="date" id="marginly-exp-date" name="expense_date" required value="' . esc_attr( wp_date( 'Y-m-d' ) ) . '"></div></div>';
		echo '<div class="marginly-field"><label for="marginly-exp-cat" class="marginly-field-label">' . esc_html__( 'Category', 'marginly-profit-analytics' ) . '</label><select id="marginly-exp-cat" name="category_id">';
		foreach ( array( 'variable' => __( 'Variable costs (reduce contribution)', 'marginly-profit-analytics' ), 'operational' => __( 'Running costs (reduce net profit)', 'marginly-profit-analytics' ) ) as $type => $group ) {
			echo '<optgroup label="' . esc_attr( $group ) . '">';
			foreach ( $cats as $c ) {
				if ( $c['type'] === $type ) {
					echo '<option value="' . esc_attr( $c['id'] ) . '" data-overlap="' . esc_attr( $c['overlaps_order_level'] ) . '">' . esc_html( $c['name'] ) . '</option>';
				}
			}
			echo '</optgroup>';
		}
		echo '</select></div>';
		echo '<div class="marginly-field"><span class="marginly-field-label" id="marginly-exp-scope">' . esc_html__( 'Applies to', 'marginly-profit-analytics' ) . '</span><div class="marginly-segment" role="radiogroup" aria-labelledby="marginly-exp-scope"><label><input type="radio" name="scope" value="business" checked><span>' . esc_html__( 'The whole business', 'marginly-profit-analytics' ) . '</span></label><label><input type="radio" name="scope" value="order"><span>' . esc_html__( 'One order', 'marginly-profit-analytics' ) . '</span></label></div></div>';
		echo '<div class="marginly-field" data-show-when-scope="order" hidden><label for="marginly-exp-order" class="marginly-field-label">' . esc_html__( 'Order number', 'marginly-profit-analytics' ) . '</label><span class="marginly-adorn"><span class="marginly-adorn-pre" aria-hidden="true">#</span><input type="number" id="marginly-exp-order" name="order_id" min="1" inputmode="numeric"></span></div>';
		echo '<div class="marginly-field"><label for="marginly-exp-desc" class="marginly-field-label">' . esc_html__( 'Notes', 'marginly-profit-analytics' ) . ' <span class="marginly-optional">' . esc_html__( 'optional', 'marginly-profit-analytics' ) . '</span></label><textarea id="marginly-exp-desc" name="description" rows="2"></textarea></div>';
		echo '<label class="marginly-callout" data-show-when-overlap hidden><input type="checkbox" name="confirmed" value="1"><span>' . esc_html__( 'This is not already counted in the shipping costs or payment fees recorded on orders.', 'marginly-profit-analytics' ) . '</span></label>';
		echo '<button type="submit" class="button button-primary button-large marginly-block">' . esc_html__( 'Add expense', 'marginly-profit-analytics' ) . '</button></form>';

		echo '<div class="marginly-card marginly-card-flush">';
		View::filter_bar( 'marginly-expenses', $f, array(), false );
		$rows  = ExpenseRepository::query( $f );
		$total = Decimal::zero();
		echo '<table class="marginly-table"><thead><tr><th>' . esc_html__( 'Date', 'marginly-profit-analytics' ) . '</th><th>' . esc_html__( 'Expense', 'marginly-profit-analytics' ) . '</th><th>' . esc_html__( 'Category', 'marginly-profit-analytics' ) . '</th><th class="num">' . esc_html__( 'Amount', 'marginly-profit-analytics' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'marginly-profit-analytics' ) . '</span></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="5" class="marginly-empty-cell">' . esc_html__( 'No expenses in this period. Add your first one with the form.', 'marginly-profit-analytics' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$total = $total->add( $r['amount'] );
			$del   = wp_nonce_url( add_query_arg( array( 'action' => 'marginly_delete_expense', 'id' => $r['id'] ), admin_url( 'admin-post.php' ) ), 'marginly_delete_expense_' . $r['id'] );
			$date  = wp_date( get_option( 'date_format' ), ( new \DateTimeImmutable( $r['expense_date'], wp_timezone() ) )->getTimestamp() );
			echo wp_kses( '<tr><td class="marginly-nowrap">' . esc_html( $date ) . '</td><td><strong>' . esc_html( $r['title'] ) . '</strong>' . ( 'order' === $r['scope'] ? '<br><small>' . esc_html( sprintf( /* translators: %d order number */ __( 'Order #%d', 'marginly-profit-analytics' ), $r['order_id'] ) ) . '</small>' : '' ) . '</td><td><span class="marginly-tag marginly-tag-' . esc_attr( $r['category_type'] ) . '">' . esc_html( $r['category'] ) . '</span></td><td class="num">' . View::money( Decimal::of( $r['amount'] ), $r['currency'] ) . '</td><td class="marginly-actions"><a href="' . esc_url( $del ) . '" class="marginly-link-danger">' . esc_html__( 'Delete', 'marginly-profit-analytics' ) . '</a></td></tr>', View::allowed_html() );
		}
		echo '</tbody>';
		if ( $rows ) {
			echo wp_kses( '<tfoot><tr><th colspan="3">' . esc_html__( 'Total', 'marginly-profit-analytics' ) . '</th><th class="num">' . View::money( $total, $f['currency'] ) . '</th><th></th></tr></tfoot>', View::allowed_html() );
		}
		echo '</table><div class="marginly-card-foot"><a class="button" href="' . esc_url( View::export_url( 'expenses', $f ) ) . '">' . esc_html__( 'Download CSV', 'marginly-profit-analytics' ) . '</a></div></div></div></div>';
	}

	public static function save_expense(): void {
		check_admin_referer( 'marginly_expense' );
		if ( ! current_user_can( Caps::EXPENSES ) ) {
			wp_die( esc_html__( 'Not allowed.', 'marginly-profit-analytics' ), 403 );
		}
		$res = ExpenseRepository::create( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised field by field in create().
		if ( is_wp_error( $res ) ) {
			self::redirect( 'marginly-expenses', $res->get_error_message(), true );
		}
		self::redirect( 'marginly-expenses', __( 'Expense added.', 'marginly-profit-analytics' ) );
	}

	public static function delete_expense(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'marginly_delete_expense_' . $id );
		if ( ! current_user_can( Caps::EXPENSES ) ) {
			wp_die( esc_html__( 'Not allowed.', 'marginly-profit-analytics' ), 403 );
		}
		ExpenseRepository::soft_delete( $id );
		self::redirect( 'marginly-expenses', __( 'Expense deleted.', 'marginly-profit-analytics' ) );
	}

	/* ---------------------------------------------------------------- Settings */

	public static function settings(): void {
		if ( ! current_user_can( Caps::SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'marginly-profit-analytics' ) );
		}
		$s   = Settings::all();
		$sym = get_woocommerce_currency_symbol();
		self::header( __( 'Settings', 'marginly-profit-analytics' ), __( 'Decide which orders count as sales, how refunds are treated, and what payment and shipping cost you.', 'marginly-profit-analytics' ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="marginly-form">';
		wp_nonce_field( 'marginly_settings' );
		echo '<input type="hidden" name="action" value="marginly_settings">';

		// Orders.
		self::section_open( __( 'Which orders count as sales', 'marginly-profit-analytics' ), __( 'Paid orders that were later refunded always stay in reports so the refund shows up. Cancelled, failed and pending orders never count.', 'marginly-profit-analytics' ) );
		echo '<fieldset class="marginly-chips"><legend class="screen-reader-text">' . esc_html__( 'Order statuses', 'marginly-profit-analytics' ) . '</legend>';
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$k = substr( $key, 3 );
			if ( in_array( $k, array( 'cancelled', 'failed', 'pending', 'checkout-draft', 'refunded' ), true ) ) {
				continue;
			}
			echo '<label class="marginly-chip"><input type="checkbox" name="eligible_statuses[]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, $s['eligible_statuses'], true ), true, false ) . '><span>' . esc_html( $label ) . '</span></label>';
		}
		echo '</fieldset>';
		self::section_close();

		// Refunds.
		self::section_open( __( 'Refunds', 'marginly-profit-analytics' ), __( 'Both options give the same all-time totals; they only change which period a refund appears in.', 'marginly-profit-analytics' ) );
		echo '<div class="marginly-field"><span class="marginly-field-label" id="marginly-rm">' . esc_html__( 'Show a refund in the period of…', 'marginly-profit-analytics' ) . '</span><div class="marginly-choices" role="radiogroup" aria-labelledby="marginly-rm">';
		self::choice( 'refund_mode', 'refund', $s['refund_mode'], __( 'The refund date', 'marginly-profit-analytics' ), __( 'Matches WooCommerce Analytics and your bank statement.', 'marginly-profit-analytics' ) );
		self::choice( 'refund_mode', 'order', $s['refund_mode'], __( 'The original order date', 'marginly-profit-analytics' ), __( 'Shows the final profit of each period’s orders.', 'marginly-profit-analytics' ) );
		echo '</div></div>';
		echo '<div class="marginly-field"><span class="marginly-field-label" id="marginly-cr">' . esc_html__( 'Take product cost back off when an item is refunded…', 'marginly-profit-analytics' ) . '</span><div class="marginly-choices" role="radiogroup" aria-labelledby="marginly-cr">';
		self::choice( 'cogs_reversal_mode', 'restocked', $s['cogs_reversal_mode'], __( 'Only if it went back into stock', 'marginly-profit-analytics' ), __( 'Recommended. Uses the “Restock refunded items” box in WooCommerce.', 'marginly-profit-analytics' ) );
		self::choice( 'cogs_reversal_mode', 'never', $s['cogs_reversal_mode'], __( 'Never', 'marginly-profit-analytics' ), __( 'Returned goods are treated as lost.', 'marginly-profit-analytics' ) );
		self::choice( 'cogs_reversal_mode', 'always', $s['cogs_reversal_mode'], __( 'Always', 'marginly-profit-analytics' ), __( 'Every refunded item is assumed resellable.', 'marginly-profit-analytics' ) );
		echo '</div></div>';
		self::section_close();

		// Cost source.
		self::section_open( __( 'Where product costs come from', 'marginly-profit-analytics' ), CostService::native_cogs_enabled() ? __( 'WooCommerce Cost of Goods is switched on in this store.', 'marginly-profit-analytics' ) : __( 'WooCommerce Cost of Goods is switched off in this store, so Marginly’s own cost field is used.', 'marginly-profit-analytics' ) );
		echo '<div class="marginly-choices" role="radiogroup" aria-label="' . esc_attr__( 'Cost source', 'marginly-profit-analytics' ) . '">';
		self::choice( 'use_native_cogs', 'auto', $s['use_native_cogs'], __( 'Use WooCommerce Cost of Goods when it is on', 'marginly-profit-analytics' ), __( 'Falls back to Marginly’s cost field for anything without a cost.', 'marginly-profit-analytics' ) );
		self::choice( 'use_native_cogs', 'never', $s['use_native_cogs'], __( 'Only use Marginly’s cost field', 'marginly-profit-analytics' ), __( 'Ignore WooCommerce Cost of Goods entirely.', 'marginly-profit-analytics' ) );
		echo '</div>';
		self::section_close();

		// Gateway fees.
		$methods = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $gid => $g ) {
			$methods[ $gid ] = $g->get_title();
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT payment_method, payment_method_title FROM %i WHERE payment_method <> ''", Schema::table( 'order_snapshots' ) ), ARRAY_A ) as $pm ) {
			$methods[ $pm['payment_method'] ] = $methods[ $pm['payment_method'] ] ?? $pm['payment_method_title'];
		}
		self::section_open( __( 'Payment gateway fees', 'marginly-profit-analytics' ), __( 'What each payment method charges you per order. Leave both amounts empty for no fee. Fees already captured on past orders stay as they were unless you re-apply rules on the Status page.', 'marginly-profit-analytics' ) );
		echo '<div class="marginly-rules">';
		echo '<div class="marginly-rules-head" aria-hidden="true"><span>' . esc_html__( 'Payment method', 'marginly-profit-analytics' ) . '</span><span>' . esc_html__( 'Fixed fee', 'marginly-profit-analytics' ) . '</span><span>' . esc_html__( 'Percentage', 'marginly-profit-analytics' ) . '</span><span>' . esc_html__( 'Charged on', 'marginly-profit-analytics' ) . '</span><span>' . esc_html__( 'Refunded by gateway', 'marginly-profit-analytics' ) . '</span></div>';
		foreach ( $methods as $gid => $title ) {
			$r  = $s['gateway_fee_rules'][ $gid ] ?? array();
			$id = 'marginly-fee-' . sanitize_html_class( $gid );
			echo '<div class="marginly-rule' . ( $r ? ' is-set' : '' ) . '"><div class="marginly-rule-name"><strong>' . esc_html( $title ) . '</strong><code>' . esc_html( $gid ) . '</code></div>';
			echo '<label class="marginly-adorn"><span class="screen-reader-text">' . esc_html__( 'Fixed fee', 'marginly-profit-analytics' ) . '</span><span class="marginly-adorn-pre" aria-hidden="true">' . esc_html( html_entity_decode( $sym ) ) . '</span><input type="text" inputmode="decimal" id="' . esc_attr( $id ) . '-fixed" name="fee[' . esc_attr( $gid ) . '][fixed]" value="' . esc_attr( self::trim0( $r['fixed'] ?? '' ) ) . '" placeholder="0"></label>';
			echo '<label class="marginly-adorn"><span class="screen-reader-text">' . esc_html__( 'Percentage', 'marginly-profit-analytics' ) . '</span><input type="text" inputmode="decimal" name="fee[' . esc_attr( $gid ) . '][rate]" value="' . esc_attr( self::trim0( $r['rate'] ?? '' ) ) . '" placeholder="0"><span class="marginly-adorn-post" aria-hidden="true">%</span></label>';
			echo '<label><span class="screen-reader-text">' . esc_html__( 'Charged on', 'marginly-profit-analytics' ) . '</span><select name="fee[' . esc_attr( $gid ) . '][base]"><option value="incl"' . selected( $r['base'] ?? 'incl', 'incl', false ) . '>' . esc_html__( 'Total incl. tax', 'marginly-profit-analytics' ) . '</option><option value="excl"' . selected( $r['base'] ?? '', 'excl', false ) . '>' . esc_html__( 'Total excl. tax', 'marginly-profit-analytics' ) . '</option></select></label>';
			echo '<label><span class="screen-reader-text">' . esc_html__( 'Refunded by gateway', 'marginly-profit-analytics' ) . '</span><select name="fee[' . esc_attr( $gid ) . '][refund]"><option value="none"' . selected( $r['refund'] ?? 'none', 'none', false ) . '>' . esc_html__( 'Never', 'marginly-profit-analytics' ) . '</option><option value="full"' . selected( $r['refund'] ?? '', 'full', false ) . '>' . esc_html__( 'On full refunds', 'marginly-profit-analytics' ) . '</option><option value="prorata"' . selected( $r['refund'] ?? '', 'prorata', false ) . '>' . esc_html__( 'In proportion', 'marginly-profit-analytics' ) . '</option></select></label></div>';
		}
		echo '</div>';
		self::section_close();

		// Shipping.
		self::section_open( __( 'Typical shipping costs', 'marginly-profit-analytics' ), __( 'What a shipment usually costs you, by shipping method. Shipping you charge customers is never assumed to equal your cost. An actual cost entered on an order always wins.', 'marginly-profit-analytics' ) );
		echo '<div class="marginly-rules marginly-rules-ship"><div class="marginly-rules-head" aria-hidden="true"><span>' . esc_html__( 'Shipping method', 'marginly-profit-analytics' ) . '</span><span>' . esc_html__( 'Per order', 'marginly-profit-analytics' ) . '</span><span>' . esc_html__( 'Plus per item', 'marginly-profit-analytics' ) . '</span></div>';
		foreach ( WC()->shipping()->get_shipping_methods() as $mid => $method ) {
			$r = $s['shipping_cost_rules'][ $mid ] ?? array();
			echo '<div class="marginly-rule' . ( $r ? ' is-set' : '' ) . '"><div class="marginly-rule-name"><strong>' . esc_html( $method->get_method_title() ) . '</strong><code>' . esc_html( $mid ) . '</code></div>';
			echo '<label class="marginly-adorn"><span class="screen-reader-text">' . esc_html__( 'Per order', 'marginly-profit-analytics' ) . '</span><span class="marginly-adorn-pre" aria-hidden="true">' . esc_html( html_entity_decode( $sym ) ) . '</span><input type="text" inputmode="decimal" name="ship[' . esc_attr( $mid ) . '][fixed]" value="' . esc_attr( self::trim0( $r['fixed'] ?? '' ) ) . '" placeholder="0"></label>';
			echo '<label class="marginly-adorn"><span class="screen-reader-text">' . esc_html__( 'Per item', 'marginly-profit-analytics' ) . '</span><span class="marginly-adorn-pre" aria-hidden="true">' . esc_html( html_entity_decode( $sym ) ) . '</span><input type="text" inputmode="decimal" name="ship[' . esc_attr( $mid ) . '][per_item]" value="' . esc_attr( self::trim0( $r['per_item'] ?? '' ) ) . '" placeholder="0"></label></div>';
		}
		echo '</div>';
		self::section_close();

		// Data.
		self::section_open( __( 'Your data', 'marginly-profit-analytics' ), __( 'Deactivating Marginly never deletes anything. WooCommerce orders and products are never touched.', 'marginly-profit-analytics' ), 'is-danger' );
		echo '<label class="marginly-switch"><input type="checkbox" name="remove_data_on_uninstall" value="1"' . checked( $s['remove_data_on_uninstall'], true, false ) . '><span class="marginly-switch-track" aria-hidden="true"></span><span><strong>' . esc_html__( 'Delete all Marginly data when the plugin is deleted', 'marginly-profit-analytics' ) . '</strong><small>' . esc_html__( 'Removes costs, cost history, expenses and reports. This cannot be undone.', 'marginly-profit-analytics' ) . '</small></span></label>';
		self::section_close();

		echo '<div class="marginly-savebar"><span>' . esc_html__( 'Saving re-analyses your orders in the background.', 'marginly-profit-analytics' ) . '</span><button type="submit" class="button button-primary button-large">' . esc_html__( 'Save settings', 'marginly-profit-analytics' ) . '</button></div>';
		echo '</form></div>';
	}

	private static function section_open( string $title, string $help = '', string $extra = '' ): void {
		echo '<section class="marginly-section ' . esc_attr( $extra ) . '"><div class="marginly-section-intro"><h2>' . esc_html( $title ) . '</h2>' . ( $help ? '<p>' . esc_html( $help ) . '</p>' : '' ) . '</div><div class="marginly-section-body">';
	}

	private static function section_close(): void {
		echo '</div></section>';
	}

	private static function choice( string $name, string $value, string $current, string $title, string $help ): void {
		echo '<label class="marginly-choice"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( $current, $value, false ) . '><span><strong>' . esc_html( $title ) . '</strong><small>' . esc_html( $help ) . '</small></span></label>';
	}

	private static function trim0( $v ): string {
		$v = (string) $v;
		return false !== strpos( $v, '.' ) ? rtrim( rtrim( $v, '0' ), '.' ) : $v;
	}

	public static function save_settings(): void {
		check_admin_referer( 'marginly_settings' );
		if ( ! current_user_can( Caps::SETTINGS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'marginly-profit-analytics' ), 403 );
		}
		$valid_status = array_map( static fn( $k ) => substr( $k, 3 ), array_keys( wc_get_order_statuses() ) );
		$statuses     = isset( $_POST['eligible_statuses'] ) ? array_values( array_intersect( array_map( 'sanitize_key', wp_unslash( (array) $_POST['eligible_statuses'] ) ), $valid_status ) ) : array();
		$num          = static function ( $v ) {
			$v = wc_format_decimal( wc_clean( $v ) );
			return ( '' !== $v && is_numeric( $v ) && ! Decimal::of( $v )->is_negative() ) ? (string) Decimal::of( $v ) : '';
		};
		$fees = array();
		foreach ( (array) ( $_POST['fee'] ?? array() ) as $gid => $r ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$r     = wp_unslash( (array) $r );
			$fixed = $num( $r['fixed'] ?? '' );
			$rate  = $num( $r['rate'] ?? '' );
			if ( '' === $fixed && '' === $rate ) {
				continue;
			}
			$fees[ sanitize_text_field( $gid ) ] = array(
				'fixed'  => '' === $fixed ? '0' : $fixed,
				'rate'   => '' === $rate ? '0' : $rate,
				'base'   => 'excl' === ( $r['base'] ?? '' ) ? 'excl' : 'incl',
				'refund' => in_array( $r['refund'] ?? '', array( 'full', 'prorata' ), true ) ? $r['refund'] : 'none',
			);
		}
		$ships = array();
		foreach ( (array) ( $_POST['ship'] ?? array() ) as $mid => $r ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$r     = wp_unslash( (array) $r );
			$fixed = $num( $r['fixed'] ?? '' );
			$item  = $num( $r['per_item'] ?? '' );
			if ( '' === $fixed && '' === $item ) {
				continue;
			}
			$ships[ sanitize_key( $mid ) ] = array(
				'fixed'    => '' === $fixed ? '0' : $fixed,
				'per_item' => '' === $item ? '0' : $item,
			);
		}
		Settings::update(
			array(
				'eligible_statuses'        => $statuses,
				'refund_mode'              => ( isset( $_POST['refund_mode'] ) && 'order' === $_POST['refund_mode'] ) ? 'order' : 'refund',
				'cogs_reversal_mode'       => isset( $_POST['cogs_reversal_mode'] ) && in_array( $_POST['cogs_reversal_mode'], array( 'restocked', 'never', 'always' ), true ) ? sanitize_key( $_POST['cogs_reversal_mode'] ) : 'restocked',
				'use_native_cogs'          => ( isset( $_POST['use_native_cogs'] ) && 'never' === $_POST['use_native_cogs'] ) ? 'never' : 'auto',
				'gateway_fee_rules'        => $fees,
				'shipping_cost_rules'      => $ships,
				'remove_data_on_uninstall' => ! empty( $_POST['remove_data_on_uninstall'] ),
			)
		);
		Jobs::start( false );
		self::redirect( 'marginly-settings', __( 'Settings saved. Orders are being re-analysed in the background.', 'marginly-profit-analytics' ) );
	}

	/* ---------------------------------------------------------------- Status */

	public static function status(): void {
		if ( ! current_user_can( Caps::VIEW ) ) {
			wp_die( esc_html__( 'Not allowed.', 'marginly-profit-analytics' ) );
		}
		global $wpdb;
		self::header( __( 'Status', 'marginly-profit-analytics' ), __( 'Health of the background analysis, and tools to rebuild it.', 'marginly-profit-analytics' ) );
		$st   = Jobs::state();
		$hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$to   = Schema::table( 'order_snapshots' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) total, SUM(is_eligible) eligible, SUM(cost_completeness <> 'complete' AND is_eligible = 1) incomplete, SUM(has_estimated AND is_eligible = 1) estimated FROM %i", $to ), ARRAY_A );
		$errors_count = function_exists( 'as_get_scheduled_actions' ) ? count( as_get_scheduled_actions( array( 'group' => 'marginly', 'status' => \ActionScheduler_Store::STATUS_FAILED, 'per_page' => 100 ), 'ids' ) ) : 0;
		$pending      = function_exists( 'as_get_scheduled_actions' ) ? count( as_get_scheduled_actions( array( 'group' => 'marginly', 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 500 ), 'ids' ) ) : 0;
		// phpcs:enable
		$rows = array(
			__( 'Plugin version', 'marginly-profit-analytics' )            => MARGINLY_VERSION . ' (DB ' . get_option( 'marginly_db_version' ) . ', calc ' . MARGINLY_CALC_VERSION . ')',
			__( 'WordPress / WooCommerce / PHP', 'marginly-profit-analytics' ) => get_bloginfo( 'version' ) . ' / ' . WC()->version . ' / ' . PHP_VERSION,
			__( 'Order storage', 'marginly-profit-analytics' )             => $hpos ? __( 'High-Performance Order Storage', 'marginly-profit-analytics' ) : __( 'Legacy (posts)', 'marginly-profit-analytics' ),
			__( 'Native COGS', 'marginly-profit-analytics' )               => CostService::native_cogs_enabled() ? __( 'enabled', 'marginly-profit-analytics' ) : __( 'disabled', 'marginly-profit-analytics' ),
			__( 'Decimal backend', 'marginly-profit-analytics' )           => function_exists( 'bcadd' ) ? 'bcmath' : __( '64-bit integer', 'marginly-profit-analytics' ),
			__( 'Store timezone / currency', 'marginly-profit-analytics' ) => wp_timezone_string() . ' / ' . get_woocommerce_currency(),
			__( 'Orders analysed', 'marginly-profit-analytics' )           => sprintf( '%d (%d eligible, %d with missing costs, %d with estimates)', $counts['total'], $counts['eligible'], $counts['incomplete'], $counts['estimated'] ),
			__( 'Historical analysis', 'marginly-profit-analytics' )       => sprintf( '%s: %d/%d processed, %d errors', $st['status'], $st['processed'], $st['total'], $st['errors'] ),
			__( 'Background jobs (pending / failed)', 'marginly-profit-analytics' ) => $pending . ' / ' . $errors_count,
		);
		echo '<div class="marginly-card marginly-card-flush"><table class="marginly-table marginly-status-table"><tbody>';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th scope="row">' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( current_user_can( Caps::SETTINGS ) ) {
			echo '<div class="marginly-card" style="margin-top:16px"><h2>' . esc_html__( 'Tools', 'marginly-profit-analytics' ) . '</h2><p class="marginly-help">' . esc_html__( 'Use these if figures look out of date, for example after importing orders with another tool.', 'marginly-profit-analytics' ) . '</p><p class="marginly-tools">';
			foreach ( array(
				'import'  => __( 'Analyse new/changed orders', 'marginly-profit-analytics' ),
				'rebuild' => __( 'Rebuild all analytics', 'marginly-profit-analytics' ),
				'reapply' => __( 'Re-apply fee & shipping rules to all orders', 'marginly-profit-analytics' ),
				'step'    => __( 'Process next batch now', 'marginly-profit-analytics' ),
			) as $a => $label ) {
				echo '<a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'marginly_job', 'job' => $a ), admin_url( 'admin-post.php' ) ), 'marginly_job' ) ) . '">' . esc_html( $label ) . '</a> ';
			}
			echo '</p></div>';
		}
		echo '</div>';
	}

	public static function job_action(): void {
		check_admin_referer( 'marginly_job' );
		if ( ! current_user_can( Caps::SETTINGS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'marginly-profit-analytics' ), 403 );
		}
		$job = isset( $_GET['job'] ) ? sanitize_key( $_GET['job'] ) : '';
		switch ( $job ) {
			case 'import':
				Jobs::start( false );
				$msg = __( 'Analysis started in the background.', 'marginly-profit-analytics' );
				break;
			case 'rebuild':
				Jobs::start( true );
				$msg = __( 'Full rebuild started in the background.', 'marginly-profit-analytics' );
				break;
			case 'reapply':
				$ids = wc_get_orders( array( 'type' => 'shop_order', 'limit' => -1, 'return' => 'ids', 'status' => array_keys( wc_get_order_statuses() ) ) );
				foreach ( $ids as $id ) {
					Snapshotter::sync( (int) $id, true, true );
				}
				\Marginly\Support\Audit::log( 'fee_rules_reapplied', 'orders', 0, null, array( 'orders' => count( $ids ) ) );
				/* translators: %d orders */
				$msg = sprintf( __( 'Rules re-applied to %d orders.', 'marginly-profit-analytics' ), count( $ids ) );
				break;
			case 'step':
				Jobs::run_batch();
				$msg = __( 'Batch processed.', 'marginly-profit-analytics' );
				break;
			default:
				$msg = __( 'Unknown action.', 'marginly-profit-analytics' );
		}
		self::redirect( 'marginly-status', $msg );
	}
}
