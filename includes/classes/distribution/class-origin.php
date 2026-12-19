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
		'anchors'   => array(
			'lsnz0X3AuTnOehgZwIGpFszoYVrE2kjmru4KrnvvLpQ' => array(
				'x' => 'TQPHJRUAyS0oFSOvmLuAUQiczMjylpw9SFlwiwdxuD0',
				'y' => 'GIBgjjB62jNPmUUH2sIm4zTZ2hhUq3GOze6QvBKD3h8',
			),
		),
	);

	/**
	 * Key of the published test vectors. Anyone can sign with it.
	 */
	const TEST_ONLY_KID = 'fnNGCjrn0cHWzTOz9yssKxuSjXdgHQHAH-YP-IL7HQQ';

	const MAX_DOCUMENT_BYTES = 1048576;
	const TIMEOUT            = 5;

	/**
	 * Length of the bootstrap answer to keep. Only its first line is read.
	 */
	const ANSWER_BYTES = 16384;

	/**
	 * Base URL of the immutable files.
	 *
	 * @var string
	 */
	private $files;

	/**
	 * Base URL of the bootstrap endpoint and of the routing pointers.
	 *
	 * @var string
	 */
	private $bootstrap;

	/**
	 * Verifier holding the pinned keys.
	 *
	 * @var Verifier
	 */
	private $verifier;

	/**
	 * Constructor.
	 *
	 * @param string                                     $files     Base URL of the immutable files.
	 * @param string                                     $bootstrap Base URL of the bootstrap endpoint.
	 * @param array<string, array{x: string, y: string}> $anchors   Publisher public keys by key id.
	 * @throws \InvalidArgumentException When a URL or a key is not valid.
	 */
	public function __construct( string $files, string $bootstrap, array $anchors ) {
		if ( ! self::is_base_url( $files ) || ! self::is_base_url( $bootstrap ) ) {
			throw new \InvalidArgumentException( 'An SDK origin is not an https URL ending with a slash.' );
		}
		$this->files     = $files;
		$this->bootstrap = $bootstrap;
		$this->verifier  = new Verifier( $anchors );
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
			if ( ! is_array( $origin ) || ! isset( $origin['files'], $origin['bootstrap'], $origin['anchors'] ) || isset( $origin['anchors'][ self::TEST_ONLY_KID ] ) ) {
				throw new \InvalidArgumentException( 'XPWP_SDK_ORIGIN is not a valid SDK origin.' );
			}
		}

		return new self( $origin['files'], $origin['bootstrap'], $origin['anchors'] );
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
		return $this->files;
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

		return $this->request( $is_pointer ? $this->bootstrap : $this->files, $key, $bytes ?? self::MAX_DOCUMENT_BYTES, array(), null === $bytes );
	}

	/**
	 * Ask which package a visitor gets.
	 *
	 * @param string                $client_id Axeptio project ID.
	 * @param array<string, string> $headers   Request headers describing the visitor.
	 * @return string Start of the answer, not verified.
	 * @throws Refusal When the endpoint does not answer.
	 */
	public function ask_bootstrap( string $client_id, array $headers ): string {
		return $this->request( $this->bootstrap, "{$client_id}/bootstrap.js", self::ANSWER_BYTES, $headers, false );
	}

	/**
	 * Send a GET request to a pinned base URL.
	 *
	 * @param string                $base      Base URL.
	 * @param string                $key       Path below it.
	 * @param int                   $max_bytes Number of bytes to accept.
	 * @param array<string, string> $headers   Request headers.
	 * @param bool                  $is_whole  Whether a longer body is an error.
	 * @return string
	 * @throws Refusal When the server does not answer with the object.
	 */
	private function request( string $base, string $key, int $max_bytes, array $headers = array(), bool $is_whole = true ): string {
		$response = wp_remote_get(
			$base . $key,
			array(
				'timeout'             => self::TIMEOUT,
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
