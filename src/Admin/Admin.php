<?php
/**
 * Admin menus and screens.
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Admin;

use WhyviruProfitLedger\Costs\CostService;
use WhyviruProfitLedger\Database\Schema;
use WhyviruProfitLedger\Expenses\ExpenseRepository;
use WhyviruProfitLedger\Finance\Decimal;
use WhyviruProfitLedger\Jobs\Jobs;
use WhyviruProfitLedger\Orders\Snapshotter;
use WhyviruProfitLedger\Reports\ReportService;
use WhyviruProfitLedger\Security\Capabilities as Caps;
use WhyviruProfitLedger\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class Admin {

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_wvpl_export', array( Export::class, 'handle' ) );
		add_action( 'admin_post_wvpl_save_costs', array( __CLASS__, 'save_costs' ) );
		add_action( 'admin_post_wvpl_expense', array( __CLASS__, 'save_expense' ) );
		add_action( 'admin_post_wvpl_delete_expense', array( __CLASS__, 'delete_expense' ) );
		add_action( 'admin_post_wvpl_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_wvpl_order_costs', array( __CLASS__, 'save_order_costs' ) );
		add_action( 'admin_post_wvpl_job', array( __CLASS__, 'job_action' ) );
	}

	public static function menu(): void {
		add_menu_page( __( 'Profit', 'whyviru-profit-ledger' ), __( 'Profit', 'whyviru-profit-ledger' ), Caps::VIEW, 'wvpl', array( __CLASS__, 'dashboard' ), 'dashicons-chart-area', 56 );
		add_submenu_page( 'wvpl', __( 'Profit dashboard', 'whyviru-profit-ledger' ), __( 'Dashboard', 'whyviru-profit-ledger' ), Caps::VIEW, 'wvpl', array( __CLASS__, 'dashboard' ) );
		add_submenu_page( 'wvpl', __( 'Order profitability', 'whyviru-profit-ledger' ), __( 'Orders', 'whyviru-profit-ledger' ), Caps::VIEW, 'wvpl-orders', array( __CLASS__, 'orders' ) );
		add_submenu_page( 'wvpl', __( 'Product profitability', 'whyviru-profit-ledger' ), __( 'Products', 'whyviru-profit-ledger' ), Caps::VIEW, 'wvpl-products', array( __CLASS__, 'products' ) );
		add_submenu_page( 'wvpl', __( 'Product costs', 'whyviru-profit-ledger' ), __( 'Costs', 'whyviru-profit-ledger' ), Caps::COSTS, 'wvpl-costs', array( __CLASS__, 'costs' ) );
		add_submenu_page( 'wvpl', __( 'Expenses', 'whyviru-profit-ledger' ), __( 'Expenses', 'whyviru-profit-ledger' ), Caps::EXPENSES, 'wvpl-expenses', array( __CLASS__, 'expenses' ) );
		add_submenu_page( 'wvpl', __( 'Settings', 'whyviru-profit-ledger' ), __( 'Settings', 'whyviru-profit-ledger' ), Caps::SETTINGS, 'wvpl-settings', array( __CLASS__, 'settings' ) );
		add_submenu_page( 'wvpl', __( 'Status', 'whyviru-profit-ledger' ), __( 'Status', 'whyviru-profit-ledger' ), Caps::VIEW, 'wvpl-status', array( __CLASS__, 'status' ) );
	}

	public static function assets( $hook ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
		if ( 0 !== strpos( $page, 'wvpl' ) ) {
			return;
		}
		wp_enqueue_style( 'wvpl-admin', WVPL_URL . 'assets/admin.css', array(), WVPL_VERSION );
		wp_style_add_data( 'wvpl-admin', 'rtl', 'replace' );
		wp_enqueue_script( 'wvpl-chart', WVPL_URL . 'assets/vendor/chart.umd.js', array(), '4.6.3', true );
		wp_enqueue_script( 'wvpl-admin', WVPL_URL . 'assets/admin.js', array( 'wvpl-chart' ), WVPL_VERSION, true );
	}

	private static function header( string $title, string $subtitle = '' ): void {
		echo '<div class="wrap wvpl-app"><header class="wvpl-page-head"><h1>' . esc_html( $title ) . '</h1>' . ( $subtitle ? '<p>' . esc_html( $subtitle ) . '</p>' : '' ) . '</header><hr class="wp-header-end">';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['wvpl_msg'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$msg = sanitize_text_field( wp_unslash( $_GET['wvpl_msg'] ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$type = isset( $_GET['wvpl_err'] ) ? 'error' : 'success';
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
		$st = Jobs::state();
		if ( 'running' === $st['status'] ) {
			/* translators: 1: processed, 2: total */
			echo '<div class="notice notice-info"><p>' . esc_html( sprintf( __( 'Analysing historical orders: %1$d of %2$d processed. Figures may be incomplete until this finishes.', 'whyviru-profit-ledger' ), $st['processed'], $st['total'] ) ) . '</p></div>';
		}
	}

	private static function redirect( string $page, string $msg, bool $error = false, array $args = array() ): void {
		$args = array_merge( array( 'page' => $page, 'wvpl_msg' => rawurlencode( $msg ) ), $args );
		if ( $error ) {
			$args['wvpl_err'] = 1;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ---------------------------------------------------------------- Dashboard */

	public static function dashboard(): void {
		DashboardPage::render();
	}

	private static function product_mini_table( string $title, array $rows, string $cur, string $empty = '' ): void {
		echo '<div class="wvpl-card"><h2>' . esc_html( $title ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html( $empty ?: __( 'No data.', 'whyviru-profit-ledger' ) ) . '</p></div>';
			return;
		}
		echo '<table class="wvpl-table"><thead><tr><th>' . esc_html__( 'Product', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Qty', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Gross profit', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Margin', 'whyviru-profit-ledger' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo wp_kses( '<tr><td>' . esc_html( $r['product_name'] ) . ( $r['missing_lines'] ? ' <span class="wvpl-badge wvpl-badge-warn">' . esc_html__( 'cost missing', 'whyviru-profit-ledger' ) . '</span>' : '' ) . '</td><td class="num">' . esc_html( wc_stock_amount( $r['qty'] ) ) . '</td><td class="num">' . View::money( $r['m']['gross_profit'], $cur ) . '</td><td class="num">' . View::pct( $r['m']['gross_margin_pct'] ) . '</td></tr>', View::allowed_html() );
		}
		echo '</tbody></table></div>';
	}

	/* ---------------------------------------------------------------- Orders */

	public static function orders(): void {
		if ( ! current_user_can( Caps::VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to view profit reports.', 'whyviru-profit-ledger' ) );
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

		self::header( __( 'Order profitability', 'whyviru-profit-ledger' ), __( 'Profit on every order after product cost, payment fees and shipping. Open an order to see how it was calculated.', 'whyviru-profit-ledger' ) );
		View::filter_bar( 'wvpl-orders', $f );
		echo '<form method="get" class="wvpl-toolbar"><input type="hidden" name="page" value="wvpl-orders">';
		foreach ( array( 'range', 'after', 'before', 'currency' ) as $k ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( 'range' === $k ? $f['preset'] : $f[ $k ] ) . '">';
		}
		echo '<input type="search" name="s" value="' . esc_attr( $f['search'] ) . '" placeholder="' . esc_attr__( 'Order number', 'whyviru-profit-ledger' ) . '"> <select name="completeness"><option value="">' . esc_html__( 'All cost states', 'whyviru-profit-ledger' ) . '</option>';
		foreach ( array( 'complete' => __( 'Complete costs', 'whyviru-profit-ledger' ), 'partial' => __( 'Partially missing', 'whyviru-profit-ledger' ), 'none' => __( 'All costs missing', 'whyviru-profit-ledger' ) ) as $k => $v ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['completeness'], $k, false ) . '>' . esc_html( $v ) . '</option>';
		}
		echo '</select> <select name="orderby">';
		foreach ( array( 'date' => __( 'Newest', 'whyviru-profit-ledger' ), 'contribution' => __( 'Contribution', 'whyviru-profit-ledger' ), 'revenue' => __( 'Revenue', 'whyviru-profit-ledger' ) ) as $k => $v ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['orderby'], $k, false ) . '>' . esc_html( $v ) . '</option>';
		}
		echo '</select> <select name="order_dir"><option value="desc"' . selected( $f['order'], 'desc', false ) . '>↓</option><option value="asc"' . selected( $f['order'], 'asc', false ) . '>↑</option></select> ';
		submit_button( __( 'Search', 'whyviru-profit-ledger' ), 'secondary', '', false );
		echo ' <a class="button" href="' . esc_url( View::export_url( 'orders', $f ) ) . '">' . esc_html__( 'Export CSV', 'whyviru-profit-ledger' ) . '</a></form>';

		$cols = array( __( 'Order', 'whyviru-profit-ledger' ), __( 'Date', 'whyviru-profit-ledger' ), __( 'Status', 'whyviru-profit-ledger' ), __( 'Revenue', 'whyviru-profit-ledger' ), __( 'Discounts', 'whyviru-profit-ledger' ), __( 'Refunds', 'whyviru-profit-ledger' ), __( 'Product cost', 'whyviru-profit-ledger' ), __( 'Shipping income', 'whyviru-profit-ledger' ), __( 'Shipping cost', 'whyviru-profit-ledger' ), __( 'Gateway fee', 'whyviru-profit-ledger' ), __( 'Contribution', 'whyviru-profit-ledger' ), __( 'Margin', 'whyviru-profit-ledger' ), __( 'Costs', 'whyviru-profit-ledger' ) );
		echo '<table class="wvpl-table"><thead><tr>';
		foreach ( $cols as $i => $c ) {
			echo '<th' . ( $i > 2 && $i < 12 ? ' class="num"' : '' ) . '>' . esc_html( $c ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $res['rows'] ) {
			echo '<tr><td colspan="13">' . esc_html__( 'No orders match these filters.', 'whyviru-profit-ledger' ) . '</td></tr>';
		}
		foreach ( $res['rows'] as $r ) {
			$mm   = $r['m'];
			$link = add_query_arg( array( 'page' => 'wvpl-orders', 'order' => $r['order_id'] ), admin_url( 'admin.php' ) );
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
		echo '<p class="description">' . esc_html( sprintf( _n( '%d order', '%d orders', $res['total'], 'whyviru-profit-ledger' ), $res['total'] ) ) . '. ' . esc_html__( 'Per-order figures include all refunds on that order regardless of the refund date setting.', 'whyviru-profit-ledger' ) . '</p></div>';
	}

	public static function source_badge( string $source ): string {
		if ( 'estimated' === $source ) {
			return ' <span class="wvpl-badge" title="' . esc_attr__( 'Estimated from your rules', 'whyviru-profit-ledger' ) . '">' . esc_html__( 'est.', 'whyviru-profit-ledger' ) . '</span>';
		}
		if ( 'actual' === $source ) {
			return ' <span class="wvpl-badge wvpl-badge-ok">' . esc_html__( 'actual', 'whyviru-profit-ledger' ) . '</span>';
		}
		return ' <span class="wvpl-badge wvpl-badge-muted" title="' . esc_attr__( 'No rule or actual amount', 'whyviru-profit-ledger' ) . '">' . esc_html__( 'none', 'whyviru-profit-ledger' ) . '</span>';
	}

	public static function completeness_badge( string $state, int $missing ): string {
		if ( 'complete' === $state ) {
			return '<span class="wvpl-badge wvpl-badge-ok">' . esc_html__( 'Complete', 'whyviru-profit-ledger' ) . '</span>';
		}
		/* translators: %d items */
		return '<span class="wvpl-badge wvpl-badge-warn">' . esc_html( sprintf( _n( '%d missing', '%d missing', $missing, 'whyviru-profit-ledger' ), $missing ) ) . '</span>';
	}

	private static function order_detail( int $order_id ): void {
		global $wpdb;
		$order = wc_get_order( $order_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$snap = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', Schema::table( 'order_snapshots' ), $order_id ), ARRAY_A );
		self::header( sprintf( /* translators: %s order number */ __( 'Profit for order #%s', 'whyviru-profit-ledger' ), $order ? $order->get_order_number() : $order_id ) );
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=wvpl-orders' ) ) . '">← ' . esc_html__( 'All orders', 'whyviru-profit-ledger' ) . '</a>';
		if ( $order ) {
			echo ' · <a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open in WooCommerce', 'whyviru-profit-ledger' ) . '</a>';
		}
		echo '</p>';
		if ( ! $snap || ! $order ) {
			echo '<p>' . esc_html__( 'This order has not been analysed yet.', 'whyviru-profit-ledger' ) . '</p></div>';
			return;
		}
		$cur = $snap['currency'];
		$m   = ReportService::order_metrics( $snap );
		echo '<div class="wvpl-charts"><div class="wvpl-card"><h2>' . esc_html__( 'Summary', 'whyviru-profit-ledger' ) . '</h2><table class="wvpl-table"><tbody>';
		$rows = array(
			array( __( 'Gross product sales', 'whyviru-profit-ledger' ), $m['gross_product_sales'] ),
			array( __( 'Discounts', 'whyviru-profit-ledger' ), $m['discounts']->neg() ),
			array( __( 'Product refunds', 'whyviru-profit-ledger' ), $m['product_refunds']->neg() ),
			array( __( 'Net product sales', 'whyviru-profit-ledger' ), $m['net_product_sales'] ),
			array( __( 'Shipping income (net of refunds)', 'whyviru-profit-ledger' ), $m['net_shipping_income'] ),
			array( __( 'Other income (fees)', 'whyviru-profit-ledger' ), $m['other_income'] ),
			array( __( 'Net revenue', 'whyviru-profit-ledger' ), $m['net_revenue'] ),
			array( __( 'Cost of goods sold (after reversals)', 'whyviru-profit-ledger' ), $m['cogs']->neg() ),
			array( __( 'Gross profit', 'whyviru-profit-ledger' ), $m['gross_profit'] ),
			array( __( 'Payment gateway fee', 'whyviru-profit-ledger' ) . self::source_badge( $snap['gateway_fee_source'] ), $m['gateway_fees']->neg() ),
			array( __( 'Shipping cost', 'whyviru-profit-ledger' ) . self::source_badge( $snap['shipping_cost_source'] ), $m['shipping_costs']->neg() ),
			array( __( 'Order-linked expenses', 'whyviru-profit-ledger' ), $m['order_expenses']->neg() ),
			array( '<strong>' . esc_html__( 'Contribution profit', 'whyviru-profit-ledger' ) . '</strong>', $m['contribution_profit'] ),
		);
		foreach ( $rows as $r ) {
			echo wp_kses( '<tr><td>' . wp_kses_post( $r[0] ) . '</td><td class="num">' . View::money( $r[1], $cur ) . '</td></tr>', View::allowed_html() );
		}
		echo wp_kses( '<tr><td>' . esc_html__( 'Contribution margin', 'whyviru-profit-ledger' ) . '</td><td class="num">' . View::pct( $m['contribution_margin_pct'], 2 ) . '</td></tr>', View::allowed_html() );
		echo wp_kses( '<tr><td>' . esc_html__( 'Tax collected (not revenue)', 'whyviru-profit-ledger' ) . '</td><td class="num">' . View::money( Decimal::of( $snap['tax_collected'] ), $cur ) . '</td></tr>', View::allowed_html() );
		echo '</tbody></table>';
		if ( $snap['flags'] ) {
			echo '<p class="description">' . esc_html__( 'Flags:', 'whyviru-profit-ledger' ) . ' ' . esc_html( $snap['flags'] ) . '</p>';
		}
		echo '</div>';

		// Editable actual costs.
		if ( current_user_can( Caps::COSTS ) ) {
			echo '<div class="wvpl-card"><h2>' . esc_html__( 'Actual costs for this order', 'whyviru-profit-ledger' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wvpl-form">';
			wp_nonce_field( 'wvpl_order_costs_' . $order_id );
			echo '<input type="hidden" name="action" value="wvpl_order_costs"><input type="hidden" name="order_id" value="' . esc_attr( $order_id ) . '">';
			$sym = html_entity_decode( get_woocommerce_currency_symbol( $order->get_currency() ) );
			echo '<p class="wvpl-help">' . esc_html__( 'Replace the estimates with the amounts on your payment and courier statements. Leave a field empty to keep using the estimate.', 'whyviru-profit-ledger' ) . '</p>';
			echo '<div class="wvpl-field"><label class="wvpl-field-label" for="wvpl-od-fee">' . esc_html__( 'Payment gateway fee', 'whyviru-profit-ledger' ) . '</label><span class="wvpl-adorn"><span class="wvpl-adorn-pre" aria-hidden="true">' . esc_html( $sym ) . '</span><input type="text" inputmode="decimal" id="wvpl-od-fee" name="fee" value="' . esc_attr( $order->get_meta( Snapshotter::META_FEE_ACTUAL ) ) . '" placeholder="' . esc_attr( Decimal::of( $snap['gateway_fee'] )->round( 2 ) ) . '"></span></div>';
			echo '<div class="wvpl-field"><label class="wvpl-field-label" for="wvpl-od-ship">' . esc_html__( 'Shipping cost', 'whyviru-profit-ledger' ) . '</label><span class="wvpl-adorn"><span class="wvpl-adorn-pre" aria-hidden="true">' . esc_html( $sym ) . '</span><input type="text" inputmode="decimal" id="wvpl-od-ship" name="ship" value="' . esc_attr( $order->get_meta( Snapshotter::META_SHIP_ACTUAL ) ) . '" placeholder="' . esc_attr( Decimal::of( $snap['shipping_cost'] )->round( 2 ) ) . '"></span></div>';
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Save and recalculate', 'whyviru-profit-ledger' ) . '</button>';
			echo '</form></div>';
		}
		echo '</div>';

		// Items.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d', Schema::table( 'order_item_snapshots' ), $order_id ), ARRAY_A );
		echo '<h2>' . esc_html__( 'Line items', 'whyviru-profit-ledger' ) . '</h2><table class="wvpl-table"><thead><tr><th>' . esc_html__( 'Product', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Qty', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Before discount', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'After discount', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Refunded qty / amount', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Unit cost', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'COGS', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Cost reversed qty', 'whyviru-profit-ledger' ) . '</th><th>' . esc_html__( 'Cost source', 'whyviru-profit-ledger' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $it ) {
			echo wp_kses( '<tr><td>' . esc_html( $it['product_name'] ) . ( $it['sku'] ? ' <code>' . esc_html( $it['sku'] ) . '</code>' : '' ) . '</td><td class="num">' . esc_html( wc_stock_amount( $it['qty'] ) ) . '</td><td class="num">' . View::money( Decimal::of( $it['line_subtotal'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $it['line_total'] ), $cur ) . '</td><td class="num">' . esc_html( wc_stock_amount( $it['refunded_qty'] ) ) . ' / ' . View::money( Decimal::of( $it['refunded_amount'] ), $cur ) . '</td><td class="num">' . ( null === $it['unit_cost'] ? '<span class="wvpl-badge wvpl-badge-warn">' . esc_html__( 'missing', 'whyviru-profit-ledger' ) . '</span>' : View::money( Decimal::of( $it['unit_cost'] ), $cur ) ) . '</td><td class="num">' . ( null === $it['cogs_total'] ? esc_html__( 'missing', 'whyviru-profit-ledger' ) : View::money( Decimal::of( $it['cogs_total'] ), $cur ) ) . '</td><td class="num">' . esc_html( wc_stock_amount( $it['reversible_qty'] ) ) . '</td><td>' . esc_html( $it['cost_state'] . ( $it['cost_source'] ? ' · ' . $it['cost_source'] : '' ) ) . '</td></tr>', View::allowed_html() );
		}
		echo '</tbody></table>';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$refunds = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY refund_date_gmt', Schema::table( 'refund_snapshots' ), $order_id ), ARRAY_A );
		if ( $refunds ) {
			echo '<h2>' . esc_html__( 'Refunds', 'whyviru-profit-ledger' ) . '</h2><table class="wvpl-table"><thead><tr><th>' . esc_html__( 'Date', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Amount (incl. tax)', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Products', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Amount-only (ex tax)', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Shipping', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Tax', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'COGS reversed', 'whyviru-profit-ledger' ) . '</th></tr></thead><tbody>';
			foreach ( $refunds as $rf ) {
				echo wp_kses( '<tr><td>' . esc_html( $rf['refund_date_local'] ) . '</td><td class="num">' . View::money( Decimal::of( $rf['amount_gross'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $rf['product_amount'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $rf['manual_amount_net'] ), $cur ) . ( $rf['estimated_tax_split'] ? ' <span class="wvpl-badge">' . esc_html__( 'est. tax split', 'whyviru-profit-ledger' ) . '</span>' : '' ) . '</td><td class="num">' . View::money( Decimal::of( $rf['shipping_amount'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $rf['tax_amount'] ), $cur ) . '</td><td class="num">' . View::money( Decimal::of( $rf['cogs_reversed'] ), $cur ) . '</td></tr>', View::allowed_html() );
			}
			echo '</tbody></table><p class="description">' . esc_html__( 'COGS is only reversed for quantities WooCommerce restocked (setting: COGS reversal mode).', 'whyviru-profit-ledger' ) . '</p>';
		}
		echo '</div>';
	}

	public static function save_order_costs(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		check_admin_referer( 'wvpl_order_costs_' . $order_id );
		if ( ! current_user_can( Caps::COSTS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'whyviru-profit-ledger' ), 403 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			self::redirect( 'wvpl-orders', __( 'Order not found.', 'whyviru-profit-ledger' ), true );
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
				self::redirect( 'wvpl-orders', __( 'Amounts must be zero or positive numbers.', 'whyviru-profit-ledger' ), true, array( 'order' => $order_id ) );
			}
			$order->update_meta_data( $key, (string) Decimal::of( $v ) );
		}
		$order->save();
		\WhyviruProfitLedger\Support\Audit::log( 'order_costs_changed', 'order', $order_id, $before, array( $order->get_meta( Snapshotter::META_FEE_ACTUAL ), $order->get_meta( Snapshotter::META_SHIP_ACTUAL ) ) );
		Snapshotter::sync( $order_id, true );
		self::redirect( 'wvpl-orders', __( 'Saved. Profit recalculated.', 'whyviru-profit-ledger' ), false, array( 'order' => $order_id ) );
	}

	/* ---------------------------------------------------------------- Products */

	public static function products(): void {
		if ( ! current_user_can( Caps::VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to view profit reports.', 'whyviru-profit-ledger' ) );
		}
		$f = View::filters();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab          = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'profit';
		$f['group']   = isset( $_GET['group'] ) && 'product' === $_GET['group'] ? 'product' : 'variation';
		$f['orderby'] = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'profit';
		$f['loss_only'] = ! empty( $_GET['loss_only'] );
		// phpcs:enable
		$cur = $f['currency'];
		self::header( __( 'Product profitability', 'whyviru-profit-ledger' ), __( 'Which products make money and which lose it, after discounts, refunds and product cost.', 'whyviru-profit-ledger' ) );
		$base = array( 'page' => 'wvpl-products', 'range' => $f['preset'], 'after' => $f['after'], 'before' => $f['before'], 'currency' => $cur );
		echo '<nav class="nav-tab-wrapper"><a class="nav-tab ' . ( 'profit' === $tab ? 'nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( $base + array( 'tab' => 'profit' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Profitability', 'whyviru-profit-ledger' ) . '</a><a class="nav-tab ' . ( 'missing' === $tab ? 'nav-tab-active' : '' ) . '" href="' . esc_url( add_query_arg( $base + array( 'tab' => 'missing' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Missing costs', 'whyviru-profit-ledger' ) . '</a></nav>';
		View::filter_bar( 'wvpl-products', $f, array( 'tab' => $tab ) );

		if ( 'missing' === $tab ) {
			$rows = ReportService::missing_costs( $f );
			echo '<p>' . esc_html__( 'Products sold in this period without a known cost at the time of the order. Add the cost on the Costs page; past orders keep their missing state unless you run a historical backfill.', 'whyviru-profit-ledger' ) . '</p>';
			echo '<table class="wvpl-table"><thead><tr><th>' . esc_html__( 'Product', 'whyviru-profit-ledger' ) . '</th><th>SKU</th><th class="num">' . esc_html__( 'Orders', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Qty', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Revenue without cost', 'whyviru-profit-ledger' ) . '</th><th></th></tr></thead><tbody>';
			if ( ! $rows ) {
				echo '<tr><td colspan="6">' . esc_html__( 'No missing costs in this period.', 'whyviru-profit-ledger' ) . '</td></tr>';
			}
			foreach ( $rows as $r ) {
				$pid = (int) ( $r['variation_id'] ?: $r['product_id'] );
				echo wp_kses( '<tr><td>' . esc_html( $r['product_name'] ) . '</td><td>' . esc_html( $r['sku'] ) . '</td><td class="num">' . esc_html( $r['orders'] ) . '</td><td class="num">' . esc_html( wc_stock_amount( $r['qty'] ) ) . '</td><td class="num">' . View::money( Decimal::of( $r['revenue'] ), $cur ) . '</td><td><a href="' . esc_url( add_query_arg( array( 'page' => 'wvpl-costs', 's' => $r['sku'] ?: $r['product_name'] ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Set cost', 'whyviru-profit-ledger' ) . '</a> (#' . esc_html( $pid ) . ')</td></tr>', View::allowed_html() );
			}
			echo '</tbody></table></div>';
			return;
		}

		$rows = ReportService::products( $f );
		echo '<form method="get" class="wvpl-toolbar">';
		foreach ( $base as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		echo '<select name="group"><option value="variation"' . selected( $f['group'], 'variation', false ) . '>' . esc_html__( 'Products and variations', 'whyviru-profit-ledger' ) . '</option><option value="product"' . selected( $f['group'], 'product', false ) . '>' . esc_html__( 'Parent products only', 'whyviru-profit-ledger' ) . '</option></select> <select name="orderby">';
		foreach ( array( 'profit' => __( 'Most profitable', 'whyviru-profit-ledger' ), 'loss' => __( 'Least profitable', 'whyviru-profit-ledger' ), 'revenue' => __( 'Revenue', 'whyviru-profit-ledger' ), 'qty' => __( 'Quantity', 'whyviru-profit-ledger' ) ) as $k => $v ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['orderby'], $k, false ) . '>' . esc_html( $v ) . '</option>';
		}
		echo '</select> <label><input type="checkbox" name="loss_only" value="1"' . checked( $f['loss_only'], true, false ) . '> ' . esc_html__( 'Loss-making only', 'whyviru-profit-ledger' ) . '</label> ';
		submit_button( __( 'Apply', 'whyviru-profit-ledger' ), 'secondary', '', false );
		echo ' <a class="button" href="' . esc_url( View::export_url( 'products', $f ) ) . '">' . esc_html__( 'Export CSV', 'whyviru-profit-ledger' ) . '</a></form>';
		echo '<table class="wvpl-table"><thead><tr><th>' . esc_html__( 'Product', 'whyviru-profit-ledger' ) . '</th><th>SKU</th><th class="num">' . esc_html__( 'Qty sold', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Refunded qty', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Discounts', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Net sales', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'COGS', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Gross profit', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Margin', 'whyviru-profit-ledger' ) . '</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="9">' . esc_html__( 'No products sold in this period.', 'whyviru-profit-ledger' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo wp_kses( '<tr><td>' . esc_html( $r['product_name'] ) . ( $r['deleted'] ? ' <em>(' . esc_html__( 'deleted', 'whyviru-profit-ledger' ) . ')</em>' : '' ) . ( $r['missing_lines'] ? ' <span class="wvpl-badge wvpl-badge-warn">' . esc_html__( 'cost missing', 'whyviru-profit-ledger' ) . '</span>' : '' ) . '</td><td>' . esc_html( $r['sku'] ) . '</td><td class="num">' . esc_html( wc_stock_amount( $r['qty'] ) ) . '</td><td class="num">' . esc_html( wc_stock_amount( $r['refunded_qty'] ) ) . '</td><td class="num">' . View::money( $r['m']['discounts'], $cur ) . '</td><td class="num">' . View::money( $r['m']['net_product_sales'], $cur ) . '</td><td class="num">' . View::money( $r['m']['cogs'], $cur ) . '</td><td class="num"><strong>' . View::money( $r['m']['gross_profit'], $cur ) . '</strong></td><td class="num">' . View::pct( $r['m']['gross_margin_pct'] ) . '</td></tr>', View::allowed_html() );
		}
		echo '</tbody></table><p class="description">' . esc_html__( 'Product reports stop at gross profit: shipping, gateway fees and business expenses are not allocated to products.', 'whyviru-profit-ledger' ) . '</p></div>';
	}

	/* ---------------------------------------------------------------- Costs */

	public static function costs(): void {
		if ( ! current_user_can( Caps::COSTS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage costs.', 'whyviru-profit-ledger' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$history = isset( $_GET['history'] ) ? absint( $_GET['history'] ) : 0;
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$missing = ! empty( $_GET['missing'] );
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		self::header( __( 'Product costs', 'whyviru-profit-ledger' ), __( 'What each product or variation costs you to buy or make, excluding recoverable tax.', 'whyviru-profit-ledger' ) );

		if ( $history ) {
			$p = wc_get_product( $history );
			/* translators: %s product name */
			echo '<h2>' . esc_html( sprintf( __( 'Cost history: %s', 'whyviru-profit-ledger' ), $p ? $p->get_name() : '#' . $history ) ) . '</h2><p><a href="' . esc_url( admin_url( 'admin.php?page=wvpl-costs' ) ) . '">← ' . esc_html__( 'Back to costs', 'whyviru-profit-ledger' ) . '</a></p><table class="wvpl-table"><thead><tr><th>' . esc_html__( 'Effective from (UTC)', 'whyviru-profit-ledger' ) . '</th><th>' . esc_html__( 'Until', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Cost', 'whyviru-profit-ledger' ) . '</th><th>' . esc_html__( 'State', 'whyviru-profit-ledger' ) . '</th><th>' . esc_html__( 'Source', 'whyviru-profit-ledger' ) . '</th><th>' . esc_html__( 'User', 'whyviru-profit-ledger' ) . '</th></tr></thead><tbody>';
			foreach ( CostService::history( $history ) as $h ) {
				$u = $h['user_id'] ? get_userdata( (int) $h['user_id'] ) : null;
				echo wp_kses( '<tr><td>' . esc_html( $h['effective_from_gmt'] ) . '</td><td>' . esc_html( $h['effective_to_gmt'] ?: __( 'current', 'whyviru-profit-ledger' ) ) . '</td><td class="num">' . ( null === $h['cost'] ? esc_html__( 'unknown', 'whyviru-profit-ledger' ) : View::money( Decimal::of( $h['cost'] ), $h['currency'] ) ) . '</td><td>' . esc_html( $h['cost_state'] ) . '</td><td>' . esc_html( $h['source'] ) . '</td><td>' . esc_html( $u ? $u->display_name : __( 'n/a', 'whyviru-profit-ledger' ) ) . '</td></tr>', View::allowed_html() );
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

		echo '<form method="get" class="wvpl-toolbar"><input type="hidden" name="page" value="wvpl-costs"><input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Name or SKU', 'whyviru-profit-ledger' ) . '"> <label><input type="checkbox" name="missing" value="1"' . checked( $missing, true, false ) . '> ' . esc_html__( 'Missing costs only', 'whyviru-profit-ledger' ) . '</label> ';
		submit_button( __( 'Filter', 'whyviru-profit-ledger' ), 'secondary', '', false );
		echo '</form><p class="wvpl-help">' . esc_html__( 'Leave a cost empty if unknown. It will be reported as missing, never treated as zero. Enter 0 only for items that genuinely cost nothing. Changing a cost affects orders from now on; past orders keep the cost that applied when they were placed.', 'whyviru-profit-ledger' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wvpl-card wvpl-card-flush wvpl-costs-form">';
		wp_nonce_field( 'wvpl_save_costs' );
		echo '<input type="hidden" name="action" value="wvpl_save_costs"><table class="wvpl-table"><thead><tr><th>' . esc_html__( 'Product', 'whyviru-profit-ledger' ) . '</th><th>SKU</th><th>' . esc_html__( 'Type', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Price', 'whyviru-profit-ledger' ) . '</th><th>' . esc_html__( 'Cost', 'whyviru-profit-ledger' ) . ' (' . esc_html( get_woocommerce_currency_symbol() ) . ')</th><th class="num">' . esc_html__( 'Margin at price', 'whyviru-profit-ledger' ) . '</th><th></th></tr></thead><tbody>';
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
			echo wp_kses( '<tr><td>' . esc_html( $p->get_name() ) . '</td><td>' . esc_html( $p->get_sku() ) . '</td><td>' . esc_html( $p->get_type() ) . '</td><td class="num">' . ( '' === $price ? esc_html__( 'n/a', 'whyviru-profit-ledger' ) : wp_kses_post( wc_price( $price ) ) ) . '</td><td><span class="wvpl-adorn wvpl-adorn-sm"><span class="wvpl-adorn-pre" aria-hidden="true">' . esc_html( html_entity_decode( get_woocommerce_currency_symbol() ) ) . '</span><input type="text" inputmode="decimal" class="wvpl-cost-input" name="costs[' . esc_attr( $id ) . ']" value="' . esc_attr( $val ) . '" data-original="' . esc_attr( $val ) . '" placeholder="' . esc_attr__( 'unknown', 'whyviru-profit-ledger' ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s product */ __( 'Cost for %s', 'whyviru-profit-ledger' ), $p->get_name() ) ) . '"></span> ' . ( $p->is_type( 'variable' ) ? '<span class="wvpl-badge wvpl-badge-muted" title="' . esc_attr__( 'Used for variations without their own cost, if “Variations inherit cost” is ticked on the product.', 'whyviru-profit-ledger' ) . '">' . esc_html__( 'optional default', 'whyviru-profit-ledger' ) . '</span>' : ( 'missing' === $cur['state'] ? '<span class="wvpl-badge wvpl-badge-warn">' . esc_html__( 'missing', 'whyviru-profit-ledger' ) . '</span>' : ( 'zero_explicit' === $cur['state'] ? '<span class="wvpl-badge">' . esc_html__( 'zero cost', 'whyviru-profit-ledger' ) . '</span>' : '' ) ) ) . '</td><td class="num">' . View::pct( $margin ) . '</td><td><a href="' . esc_url( add_query_arg( array( 'page' => 'wvpl-costs', 'history' => $id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'History', 'whyviru-profit-ledger' ) . '</a></td></tr>', View::allowed_html() );
		}
		echo '</tbody></table>';
		echo '<div class="wvpl-savebar"><span class="wvpl-savebar-count" data-none="' . esc_attr__( 'No changes yet', 'whyviru-profit-ledger' ) . '" data-some="' . /* translators: %d: number of products whose cost was changed */ esc_attr__( '%d costs changed', 'whyviru-profit-ledger' ) . '">' . esc_html__( 'No changes yet', 'whyviru-profit-ledger' ) . '</span><button type="submit" class="button button-primary button-large">' . esc_html__( 'Save changed costs', 'whyviru-profit-ledger' ) . '</button></div>';
		echo '</form>';
		if ( $q->max_num_pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $q->max_num_pages ) ) ) . '</div></div>';
		}
		echo '</div>';
	}

	public static function save_costs(): void {
		check_admin_referer( 'wvpl_save_costs' );
		if ( ! current_user_can( Caps::COSTS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'whyviru-profit-ledger' ), 403 );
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
		self::redirect( 'wvpl-costs', sprintf( __( '%1$d costs updated, %2$d invalid values skipped.', 'whyviru-profit-ledger' ), $changed, $errors ), $errors > 0 );
	}

	/* ---------------------------------------------------------------- Expenses */

	public static function expenses(): void {
		if ( ! current_user_can( Caps::EXPENSES ) ) {
			wp_die( esc_html__( 'You do not have permission to manage expenses.', 'whyviru-profit-ledger' ) );
		}
		$f    = View::filters();
		$cats = ExpenseRepository::categories();
		$sym  = html_entity_decode( get_woocommerce_currency_symbol() );
		self::header( __( 'Expenses', 'whyviru-profit-ledger' ), __( 'Costs of running the business that are not tied to a product: ads, salaries, rent, software and more.', 'whyviru-profit-ledger' ) );
		echo '<div class="wvpl-split"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wvpl-card wvpl-form wvpl-expense-form" novalidate>';
		wp_nonce_field( 'wvpl_expense' );
		echo '<input type="hidden" name="action" value="wvpl_expense"><input type="hidden" name="currency" value="' . esc_attr( get_woocommerce_currency() ) . '">';
		echo '<h2>' . esc_html__( 'Add an expense', 'whyviru-profit-ledger' ) . '</h2>';
		echo '<div class="wvpl-field"><label for="wvpl-exp-title" class="wvpl-field-label">' . esc_html__( 'What was it for?', 'whyviru-profit-ledger' ) . '</label><input type="text" id="wvpl-exp-title" name="title" required maxlength="200" placeholder="' . esc_attr__( 'e.g. Meta ads, December', 'whyviru-profit-ledger' ) . '"></div>';
		echo '<div class="wvpl-field-row"><div class="wvpl-field"><label for="wvpl-exp-amount" class="wvpl-field-label">' . esc_html__( 'Amount', 'whyviru-profit-ledger' ) . '</label><span class="wvpl-adorn"><span class="wvpl-adorn-pre" aria-hidden="true">' . esc_html( $sym ) . '</span><input type="text" inputmode="decimal" id="wvpl-exp-amount" name="amount" required placeholder="0.00"></span></div>';
		echo '<div class="wvpl-field"><label for="wvpl-exp-date" class="wvpl-field-label">' . esc_html__( 'Date', 'whyviru-profit-ledger' ) . '</label><input type="date" id="wvpl-exp-date" name="expense_date" required value="' . esc_attr( wp_date( 'Y-m-d' ) ) . '"></div></div>';
		echo '<div class="wvpl-field"><label for="wvpl-exp-cat" class="wvpl-field-label">' . esc_html__( 'Category', 'whyviru-profit-ledger' ) . '</label><select id="wvpl-exp-cat" name="category_id">';
		foreach ( array( 'variable' => __( 'Variable costs (reduce contribution)', 'whyviru-profit-ledger' ), 'operational' => __( 'Running costs (reduce net profit)', 'whyviru-profit-ledger' ) ) as $type => $group ) {
			echo '<optgroup label="' . esc_attr( $group ) . '">';
			foreach ( $cats as $c ) {
				if ( $c['type'] === $type ) {
					echo '<option value="' . esc_attr( $c['id'] ) . '" data-overlap="' . esc_attr( $c['overlaps_order_level'] ) . '">' . esc_html( $c['name'] ) . '</option>';
				}
			}
			echo '</optgroup>';
		}
		echo '</select></div>';
		echo '<div class="wvpl-field"><span class="wvpl-field-label" id="wvpl-exp-scope">' . esc_html__( 'Applies to', 'whyviru-profit-ledger' ) . '</span><div class="wvpl-segment" role="radiogroup" aria-labelledby="wvpl-exp-scope"><label><input type="radio" name="scope" value="business" checked><span>' . esc_html__( 'The whole business', 'whyviru-profit-ledger' ) . '</span></label><label><input type="radio" name="scope" value="order"><span>' . esc_html__( 'One order', 'whyviru-profit-ledger' ) . '</span></label></div></div>';
		echo '<div class="wvpl-field" data-show-when-scope="order" hidden><label for="wvpl-exp-order" class="wvpl-field-label">' . esc_html__( 'Order number', 'whyviru-profit-ledger' ) . '</label><span class="wvpl-adorn"><span class="wvpl-adorn-pre" aria-hidden="true">#</span><input type="number" id="wvpl-exp-order" name="order_id" min="1" inputmode="numeric"></span></div>';
		echo '<div class="wvpl-field"><label for="wvpl-exp-desc" class="wvpl-field-label">' . esc_html__( 'Notes', 'whyviru-profit-ledger' ) . ' <span class="wvpl-optional">' . esc_html__( 'optional', 'whyviru-profit-ledger' ) . '</span></label><textarea id="wvpl-exp-desc" name="description" rows="2"></textarea></div>';
		echo '<label class="wvpl-callout" data-show-when-overlap hidden><input type="checkbox" name="confirmed" value="1"><span>' . esc_html__( 'This is not already counted in the shipping costs or payment fees recorded on orders.', 'whyviru-profit-ledger' ) . '</span></label>';
		echo '<button type="submit" class="button button-primary button-large wvpl-block">' . esc_html__( 'Add expense', 'whyviru-profit-ledger' ) . '</button></form>';

		echo '<div class="wvpl-card wvpl-card-flush">';
		View::filter_bar( 'wvpl-expenses', $f, array(), false );
		$rows  = ExpenseRepository::query( $f );
		$total = Decimal::zero();
		echo '<table class="wvpl-table"><thead><tr><th>' . esc_html__( 'Date', 'whyviru-profit-ledger' ) . '</th><th>' . esc_html__( 'Expense', 'whyviru-profit-ledger' ) . '</th><th>' . esc_html__( 'Category', 'whyviru-profit-ledger' ) . '</th><th class="num">' . esc_html__( 'Amount', 'whyviru-profit-ledger' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'whyviru-profit-ledger' ) . '</span></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="5" class="wvpl-empty-cell">' . esc_html__( 'No expenses in this period. Add your first one with the form.', 'whyviru-profit-ledger' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$total = $total->add( $r['amount'] );
			$del   = wp_nonce_url( add_query_arg( array( 'action' => 'wvpl_delete_expense', 'id' => $r['id'] ), admin_url( 'admin-post.php' ) ), 'wvpl_delete_expense_' . $r['id'] );
			$date  = wp_date( get_option( 'date_format' ), ( new \DateTimeImmutable( $r['expense_date'], wp_timezone() ) )->getTimestamp() );
			echo wp_kses( '<tr><td class="wvpl-nowrap">' . esc_html( $date ) . '</td><td><strong>' . esc_html( $r['title'] ) . '</strong>' . ( 'order' === $r['scope'] ? '<br><small>' . esc_html( sprintf( /* translators: %d order number */ __( 'Order #%d', 'whyviru-profit-ledger' ), $r['order_id'] ) ) . '</small>' : '' ) . '</td><td><span class="wvpl-tag wvpl-tag-' . esc_attr( $r['category_type'] ) . '">' . esc_html( $r['category'] ) . '</span></td><td class="num">' . View::money( Decimal::of( $r['amount'] ), $r['currency'] ) . '</td><td class="wvpl-actions"><a href="' . esc_url( $del ) . '" class="wvpl-link-danger">' . esc_html__( 'Delete', 'whyviru-profit-ledger' ) . '</a></td></tr>', View::allowed_html() );
		}
		echo '</tbody>';
		if ( $rows ) {
			echo wp_kses( '<tfoot><tr><th colspan="3">' . esc_html__( 'Total', 'whyviru-profit-ledger' ) . '</th><th class="num">' . View::money( $total, $f['currency'] ) . '</th><th></th></tr></tfoot>', View::allowed_html() );
		}
		echo '</table><div class="wvpl-card-foot"><a class="button" href="' . esc_url( View::export_url( 'expenses', $f ) ) . '">' . esc_html__( 'Download CSV', 'whyviru-profit-ledger' ) . '</a></div></div></div></div>';
	}

	public static function save_expense(): void {
		check_admin_referer( 'wvpl_expense' );
		if ( ! current_user_can( Caps::EXPENSES ) ) {
			wp_die( esc_html__( 'Not allowed.', 'whyviru-profit-ledger' ), 403 );
		}
		$res = ExpenseRepository::create( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised field by field in create().
		if ( is_wp_error( $res ) ) {
			self::redirect( 'wvpl-expenses', $res->get_error_message(), true );
		}
		self::redirect( 'wvpl-expenses', __( 'Expense added.', 'whyviru-profit-ledger' ) );
	}

	public static function delete_expense(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'wvpl_delete_expense_' . $id );
		if ( ! current_user_can( Caps::EXPENSES ) ) {
			wp_die( esc_html__( 'Not allowed.', 'whyviru-profit-ledger' ), 403 );
		}
		ExpenseRepository::soft_delete( $id );
		self::redirect( 'wvpl-expenses', __( 'Expense deleted.', 'whyviru-profit-ledger' ) );
	}

	/* ---------------------------------------------------------------- Settings */

	public static function settings(): void {
		if ( ! current_user_can( Caps::SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'whyviru-profit-ledger' ) );
		}
		$s   = Settings::all();
		$sym = get_woocommerce_currency_symbol();
		self::header( __( 'Settings', 'whyviru-profit-ledger' ), __( 'Decide which orders count as sales, how refunds are treated, and what payment and shipping cost you.', 'whyviru-profit-ledger' ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wvpl-form">';
		wp_nonce_field( 'wvpl_settings' );
		echo '<input type="hidden" name="action" value="wvpl_settings">';

		// Orders.
		self::section_open( __( 'Which orders count as sales', 'whyviru-profit-ledger' ), __( 'Paid orders that were later refunded always stay in reports so the refund shows up. Cancelled, failed and pending orders never count.', 'whyviru-profit-ledger' ) );
		echo '<fieldset class="wvpl-chips"><legend class="screen-reader-text">' . esc_html__( 'Order statuses', 'whyviru-profit-ledger' ) . '</legend>';
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$k = substr( $key, 3 );
			if ( in_array( $k, array( 'cancelled', 'failed', 'pending', 'checkout-draft', 'refunded' ), true ) ) {
				continue;
			}
			echo '<label class="wvpl-chip"><input type="checkbox" name="eligible_statuses[]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, $s['eligible_statuses'], true ), true, false ) . '><span>' . esc_html( $label ) . '</span></label>';
		}
		echo '</fieldset>';
		self::section_close();

		// Refunds.
		self::section_open( __( 'Refunds', 'whyviru-profit-ledger' ), __( 'Both options give the same all-time totals; they only change which period a refund appears in.', 'whyviru-profit-ledger' ) );
		echo '<div class="wvpl-field"><span class="wvpl-field-label" id="wvpl-rm">' . esc_html__( 'Show a refund in the period of…', 'whyviru-profit-ledger' ) . '</span><div class="wvpl-choices" role="radiogroup" aria-labelledby="wvpl-rm">';
		self::choice( 'refund_mode', 'refund', $s['refund_mode'], __( 'The refund date', 'whyviru-profit-ledger' ), __( 'Matches WooCommerce Analytics and your bank statement.', 'whyviru-profit-ledger' ) );
		self::choice( 'refund_mode', 'order', $s['refund_mode'], __( 'The original order date', 'whyviru-profit-ledger' ), __( 'Shows the final profit of each period’s orders.', 'whyviru-profit-ledger' ) );
		echo '</div></div>';
		echo '<div class="wvpl-field"><span class="wvpl-field-label" id="wvpl-cr">' . esc_html__( 'Take product cost back off when an item is refunded…', 'whyviru-profit-ledger' ) . '</span><div class="wvpl-choices" role="radiogroup" aria-labelledby="wvpl-cr">';
		self::choice( 'cogs_reversal_mode', 'restocked', $s['cogs_reversal_mode'], __( 'Only if it went back into stock', 'whyviru-profit-ledger' ), __( 'Recommended. Uses the “Restock refunded items” box in WooCommerce.', 'whyviru-profit-ledger' ) );
		self::choice( 'cogs_reversal_mode', 'never', $s['cogs_reversal_mode'], __( 'Never', 'whyviru-profit-ledger' ), __( 'Returned goods are treated as lost.', 'whyviru-profit-ledger' ) );
		self::choice( 'cogs_reversal_mode', 'always', $s['cogs_reversal_mode'], __( 'Always', 'whyviru-profit-ledger' ), __( 'Every refunded item is assumed resellable.', 'whyviru-profit-ledger' ) );
		echo '</div></div>';
		self::section_close();

		// Cost source.
		self::section_open( __( 'Where product costs come from', 'whyviru-profit-ledger' ), CostService::native_cogs_enabled() ? __( 'WooCommerce Cost of Goods is switched on in this store.', 'whyviru-profit-ledger' ) : __( 'WooCommerce Cost of Goods is switched off in this store, so Whyviru Profit Ledger’s own cost field is used.', 'whyviru-profit-ledger' ) );
		echo '<div class="wvpl-choices" role="radiogroup" aria-label="' . esc_attr__( 'Cost source', 'whyviru-profit-ledger' ) . '">';
		self::choice( 'use_native_cogs', 'auto', $s['use_native_cogs'], __( 'Use WooCommerce Cost of Goods when it is on', 'whyviru-profit-ledger' ), __( 'Falls back to Whyviru Profit Ledger’s cost field for anything without a cost.', 'whyviru-profit-ledger' ) );
		self::choice( 'use_native_cogs', 'never', $s['use_native_cogs'], __( 'Only use Whyviru Profit Ledger’s cost field', 'whyviru-profit-ledger' ), __( 'Ignore WooCommerce Cost of Goods entirely.', 'whyviru-profit-ledger' ) );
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
		self::section_open( __( 'Payment gateway fees', 'whyviru-profit-ledger' ), __( 'What each payment method charges you per order. Leave both amounts empty for no fee. Fees already captured on past orders stay as they were unless you re-apply rules on the Status page.', 'whyviru-profit-ledger' ) );
		echo '<div class="wvpl-rules">';
		echo '<div class="wvpl-rules-head" aria-hidden="true"><span>' . esc_html__( 'Payment method', 'whyviru-profit-ledger' ) . '</span><span>' . esc_html__( 'Fixed fee', 'whyviru-profit-ledger' ) . '</span><span>' . esc_html__( 'Percentage', 'whyviru-profit-ledger' ) . '</span><span>' . esc_html__( 'Charged on', 'whyviru-profit-ledger' ) . '</span><span>' . esc_html__( 'Refunded by gateway', 'whyviru-profit-ledger' ) . '</span></div>';
		foreach ( $methods as $gid => $title ) {
			$r  = $s['gateway_fee_rules'][ $gid ] ?? array();
			$id = 'wvpl-fee-' . sanitize_html_class( $gid );
			echo '<div class="wvpl-rule' . ( $r ? ' is-set' : '' ) . '"><div class="wvpl-rule-name"><strong>' . esc_html( $title ) . '</strong><code>' . esc_html( $gid ) . '</code></div>';
			echo '<label class="wvpl-adorn"><span class="screen-reader-text">' . esc_html__( 'Fixed fee', 'whyviru-profit-ledger' ) . '</span><span class="wvpl-adorn-pre" aria-hidden="true">' . esc_html( html_entity_decode( $sym ) ) . '</span><input type="text" inputmode="decimal" id="' . esc_attr( $id ) . '-fixed" name="fee[' . esc_attr( $gid ) . '][fixed]" value="' . esc_attr( self::trim0( $r['fixed'] ?? '' ) ) . '" placeholder="0"></label>';
			echo '<label class="wvpl-adorn"><span class="screen-reader-text">' . esc_html__( 'Percentage', 'whyviru-profit-ledger' ) . '</span><input type="text" inputmode="decimal" name="fee[' . esc_attr( $gid ) . '][rate]" value="' . esc_attr( self::trim0( $r['rate'] ?? '' ) ) . '" placeholder="0"><span class="wvpl-adorn-post" aria-hidden="true">%</span></label>';
			echo '<label><span class="screen-reader-text">' . esc_html__( 'Charged on', 'whyviru-profit-ledger' ) . '</span><select name="fee[' . esc_attr( $gid ) . '][base]"><option value="incl"' . selected( $r['base'] ?? 'incl', 'incl', false ) . '>' . esc_html__( 'Total incl. tax', 'whyviru-profit-ledger' ) . '</option><option value="excl"' . selected( $r['base'] ?? '', 'excl', false ) . '>' . esc_html__( 'Total excl. tax', 'whyviru-profit-ledger' ) . '</option></select></label>';
			echo '<label><span class="screen-reader-text">' . esc_html__( 'Refunded by gateway', 'whyviru-profit-ledger' ) . '</span><select name="fee[' . esc_attr( $gid ) . '][refund]"><option value="none"' . selected( $r['refund'] ?? 'none', 'none', false ) . '>' . esc_html__( 'Never', 'whyviru-profit-ledger' ) . '</option><option value="full"' . selected( $r['refund'] ?? '', 'full', false ) . '>' . esc_html__( 'On full refunds', 'whyviru-profit-ledger' ) . '</option><option value="prorata"' . selected( $r['refund'] ?? '', 'prorata', false ) . '>' . esc_html__( 'In proportion', 'whyviru-profit-ledger' ) . '</option></select></label></div>';
		}
		echo '</div>';
		self::section_close();

		// Shipping.
		self::section_open( __( 'Typical shipping costs', 'whyviru-profit-ledger' ), __( 'What a shipment usually costs you, by shipping method. Shipping you charge customers is never assumed to equal your cost. An actual cost entered on an order always wins.', 'whyviru-profit-ledger' ) );
		echo '<div class="wvpl-rules wvpl-rules-ship"><div class="wvpl-rules-head" aria-hidden="true"><span>' . esc_html__( 'Shipping method', 'whyviru-profit-ledger' ) . '</span><span>' . esc_html__( 'Per order', 'whyviru-profit-ledger' ) . '</span><span>' . esc_html__( 'Plus per item', 'whyviru-profit-ledger' ) . '</span></div>';
		foreach ( WC()->shipping()->get_shipping_methods() as $mid => $method ) {
			$r = $s['shipping_cost_rules'][ $mid ] ?? array();
			echo '<div class="wvpl-rule' . ( $r ? ' is-set' : '' ) . '"><div class="wvpl-rule-name"><strong>' . esc_html( $method->get_method_title() ) . '</strong><code>' . esc_html( $mid ) . '</code></div>';
			echo '<label class="wvpl-adorn"><span class="screen-reader-text">' . esc_html__( 'Per order', 'whyviru-profit-ledger' ) . '</span><span class="wvpl-adorn-pre" aria-hidden="true">' . esc_html( html_entity_decode( $sym ) ) . '</span><input type="text" inputmode="decimal" name="ship[' . esc_attr( $mid ) . '][fixed]" value="' . esc_attr( self::trim0( $r['fixed'] ?? '' ) ) . '" placeholder="0"></label>';
			echo '<label class="wvpl-adorn"><span class="screen-reader-text">' . esc_html__( 'Per item', 'whyviru-profit-ledger' ) . '</span><span class="wvpl-adorn-pre" aria-hidden="true">' . esc_html( html_entity_decode( $sym ) ) . '</span><input type="text" inputmode="decimal" name="ship[' . esc_attr( $mid ) . '][per_item]" value="' . esc_attr( self::trim0( $r['per_item'] ?? '' ) ) . '" placeholder="0"></label></div>';
		}
		echo '</div>';
		self::section_close();

		// Data.
		self::section_open( __( 'Your data', 'whyviru-profit-ledger' ), __( 'Deactivating Whyviru Profit Ledger never deletes anything. WooCommerce orders and products are never touched.', 'whyviru-profit-ledger' ), 'is-danger' );
		echo '<label class="wvpl-switch"><input type="checkbox" name="remove_data_on_uninstall" value="1"' . checked( $s['remove_data_on_uninstall'], true, false ) . '><span class="wvpl-switch-track" aria-hidden="true"></span><span><strong>' . esc_html__( 'Delete all Whyviru Profit Ledger data when the plugin is deleted', 'whyviru-profit-ledger' ) . '</strong><small>' . esc_html__( 'Removes costs, cost history, expenses and reports. This cannot be undone.', 'whyviru-profit-ledger' ) . '</small></span></label>';
		self::section_close();

		echo '<div class="wvpl-savebar"><span>' . esc_html__( 'Saving re-analyses your orders in the background.', 'whyviru-profit-ledger' ) . '</span><button type="submit" class="button button-primary button-large">' . esc_html__( 'Save settings', 'whyviru-profit-ledger' ) . '</button></div>';
		echo '</form></div>';
	}

	private static function section_open( string $title, string $help = '', string $extra = '' ): void {
		echo '<section class="wvpl-section ' . esc_attr( $extra ) . '"><div class="wvpl-section-intro"><h2>' . esc_html( $title ) . '</h2>' . ( $help ? '<p>' . esc_html( $help ) . '</p>' : '' ) . '</div><div class="wvpl-section-body">';
	}

	private static function section_close(): void {
		echo '</div></section>';
	}

	private static function choice( string $name, string $value, string $current, string $title, string $help ): void {
		echo '<label class="wvpl-choice"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( $current, $value, false ) . '><span><strong>' . esc_html( $title ) . '</strong><small>' . esc_html( $help ) . '</small></span></label>';
	}

	private static function trim0( $v ): string {
		$v = (string) $v;
		return false !== strpos( $v, '.' ) ? rtrim( rtrim( $v, '0' ), '.' ) : $v;
	}

	public static function save_settings(): void {
		check_admin_referer( 'wvpl_settings' );
		if ( ! current_user_can( Caps::SETTINGS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'whyviru-profit-ledger' ), 403 );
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
		self::redirect( 'wvpl-settings', __( 'Settings saved. Orders are being re-analysed in the background.', 'whyviru-profit-ledger' ) );
	}

	/* ---------------------------------------------------------------- Status */

	public static function status(): void {
		if ( ! current_user_can( Caps::VIEW ) ) {
			wp_die( esc_html__( 'Not allowed.', 'whyviru-profit-ledger' ) );
		}
		global $wpdb;
		self::header( __( 'Status', 'whyviru-profit-ledger' ), __( 'Health of the background analysis, and tools to rebuild it.', 'whyviru-profit-ledger' ) );
		$st   = Jobs::state();
		$hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$to   = Schema::table( 'order_snapshots' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) total, SUM(is_eligible) eligible, SUM(cost_completeness <> 'complete' AND is_eligible = 1) incomplete, SUM(has_estimated AND is_eligible = 1) estimated FROM %i", $to ), ARRAY_A );
		$errors_count = function_exists( 'as_get_scheduled_actions' ) ? count( as_get_scheduled_actions( array( 'group' => 'wvpl', 'status' => \ActionScheduler_Store::STATUS_FAILED, 'per_page' => 100 ), 'ids' ) ) : 0;
		$pending      = function_exists( 'as_get_scheduled_actions' ) ? count( as_get_scheduled_actions( array( 'group' => 'wvpl', 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 500 ), 'ids' ) ) : 0;
		// phpcs:enable
		$rows = array(
			__( 'Plugin version', 'whyviru-profit-ledger' )            => WVPL_VERSION . ' (DB ' . get_option( 'wvpl_db_version' ) . ', calc ' . WVPL_CALC_VERSION . ')',
			__( 'WordPress / WooCommerce / PHP', 'whyviru-profit-ledger' ) => get_bloginfo( 'version' ) . ' / ' . WC()->version . ' / ' . PHP_VERSION,
			__( 'Order storage', 'whyviru-profit-ledger' )             => $hpos ? __( 'High-Performance Order Storage', 'whyviru-profit-ledger' ) : __( 'Legacy (posts)', 'whyviru-profit-ledger' ),
			__( 'Native COGS', 'whyviru-profit-ledger' )               => CostService::native_cogs_enabled() ? __( 'enabled', 'whyviru-profit-ledger' ) : __( 'disabled', 'whyviru-profit-ledger' ),
			__( 'Decimal backend', 'whyviru-profit-ledger' )           => function_exists( 'bcadd' ) ? 'bcmath' : __( '64-bit integer', 'whyviru-profit-ledger' ),
			__( 'Store timezone / currency', 'whyviru-profit-ledger' ) => wp_timezone_string() . ' / ' . get_woocommerce_currency(),
			__( 'Orders analysed', 'whyviru-profit-ledger' )           => sprintf( '%d (%d eligible, %d with missing costs, %d with estimates)', $counts['total'], $counts['eligible'], $counts['incomplete'], $counts['estimated'] ),
			__( 'Historical analysis', 'whyviru-profit-ledger' )       => sprintf( '%s: %d/%d processed, %d errors', $st['status'], $st['processed'], $st['total'], $st['errors'] ),
			__( 'Background jobs (pending / failed)', 'whyviru-profit-ledger' ) => $pending . ' / ' . $errors_count,
		);
		echo '<div class="wvpl-card wvpl-card-flush"><table class="wvpl-table wvpl-status-table"><tbody>';
		foreach ( $rows as $k => $v ) {
			echo '<tr><th scope="row">' . esc_html( $k ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( current_user_can( Caps::SETTINGS ) ) {
			echo '<div class="wvpl-card" style="margin-top:16px"><h2>' . esc_html__( 'Tools', 'whyviru-profit-ledger' ) . '</h2><p class="wvpl-help">' . esc_html__( 'Use these if figures look out of date, for example after importing orders with another tool.', 'whyviru-profit-ledger' ) . '</p><p class="wvpl-tools">';
			foreach ( array(
				'import'  => __( 'Analyse new/changed orders', 'whyviru-profit-ledger' ),
				'rebuild' => __( 'Rebuild all analytics', 'whyviru-profit-ledger' ),
				'reapply' => __( 'Re-apply fee & shipping rules to all orders', 'whyviru-profit-ledger' ),
				'step'    => __( 'Process next batch now', 'whyviru-profit-ledger' ),
			) as $a => $label ) {
				echo '<a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'wvpl_job', 'job' => $a ), admin_url( 'admin-post.php' ) ), 'wvpl_job' ) ) . '">' . esc_html( $label ) . '</a> ';
			}
			echo '</p></div>';
		}
		echo '</div>';
	}

	public static function job_action(): void {
		check_admin_referer( 'wvpl_job' );
		if ( ! current_user_can( Caps::SETTINGS ) ) {
			wp_die( esc_html__( 'Not allowed.', 'whyviru-profit-ledger' ), 403 );
		}
		$job = isset( $_GET['job'] ) ? sanitize_key( $_GET['job'] ) : '';
		switch ( $job ) {
			case 'import':
				Jobs::start( false );
				$msg = __( 'Analysis started in the background.', 'whyviru-profit-ledger' );
				break;
			case 'rebuild':
				Jobs::start( true );
				$msg = __( 'Full rebuild started in the background.', 'whyviru-profit-ledger' );
				break;
			case 'reapply':
				$ids = wc_get_orders( array( 'type' => 'shop_order', 'limit' => -1, 'return' => 'ids', 'status' => array_keys( wc_get_order_statuses() ) ) );
				foreach ( $ids as $id ) {
					Snapshotter::sync( (int) $id, true, true );
				}
				\WhyviruProfitLedger\Support\Audit::log( 'fee_rules_reapplied', 'orders', 0, null, array( 'orders' => count( $ids ) ) );
				/* translators: %d orders */
				$msg = sprintf( __( 'Rules re-applied to %d orders.', 'whyviru-profit-ledger' ), count( $ids ) );
				break;
			case 'step':
				Jobs::run_batch();
				$msg = __( 'Batch processed.', 'whyviru-profit-ledger' );
				break;
			default:
				$msg = __( 'Unknown action.', 'whyviru-profit-ledger' );
		}
		self::redirect( 'wvpl-status', $msg );
	}
}
