<?php
/**
 * Settings (option wvpl_settings, autoload off).
 *
 * Gateway fee and shipping cost rules are stored here in this build; snapshots copy
 * the applied rule values, so editing a rule never changes historical orders.
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Support;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public static function defaults(): array {
		return array(
			'eligible_statuses'        => array( 'processing', 'completed' ),
			'refund_mode'              => 'refund',          // refund | order (D-04).
			'cogs_reversal_mode'       => 'restocked',       // restocked | never | always (D-06).
			'use_native_cogs'          => 'auto',            // auto | never (D-03).
			'gateway_fee_rules'        => array(),           // [ method => [fixed, rate, base(incl|excl), refund(none|full|prorata)] ].
			'shipping_cost_rules'      => array(),           // [ method_id => [fixed, per_item] ].
			'remove_data_on_uninstall' => false,
		);
	}

	public static function all(): array {
		$s = get_option( 'wvpl_settings', array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function update( array $values ): void {
		$before = self::all();
		$after  = array_merge( $before, $values );
		update_option( 'wvpl_settings', $after, false );
		Audit::log( 'settings_changed', 'settings', 0, $before, $after );
		update_option( 'wvpl_cache_generation', (int) get_option( 'wvpl_cache_generation', 0 ) + 1, false );
	}

	/** Store timezone helpers. */
	public static function tz(): \DateTimeZone {
		return wp_timezone();
	}

	public static function local_date_from_gmt( string $gmt ): string {
		$d = new \DateTimeImmutable( $gmt, new \DateTimeZone( 'UTC' ) );
		return $d->setTimezone( self::tz() )->format( 'Y-m-d' );
	}
}
