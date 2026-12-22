<?php
/**
 * Business expenses CRUD with double-counting guard (D-10).
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Expenses;

use WhyviruProfitLedger\Database\Schema;
use WhyviruProfitLedger\Finance\Decimal;
use WhyviruProfitLedger\Orders\Snapshotter;
use WhyviruProfitLedger\Support\Audit;
use WhyviruProfitLedger\Support\Settings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

final class ExpenseRepository {

	public static function categories(): array {
		global $wpdb;
		$t = Schema::table( 'expense_categories' );
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY sort_order, name', $t ), ARRAY_A );
	}

	private static function order_level_tracking_active(): bool {
		return ! empty( Settings::get( 'gateway_fee_rules' ) ) || ! empty( Settings::get( 'shipping_cost_rules' ) );
	}

	/**
	 * @param array $in title, category_id, amount, currency, expense_date, scope, order_id, description, confirmed.
	 * @return int|\WP_Error
	 */
	public static function create( array $in ) {
		global $wpdb;
		$title = sanitize_text_field( $in['title'] ?? '' );
		$cat   = absint( $in['category_id'] ?? 0 );
		$date  = sanitize_text_field( $in['expense_date'] ?? '' );
		$scope = ( 'order' === ( $in['scope'] ?? '' ) ) ? 'order' : 'business';
		$cur   = strtoupper( sanitize_text_field( $in['currency'] ?? get_woocommerce_currency() ) );
		$amt   = wc_format_decimal( $in['amount'] ?? '' );

		if ( '' === $title ) {
			return new \WP_Error( 'wvpl_title', __( 'Title is required.', 'whyviru-profit-ledger' ) );
		}
		if ( '' === $amt || ! is_numeric( $amt ) || Decimal::of( $amt )->is_negative() || Decimal::of( $amt )->is_zero() ) {
			return new \WP_Error( 'wvpl_amount', __( 'Amount must be a positive number.', 'whyviru-profit-ledger' ) );
		}
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( ! $d || $d->format( 'Y-m-d' ) !== $date ) {
			return new \WP_Error( 'wvpl_date', __( 'Enter a valid date (YYYY-MM-DD).', 'whyviru-profit-ledger' ) );
		}
		if ( ! preg_match( '/^[A-Z]{3}$/', $cur ) ) {
			return new \WP_Error( 'wvpl_currency', __( 'Invalid currency.', 'whyviru-profit-ledger' ) );
		}
		$category = null;
		foreach ( self::categories() as $c ) {
			if ( (int) $c['id'] === $cat ) {
				$category = $c;
			}
		}
		if ( ! $category ) {
			return new \WP_Error( 'wvpl_category', __( 'Choose a category.', 'whyviru-profit-ledger' ) );
		}
		$order_id = null;
		if ( 'order' === $scope ) {
			$order = wc_get_order( absint( $in['order_id'] ?? 0 ) );
			if ( ! $order || $order instanceof \WC_Order_Refund ) {
				return new \WP_Error( 'wvpl_order', __( 'Order not found.', 'whyviru-profit-ledger' ) );
			}
			$order_id = $order->get_id();
			$cur      = $order->get_currency();
		}
		$confirmed = ! empty( $in['confirmed'] ) ? 1 : 0;
		if ( 'business' === $scope && (int) $category['overlaps_order_level'] && self::order_level_tracking_active() && ! $confirmed ) {
			return new \WP_Error(
				'wvpl_expense_overlap',
				__( 'Order-level shipping costs or gateway fees are already being tracked. Tick "Not already counted in order-level costs" if this expense is genuinely separate, otherwise it would be counted twice.', 'whyviru-profit-ledger' )
			);
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert(
			Schema::table( 'expenses' ),
			array(
				'title'                     => substr( $title, 0, 200 ),
				'category_id'               => $cat,
				'amount'                    => (string) Decimal::of( $amt ),
				'currency'                  => $cur,
				'expense_date'              => $date,
				'scope'                     => $scope,
				'order_id'                  => $order_id,
				'description'               => sanitize_textarea_field( $in['description'] ?? '' ),
				'source'                    => sanitize_key( $in['source'] ?? 'manual' ),
				'confirmed_not_order_level' => $confirmed,
				'created_by'                => get_current_user_id(),
				'created_at_gmt'            => $now,
				'updated_at_gmt'            => $now,
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( $order_id ) {
			Snapshotter::sync( $order_id, true );
		}
		return $id;
	}

	public static function soft_delete( int $id ): void {
		global $wpdb;
		$t   = Schema::table( 'expenses' );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t, $id ), ARRAY_A );
		if ( ! $row ) {
			return;
		}
		$wpdb->update( $t, array( 'deleted_at_gmt' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id ) );
		Audit::log( 'expense_deleted', 'expense', $id, $row, null );
		if ( $row['order_id'] ) {
			Snapshotter::sync( (int) $row['order_id'], true );
		}
	}

	public static function query( array $f ): array {
		global $wpdb;
		$te    = Schema::table( 'expenses' );
		$tc    = Schema::table( 'expense_categories' );
		$cat = absint( $f['category_id'] ?? 0 );
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.*, c.name category, c.type category_type FROM %i e INNER JOIN %i c ON c.id = e.category_id
				WHERE e.deleted_at_gmt IS NULL AND e.currency = %s AND e.expense_date BETWEEN %s AND %s AND ( %d = 0 OR e.category_id = %d )
				ORDER BY e.expense_date DESC, e.id DESC',
				$te,
				$tc,
				$f['currency'],
				$f['after'],
				$f['before'],
				$cat,
				$cat
			),
			ARRAY_A
		);
	}
}
// phpcs:enable
