<?php
/**
 * Media
 *
 * Passes the fonts, vendor icons, images and videos of the banner on, from fixed
 * hosts. Nothing signs them, so only these types of files go through.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

use Axeptio\Plugin\Models\Sdk_Delivery;

class Media {

	/**
	 * Largest file, and largest part of a video in one answer.
	 */
	const MAX_BYTES  = 2097152;
	const VIDEO_PART = 1048576;

	/**
	 * Both image hosts have videos, and still images of them.
	 */
	const IMAGE_OR_VIDEO = '~^(?:image/(?:png|jpeg|gif|webp|avif|svg\+xml)|video/(?:mp4|webm|ogg|quicktime))$~D';

	/**
	 * Content types accepted from each host. SVG can hold scripts: the policy sent
	 * with every file keeps them from running.
	 */
	const TYPES  = array(
		'fonts'    => '~^(?:text/css|font/(?:woff2?|ttf|otf))$~D',
		'favicons' => '~^image/(?:png|jpeg|gif|webp|avif|svg\+xml|x-icon|vnd\.microsoft\.icon)$~D',
		'images'   => self::IMAGE_OR_VIDEO,
		'videos'   => self::IMAGE_OR_VIDEO,
	);
	const POLICY = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

	/**
	 * Transformations of the image hosts the SDK asks for, with the form of their
	 * values. Any other one is left out, so it cannot fill the cache with variants.
	 */
	const TRANSFORMATIONS = array(
		'auto'        => '/^[a-z]{1,16}(?:,[a-z]{1,16}){0,2}$/D',
		'crop'        => '/^[a-z]{1,16}(?:,[a-z]{1,16}){0,2}$/D',
		'dpr'         => '/^[1-5](?:\.[0-9]{1,2})?$/D',
		'fit'         => '/^[a-z]{1,16}$/D',
		'fm'          => '/^[a-z0-9]{1,8}$/D',
		'h'           => '/^[0-9]{1,4}$/D',
		'q'           => '/^[0-9]{1,3}$/D',
		'video-aq'    => '/^[a-z]{1,16}$/D',
		'video-codec' => '/^[a-z0-9]{1,16}$/D',
		'w'           => '/^[0-9]{1,4}$/D',
	);

	/**
	 * Browser caching of each host. The font stylesheet depends on the browser.
	 */
	const CACHE = array(
		'fonts'    => 'private, max-age=86400',
		'favicons' => 'public, max-age=604800',
		'images'   => 'public, max-age=31536000',
		'videos'   => 'public, max-age=31536000',
	);

	/**
	 * Find the font, icon, image or video that a request asks for.
	 *
	 * @param string                $path  Path below the base path.
	 * @param array<string, string> $query Query parameters.
	 * @return string Namespace, path and query at the media host. Empty when the request asks for something else.
	 */
	public static function match( string $path, array $query ): string {
		// Decoded then encoded again, so the server reads the same segments as this check.
		$segments = array_map( 'rawurldecode', explode( '/', $path ) );
		foreach ( $segments as $segment ) {
			if ( ! Endpoint::is_short_text( $segment ) || in_array( $segment, array( '.', '..' ), true ) || preg_match( '#[/\\\\]#', $segment ) ) {
				return '';
			}
		}

		$path = implode( '/', $segments );
		if ( 'fonts/fonts.googleapis.com/css' === $path ) {
			$names = array( 'family', 'display', 'ax-prefix' );
		} elseif ( 'fonts/fonts.gstatic.com/l/font' === $path ) {
			$names = array( 'kit', 'skey', 'v' );
		} elseif ( preg_match( '#^fonts/fonts\.gstatic\.com/s/[^/]+/[^/]+/[^/]+$#D', $path ) ) {
			$names = array();
		} elseif ( 'favicons/favicons' === $path ) {
			$names = array( 'domain', 'sz' );
		} elseif ( preg_match( '#^(?:images|videos)/.#', $path ) ) {
			$names = array();
			foreach ( self::TRANSFORMATIONS as $name => $pattern ) {
				if ( preg_match( $pattern, $query[ $name ] ?? '' ) ) {
					$names[] = $name;
				}
			}
		} else {
			return '';
		}

		$query = array_filter(
			array_intersect_key( $query, array_flip( $names ) ),
			function ( string $value ): bool {
				return strlen( $value ) <= 2048 && ! preg_match( '/[\x00-\x1f\x7f]/', $value );
			}
		);
		ksort( $query );
		return implode( '/', array_map( 'rawurlencode', $segments ) ) . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	/**
	 * Serve a font, an icon, an image or a video. The hosts learn nothing about the
	 * visitor but the formats the browser reads.
	 *
	 * @param string $target Namespace, path and query.
	 * @return void
	 */
	public static function serve( string $target ) {
		list( $name, $path ) = explode( '/', $target, 2 );

		$headers = self::get_request_headers( $name );
		$files   = in_array( $name, array( 'favicons', 'images' ), true ) ? Delivery::get_files() : null;
		$id      = $headers['Accept'] . ' ' . $target;
		$kept    = $files ? $files->read_media( $id ) : null;
		if ( $kept ) {
			self::respond( 200, $name, $kept[0], $kept[1] );
			return;
		}

		$response = Origin::read_media( $name, $path, $headers, self::MAX_BYTES );
		$status   = (int) wp_remote_retrieve_response_code( $response );
		$type     = wp_remote_retrieve_header( $response, 'content-type' );
		$type     = strtolower( trim( explode( ';', is_string( $type ) ? $type : '' )[0] ) );
		$bytes    = wp_remote_retrieve_body( $response );
		if ( ! in_array( $status, array( 200, 206 ), true ) || ! preg_match( self::TYPES[ $name ], $type ) || strlen( $bytes ) > self::MAX_BYTES ) {
			Endpoint::respond( $status >= 400 && $status < 500 ? 404 : 502, Endpoint::TEXT, 'Not available' );
			return;
		}

		if ( 'text/css' === $type ) {
			// The stylesheet names its font files at their own host.
			$bytes = str_replace( Origin::MEDIA['fonts'], Sdk_Delivery::get_base_url() . '/fonts/', $bytes );
		}
		$range = wp_remote_retrieve_header( $response, 'content-range' );
		self::respond( $status, $name, $type, $bytes, 206 === $status && is_string( $range ) ? $range : '' );
		if ( $files && 200 === $status && 0 === strpos( $type, 'image/' ) ) {
			$files->write_media( $id, $type, $bytes );
		}
	}

	/**
	 * Get the headers to send to a host.
	 *
	 * @param string $name Namespace.
	 * @return array<string, string>
	 */
	private static function get_request_headers( string $name ): array {
		$server  = wp_unslash( $_SERVER );
		$accept  = isset( $server['HTTP_ACCEPT'] ) && is_string( $server['HTTP_ACCEPT'] ) ? $server['HTTP_ACCEPT'] : '';
		$formats = array_filter(
			array( 'image/avif', 'image/webp' ),
			function ( string $format ) use ( $accept ): bool {
				return false !== strpos( $accept, $format );
			}
		);
		$headers = array(
			'Accept'     => implode( ',', array_merge( $formats, array( '*/*' ) ) ),
			// The font format depends on the browser.
			'User-Agent' => 'fonts' === $name ? Endpoint::get_visitor_headers()['User-Agent'] : '',
		);

		// In parts, so that PHP never holds a whole video.
		if ( self::IMAGE_OR_VIDEO === self::TYPES[ $name ] && preg_match( '/^bytes=([0-9]{1,12})-([0-9]{0,12})$/D', $server['HTTP_RANGE'] ?? '', $range ) ) {
			$last             = (int) $range[1] + self::VIDEO_PART - 1;
			$headers['Range'] = "bytes={$range[1]}-" . ( '' === $range[2] ? $last : min( $last, (int) $range[2] ) );
		}
		return $headers;
	}

	/**
	 * Send a font, an icon, an image or a video.
	 *
	 * @param int    $status HTTP status.
	 * @param string $name   Namespace.
	 * @param string $type   Content type.
	 * @param string $bytes  File content.
	 * @param string $range  Part of the file it is, empty for all of it.
	 * @return void
	 */
	private static function respond( int $status, string $name, string $type, string $bytes, string $range = '' ) {
		$headers = array(
			'Content-Length'          => (string) strlen( $bytes ),
			'Content-Security-Policy' => self::POLICY,
			'Vary'                    => 'Accept',
		);
		if ( 0 === strpos( $type, 'video/' ) ) {
			$headers['Accept-Ranges'] = 'bytes';
		}
		if ( preg_match( '#^bytes [0-9]+-[0-9]+/[0-9]+$#D', $range ) ) {
			$headers['Content-Range'] = $range;
		}
		Endpoint::respond( $status, 'text/css' === $type ? 'text/css; charset=utf-8' : $type, $bytes, self::CACHE[ $name ], $headers );
	}
}
