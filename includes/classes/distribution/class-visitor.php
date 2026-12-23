<?php
/**
 * Visitor
 *
 * What the website knows about the visitor of a request, as headers for Axeptio.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

class Visitor {

	/**
	 * Address ranges of Cloudflare: https://www.cloudflare.com/ips/
	 */
	const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Headers of the browser that Axeptio receives unchanged. Cookie and
	 * Authorization are never among them: they carry WordPress sessions.
	 */
	const BROWSER_HEADERS = array(
		'CONTENT_TYPE'         => 'Content-Type',
		'HTTP_USER_AGENT'      => 'User-Agent',
		'HTTP_ACCEPT_LANGUAGE' => 'Accept-Language',
		'HTTP_ORIGIN'          => 'Origin',
		'HTTP_REFERER'         => 'Referer',
	);

	const MAX_HEADER_LENGTH = 2048;

	/**
	 * Get the headers to send to Axeptio for a request.
	 *
	 * @param array<string, mixed> $server Server variables of the request.
	 * @return array<string, string>
	 */
	public static function get_headers( array $server ): array {
		$headers = array(
			// Without one, WordPress would send its own version and the website URL.
			'User-Agent' => '',
		);
		foreach ( self::BROWSER_HEADERS as $name => $header ) {
			$value = self::get_text( $server, $name );
			if ( '' !== $value && strlen( $value ) <= self::MAX_HEADER_LENGTH && ! preg_match( '/[\x00-\x1f\x7f]/', $value ) ) {
				$headers[ $header ] = $value;
			}
		}

		// The first address of the list is the visitor, whatever CDN or proxy stands in
		// front of the website. A visitor can write one, but only misleads the answer
		// to that same request.
		$connected = self::get_address( self::get_text( $server, 'REMOTE_ADDR' ) );
		$hops      = array_filter( array_map( array( self::class, 'get_address' ), explode( ',', self::get_text( $server, 'HTTP_X_FORWARDED_FOR' ) ) ), array( self::class, 'is_public' ) );
		$address   = $hops ? reset( $hops ) : $connected;
		if ( self::is_cloudflare( $connected ) || ( $hops && self::is_cloudflare( end( $hops ) ) ) ) {
			$address = self::get_address( self::get_text( $server, 'HTTP_CF_CONNECTING_IP' ) );
			$country = self::get_text( $server, 'HTTP_CF_IPCOUNTRY' );
			// XX means that Cloudflare does not know.
			if ( preg_match( '/^[A-Z]{2}$/D', $country ) && 'XX' !== $country ) {
				$headers['X-Viewer-Country'] = $country;
			}
		}
		// Without this header, Axeptio would locate the server of this website instead.
		$headers['X-Viewer-Ip'] = self::is_public( $address ) ? $address : 'unknown';
		return $headers;
	}

	/**
	 * Get a server variable.
	 *
	 * @param array<string, mixed> $server Server variables.
	 * @param string               $name   Name.
	 * @return string Empty when it is missing.
	 */
	private static function get_text( array $server, string $name ): string {
		return isset( $server[ $name ] ) && is_string( $server[ $name ] ) ? $server[ $name ] : '';
	}

	/**
	 * Get an IP address in one spelling: IPv4 inside IPv6 becomes IPv4.
	 *
	 * @param string $text Text.
	 * @return string Empty when the text is not an address.
	 */
	private static function get_address( string $text ): string {
		$text = (string) preg_replace( '/^::ffff:(?=\d+\.)/i', '', trim( $text ) );
		return (string) filter_var( $text, FILTER_VALIDATE_IP );
	}

	/**
	 * Whether an address belongs to the public internet.
	 *
	 * @param string $address IP address.
	 * @return bool
	 */
	private static function is_public( string $address ): bool {
		return false !== filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Whether an address belongs to Cloudflare.
	 *
	 * @param string $address IP address, or an empty string.
	 * @return bool
	 */
	private static function is_cloudflare( string $address ): bool {
		$packed = '' === $address ? '' : (string) inet_pton( $address );
		foreach ( self::CLOUDFLARE_RANGES as $range ) {
			list( $network, $bits ) = explode( '/', $range );

			$network = (string) inet_pton( $network );
			$bytes   = intdiv( (int) $bits, 8 );
			$mask    = chr( 0xff << ( 8 - (int) $bits % 8 ) & 0xff );
			if ( strlen( $packed ) === strlen( $network )
				&& substr( $packed, 0, $bytes ) === substr( $network, 0, $bytes )
				&& ( $packed[ $bytes ] & $mask ) === ( $network[ $bytes ] & $mask )
			) {
				return true;
			}
		}
		return false;
	}
}
