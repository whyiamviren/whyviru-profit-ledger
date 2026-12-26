<?php
/**
 * Formatting and filter helpers for admin screens.
 *
 * @package Marginly
 */

namespace Marginly\Admin;

use Marginly\Finance\Calculator;
use Marginly\Finance\Decimal;
use Marginly\Reports\ReportService;
use Marginly\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class View {

	public static function money( ?Decimal $d, string $currency ): string {
		if ( null === $d ) {
			return '<span class="marginly-na" title="' . esc_attr__( 'Not meaningful', 'marginly-profit-analytics' ) . '">' . esc_html__( 'n/a', 'marginly-profit-analytics' ) . '</span>';
		}
		$dp   = get_woocommerce_currency() === $currency ? wc_get_price_decimals() : 2;
		$html = wc_price( (float) $d->round( $dp ), array( 'currency' => $currency, 'decimals' => $dp ) );
		$cls  = $d->is_negative() ? 'marginly-neg' : '';
		return '<span class="marginly-money ' . $cls . '">' . wp_kses_post( $html ) . '</span>';
	}

	public static function pct( ?Decimal $d, int $dp = 1 ): string {
		if ( null === $d ) {
			return '<span class="marginly-na" title="' . esc_attr__( 'Not meaningful: revenue is zero or negative', 'marginly-profit-analytics' ) . '">' . esc_html__( 'n/a', 'marginly-profit-analytics' ) . '</span>';
		}
		$cls = $d->is_negative() ? 'marginly-neg' : '';
		return '<span class="' . $cls . '">' . esc_html( number_format_i18n( (float) $d->round( $dp ), $dp ) ) . '%</span>';
	}

	/**
	 * Tags and attributes our report markup uses. Output built from View helpers is
	 * passed through wp_kses() with this list right before it is echoed.
	 */
	public static function allowed_html(): array {
		$common = array( 'class' => true, 'title' => true, 'aria-hidden' => true, 'aria-label' => true, 'style' => true, 'id' => true );
		$tags   = array( 'div', 'span', 'strong', 'em', 'b', 'i', 'small', 'code', 'p', 'br', 'ul', 'li', 'tr', 'td', 'th', 'details', 'summary', 'tfoot', 'bdi' );
		$out    = array();
		foreach ( $tags as $t ) {
			$out[ $t ] = $common;
		}
		$out['td']   += array( 'colspan' => true );
		$out['th']   += array( 'colspan' => true, 'scope' => true );
		$out['a']     = $common + array( 'href' => true );
		$out['input'] = $common + array( 'type' => true, 'inputmode' => true, 'name' => true, 'value' => true, 'placeholder' => true, 'data-original' => true );
		$out['svg']   = array( 'class' => true, 'viewbox' => true, 'aria-hidden' => true, 'focusable' => true );
		$out['rect']  = array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true );
		$out['path']  = array( 'd' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'fill' => true );
		return $out;
	}

	/** Comparison badge per FINANCIAL-CALCULATIONS §11. */
	public static function change( $cur, $prev, bool $is_pct = false, bool $lower_is_better = false ): string {
		$c = Calculator::change( $cur instanceof Decimal ? $cur : null, $prev instanceof Decimal ? $prev : null, $is_pct );
		switch ( $c['type'] ) {
			case 'none':
				return '<span class="marginly-chg">' . esc_html__( 'No change', 'marginly-profit-analytics' ) . '</span>';
			case 'new':
				return '<span class="marginly-chg" title="' . esc_attr__( 'The previous period was zero, so a percentage is not meaningful.', 'marginly-profit-analytics' ) . '">' . esc_html__( 'New', 'marginly-profit-analytics' ) . '</span>';
			case 'na':
				return '<span class="marginly-chg">' . esc_html__( 'n/a', 'marginly-profit-analytics' ) . '</span>';
		}
		$v    = $c['value'];
		if ( $v->is_zero() ) {
			return '<span class="marginly-chg">' . esc_html__( 'No change', 'marginly-profit-analytics' ) . '</span>';
		}
		$up   = ! $v->is_negative() && ! $v->is_zero();
		$good = $lower_is_better ? ! $up : $up;
		$cls  = $v->is_zero() ? '' : ( $good ? 'marginly-good' : 'marginly-bad' );
		$sign = $up ? '+' : '';
		$arrow = $v->is_zero() ? '' : ( $up ? '▲ ' : '▼ ' );
		if ( 'points' === $c['type'] ) {
			$txt = $sign . number_format_i18n( (float) $v->round( 1 ), 1 ) . ' pp';
		} elseif ( 'absolute' === $c['type'] ) {
			$txt = $sign . number_format_i18n( (float) $v->round( 0 ), 0 );
		} else {
			$txt = $sign . number_format_i18n( (float) $v->round( 1 ), 1 ) . '%';
		}
		$title = 'absolute' === $c['type'] ? ' title="' . esc_attr__( 'Change in amount. The previous period was negative, so a percentage would be misleading.', 'marginly-profit-analytics' ) . '"' : '';
		return '<span class="marginly-chg ' . $cls . '"' . $title . '>' . esc_html( $arrow . $txt ) . '</span>';
	}

	/** Read and sanitise common report filters from the query string. */
	public static function filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$preset   = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : 'last_30_days';
		$after    = isset( $_GET['after'] ) ? sanitize_text_field( wp_unslash( $_GET['after'] ) ) : '';
		$before   = isset( $_GET['before'] ) ? sanitize_text_field( wp_unslash( $_GET['before'] ) ) : '';
		$currency = isset( $_GET['currency'] ) ? strtoupper( sanitize_key( wp_unslash( $_GET['currency'] ) ) ) : get_woocommerce_currency();
		$mode     = isset( $_GET['refund_mode'] ) && in_array( $_GET['refund_mode'], array( 'refund', 'order' ), true ) ? sanitize_key( $_GET['refund_mode'] ) : Settings::get( 'refund_mode' );
		$complete = ! empty( $_GET['complete_only'] );
		$compare  = isset( $_GET['compare'] ) && 'year' === $_GET['compare'] ? 'year' : 'previous';
		// phpcs:enable
		$p = ReportService::period( $preset, $after, $before );
		if ( 'year' === $compare ) {
			$tz               = wp_timezone();
			$p['prev_after']  = ( new \DateTimeImmutable( $p['after'], $tz ) )->modify( '-1 year' )->format( 'Y-m-d' );
			$p['prev_before'] = ( new \DateTimeImmutable( $p['before'], $tz ) )->modify( '-1 year' )->format( 'Y-m-d' );
		}
		return $p + array(
			'compare'       => $compare,
			'currency'      => preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : get_woocommerce_currency(),
			'refund_mode'   => $mode,
			'complete_only' => $complete,
		);
	}

	public static function filter_bar( string $page, array $f, array $extra_hidden = array(), bool $report_options = true ): void {
		$presets = array(
			'today'        => __( 'Today', 'marginly-profit-analytics' ),
			'yesterday'    => __( 'Yesterday', 'marginly-profit-analytics' ),
			'last_7_days'  => __( 'Last 7 days', 'marginly-profit-analytics' ),
			'last_30_days' => __( 'Last 30 days', 'marginly-profit-analytics' ),
			'this_month'   => __( 'This month', 'marginly-profit-analytics' ),
			'last_month'   => __( 'Previous month', 'marginly-profit-analytics' ),
			'this_year'    => __( 'This year', 'marginly-profit-analytics' ),
			'last_year'    => __( 'Previous year', 'marginly-profit-analytics' ),
			'custom'       => __( 'Custom range', 'marginly-profit-analytics' ),
		);
		echo '<form method="get" class="marginly-toolbar"><input type="hidden" name="page" value="' . esc_attr( $page ) . '">';
		foreach ( $extra_hidden as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		echo '<label class="marginly-tool"><span>' . esc_html__( 'Period', 'marginly-profit-analytics' ) . '</span><select name="range" class="marginly-range">';
		foreach ( $presets as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $f['preset'], $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<span class="marginly-custom"><label class="marginly-tool"><span>' . esc_html__( 'From', 'marginly-profit-analytics' ) . '</span><input type="date" name="after" value="' . esc_attr( $f['after'] ) . '"></label><label class="marginly-tool"><span>' . esc_html__( 'To', 'marginly-profit-analytics' ) . '</span><input type="date" name="before" value="' . esc_attr( $f['before'] ) . '"></label></span>';
		$currencies = ReportService::currencies();
		if ( count( $currencies ) > 1 ) {
			echo '<label class="marginly-tool"><span>' . esc_html__( 'Currency', 'marginly-profit-analytics' ) . '</span><select name="currency">';
			foreach ( $currencies as $c ) {
				echo '<option' . selected( $f['currency'], $c, false ) . '>' . esc_html( $c ) . '</option>';
			}
			echo '</select></label>';
		}
		if ( $report_options ) {
			echo '<label class="marginly-tool"><span>' . esc_html__( 'Count refunds on', 'marginly-profit-analytics' ) . '</span><select name="refund_mode"><option value="refund"' . selected( $f['refund_mode'], 'refund', false ) . '>' . esc_html__( 'Refund date', 'marginly-profit-analytics' ) . '</option><option value="order"' . selected( $f['refund_mode'], 'order', false ) . '>' . esc_html__( 'Order date', 'marginly-profit-analytics' ) . '</option></select></label>';
			echo '<label class="marginly-tool-check"><input type="checkbox" name="complete_only" value="1"' . checked( $f['complete_only'], true, false ) . '> ' . esc_html__( 'Complete costs only', 'marginly-profit-analytics' ) . '</label>';
		}
		echo '<button type="submit" class="button">' . esc_html__( 'Apply', 'marginly-profit-analytics' ) . '</button></form>';
		/* translators: 1: start date, 2: end date, 3: timezone */
		echo '<p class="marginly-toolbar-note">' . esc_html( sprintf( __( 'Showing %1$s to %2$s (%3$s). Amounts exclude tax.', 'marginly-profit-analytics' ), $f['after'], $f['before'], wp_timezone_string() ) ) . '</p>';
	}

	public static function export_url( string $report, array $f ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'        => 'marginly_export',
					'report'        => $report,
					'range'         => 'custom',
					'after'         => $f['after'],
					'before'        => $f['before'],
					'currency'      => $f['currency'],
					'refund_mode'   => $f['refund_mode'],
					'complete_only' => $f['complete_only'] ? 1 : 0,
				),
				admin_url( 'admin-post.php' )
			),
			'marginly_export'
		);
	}
}
