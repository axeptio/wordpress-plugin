<?php
/**
 * Canonical JSON
 *
 * JSON Canonicalization Scheme (RFC 8785). The publisher signs the canonical
 * form of a payload, so both sides must print the same bytes for the same data.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

class Canonical_Json {

	/**
	 * Decode JSON text. Objects become stdClass, so `{}` and `[]` stay different.
	 *
	 * @param string $json JSON text.
	 * @return mixed
	 * @throws \JsonException When the text is not JSON.
	 */
	public static function decode( string $json ) {
		return json_decode( $json, false, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * Get the canonical text of a decoded value.
	 *
	 * @param mixed $value Value made of stdClass, lists and scalars.
	 * @return string UTF-8 text.
	 * @throws \InvalidArgumentException When the value is not JSON data.
	 */
	public static function encode( $value ): string {
		if ( is_int( $value ) || is_float( $value ) ) {
			return self::encode_number( (float) $value );
		}

		if ( is_array( $value ) ) {
			return '[' . implode( ',', array_map( array( self::class, 'encode' ), $value ) ) . ']';
		}

		if ( $value instanceof \stdClass ) {
			return self::encode_object( $value );
		}

		if ( null === $value || is_bool( $value ) || is_string( $value ) ) {
			return self::encode_scalar( $value );
		}

		throw new \InvalidArgumentException( 'The value is not JSON data.' );
	}

	/**
	 * Print an object, its keys sorted by UTF-16 code units.
	 *
	 * UTF-8 bytes sort like code points. UTF-16 differs in one place: U+E000 to
	 * U+FFFF (lead bytes EE and EF) come after the supplementary planes (lead
	 * bytes F0 to F4), so the two lead bytes are raised above F4 to compare.
	 *
	 * @param \stdClass $value Object.
	 * @return string
	 */
	private static function encode_object( \stdClass $value ): string {
		$members = array();
		foreach ( get_object_vars( $value ) as $key => $member ) {
			$key       = (string) $key;
			$members[] = array(
				strtr( $key, "\xEE\xEF", "\xFE\xFF" ),
				self::encode_scalar( $key ) . ':' . self::encode( $member ),
			);
		}

		usort(
			$members,
			function ( array $a, array $b ): int {
				return strcmp( $a[0], $b[0] );
			}
		);

		return '{' . implode( ',', array_column( $members, 1 ) ) . '}';
	}

	/**
	 * Print a string, a boolean or null.
	 *
	 * The native encoder is used because wp_json_encode() repairs invalid text
	 * instead of refusing it.
	 *
	 * @param string|bool|null $value Value.
	 * @return string
	 * @throws \InvalidArgumentException When a string is not valid UTF-8.
	 */
	private static function encode_scalar( $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$text = json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS );
		if ( false === $text ) {
			throw new \InvalidArgumentException( 'The text is not valid UTF-8.' );
		}
		return $text;
	}

	/**
	 * Print a number as ECMAScript does: the fewest digits that read back as the
	 * same double, whatever the `precision` settings of the server are.
	 *
	 * @param float $value Number.
	 * @return string
	 * @throws \InvalidArgumentException When the number is not finite.
	 */
	private static function encode_number( float $value ): string {
		if ( ! is_finite( $value ) ) {
			throw new \InvalidArgumentException( 'The number is not finite.' );
		}
		if ( 0.0 === $value ) {
			return '0';
		}

		$sign  = $value < 0 ? '-' : '';
		$value = abs( $value );
		for ( $size = 0; $size < 17; $size++ ) {
			list( $mantissa, $exponent ) = explode( 'e', sprintf( '%.' . $size . 'e', $value ) );

			$digits = (string) preg_replace( '/\D/', '', $mantissa );
			$scale  = (int) $exponent - $size;
			if ( (float) ( $digits . 'e' . $scale ) === $value ) {
				break;
			}
			// Doubles are twice as sparse above a power of two as below it, so the next
			// decimal up can read back as the number when the nearest one does not.
			$next = (string) ( (int) $digits + 1 );
			if ( (float) ( $next . 'e' . $scale ) === $value ) {
				$digits = $next;
				break;
			}
		}

		$exponent = $scale + strlen( $digits ) - 1;
		$digits   = rtrim( $digits, '0' );
		$length   = strlen( $digits );

		if ( $exponent < -6 || $exponent > 20 ) {
			$fraction = $length > 1 ? '.' . substr( $digits, 1 ) : '';
			return $sign . $digits[0] . $fraction . 'e' . ( $exponent < 0 ? '-' : '+' ) . abs( $exponent );
		}
		if ( $exponent < 0 ) {
			return $sign . '0.' . str_repeat( '0', -$exponent - 1 ) . $digits;
		}
		if ( $length <= $exponent + 1 ) {
			return $sign . str_pad( $digits, $exponent + 1, '0' );
		}
		return $sign . substr( $digits, 0, $exponent + 1 ) . '.' . substr( $digits, $exponent + 1 );
	}
}
