<?php
/**
 * Endpoint
 *
 * Answers the requests of the SDK v2 below the base path. The web server answers
 * the mirrored files itself; the rest comes here.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

use Axeptio\Plugin\Models\Sdk_Delivery;
use Axeptio\Plugin\Module;

class Endpoint extends Module {

	/**
	 * Largest request bodies.
	 */
	const MAX_CONSENT_BYTES   = 16384;
	const MAX_ANALYTICS_BYTES = 65536;

	/**
	 * Largest font, icon or image, and largest part of a video in one answer.
	 */
	const MAX_MEDIA_BYTES = 4194304;
	const VIDEO_PART      = 1048576;

	/**
	 * Both image hosts have videos, and still images of them.
	 */
	const IMAGE_OR_VIDEO = '~^(?:image/(?:png|jpeg|gif|webp|avif|svg\+xml)|video/(?:mp4|webm|ogg|quicktime))$~D';

	/**
	 * Content types accepted from each media host. SVG can hold scripts: the policy
	 * sent with every file keeps them from running.
	 */
	const MEDIA_TYPES  = array(
		'fonts'    => '~^(?:text/css|font/(?:woff2?|ttf|otf))$~D',
		'favicons' => '~^image/(?:png|jpeg|gif|webp|avif|svg\+xml|x-icon|vnd\.microsoft\.icon)$~D',
		'images'   => self::IMAGE_OR_VIDEO,
		'videos'   => self::IMAGE_OR_VIDEO,
	);
	const MEDIA_POLICY = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

	/**
	 * Browser caching of each media host. The font stylesheet depends on the browser.
	 */
	const MEDIA_CACHE = array(
		'fonts'    => 'private, max-age=86400',
		'favicons' => 'public, max-age=604800',
		'images'   => 'public, max-age=31536000',
		'videos'   => 'public, max-age=31536000',
	);

	const VENDOR_LIST_TRANSIENT = 'axeptio_sdk_vendor_list';

	/**
	 * Browser caching of the bootstrap, as the Axeptio origin sets it.
	 */
	const BOOTSTRAP_CACHE = 'private, max-age=3600, stale-while-revalidate=3600';

	/**
	 * Browser caching of the bootstrap when the origin did not choose it.
	 */
	const FALLBACK_CACHE = 'private, max-age=300';

	const IMMUTABLE_CACHE = 'public, max-age=31536000, immutable';
	const NO_CACHE        = 'no-store';

	const JAVASCRIPT = 'application/javascript; charset=utf-8';
	const JSON       = 'application/json; charset=utf-8';
	const CSV        = 'text/csv; charset=utf-8';
	const TEXT       = 'text/plain; charset=utf-8';

	/**
	 * The endpoint exists only when the plugin serves the SDK v2.
	 *
	 * @return bool
	 */
	public function can_register() {
		return Delivery::is_proxy_enabled();
	}

	/**
	 * Register the endpoint, before WordPress parses the request.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'serve' ), 9 );
	}

	/**
	 * Answer the request when it is below the base path.
	 *
	 * @return void
	 */
	public function serve() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification -- match() accepts known requests only, and the SDK has no WordPress nonce.
		$path = explode( '?', wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), 2 )[0];
		$base = wp_parse_url( Sdk_Delivery::get_base_url(), PHP_URL_PATH ) . '/';
		if ( 0 !== strpos( $path, $base ) ) {
			return;
		}

		// Page cache plugins could otherwise store the answer of one visitor for another.
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by cache plugins.

		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		$route  = self::match( $method, substr( $path, strlen( $base ) ), wp_unslash( $_GET ), Delivery::get_client_id() ) ?? self::route( '' );
		// phpcs:enable

		switch ( $route['name'] ) {
			case 'bootstrap':
				$this->serve_bootstrap( $route['query'] );
				break;
			case 'file':
				$this->serve_file( $route['target'] );
				break;
			case 'vendor-list':
				$this->serve_vendor_list();
				break;
			case 'media':
				$this->serve_media( $route['target'] );
				break;
			case 'consent':
				$this->forward_consent( $method, $route['target'] );
				break;
			case 'analytics':
				$this->forward_analytics( $route['target'] );
				break;
			default:
				self::respond( 404, self::TEXT, 'Not found' );
		}
		exit;
	}

	/**
	 * Find what a request asks for.
	 *
	 * @param string               $method    HTTP method.
	 * @param string               $path      Path below the base path, as the browser sent it.
	 * @param array<string, mixed> $query     Query parameters.
	 * @param string               $client_id Axeptio project ID of this website.
	 * @return array{name: string, target: string, query: array<string, string>}|null Null when the endpoint does not answer such a request.
	 */
	public static function match( string $method, string $path, array $query, string $client_id ): ?array {
		$query = array_filter( $query, 'is_string' );

		if ( 'GET' === $method ) {
			if ( "sdk/{$client_id}/bootstrap" === $path ) {
				$accepted = array();
				if ( preg_match( '/^[a-z]{2,3}(-[a-z0-9]{1,8})*$/iD', $query['axlang'] ?? '' ) ) {
					$accepted['axlang'] = $query['axlang'];
				}
				if ( self::is_short_text( $query['axv'] ?? '' ) ) {
					$accepted['axv'] = $query['axv'];
				}
				return self::route( 'bootstrap', '', $accepted );
			}
			if ( 'sdk/' . Origin::VENDOR_LIST === $path ) {
				return self::route( 'vendor-list' );
			}
			if ( 0 === strpos( $path, "sdk/{$client_id}/" ) ) {
				return self::route( 'file', substr( $path, strlen( 'sdk/' ) ) );
			}
			$media = self::match_media( $path, $query );
			if ( '' !== $media ) {
				return self::route( 'media', $media );
			}
		}

		$project = "v2/projects/{$client_id}";
		if ( "consent/{$project}/consents" === $path && 'POST' === $method ) {
			return self::route( 'consent', "{$project}/consents" );
		}
		if ( "consent/{$project}/consents" === $path && 'GET' === $method ) {
			$subject = array_filter( array_intersect_key( $query, array_flip( array( 'canonicalId', 'tempId' ) ) ), array( self::class, 'is_short_text' ) );
			return self::route( 'consent', "{$project}/consents?" . http_build_query( $subject, '', '&', PHP_QUERY_RFC3986 ) );
		}
		if ( 'POST' === $method && preg_match( "#^consent/{$project}/data-subject/([^/]+)/ids$#D", $path, $matches ) ) {
			// Decoded then encoded again, so the server reads the same segment as this check.
			$subject = rawurldecode( $matches[1] );
			if ( self::is_short_text( $subject ) && ! in_array( $subject, array( '.', '..' ), true ) && ! preg_match( '#[/\\\\]#', $subject ) ) {
				return self::route( 'consent', "{$project}/data-subject/" . rawurlencode( $subject ) . '/ids' );
			}
		}
		if ( 'POST' === $method && 'api/v1/analytics/evts' === $path ) {
			return self::route( 'analytics', 'v1/analytics/evts' );
		}
		return null;
	}

	/**
	 * Find the font, icon, image or video that a request asks for.
	 *
	 * @param string                $path  Path below the base path.
	 * @param array<string, string> $query Query parameters.
	 * @return string Namespace, path and query at the media host. Empty when the request asks for something else.
	 */
	private static function match_media( string $path, array $query ): string {
		// Decoded then encoded again, so the server reads the same segments as this check.
		$segments = array_map( 'rawurldecode', explode( '/', $path ) );
		foreach ( $segments as $segment ) {
			if ( ! self::is_short_text( $segment ) || in_array( $segment, array( '.', '..' ), true ) || preg_match( '#[/\\\\]#', $segment ) ) {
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
			// Every transformation of the image host, except those that draw a text or another image.
			$names = preg_grep( '/^(?!txt|mark|blend)[a-z][a-z0-9-]{0,31}$/D', array_map( 'strval', array_keys( $query ) ) );
		} else {
			return '';
		}

		$query = array_filter(
			array_intersect_key( $query, array_flip( (array) $names ) ),
			function ( string $value ): bool {
				return strlen( $value ) <= 2048 && ! preg_match( '/[\x00-\x1f\x7f]/', $value );
			}
		);
		ksort( $query );
		return implode( '/', array_map( 'rawurlencode', $segments ) ) . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	/**
	 * Describe what a request asks for.
	 *
	 * @param string                $name   Name of the answer.
	 * @param string                $target Store key, or path at Axeptio.
	 * @param array<string, string> $query  Accepted query parameters.
	 * @return array{name: string, target: string, query: array<string, string>}
	 */
	private static function route( string $name, string $target = '', array $query = array() ): array {
		return array(
			'name'   => $name,
			'target' => $target,
			'query'  => $query,
		);
	}

	/**
	 * Whether a value is a short text without control characters.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	private static function is_short_text( string $value ): bool {
		return 1 === preg_match( '/^[^\p{Cc}]{1,200}$/uD', $value );
	}

	/**
	 * Serve the script that starts the SDK.
	 *
	 * @param array<string, string> $query Language and configuration version.
	 * @return void
	 */
	private function serve_bootstrap( array $query ) {
		$packages = Delivery::get_packages();
		if ( ! $packages ) {
			self::respond( 503, self::TEXT, 'No SDK' );
			return;
		}

		$composer = new Bootstrap_Composer( Delivery::get_client_id(), Origin::current(), $packages );
		$script   = $composer->compose( Sdk_Delivery::get_base_url(), self::get_visitor_headers( array( 'Accept-Language', 'X-Viewer-Ip', 'X-Viewer-Country' ) ), $query );
		if ( null === $script ) {
			self::respond( 503, self::TEXT, 'No SDK' );
		} else {
			self::respond( 200, self::JAVASCRIPT, $script, $composer->is_fallback() ? self::FALLBACK_CACHE : self::BOOTSTRAP_CACHE );
		}
		if ( $composer->needs_refresh() ) {
			Delivery::request_refresh();
		}
	}

	/**
	 * Serve a mirrored file that the web server did not serve itself.
	 *
	 * @param string $key Store key.
	 * @return void
	 */
	private function serve_file( string $key ) {
		$packages = Delivery::get_packages();
		$bytes    = $packages ? $packages->get_asset( $key ) : null;
		if ( null === $bytes ) {
			self::respond( 404, self::TEXT, 'Not found' );
			return;
		}
		self::respond( 200, '.json' === substr( $key, -5 ) ? self::JSON : self::JAVASCRIPT, $bytes, self::IMMUTABLE_CACHE );
	}

	/**
	 * Serve the list of TCF vendors.
	 *
	 * No descriptor names the list, so it is data only: its type and `nosniff` keep
	 * a browser from running it.
	 *
	 * @return void
	 */
	private function serve_vendor_list() {
		$list = get_transient( self::VENDOR_LIST_TRANSIENT );
		if ( ! is_string( $list ) ) {
			try {
				$list = Origin::current()->read( Origin::VENDOR_LIST );
			} catch ( Refusal $refusal ) {
				$list = '';
			}
			set_transient( self::VENDOR_LIST_TRANSIENT, $list, '' === $list ? MINUTE_IN_SECONDS : HOUR_IN_SECONDS );
		}
		if ( '' === $list ) {
			self::respond( 503, self::TEXT, 'No vendor list' );
			return;
		}
		self::respond( 200, self::CSV, $list, 'public, max-age=3600' );
	}

	/**
	 * Serve a font, an icon, an image or a video. The media hosts learn nothing
	 * about the visitor but the formats the browser reads.
	 *
	 * @param string $target Namespace, path and query.
	 * @return void
	 */
	private function serve_media( string $target ) {
		list( $name, $path ) = explode( '/', $target, 2 );

		$visitor = wp_unslash( $_SERVER );
		$accept  = isset( $visitor['HTTP_ACCEPT'] ) && is_string( $visitor['HTTP_ACCEPT'] ) ? $visitor['HTTP_ACCEPT'] : '';
		$formats = array_filter(
			array( 'image/avif', 'image/webp' ),
			function ( string $format ) use ( $accept ): bool {
				return false !== strpos( $accept, $format );
			}
		);
		$headers = array(
			'Accept'     => implode( ',', array_merge( $formats, array( '*/*' ) ) ),
			'User-Agent' => 'fonts' === $name ? self::get_visitor_headers()['User-Agent'] : '',
		);

		$is_kept = in_array( $name, array( 'favicons', 'images' ), true );
		$files   = $is_kept ? Delivery::get_files() : null;
		$id      = $headers['Accept'] . ' ' . $target;
		$media   = $files ? $files->read_media( $id ) : null;
		if ( $media ) {
			self::respond_media( 200, $name, $media[0], $media[1] );
			return;
		}

		// In parts, so that PHP never holds a whole video.
		if ( self::IMAGE_OR_VIDEO === self::MEDIA_TYPES[ $name ] && preg_match( '/^bytes=([0-9]{1,12})-([0-9]{0,12})$/D', $visitor['HTTP_RANGE'] ?? '', $range ) ) {
			$last             = (int) $range[1] + self::VIDEO_PART - 1;
			$headers['Range'] = "bytes={$range[1]}-" . ( '' === $range[2] ? $last : min( $last, (int) $range[2] ) );
		}

		$response = Origin::read_media( $name, $path, $headers, self::MAX_MEDIA_BYTES );
		$status   = (int) wp_remote_retrieve_response_code( $response );
		$type     = wp_remote_retrieve_header( $response, 'content-type' );
		$type     = strtolower( trim( explode( ';', is_string( $type ) ? $type : '' )[0] ) );
		$bytes    = wp_remote_retrieve_body( $response );
		if ( ! in_array( $status, array( 200, 206 ), true ) || ! preg_match( self::MEDIA_TYPES[ $name ], $type ) || strlen( $bytes ) > self::MAX_MEDIA_BYTES ) {
			self::respond( $status >= 400 && $status < 500 ? 404 : 502, self::TEXT, 'Not available' );
			return;
		}

		$extra = array();
		if ( 'text/css' === $type ) {
			// The stylesheet names its font files at their own host.
			$bytes = str_replace( Origin::MEDIA['fonts'], Sdk_Delivery::get_base_url() . '/fonts/', $bytes );
		}
		if ( 0 === strpos( $type, 'video/' ) ) {
			$extra['Accept-Ranges'] = 'bytes';
			$content_range          = wp_remote_retrieve_header( $response, 'content-range' );
			if ( 206 === $status && is_string( $content_range ) && preg_match( '#^bytes [0-9]+-[0-9]+/[0-9]+$#D', $content_range ) ) {
				$extra['Content-Range'] = $content_range;
			}
		}
		self::respond_media( $status, $name, $type, $bytes, $extra );
		if ( $files && 200 === $status && 0 === strpos( $type, 'image/' ) ) {
			$files->write_media( $id, $type, $bytes );
		}
	}

	/**
	 * Send a font, an icon, an image or a video.
	 *
	 * @param int                   $status HTTP status.
	 * @param string                $name   Namespace.
	 * @param string                $type   Content type.
	 * @param string                $bytes  File content.
	 * @param array<string, string> $extra  Other headers.
	 * @return void
	 */
	private static function respond_media( int $status, string $name, string $type, string $bytes, array $extra = array() ) {
		self::respond(
			$status,
			'text/css' === $type ? 'text/css; charset=utf-8' : $type,
			$bytes,
			self::MEDIA_CACHE[ $name ],
			$extra + array(
				'Content-Length'          => (string) strlen( $bytes ),
				'Content-Security-Policy' => self::MEDIA_POLICY,
				'Vary'                    => 'Accept',
			)
		);
	}

	/**
	 * Pass a consent request on, and its answer back.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path and query of the consent API.
	 * @return void
	 */
	private function forward_consent( string $method, string $path ) {
		$body = self::read_body( self::MAX_CONSENT_BYTES );
		if ( null === $body ) {
			self::respond( 413, self::TEXT, 'Too large' );
			return;
		}

		$response = Origin::current()->forward( 'consent', $path, $method, $body, self::get_visitor_headers() );
		$status   = (int) wp_remote_retrieve_response_code( $response );
		// The SDK sends the consent again later after a 503.
		if ( $status < 200 || ( $status >= 300 && $status < 400 ) ) {
			self::respond( 503, self::TEXT, 'Not available' );
			return;
		}

		$headers = array();
		foreach ( array( 'X-Consent-Server-Time', 'Retry-After' ) as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );
			if ( is_string( $value ) && preg_match( '/^[A-Za-z0-9 ,:.+-]{1,64}$/D', $value ) ) {
				$headers[ $name ] = $value;
			}
		}
		$type = wp_remote_retrieve_header( $response, 'content-type' );
		$type = is_string( $type ) && 0 === stripos( $type, 'application/json' ) ? self::JSON : self::TEXT;
		self::respond( $status, $type, wp_remote_retrieve_body( $response ), self::NO_CACHE, $headers );
	}

	/**
	 * Pass analytics events on, once the visitor has an answer.
	 *
	 * @param string $path Path of the API.
	 * @return void
	 */
	private function forward_analytics( string $path ) {
		$body = self::read_body( self::MAX_ANALYTICS_BYTES );
		if ( null === $body ) {
			self::respond( 413, self::TEXT, 'Too large' );
			return;
		}
		ignore_user_abort( true );
		// With a body and its length: Apache holds a 204 back until PHP ends.
		self::respond( 202, self::TEXT, 'ok', self::NO_CACHE, array( 'Content-Length' => '2' ) );
		Origin::current()->forward( 'api', $path, 'POST', $body, self::get_visitor_headers() );
	}

	/**
	 * Get the headers that describe the visitor.
	 *
	 * @param string[] $names Headers to keep, none for all.
	 * @return array<string, string>
	 */
	private static function get_visitor_headers( array $names = array() ): array {
		$headers = Visitor::get_headers( wp_unslash( $_SERVER ) );
		return $names ? array_intersect_key( $headers, array_flip( $names ) ) : $headers;
	}

	/**
	 * Read the request body.
	 *
	 * @param int $max_bytes Largest accepted size.
	 * @return string|null Null when the body is larger.
	 */
	private static function read_body( int $max_bytes ): ?string {
		$body = (string) file_get_contents( 'php://input', false, null, 0, max( 0, $max_bytes + 1 ) );
		return strlen( $body ) > $max_bytes ? null : $body;
	}

	/**
	 * Send an answer, without anything other plugins print around it.
	 *
	 * @param int                   $status  HTTP status.
	 * @param string                $type    Content type.
	 * @param string                $body    Body.
	 * @param string                $cache   Cache-Control.
	 * @param array<string, string> $headers Other headers.
	 * @return void
	 */
	private static function respond( int $status, string $type, string $body, string $cache = self::NO_CACHE, array $headers = array() ) {
		do {
			$is_cleaned = ob_get_level() > 0 && @ob_end_clean(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A buffer that cannot be removed ends the loop.
		} while ( $is_cleaned );

		if ( ! headers_sent() ) {
			foreach ( array( 'Set-Cookie', 'Expires', 'Pragma', 'Last-Modified', 'ETag' ) as $name ) {
				header_remove( $name );
			}
			status_header( $status );
			$headers += array(
				'Content-Type'           => $type,
				'Cache-Control'          => $cache,
				'X-Content-Type-Options' => 'nosniff',
			);
			foreach ( $headers as $name => $value ) {
				header( "{$name}: {$value}" );
			}
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Verified SDK files, or data with a type that browsers do not run.

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			flush();
		}
		// What is printed from here on, by shutdown hooks for example, is dropped.
		ob_start( '__return_empty_string' );
	}
}
