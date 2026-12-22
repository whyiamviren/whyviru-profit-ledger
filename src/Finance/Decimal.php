<?php
/**
 * Decimal-safe monetary value (scale 6, round half up / away from zero).
 *
 * Uses bcmath when available; otherwise falls back to 64-bit integer micro-units
 * with overflow detection. Floats are never used for arithmetic.
 *
 * @package WhyviruProfitLedger
 */

namespace WhyviruProfitLedger\Finance;

defined( 'ABSPATH' ) || exit;

final class Decimal {

	const SCALE = 6;

	/** @var bool|null Force arithmetic backend (tests). null = auto. */
	public static $use_bc = null;

	/** @var string Normalised value, e.g. "-12.500000". */
	private $v;

	private function __construct( string $v ) {
		$this->v = $v;
	}

	private static function bc(): bool {
		if ( null === self::$use_bc ) {
			self::$use_bc = function_exists( 'bcadd' );
		}
		return self::$use_bc;
	}

	/**
	 * @param mixed $x int|string|float|Decimal|null.
	 */
	public static function of( $x ): self {
		if ( $x instanceof self ) {
			return $x;
		}
		if ( null === $x || '' === $x ) {
			return self::zero();
		}
		if ( is_float( $x ) ) {
			// Values coming from WooCommerce getters may be floats; stringify with enough precision, never compute with them.
			$x = rtrim( rtrim( sprintf( '%.10F', $x ), '0' ), '.' );
		}
		$x = trim( (string) $x );
		if ( '' === $x || '-' === $x ) {
			return self::zero();
		}
		if ( ! preg_match( '/^[+-]?(\d+)?(\.\d+)?$/', $x ) || '.' === $x ) {
			throw new \InvalidArgumentException( 'Invalid decimal value.' );
		}
		return new self( self::round_str( $x, self::SCALE ) );
	}

	public static function zero(): self {
		return new self( '0.000000' );
	}

	/** Round a numeric string half-up (away from zero) to $scale places. */
	private static function round_str( string $x, int $scale ): string {
		$neg = ( '-' === $x[0] );
		$x   = ltrim( $x, '+-' );
		if ( '' === $x || '.' === $x[0] ) {
			$x = '0' . $x;
		}
		$parts = explode( '.', $x . '.' );
		$int   = ltrim( $parts[0], '0' );
		$int   = '' === $int ? '0' : $int;
		$frac  = $parts[1];
		if ( strlen( $frac ) > $scale ) {
			$round_digit = (int) $frac[ $scale ];
			$frac        = substr( $frac, 0, $scale );
			if ( $round_digit >= 5 ) {
				// Add one unit in the last place.
				$digits = $int . $frac;
				$i      = strlen( $digits ) - 1;
				$carry  = 1;
				while ( $carry && $i >= 0 ) {
					$d            = (int) $digits[ $i ] + 1;
					$carry        = $d > 9 ? 1 : 0;
					$digits[ $i ] = (string) ( $d % 10 );
					$i--;
				}
				if ( $carry ) {
					$digits = '1' . $digits;
				}
				$int  = $scale > 0 ? substr( $digits, 0, strlen( $digits ) - $scale ) : $digits;
				$frac = $scale > 0 ? substr( $digits, -$scale ) : '';
				$int  = '' === $int ? '0' : $int;
			}
		}
		$frac = str_pad( $frac, $scale, '0' );
		$out  = $scale > 0 ? $int . '.' . $frac : $int;
		if ( $neg && preg_match( '/[1-9]/', $out ) ) {
			$out = '-' . $out;
		}
		return $out;
	}

	private function micros(): int {
		$neg  = '-' === $this->v[0];
		$abs  = ltrim( $this->v, '-' );
		$digs = str_replace( '.', '', $abs );
		if ( strlen( ltrim( $digs, '0' ) ) > 18 ) {
			throw new \OverflowException( 'Decimal too large for integer backend.' );
		}
		$n = (int) $digs;
		return $neg ? -$n : $n;
	}

	private static function from_micros( int $n ): self {
		$neg = $n < 0;
		$s   = str_pad( (string) abs( $n ), self::SCALE + 1, '0', STR_PAD_LEFT );
		$out = substr( $s, 0, -self::SCALE ) . '.' . substr( $s, -self::SCALE );
		return new self( ( $neg && 0 !== $n ) ? '-' . $out : $out );
	}

	private static function check_int( $r ): int {
		if ( ! is_int( $r ) ) {
			throw new \OverflowException( 'Integer overflow in Decimal arithmetic.' );
		}
		return $r;
	}

	public function add( $o ): self {
		$o = self::of( $o );
		if ( self::bc() ) {
			return new self( self::round_str( bcadd( $this->v, $o->v, self::SCALE ), self::SCALE ) );
		}
		return self::from_micros( self::check_int( $this->micros() + $o->micros() ) );
	}

	public function sub( $o ): self {
		return $this->add( self::of( $o )->neg() );
	}

	public function mul( $o ): self {
		$o = self::of( $o );
		if ( self::bc() ) {
			return new self( self::round_str( bcmul( $this->v, $o->v, self::SCALE + 2 ), self::SCALE ) );
		}
		$a = $this->micros();
		$b = $o->micros();
		$p = self::check_int( $a * $b ); // micro^2
		return self::from_micros( self::div_round( $p, 1000000 ) );
	}

	/** Division; returns null when dividing by zero. */
	public function div( $o ): ?self {
		$o = self::of( $o );
		if ( $o->is_zero() ) {
			return null;
		}
		if ( self::bc() ) {
			return new self( self::round_str( bcdiv( $this->v, $o->v, self::SCALE + 2 ), self::SCALE ) );
		}
		$a = self::check_int( $this->micros() * 1000000 );
		return self::from_micros( self::div_round( $a, $o->micros() ) );
	}

	/** Integer division rounding half away from zero. */
	private static function div_round( int $a, int $b ): int {
		$q   = intdiv( $a, $b );
		$r   = $a % $b;
		$neg = ( $a < 0 ) !== ( $b < 0 );
		if ( 0 !== $r && abs( $r ) * 2 >= abs( $b ) ) {
			$q += $neg ? -1 : 1;
		}
		return $q;
	}

	public function neg(): self {
		if ( $this->is_zero() ) {
			return $this;
		}
		return new self( '-' === $this->v[0] ? substr( $this->v, 1 ) : '-' . $this->v );
	}

	public function abs(): self {
		return '-' === $this->v[0] ? $this->neg() : $this;
	}

	public function cmp( $o ): int {
		$d = $this->sub( $o );
		if ( $d->is_zero() ) {
			return 0;
		}
		return $d->is_negative() ? -1 : 1;
	}

	public function is_zero(): bool {
		return ! preg_match( '/[1-9]/', $this->v );
	}

	public function is_negative(): bool {
		return '-' === $this->v[0];
	}

	public function is_positive(): bool {
		return ! $this->is_zero() && ! $this->is_negative();
	}

	public function min( $o ): self {
		$o = self::of( $o );
		return $this->cmp( $o ) <= 0 ? $this : $o;
	}

	/** Raw 6-dp string. */
	public function __toString(): string {
		return $this->v;
	}

	/** Rounded string for display/export (half up). */
	public function round( int $places ): string {
		return self::round_str( $this->v, $places );
	}
}
