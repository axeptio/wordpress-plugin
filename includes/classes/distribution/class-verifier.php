<?php
/**
 * Verifier
 *
 * Checks signed documents against pinned publisher keys, and files against the
 * digests those documents carry.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- The contract names these properties.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A refusal is data; whoever prints it escapes it.

class Verifier {

	const MAX_SAFE_INTEGER = 9007199254740991;

	/**
	 * DER header of a P-256 public key (SubjectPublicKeyInfo), up to its X and Y.
	 */
	const P256_KEY_HEADER = '3059301306072a8648ce3d020106082a8648ce3d03010703420004';

	/**
	 * Host capabilities this plugin provides.
	 */
	const CAPABILITIES = array( 'bootstrap-before-sdk' );

	/**
	 * PEM public keys by key id.
	 *
	 * @var array<string, string>
	 */
	private $keys = array();

	/**
	 * Constructor.
	 *
	 * @param array<string, array{x: string, y: string}> $anchors P-256 public keys by key id.
	 * @throws \InvalidArgumentException When a key id is not the thumbprint of its key.
	 */
	public function __construct( array $anchors ) {
		foreach ( $anchors as $kid => $jwk ) {
			if ( self::thumbprint( $jwk ) !== $kid ) {
				throw new \InvalidArgumentException( 'A trust anchor id is not the thumbprint of its key.' );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM is base64.
			$key = base64_encode( hex2bin( self::P256_KEY_HEADER ) . self::decode_base64url( $jwk['x'], 32 ) . self::decode_base64url( $jwk['y'], 32 ) );

			$this->keys[ $kid ] = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( $key, 64, "\n" ) . "-----END PUBLIC KEY-----\n";
		}
	}

	/**
	 * Whether the server can verify signatures.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return function_exists( 'openssl_verify' ) && in_array( 'prime256v1', (array) openssl_get_curve_names(), true );
	}

	/**
	 * Whether a value can be one segment of a store key.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 * @phpstan-assert-if-true =string $value
	 */
	public static function is_path_component( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^(?!\.\.?$)[A-Za-z0-9._-]+$/D', $value );
	}

	/**
	 * Whether a value is a whole number from 0 to 2^53 - 1.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 * @phpstan-assert-if-true =int|float $value
	 */
	public static function is_whole_number( $value ): bool {
		return ( is_int( $value ) || ( is_float( $value ) && floor( $value ) === $value ) ) && $value >= 0 && $value <= self::MAX_SAFE_INTEGER;
	}

	/**
	 * Get the SRI value of a file.
	 *
	 * @param string $bytes File content.
	 * @return string
	 */
	public static function integrity( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SRI values are base64.
		return 'sha384-' . base64_encode( hash( 'sha384', $bytes, true ) );
	}

	/**
	 * Whether a file is the one a verified descriptor references.
	 *
	 * @param string    $bytes File content.
	 * @param \stdClass $asset Asset reference.
	 * @return bool
	 */
	public static function matches( string $bytes, \stdClass $asset ): bool {
		return strlen( $bytes ) === (int) $asset->bytes && hash_equals( (string) $asset->integrity, self::integrity( $bytes ) );
	}

	/**
	 * Verify a signed routing snapshot.
	 *
	 * @param string         $json      Signed document.
	 * @param string         $client_id Expected client.
	 * @param int|float|null $last_good Revision below which a snapshot is refused.
	 * @return \stdClass The signed payload, with the key id in `kid`.
	 * @throws Refusal When the snapshot is not acceptable.
	 */
	public function routing_snapshot( string $json, string $client_id, $last_good = null ): \stdClass {
		list( $payload, $kid ) = $this->envelope( $json );

		if ( ! $payload instanceof \stdClass || 'routing-snapshot' !== ( $payload->kind ?? null ) ) {
			throw new Refusal( 'malformed', 'The payload is not a routing snapshot.', $kid );
		}
		if ( ! is_string( $payload->clientId ?? null ) ) {
			throw new Refusal( 'malformed', 'The snapshot has no clientId.', $kid );
		}
		if ( ! self::is_whole_number( $payload->revision ?? null ) ) {
			throw new Refusal( 'malformed', 'The snapshot revision is not a whole number.', $kid );
		}

		$manifest = $payload->manifest ?? null;
		if ( ! Routing_Manifest::is_valid( $manifest ) ) {
			throw new Refusal( 'malformed', 'The snapshot manifest is not valid.', $kid );
		}
		if ( isset( $manifest->revision ) && (float) $manifest->revision !== (float) $payload->revision ) {
			throw new Refusal( 'malformed', 'The snapshot and manifest revisions differ.', $kid );
		}
		if ( $payload->clientId !== $client_id || $manifest->clientId !== $client_id ) {
			throw new Refusal( 'identity-mismatch', 'The snapshot belongs to another client.', $kid );
		}
		if ( null !== $last_good && $payload->revision < $last_good ) {
			throw new Refusal( 'stale-revision', 'The snapshot is older than the last good one.', $kid );
		}

		$payload->kid = $kid;
		return $payload;
	}

	/**
	 * Verify a signed descriptor set.
	 *
	 * @param string $json      Signed document.
	 * @param string $client_id Expected client.
	 * @return \stdClass The signed payload, with the key id in `kid`.
	 * @throws Refusal When the set is not acceptable.
	 */
	public function descriptor_set( string $json, string $client_id ): \stdClass {
		list( $set, $kid ) = $this->envelope( $json );

		$problem = self::descriptor_set_problem( $set );
		if ( '' !== $problem ) {
			throw new Refusal( 'malformed', $problem, $kid );
		}
		if ( $set->clientId !== $client_id ) {
			throw new Refusal( 'identity-mismatch', 'The descriptor set belongs to another client.', $kid );
		}

		$set->kid = $kid;
		return $set;
	}

	/**
	 * Verify the ES256 signature of a document over its canonical payload.
	 *
	 * @param string $json Signed document.
	 * @return array{0: mixed, 1: string} Payload, not yet checked, and key id.
	 * @throws Refusal When the document is not signed by a pinned key.
	 */
	private function envelope( string $json ): array {
		if ( ! self::is_available() ) {
			throw new Refusal( 'unavailable', 'PHP has no OpenSSL extension with P-256 keys.' );
		}

		try {
			$envelope = Canonical_Json::decode( $json );
		} catch ( \JsonException $e ) {
			throw new Refusal( 'malformed', 'The document is not JSON.' );
		}

		if ( ! $envelope instanceof \stdClass || ! property_exists( $envelope, 'payload' ) ) {
			throw new Refusal( 'malformed', 'The document has no payload.' );
		}

		$kid = $envelope->kid ?? null;
		if ( ! is_string( $kid ) || '' === $kid ) {
			throw new Refusal( 'malformed', 'The document has no kid.' );
		}
		if ( 'ES256' !== ( $envelope->alg ?? null ) ) {
			throw new Refusal( 'malformed', 'The signature algorithm is not ES256.', $kid );
		}

		$signature = self::decode_base64url( $envelope->sig ?? null, 64 );
		if ( null === $signature ) {
			throw new Refusal( 'malformed', 'The signature is not a 64-byte value.', $kid );
		}
		if ( ! isset( $this->keys[ $kid ] ) ) {
			throw new Refusal( 'unknown-key', 'The signing key is not pinned.', $kid );
		}

		try {
			$message = Canonical_Json::encode( $envelope->payload );
		} catch ( \InvalidArgumentException $e ) {
			throw new Refusal( 'malformed', 'The payload has no canonical form.', $kid );
		}

		if ( 1 !== openssl_verify( $message, self::to_der( $signature ), $this->keys[ $kid ], OPENSSL_ALGO_SHA256 ) ) {
			throw new Refusal( 'bad-signature', 'The signature does not match the payload.', $kid );
		}

		return array( $envelope->payload, $kid );
	}

	/**
	 * Explain why a payload is not a descriptor set.
	 *
	 * @param mixed $set Signed payload.
	 * @return string Empty when the payload is a descriptor set.
	 * @phpstan-assert \stdClass $set
	 */
	private static function descriptor_set_problem( $set ): string {
		if ( ! $set instanceof \stdClass || 'descriptor-set' !== ( $set->kind ?? null ) ) {
			return 'The payload is not a descriptor set.';
		}
		if ( ! self::is_path_component( $set->clientId ?? null ) || ! self::is_path_component( $set->deploymentId ?? null ) ) {
			return 'The descriptor set has no valid identity.';
		}
		if ( ! is_array( $set->descriptors ?? null ) || array() === $set->descriptors ) {
			return 'The descriptor set has no descriptors.';
		}

		$locations = array();
		foreach ( $set->descriptors as $descriptor ) {
			$problem = self::descriptor_problem( $descriptor );
			if ( '' !== $problem ) {
				return $problem;
			}
			if ( $descriptor->clientId !== $set->clientId ) {
				return 'A descriptor names another client.';
			}
			$location = "{$descriptor->language}/{$descriptor->jurisdiction}/{$descriptor->artifactVersion}";
			if ( isset( $locations[ $location ] ) ) {
				return 'Two descriptors share a location.';
			}
			$locations[ $location ] = true;
		}
		return '';
	}

	/**
	 * Explain why a value is not a descriptor.
	 *
	 * @param mixed $descriptor Value.
	 * @return string Empty when the value is a descriptor.
	 */
	private static function descriptor_problem( $descriptor ): string {
		if ( ! $descriptor instanceof \stdClass || ! in_array( $descriptor->schemaVersion ?? null, array( 1, 1.0 ), true ) ) {
			return 'A descriptor has an unsupported schemaVersion.';
		}
		if ( ! is_int( $descriptor->protocolVersion ?? null ) && ! is_float( $descriptor->protocolVersion ?? null ) ) {
			return 'A descriptor has no protocolVersion.';
		}
		foreach ( array( 'clientId', 'configurationId', 'artifactVersion', 'language', 'jurisdiction' ) as $field ) {
			if ( ! self::is_path_component( $descriptor->$field ?? null ) ) {
				return "A descriptor has no valid {$field}.";
			}
		}
		if ( ! is_string( $descriptor->sdkVersion ?? null ) ) {
			return 'A descriptor has no sdkVersion.';
		}
		if ( ! is_array( $descriptor->requiredCapabilities ?? null ) || array_filter( $descriptor->requiredCapabilities, 'is_string' ) !== $descriptor->requiredCapabilities ) {
			return 'A descriptor has no valid requiredCapabilities.';
		}
		if ( ! is_array( $descriptor->lazyAssets ?? null ) ) {
			return 'A descriptor has no lazyAssets.';
		}

		$assets = array_merge( array( $descriptor->sdk ?? null ), $descriptor->lazyAssets );
		foreach ( array( 'bootstrap', 'report' ) as $field ) {
			if ( property_exists( $descriptor, $field ) ) {
				$assets[] = $descriptor->$field;
			}
		}
		foreach ( $assets as $asset ) {
			if ( ! self::is_asset( $asset ) ) {
				return 'A descriptor has an asset without a valid path, length or integrity.';
			}
		}
		return '';
	}

	/**
	 * Whether a value is an asset reference.
	 *
	 * @param mixed $asset Value.
	 * @return bool
	 */
	private static function is_asset( $asset ): bool {
		if ( ! $asset instanceof \stdClass || ! is_string( $asset->path ?? null ) ) {
			return false;
		}
		$segments = explode( '/', $asset->path );

		return array_filter( $segments, array( self::class, 'is_path_component' ) ) === $segments
			&& self::is_whole_number( $asset->bytes ?? null )
			&& is_string( $asset->integrity ?? null )
			&& 1 === preg_match( '#^sha384-[A-Za-z0-9+/]{64}$#D', $asset->integrity );
	}

	/**
	 * Get the RFC 7638 thumbprint of a P-256 public key.
	 *
	 * @param array{x: string, y: string} $jwk Public key.
	 * @return string
	 */
	private static function thumbprint( array $jwk ): string {
		$members = (object) array(
			'crv' => 'P-256',
			'kty' => 'EC',
			'x'   => $jwk['x'],
			'y'   => $jwk['y'],
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Thumbprints are base64url.
		return rtrim( strtr( base64_encode( hash( 'sha256', Canonical_Json::encode( $members ), true ) ), '+/', '-_' ), '=' );
	}

	/**
	 * Decode base64url text without padding.
	 *
	 * @param mixed $text   Text.
	 * @param int   $length Expected number of bytes.
	 * @return string|null Null for anything else than `$length` encoded bytes.
	 */
	private static function decode_base64url( $text, int $length ): ?string {
		if ( ! is_string( $text ) || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $text ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Keys and signatures are base64url.
		$bytes = base64_decode( strtr( $text, '-_', '+/' ), true );
		return is_string( $bytes ) && strlen( $bytes ) === $length ? $bytes : null;
	}

	/**
	 * Convert a signature from r||s to the DER form OpenSSL reads.
	 *
	 * @param string $signature 64 bytes.
	 * @return string
	 */
	private static function to_der( string $signature ): string {
		$integers = '';
		foreach ( str_split( $signature, 32 ) as $integer ) {
			$integer = ltrim( $integer, "\0" );
			if ( '' === $integer || ord( $integer[0] ) > 0x7f ) {
				$integer = "\0" . $integer;
			}
			$integers .= "\x02" . chr( strlen( $integer ) ) . $integer;
		}
		return "\x30" . chr( strlen( $integers ) ) . $integers;
	}
}
