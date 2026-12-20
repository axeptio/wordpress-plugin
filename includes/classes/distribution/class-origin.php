<?php
/**
 * Origin
 *
 * The Axeptio servers the SDK comes from, and the keys that sign it.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A refusal is data; whoever prints it escapes it.

class Origin {

	const PRODUCTION = array(
		'files'     => 'https://files.sdk.axeptio.tech/',
		'bootstrap' => 'https://sdk.axeptio.tech/',
		'consent'   => 'https://consent.axeptio.tech/',
		'api'       => 'https://api.axept.io/',
		'anchors'   => array(
			'OWMfK272NFES6S5LfXSkM1IFENPwmWsccr4Ec3s7N5U' => array(
				'x' => 'rmc8Y7Vjw6hjcy9S7tvkEt-UpOyKJR8ovBWNHp73Kzk',
				'y' => 'ZVHD4bRzty3kVtyjA3P6ynIVDaRzLYdf5AXn6DH18O0',
			),
		),
	);

	const STAGING = array(
		'files'     => 'https://files.staging-sdk.axeptio.tech/',
		'bootstrap' => 'https://staging-sdk.axeptio.tech/',
		'consent'   => 'https://staging-consent.axeptio.tech/',
		'api'       => 'https://api.axept.io/',
		'anchors'   => array(
			'lsnz0X3AuTnOehgZwIGpFszoYVrE2kjmru4KrnvvLpQ' => array(
				'x' => 'TQPHJRUAyS0oFSOvmLuAUQiczMjylpw9SFlwiwdxuD0',
				'y' => 'GIBgjjB62jNPmUUH2sIm4zTZ2hhUq3GOze6QvBKD3h8',
			),
		),
	);

	/**
	 * Hosts of the fonts, vendor icons, images and videos, by namespace of the proxy
	 * URLs. They are the same in every environment, and nothing signs their files.
	 */
	const MEDIA = array(
		'fonts'    => 'https://fonts.axept.io/',
		'favicons' => 'https://favicons.axept.io/',
		'images'   => 'https://axeptio.imgix.net/',
		'videos'   => 'https://axeptio-videos.imgix.net/',
	);

	/**
	 * Key of the published test vectors. Anyone can sign with it.
	 */
	const TEST_ONLY_KID = 'fnNGCjrn0cHWzTOz9yssKxuSjXdgHQHAH-YP-IL7HQQ';

	/**
	 * The list of TCF vendors. It changes over time, so no descriptor names it.
	 */
	const VENDOR_LIST = 'gvl/minimal-gvl.csv';

	const MAX_DOCUMENT_BYTES = 1048576;
	const TIMEOUT            = 5;

	/**
	 * Time given to the bootstrap endpoint, in seconds. The page waits for its answer.
	 */
	const BOOTSTRAP_TIMEOUT = 2;

	/**
	 * Length of the bootstrap answer to keep. Only its first line is read.
	 */
	const ANSWER_BYTES = 16384;

	/**
	 * Base URLs: `files` for the immutable files, `bootstrap` for the bootstrap
	 * endpoint and the routing pointers, `consent` and `api` for what the SDK sends.
	 *
	 * @var array<string, string>
	 */
	private $hosts;

	/**
	 * Verifier holding the pinned keys.
	 *
	 * @var Verifier
	 */
	private $verifier;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $origin Base URLs and keys, shaped like the PRODUCTION constant.
	 * @phpstan-param array{files?: string, bootstrap?: string, consent?: string, api?: string, anchors?: array<string, array{x: string, y: string}>} $origin
	 * @throws \InvalidArgumentException When a URL or a key is not valid.
	 */
	public function __construct( array $origin ) {
		foreach ( array( 'files', 'bootstrap', 'consent', 'api' ) as $host ) {
			$url = $origin[ $host ] ?? '';
			if ( ! self::is_base_url( $url ) ) {
				throw new \InvalidArgumentException( 'An SDK origin is not an https URL ending with a slash.' );
			}
			$this->hosts[ $host ] = $url;
		}
		$this->verifier = new Verifier( $origin['anchors'] ?? array() );
	}

	/**
	 * Get the origin this website uses: production, unless a developer chose
	 * another one on a local or development website with the XPWP_SDK_ORIGIN
	 * constant, either 'staging' or an array shaped like the PRODUCTION constant.
	 *
	 * @return self
	 * @throws \InvalidArgumentException When the developer's origin is not valid.
	 */
	public static function current(): self {
		$origin = self::PRODUCTION;

		if ( defined( 'XPWP_SDK_ORIGIN' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			$origin = 'staging' === XPWP_SDK_ORIGIN ? self::STAGING : XPWP_SDK_ORIGIN;
			if ( ! is_array( $origin ) || isset( $origin['anchors'][ self::TEST_ONLY_KID ] ) ) {
				throw new \InvalidArgumentException( 'XPWP_SDK_ORIGIN is not a valid SDK origin.' );
			}
		}

		return new self( $origin );
	}

	/**
	 * Whether a value is a canonical https URL ending with a slash. Plain http is
	 * accepted on this machine only.
	 *
	 * @param mixed $url Value.
	 * @return bool
	 */
	public static function is_base_url( $url ): bool {
		return is_string( $url )
			&& 1 === preg_match( '~^(?:https://[a-z0-9.-]+|http://(?:localhost|127\.0\.0\.1))(?!:(?:80|443)/)(?::[1-9][0-9]*)?/(?:(?!\.\.?/)[A-Za-z0-9._\~-]+/)*$~D', $url );
	}

	/**
	 * Get the base URL of the immutable files.
	 *
	 * @return string
	 */
	public function get_files_url(): string {
		return $this->hosts['files'];
	}

	/**
	 * Get the URL of the bootstrap endpoint.
	 *
	 * @param string                $client_id Axeptio project ID.
	 * @param array<string, string> $query     Query parameters.
	 * @return string
	 */
	public function get_bootstrap_url( string $client_id, array $query ): string {
		return "{$this->hosts['bootstrap']}{$client_id}/bootstrap.js" . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	/**
	 * Get the verifier holding the pinned keys.
	 *
	 * @return Verifier
	 */
	public function get_verifier(): Verifier {
		return $this->verifier;
	}

	/**
	 * Read an object of the store. The bytes are not verified.
	 *
	 * @param string   $key   Store key.
	 * @param int|null $bytes Declared length of a file: a longer one is cut after one more
	 *                        byte, so it fails verification. Null for a document.
	 * @return string
	 * @throws Refusal When the object is absent, out of reach or a too large document.
	 */
	public function read( string $key, ?int $bytes = null ): string {
		$segments = explode( '/', $key );
		if ( array_filter( $segments, array( Verifier::class, 'is_path_component' ) ) !== $segments ) {
			throw new Refusal( 'malformed', 'The store key is not made of path components.', '', $key );
		}

		// The routing pointers are in a store of their own, which the files host does not serve.
		$is_pointer = 2 === count( $segments ) && 'routing.json' === $segments[1];

		return $this->request( $this->hosts[ $is_pointer ? 'bootstrap' : 'files' ] . $key, $key, $bytes ?? self::MAX_DOCUMENT_BYTES, null === $bytes );
	}

	/**
	 * Ask which package a visitor gets.
	 *
	 * @param string                $client_id Axeptio project ID.
	 * @param array<string, string> $headers   Request headers describing the visitor.
	 * @param array<string, string> $query     Language and configuration version the page asks for.
	 * @return string Start of the answer, not verified.
	 * @throws Refusal When the endpoint does not answer.
	 */
	public function ask_bootstrap( string $client_id, array $headers, array $query ): string {
		return $this->request( $this->get_bootstrap_url( $client_id, $query ), "{$client_id}/bootstrap.js", self::ANSWER_BYTES, false, $headers, self::BOOTSTRAP_TIMEOUT );
	}

	/**
	 * Pass a request of the SDK on.
	 *
	 * @param string                $host    Pinned host: `consent` or `api`.
	 * @param string                $path    Path and query below it.
	 * @param string                $method  GET or POST.
	 * @param string                $body    Request body.
	 * @param array<string, string> $headers Request headers.
	 * @return array<string, mixed>|\WP_Error Response of the WordPress HTTP API.
	 */
	public function forward( string $host, string $path, string $method, string $body, array $headers ) {
		return wp_remote_request(
			$this->hosts[ $host ] . $path,
			array(
				'method'              => $method,
				'body'                => $body,
				'headers'             => $headers,
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => self::MAX_DOCUMENT_BYTES,
			)
		);
	}

	/**
	 * Read a font, an icon, an image or a video.
	 *
	 * @param string                $name      Namespace of the MEDIA constant.
	 * @param string                $path      Path and query below it.
	 * @param array<string, string> $headers   Request headers.
	 * @param int                   $max_bytes Number of bytes to accept.
	 * @return array<string, mixed>|\WP_Error Response of the WordPress HTTP API.
	 */
	public static function read_media( string $name, string $path, array $headers, int $max_bytes ) {
		return wp_remote_get(
			self::MEDIA[ $name ] . $path,
			array(
				'headers'             => $headers,
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'sslverify'           => true,
				// One more byte, to notice a longer body.
				'limit_response_size' => $max_bytes + 1,
			)
		);
	}

	/**
	 * Send a GET request to a pinned host.
	 *
	 * @param string                $url       URL.
	 * @param string                $key       Store key, to report a failure.
	 * @param int                   $max_bytes Number of bytes to accept.
	 * @param bool                  $is_whole  Whether a longer body is an error.
	 * @param array<string, string> $headers   Request headers.
	 * @param int                   $timeout   Time given to the server, in seconds.
	 * @return string
	 * @throws Refusal When the server does not answer with the object.
	 */
	private function request( string $url, string $key, int $max_bytes, bool $is_whole, array $headers = array(), int $timeout = self::TIMEOUT ): string {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => $timeout,
				'redirection'         => 0,
				'sslverify'           => true,
				// One more byte, to notice a longer body.
				'limit_response_size' => $max_bytes + 1,
				// The size limit applies to the bytes received, so they must not be compressed.
				'headers'             => array( 'Accept-Encoding' => 'identity' ) + $headers,
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Refusal( 'unavailable', $response->get_error_message(), '', $key );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 403 === $status || 404 === $status ) {
			throw new Refusal( 'missing', 'The server has no such object.', '', $key );
		}
		if ( 200 !== $status ) {
			throw new Refusal( 'unavailable', "The server answered with status {$status}.", '', $key );
		}

		$body = wp_remote_retrieve_body( $response );
		if ( $is_whole && strlen( $body ) > $max_bytes ) {
			throw new Refusal( 'malformed', "The object is larger than {$max_bytes} bytes.", '', $key );
		}
		return $body;
	}
}
