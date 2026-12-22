<?php
/**
 * CSV writer with spreadsheet formula-injection protection (SECURITY.md §4).
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Security;

defined( 'ABSPATH' ) || exit;

final class CsvEscaper {

	const DANGEROUS = array( '=', '+', '-', '@', "\t", "\r", '＝', '＋', '－', '＠' );

	/** Escape a user-controlled string cell. Numeric cells must not be passed here. */
	public static function text( $value ): string {
		$value = (string) $value;
		if ( '' === $value ) {
			return $value;
		}
		foreach ( self::DANGEROUS as $char ) {
			if ( 0 === strpos( $value, $char ) ) {
				return "'" . $value;
			}
		}
		return $value;
	}

	/** RFC 4180 line. $cells: [ [ 'text'|'num', value ], ... ]. */
	public static function line( array $cells ): string {
		$out = array();
		foreach ( $cells as $cell ) {
			list( $type, $value ) = $cell;
			$v     = 'num' === $type ? (string) $value : self::text( $value );
			$v     = str_replace( array( "\r\n", "\r" ), "\n", $v );
			$out[] = '"' . str_replace( '"', '""', $v ) . '"';
		}
		return implode( ',', $out ) . "\r\n";
	}
}
