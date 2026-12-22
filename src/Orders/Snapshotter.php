<?php
/**
 * Builds order, item and refund snapshots from WooCommerce CRUD objects.
 * Idempotent: unchanged orders (same source hash + calc version) are skipped.
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Orders;

use WhyviruProfitLedger\Costs\CostService;
use WhyviruProfitLedger\Database\Schema;
use WhyviruProfitLedger\Finance\Decimal;
use WhyviruProfitLedger\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class Snapshotter {

	const META_FEE_ACTUAL  = '_wvpl_gateway_fee_actual';
	const META_SHIP_ACTUAL = '_wvpl_shipping_cost_actual';
	const META_OVERRIDES   = '_wvpl_cogs_overrides';

	/**
	 * @param bool $force         Recompute even if hash unchanged.
	 * @param bool $reapply_rules Use current fee/shipping rules instead of the ones captured earlier.
	 */
	public static function sync( int $order_id, bool $force = false, bool $reapply_rules = false ): string {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			self::delete( $order_id );
			return 'deleted';
		}
		if ( $order instanceof \WC_Order_Refund ) {
			return self::sync( $order->get_parent_id(), $force, $reapply_rules );
		}
		if ( ! $order instanceof \WC_Order ) {
			return 'not_order';
		}

		global $wpdb;
		$t_orders = Schema::table( 'order_snapshots' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT source_hash, calc_version, gateway_fee_source, gateway_fee_rule_json, shipping_cost, shipping_cost_source FROM %i WHERE order_id = %d', $t_orders, $order_id ), ARRAY_A );
		$hash     = self::hash( $order );
		if ( ! $force && $existing && $existing['source_hash'] === $hash && (int) $existing['calc_version'] === WVPL_CALC_VERSION ) {
			return 'skipped';
		}

		$data = self::build( $order, $existing, $reapply_rules );
		$data['order']['source_hash'] = $hash;
		self::write( $order_id, $data );
		do_action( 'wvpl_order_snapshot_saved', $order_id, $data );
		return 'saved';
	}

	public static function delete( int $order_id ): void {
		global $wpdb;
		foreach ( array( 'order_snapshots', 'order_item_snapshots', 'refund_snapshots' ) as $t ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( Schema::table( $t ), array( 'order_id' => $order_id ) );
		}
	}

	private static function hash( \WC_Order $order ): string {
		$parts = array(
			$order->get_status(),
			$order->get_currency(),
			(string) ( $order->get_date_modified() ? $order->get_date_modified()->getTimestamp() : 0 ),
			(string) ( $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() : 0 ),
			$order->get_total(),
			$order->get_meta( self::META_FEE_ACTUAL ),
			$order->get_meta( self::META_SHIP_ACTUAL ),
			wp_json_encode( $order->get_meta( self::META_OVERRIDES ) ),
			(string) get_option( 'wvpl_cache_generation', 0 ),
		);
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $id => $item ) {
			$parts[] = $id . ':' . $item->get_quantity() . ':' . $item->get_total() . ':' . $item->get_meta( '_restock_refunded_items' );
		}
		foreach ( $order->get_refunds() as $refund ) {
			$parts[] = 'r' . $refund->get_id() . ':' . $refund->get_amount();
		}
		$parts[] = (string) self::order_expenses( $order->get_id() );
		return sha1( implode( '|', $parts ) );
	}

	private static function gmt( $wc_date ): ?string {
		return $wc_date ? gmdate( 'Y-m-d H:i:s', $wc_date->getTimestamp() ) : null;
	}

	public static function is_eligible( \WC_Order $order ): bool {
		$status = $order->get_status();
		if ( in_array( $status, (array) Settings::get( 'eligible_statuses' ), true ) ) {
			return true;
		}
		// Refunded orders stay visible when they had been paid (so the refund is reported).
		return 'refunded' === $status && null !== $order->get_date_paid();
	}

	private static function order_expenses( int $order_id ): Decimal {
		global $wpdb;
		$t = Schema::table( 'expenses' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sum = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM %i WHERE scope = 'order' AND order_id = %d AND deleted_at_gmt IS NULL", $t, $order_id ) );
		return Decimal::of( $sum );
	}

	/** Build all rows for one order. */
	private static function build( \WC_Order $order, ?array $existing, bool $reapply ): array {
		$id          = $order->get_id();
		$currency    = $order->get_currency();
		$created_gmt = self::gmt( $order->get_date_created() ) ?? gmdate( 'Y-m-d H:i:s' );
		$paid_gmt    = self::gmt( $order->get_date_paid() );
		$report_gmt  = $paid_gmt ?? $created_gmt;
		$report_loc  = Settings::local_date_from_gmt( $report_gmt );
		$eligible    = self::is_eligible( $order ) ? 1 : 0;
		$mode        = Settings::get( 'cogs_reversal_mode' );
		$overrides   = (array) $order->get_meta( self::META_OVERRIDES );

		$gross = Decimal::zero();
		$disc  = Decimal::zero();
		$cogs  = Decimal::zero();
		$rev   = Decimal::zero();
		$items = array();
		$unit  = array();
		$rev_q = array(); // remaining reversible qty per item for refund allocation.
		$missing     = 0;
		$line_count  = 0;
		$estimated   = false;

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			/** @var \WC_Order_Item_Product $item */
			$line_count++;
			$sub  = Decimal::of( $item->get_subtotal() );
			$tot  = Decimal::of( $item->get_total() );
			$qty  = Decimal::of( $item->get_quantity() );
			$rqty = Decimal::of( abs( (float) $order->get_qty_refunded_for_item( $item_id ) ) );
			$ramt = Decimal::of( $order->get_total_refunded_for_item( $item_id ) )->abs();

			$restocked = Decimal::of( (int) $item->get_meta( '_restock_refunded_items', true ) );
			if ( isset( $overrides[ $item_id ] ) && '' !== $overrides[ $item_id ] ) {
				$reversible = Decimal::of( $overrides[ $item_id ] );
			} elseif ( 'never' === $mode ) {
				$reversible = Decimal::zero();
			} elseif ( 'always' === $mode ) {
				$reversible = $rqty;
			} else {
				$reversible = $restocked->min( $rqty );
			}
			// Clamp 0 <= reversible <= refunded qty.
			$reversible = $reversible->is_negative() ? Decimal::zero() : $reversible->min( $rqty );

			$cost  = CostService::resolve_item( $item, $created_gmt, $currency );
			$gross = $gross->add( $sub );
			$disc  = $disc->add( $sub->sub( $tot ) );

			if ( 'missing' === $cost['state'] ) {
				$missing++;
			} else {
				$cogs = $cogs->add( $cost['line_cost'] );
				if ( $cost['unit_cost'] ) {
					$rev = $rev->add( $cost['unit_cost']->mul( $reversible ) );
				}
				$estimated = $estimated || 'estimated' === $cost['state'];
			}
			$unit[ $item_id ]  = $cost['unit_cost'];
			$rev_q[ $item_id ] = $reversible;

			$product = $item->get_product();
			$items[] = array(
				'item_id'           => $item_id,
				'order_id'          => $id,
				'product_id'        => $item->get_product_id(),
				'variation_id'      => $item->get_variation_id(),
				'product_name'      => substr( $item->get_name(), 0, 255 ),
				'sku'               => $product ? substr( (string) $product->get_sku(), 0, 100 ) : '',
				'currency'          => $currency,
				'report_date_local' => $report_loc,
				'is_eligible'       => $eligible,
				'qty'               => (string) $qty,
				'line_subtotal'     => (string) $sub,
				'line_total'        => (string) $tot,
				'refunded_qty'      => (string) $rqty,
				'refunded_amount'   => (string) $ramt,
				'reversible_qty'    => (string) $reversible,
				'unit_cost'         => $cost['unit_cost'] ? (string) $cost['unit_cost'] : null,
				'cogs_total'        => $cost['line_cost'] ? (string) $cost['line_cost'] : null,
				'cost_state'        => $cost['state'],
				'cost_source'       => $cost['source'],
			);
		}

		$other = Decimal::zero();
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			$t = Decimal::of( $fee->get_total() );
			if ( $t->is_negative() ) {
				$disc = $disc->add( $t->abs() ); // D-14: negative fees are discounts.
			} else {
				$other = $other->add( $t );
			}
		}

		$ship_income = Decimal::zero();
		$ship_qty    = Decimal::zero();
		$ship_method = '';
		foreach ( $order->get_items( 'shipping' ) as $s ) {
			$ship_income = $ship_income->add( $s->get_total() );
			$ship_method = $ship_method ?: $s->get_method_id();
		}
		foreach ( $items as $row ) {
			$ship_qty = $ship_qty->add( $row['qty'] );
		}

		$order_total = Decimal::of( $order->get_total() );
		$total_tax   = Decimal::of( $order->get_total_tax() );
		$order_ex_tax = $order_total->sub( $total_tax );

		// Gateway fee (§7.1).
		$rules       = (array) Settings::get( 'gateway_fee_rules' );
		$fee_actual  = $order->get_meta( self::META_FEE_ACTUAL );
		$fee_rule    = null;
		$fee         = Decimal::zero();
		$fee_source  = 'none';
		if ( '' !== (string) $fee_actual ) {
			$fee        = Decimal::of( $fee_actual );
			$fee_source = 'actual';
		} else {
			if ( ! $reapply && $existing && 'estimated' === $existing['gateway_fee_source'] && $existing['gateway_fee_rule_json'] ) {
				$fee_rule = json_decode( $existing['gateway_fee_rule_json'], true ); // Preserve the rule captured at the time.
			} elseif ( isset( $rules[ $order->get_payment_method() ] ) ) {
				$fee_rule = $rules[ $order->get_payment_method() ];
			}
			if ( is_array( $fee_rule ) ) {
				$base       = ( 'excl' === ( $fee_rule['base'] ?? 'incl' ) ) ? $order_total->sub( $total_tax ) : $order_total;
				$fee        = Decimal::of( $fee_rule['fixed'] ?? 0 )->add( $base->mul( Decimal::of( $fee_rule['rate'] ?? 0 )->div( 100 ) ) );
				$fee_source = 'estimated';
			}
		}

		// Shipping cost (§7.2), never assumed equal to shipping income.
		$ship_actual = $order->get_meta( self::META_SHIP_ACTUAL );
		$ship_cost   = Decimal::zero();
		$ship_source = 'none';
		if ( '' !== (string) $ship_actual ) {
			$ship_cost   = Decimal::of( $ship_actual );
			$ship_source = 'actual';
		} elseif ( ! $reapply && $existing && 'estimated' === $existing['shipping_cost_source'] ) {
			$ship_cost   = Decimal::of( $existing['shipping_cost'] );
			$ship_source = 'estimated';
		} elseif ( $ship_method ) {
			$srules = (array) Settings::get( 'shipping_cost_rules' );
			if ( isset( $srules[ $ship_method ] ) ) {
				$ship_cost   = Decimal::of( $srules[ $ship_method ]['fixed'] ?? 0 )->add( Decimal::of( $srules[ $ship_method ]['per_item'] ?? 0 )->mul( $ship_qty ) );
				$ship_source = 'estimated';
			}
		}

		// Refunds (§4, §6).
		$refunds      = array();
		$p_ref        = Decimal::zero();
		$s_ref        = Decimal::zero();
		$o_ref        = Decimal::zero();
		$tax_ref      = Decimal::zero();
		$fee_ref      = Decimal::zero();
		$refund_total = Decimal::zero();
		$flags        = array();
		$all_refunds  = array_reverse( $order->get_refunds() ); // oldest first.
		foreach ( $all_refunds as $refund ) {
			$refund_total = $refund_total->add( Decimal::of( $refund->get_amount() ) );
		}
		$running = Decimal::zero();
		foreach ( $all_refunds as $refund ) {
			$r_prod = Decimal::zero();
			$r_ship = Decimal::zero();
			$r_oth  = Decimal::zero();
			$r_cogs = Decimal::zero();
			$r_tax  = Decimal::of( $refund->get_total_tax() )->abs();
			$r_amt  = Decimal::of( $refund->get_amount() );
			$itemized = $r_tax;
			foreach ( $refund->get_items( 'line_item' ) as $ri ) {
				$r_prod   = $r_prod->add( Decimal::of( $ri->get_total() )->abs() );
				$itemized = $itemized->add( Decimal::of( $ri->get_total() )->abs() );
				$orig     = (int) $ri->get_meta( '_refunded_item_id' );
				$q        = Decimal::of( abs( (float) $ri->get_quantity() ) );
				if ( $orig && isset( $rev_q[ $orig ] ) && $unit[ $orig ] && $q->is_positive() ) {
					$take            = $q->min( $rev_q[ $orig ] );
					$rev_q[ $orig ]  = $rev_q[ $orig ]->sub( $take );
					$r_cogs          = $r_cogs->add( $unit[ $orig ]->mul( $take ) );
				}
			}
			foreach ( $refund->get_items( 'shipping' ) as $rs ) {
				$r_ship   = $r_ship->add( Decimal::of( $rs->get_total() )->abs() );
				$itemized = $itemized->add( Decimal::of( $rs->get_total() )->abs() );
			}
			foreach ( $refund->get_items( 'fee' ) as $rf ) {
				$r_oth    = $r_oth->add( Decimal::of( $rf->get_total() )->abs() );
				$itemized = $itemized->add( Decimal::of( $rf->get_total() )->abs() );
			}
			$manual_gross = $r_amt->sub( $itemized );
			$manual_net   = Decimal::zero();
			$est_split    = 0;
			if ( $manual_gross->is_positive() ) {
				// Multiply before dividing so no rounded ratio is carried (exact to 6 dp).
				$manual_net = $order_total->is_positive() ? $manual_gross->mul( $order_ex_tax )->div( $order_total ) : $manual_gross;
				$r_tax      = $r_tax->add( $manual_gross->sub( $manual_net ) );
				if ( $total_tax->is_positive() ) {
					$est_split = 1;
					$flags[]   = 'refund_estimated_tax_split';
				}
			}

			// Gateway fee refund (D-07).
			$r_fee  = Decimal::zero();
			$rmode  = is_array( $fee_rule ) ? ( $fee_rule['refund'] ?? 'none' ) : 'none';
			$running = $running->add( $r_amt );
			if ( 'estimated' === $fee_source && 'prorata' === $rmode && $order_total->is_positive() ) {
				$r_fee = $fee->mul( $r_amt )->div( $order_total )->min( $fee );
			} elseif ( 'estimated' === $fee_source && 'full' === $rmode && $running->cmp( $order_total ) >= 0 ) {
				$r_fee = $fee;
			}

			$p_ref   = $p_ref->add( $r_prod )->add( $manual_net );
			$s_ref   = $s_ref->add( $r_ship );
			$o_ref   = $o_ref->add( $r_oth );
			$tax_ref = $tax_ref->add( $r_tax );
			$fee_ref = $fee_ref->add( $r_fee );

			$r_gmt     = self::gmt( $refund->get_date_created() ) ?? gmdate( 'Y-m-d H:i:s' );
			$refunds[] = array(
				'refund_id'            => $refund->get_id(),
				'order_id'             => $id,
				'currency'             => $currency,
				'is_eligible'          => $eligible,
				'refund_date_gmt'      => $r_gmt,
				'refund_date_local'    => Settings::local_date_from_gmt( $r_gmt ),
				'amount_gross'         => (string) $r_amt,
				'product_amount'       => (string) $r_prod,
				'shipping_amount'      => (string) $r_ship,
				'other_amount'         => (string) $r_oth,
				'tax_amount'           => (string) $r_tax,
				'manual_amount_net'    => (string) $manual_net,
				'cogs_reversed'        => (string) $r_cogs,
				'gateway_fee_refunded' => (string) $r_fee,
				'estimated_tax_split'  => $est_split,
			);
		}

		if ( 0 === $line_count || 0 === $missing ) {
			$completeness = 'complete';
		} elseif ( $missing === $line_count ) {
			$completeness = 'none';
		} else {
			$completeness = 'partial';
		}
		if ( $missing ) {
			$flags[] = 'missing_costs';
		}
		if ( $ship_income->is_positive() && 'none' === $ship_source ) {
			$flags[] = 'no_shipping_cost';
		}

		$order_row = array(
			'order_id'              => $id,
			'order_number'          => substr( (string) $order->get_order_number(), 0, 64 ),
			'currency'              => $currency,
			'status'                => $order->get_status(),
			'is_eligible'           => $eligible,
			'created_via'           => substr( (string) $order->get_created_via(), 0, 32 ),
			'payment_method'        => substr( (string) $order->get_payment_method(), 0, 100 ),
			'payment_method_title'  => substr( (string) $order->get_payment_method_title(), 0, 191 ),
			'date_created_gmt'      => $created_gmt,
			'date_paid_gmt'         => $paid_gmt,
			'report_date_gmt'       => $report_gmt,
			'report_date_local'     => $report_loc,
			'gross_product_sales'   => (string) $gross,
			'discounts'             => (string) $disc,
			'product_refunds'       => (string) $p_ref,
			'shipping_income'       => (string) $ship_income,
			'shipping_refunds'      => (string) $s_ref,
			'other_income'          => (string) $other,
			'other_income_refunds'  => (string) $o_ref,
			'tax_collected'         => (string) $total_tax,
			'tax_refunded'          => (string) $tax_ref,
			'order_total'           => (string) $order_total,
			'cogs_gross'            => (string) $cogs,
			'cogs_reversed'         => (string) $rev,
			'gateway_fee'           => (string) $fee,
			'gateway_fee_refunded'  => (string) $fee_ref,
			'gateway_fee_source'    => $fee_source,
			'gateway_fee_rule_json' => is_array( $fee_rule ) && 'estimated' === $fee_source ? wp_json_encode( $fee_rule ) : null,
			'shipping_cost'         => (string) $ship_cost,
			'shipping_cost_source'  => $ship_source,
			'order_expenses'        => (string) self::order_expenses( $id ),
			'cost_completeness'     => $completeness,
			'missing_cost_items'    => $missing,
			'has_estimated'         => ( $estimated || 'estimated' === $fee_source || 'estimated' === $ship_source || in_array( 'refund_estimated_tax_split', $flags, true ) ) ? 1 : 0,
			'flags'                 => substr( implode( ',', array_unique( $flags ) ), 0, 255 ),
			'calc_version'          => WVPL_CALC_VERSION,
			'synced_at_gmt'         => gmdate( 'Y-m-d H:i:s' ),
		);

		return array(
			'order'   => $order_row,
			'items'   => $items,
			'refunds' => $refunds,
		);
	}

	private static function write( int $order_id, array $data ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->replace( Schema::table( 'order_snapshots' ), $data['order'] );
		$wpdb->delete( Schema::table( 'order_item_snapshots' ), array( 'order_id' => $order_id ) );
		$wpdb->delete( Schema::table( 'refund_snapshots' ), array( 'order_id' => $order_id ) );
		foreach ( $data['items'] as $row ) {
			$wpdb->insert( Schema::table( 'order_item_snapshots' ), $row );
		}
		foreach ( $data['refunds'] as $row ) {
			$wpdb->insert( Schema::table( 'refund_snapshots' ), $row );
		}
		$wpdb->query( 'COMMIT' );
		// phpcs:enable
	}
}
