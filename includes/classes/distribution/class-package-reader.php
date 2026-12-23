<?php
/**
 * Package Reader
 *
 * Reads the signed packages of one client, keeps the last good ones, and mirrors
 * their files.
 *
 * Order of the checks: routing pointer, signed routing snapshot, signed
 * descriptor set of each version, then the length and SHA-384 of each file.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- The contract names these properties.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A refusal is data; whoever prints it escapes it.

/**
 * Reader of the signed packages of one client.
 *
 * @phpstan-type State array{
 *     client_id: string,
 *     origin: string,
 *     revision: int|float,
 *     snapshot: string,
 *     sets: array<string, string>,
 *     ready: array<string, string[]>,
 *     last_good: array<string, string>,
 *     unrouted_since: array<string, int>,
 *     failures: array<int, array<string, string>>,
 *     checked_at: int
 * }
 */
class Package_Reader {

	/**
	 * Option holding the signed documents and what was read from them.
	 */
	const OPTION = 'axeptio/sdk_packages';

	const MAX_ASSET_BYTES = 8388608;

	/**
	 * Time a version is kept after the routing stopped naming it.
	 */
	const RETENTION = WEEK_IN_SECONDS;

	/**
	 * Axeptio project ID.
	 *
	 * @var string
	 */
	private $client_id;

	/**
	 * Where the packages come from.
	 *
	 * @var Origin
	 */
	private $origin;

	/**
	 * Where the files are mirrored.
	 *
	 * @var File_Cache
	 */
	private $files;

	/**
	 * Stored state. The signed documents are kept in base64, byte for byte.
	 *
	 * @var array<string, mixed>
	 * @phpstan-var State
	 */
	private $state;

	/**
	 * Verified routing snapshot, once read from the state.
	 *
	 * @var \stdClass|null
	 */
	private $snapshot;

	/**
	 * Verified descriptor sets by version, once read from the state.
	 *
	 * @var array<string, \stdClass|null>
	 */
	private $sets = array();

	/**
	 * Constructor.
	 *
	 * @param string     $client_id Axeptio project ID.
	 * @param Origin     $origin    Where the packages come from.
	 * @param File_Cache $files     Where the files are mirrored.
	 */
	public function __construct( string $client_id, Origin $origin, File_Cache $files ) {
		$this->client_id = $client_id;
		$this->origin    = $origin;
		$this->files     = $files;

		$this->state = $this->get_stored_state() ?? array(
			'client_id'      => $client_id,
			'origin'         => $origin->get_files_url(),
			'revision'       => 0,
			'snapshot'       => '',
			'sets'           => array(),
			'ready'          => array(),
			'last_good'      => array(),
			'unrouted_since' => array(),
			'failures'       => array(),
			'checked_at'     => 0,
		);
	}

	/**
	 * Read the routing again, then mirror the packages it serves.
	 *
	 * What fails verification is left out and reported; the last good routing and
	 * packages stay. One process at a time: the next one starts from what it stored.
	 *
	 * @return array<int, array<string, string>> Failures of this run.
	 */
	public function refresh(): array {
		$lock = $this->files->lock();
		wp_cache_delete( self::OPTION, 'options' );
		$this->state    = $this->get_stored_state() ?? $this->state;
		$this->snapshot = null;
		$this->sets     = array();

		$this->state['failures']   = array();
		$this->state['checked_at'] = time();

		try {
			$this->read_routing();
		} catch ( Refusal $refusal ) {
			$this->state['failures'][] = $refusal->to_array();
		}

		$routing = $this->get_routing();
		if ( $routing ) {
			foreach ( $routing->get_served_versions() as $key => $versions ) {
				foreach ( $versions as $version ) {
					$this->mirror_package( $key, $version );
				}
				$live = $routing->get_live_version( $key );
				if ( in_array( $live, $this->state['ready'][ $key ] ?? array(), true ) ) {
					$this->state['last_good'][ $key ] = $live;
				}
			}
			$this->clean( $routing );
		}

		$this->save();
		if ( $lock ) {
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Ends the lock.
		}
		return $this->state['failures'];
	}

	/**
	 * Get the failures of the last refresh.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function get_failures(): array {
		return $this->state['failures'];
	}

	/**
	 * Get the verified routing.
	 *
	 * @return Routing_Manifest|null Null when no routing was ever verified.
	 */
	public function get_routing(): ?Routing_Manifest {
		if ( ! $this->snapshot && '' !== $this->state['snapshot'] ) {
			try {
				$this->snapshot = $this->origin->get_verifier()->routing_snapshot( self::unpack( $this->state['snapshot'] ), $this->client_id );
			} catch ( Refusal $refusal ) {
				return null;
			}
		}
		return $this->snapshot ? new Routing_Manifest( $this->snapshot->manifest ) : null;
	}

	/**
	 * Whether the routing names a version that is verified and mirrored.
	 *
	 * @param string $entry   Configuration, `{locale}/{framework}`.
	 * @param string $version Version.
	 * @return bool
	 */
	public function has( string $entry, string $version ): bool {
		$routing = $this->get_routing();
		return $routing
			&& in_array( $version, $routing->get_named_versions( $entry ), true )
			&& in_array( $version, $this->state['ready'][ $entry ] ?? array(), true );
	}

	/**
	 * Select the package of a configuration: the given version when the routing
	 * names it and it is verified, else the last good one.
	 *
	 * @param string $entry   Configuration, `{locale}/{framework}`.
	 * @param string $version Version, empty for the one served by default.
	 * @return \stdClass|null Verified descriptor, with the publication in `publicationId`.
	 */
	public function select( string $entry, string $version = '' ): ?\stdClass {
		$routing = $this->get_routing();
		if ( ! $routing || ! $routing->get_named_versions( $entry ) ) {
			return null;
		}
		if ( '' === $version ) {
			$version = $routing->get_live_version( $entry );
		}
		if ( ! $this->has( $entry, $version ) ) {
			$version = $this->state['last_good'][ $entry ] ?? '';
		}

		$set        = $this->get_set( $version );
		$descriptor = $set ? self::find_descriptor( $set, $entry, $version ) : null;
		if ( $set && $descriptor ) {
			$descriptor->publicationId = $set->deploymentId;
		}
		return $descriptor;
	}

	/**
	 * Get the verified bytes of every bootstrap a visitor can get.
	 *
	 * @return string[]
	 */
	public function get_bootstraps(): array {
		$routing    = $this->get_routing();
		$bootstraps = array();
		foreach ( $routing ? $routing->get_served_versions() : array() as $entry => $versions ) {
			foreach ( $versions as $version ) {
				$descriptor   = $this->select( $entry, $version );
				$bootstraps[] = isset( $descriptor->bootstrap ) ? (string) $this->get_asset( "{$this->client_id}/{$entry}/{$descriptor->bootstrap->path}" ) : '';
			}
		}
		return array_values( array_unique( array_diff( $bootstraps, array( '' ) ) ) );
	}

	/**
	 * Get the verified bytes of a mirrored file of a kept package.
	 *
	 * @param string $key Store key: `{client}/{locale}/{framework}/{path}`.
	 * @return string|null Null when no verified descriptor names the file, or when
	 *                     the mirror does not hold the bytes it names.
	 */
	public function get_asset( string $key ): ?string {
		foreach ( array_keys( $this->state['sets'] ) as $version ) {
			$set   = $this->get_set( (string) $version );
			$asset = $set ? $this->list_assets( $set )[ $key ] ?? null : null;
			if ( $asset ) {
				$bytes = $this->files->read( $key );
				return null !== $bytes && Verifier::matches( $bytes, $asset ) ? $bytes : null;
			}
		}
		return null;
	}

	/**
	 * Read the routing pointer, then the signed snapshot it names. A pointer at or
	 * below the last good revision is a late cache, not a failure.
	 *
	 * @throws Refusal When the pointer or the snapshot is not acceptable.
	 */
	private function read_routing(): void {
		$this->get_routing();
		$last_good = $this->snapshot->revision ?? null;

		$key  = "{$this->client_id}/routing.json";
		$json = $this->origin->read( $key );
		try {
			$pointer  = Canonical_Json::decode( $json );
			$revision = $pointer instanceof \stdClass ? $pointer->revision ?? null : null;
		} catch ( \JsonException $e ) {
			$revision = null;
		}
		if ( ! Verifier::is_whole_number( $revision ) ) {
			throw new Refusal( 'malformed', 'The routing pointer names no signed revision.', '', $key, $json );
		}
		if ( null !== $last_good && $revision <= $last_good ) {
			return;
		}

		$key  = "{$this->client_id}/routing-snapshots/" . Canonical_Json::encode( $revision ) . '.json';
		$json = $this->origin->read( $key );
		try {
			$snapshot = $this->origin->get_verifier()->routing_snapshot( $json, $this->client_id, $last_good );
			if ( (float) $snapshot->revision !== (float) $revision ) {
				throw new Refusal( 'malformed', 'The snapshot revision differs from its key.', $snapshot->kid );
			}
		} catch ( Refusal $refusal ) {
			throw $refusal->at( $key, $json );
		}

		$this->snapshot          = $snapshot;
		$this->state['snapshot'] = self::pack( $json );
		$this->state['revision'] = $revision;
	}

	/**
	 * Mirror one package, and record whether all of it is verified.
	 *
	 * @param string $entry   Configuration, `{locale}/{framework}`.
	 * @param string $version Version.
	 */
	private function mirror_package( string $entry, string $version ): void {
		$ready = array_diff( $this->state['ready'][ $entry ] ?? array(), array( $version ) );
		try {
			$set        = $this->read_set( $version );
			$descriptor = $this->read_descriptor( $set, $entry, $version );
			foreach ( array_merge( array( $descriptor->sdk ), $descriptor->lazyAssets, array_filter( array( $descriptor->bootstrap ?? null ) ) ) as $asset ) {
				$this->mirror_asset( "{$this->client_id}/{$entry}/{$asset->path}", $asset, $set->kid );
			}
			$ready[] = $version;
		} catch ( Refusal $refusal ) {
			$this->state['failures'][] = $refusal->to_array();
		}
		$this->state['ready'][ $entry ] = array_values( $ready );
	}

	/**
	 * Get the verified descriptor set of a version, from the state or else from
	 * the origin.
	 *
	 * @param string $version Version.
	 * @return \stdClass
	 * @throws Refusal When the set is not acceptable.
	 */
	private function read_set( string $version ): \stdClass {
		$set = $this->get_set( $version );
		if ( $set ) {
			return $set;
		}

		$key = "{$this->client_id}/{$version}/descriptors.json";
		if ( ! Verifier::is_path_component( $version ) ) {
			throw new Refusal( 'malformed', 'The version has no signed descriptor set.', '', $key );
		}
		$json = $this->origin->read( $key );
		try {
			$set = $this->origin->get_verifier()->descriptor_set( $json, $this->client_id );
		} catch ( Refusal $refusal ) {
			throw $refusal->at( $key, $json );
		}

		$this->sets[ $version ]          = $set;
		$this->state['sets'][ $version ] = self::pack( $json );
		return $set;
	}

	/**
	 * Get the descriptor of a package this plugin can serve.
	 *
	 * @param \stdClass $set     Verified descriptor set.
	 * @param string    $entry   Configuration, `{locale}/{framework}`.
	 * @param string    $version Version.
	 * @return \stdClass
	 * @throws Refusal When the set has no such descriptor or it needs another host.
	 */
	private function read_descriptor( \stdClass $set, string $entry, string $version ): \stdClass {
		$key        = "{$this->client_id}/{$version}/descriptors.json";
		$descriptor = self::find_descriptor( $set, $entry, $version );

		if ( ! $descriptor ) {
			throw new Refusal( 'identity-mismatch', "The set has no descriptor for {$entry}/{$version}.", $set->kid, $key );
		}
		if ( ! in_array( $descriptor->protocolVersion, array( 1, 1.0 ), true ) ) {
			throw new Refusal( 'malformed', 'The package uses an unsupported protocolVersion.', $set->kid, $key );
		}
		if ( array_diff( $descriptor->requiredCapabilities, Verifier::CAPABILITIES ) ) {
			throw new Refusal( 'malformed', 'The package requires a capability this plugin does not have.', $set->kid, $key );
		}
		return $descriptor;
	}

	/**
	 * Mirror an asset, when the mirror does not hold the bytes its reference names.
	 *
	 * @param string    $key   Store key.
	 * @param \stdClass $asset Verified asset reference.
	 * @param string    $kid   Id of the key that signed the reference.
	 * @throws Refusal When the bytes are not the ones the reference names.
	 */
	private function mirror_asset( string $key, \stdClass $asset, string $kid ): void {
		$bytes = $this->files->read( $key );
		if ( null !== $bytes && Verifier::matches( $bytes, $asset ) ) {
			return;
		}

		if ( $asset->bytes > self::MAX_ASSET_BYTES ) {
			throw new Refusal( 'malformed', 'The file is declared larger than the limit.', $kid, $key );
		}
		$bytes = $this->origin->read( $key, (int) $asset->bytes );
		if ( ! Verifier::matches( $bytes, $asset ) ) {
			throw new Refusal( 'digest-mismatch', "Expected {$asset->bytes} bytes with {$asset->integrity}.", $kid, $key, $bytes );
		}
		$this->files->write( $key, $bytes );
	}

	/**
	 * Forget the versions the routing stopped naming long enough ago, then delete
	 * every file that no kept version names or that was altered.
	 *
	 * @param Routing_Manifest $routing Verified routing.
	 */
	private function clean( Routing_Manifest $routing ): void {
		$entries = $routing->get_served_versions();

		$this->state['last_good'] = array_intersect_key( $this->state['last_good'], $entries );
		$this->state['ready']     = array_intersect_key( $this->state['ready'], $entries );

		$named  = array_merge( $routing->get_named_versions(), array_values( $this->state['last_good'] ) );
		$assets = array();
		foreach ( array_map( 'strval', array_keys( $this->state['sets'] ) ) as $version ) {
			if ( in_array( $version, $named, true ) ) {
				unset( $this->state['unrouted_since'][ $version ] );
			} else {
				$this->state['unrouted_since'] += array( $version => time() );
				if ( time() - $this->state['unrouted_since'][ $version ] >= self::RETENTION ) {
					unset( $this->state['sets'][ $version ], $this->state['unrouted_since'][ $version ] );
					continue;
				}
			}
			$set     = $this->get_set( $version );
			$assets += $set ? $this->list_assets( $set ) : array();
		}

		$this->files->prune( $assets );
	}

	/**
	 * Get the verified descriptor set of a version from the state.
	 *
	 * @param string $version Version.
	 * @return \stdClass|null
	 */
	private function get_set( string $version ): ?\stdClass {
		if ( ! isset( $this->sets[ $version ], $this->state['sets'][ $version ] ) ) {
			try {
				$this->sets[ $version ] = isset( $this->state['sets'][ $version ] )
					? $this->origin->get_verifier()->descriptor_set( self::unpack( $this->state['sets'][ $version ] ), $this->client_id )
					: null;
			} catch ( Refusal $refusal ) {
				$this->sets[ $version ] = null;
			}
		}
		return $this->sets[ $version ];
	}

	/**
	 * Find the descriptor of a package in a set.
	 *
	 * @param \stdClass $set     Verified descriptor set.
	 * @param string    $entry   Configuration, `{locale}/{framework}`.
	 * @param string    $version Version.
	 * @return \stdClass|null
	 */
	private static function find_descriptor( \stdClass $set, string $entry, string $version ): ?\stdClass {
		foreach ( $set->descriptors as $descriptor ) {
			if ( "{$descriptor->language}/{$descriptor->jurisdiction}" === $entry && $descriptor->artifactVersion === $version ) {
				return $descriptor;
			}
		}
		return null;
	}

	/**
	 * List the files a descriptor set names.
	 *
	 * @param \stdClass $set Verified descriptor set.
	 * @return array<string, \stdClass> Asset references by store key.
	 */
	private function list_assets( \stdClass $set ): array {
		$assets = array();
		foreach ( $set->descriptors as $descriptor ) {
			foreach ( array_merge( array( $descriptor->sdk ), $descriptor->lazyAssets, array_filter( array( $descriptor->bootstrap ?? null ) ) ) as $asset ) {
				$assets[ "{$this->client_id}/{$descriptor->language}/{$descriptor->jurisdiction}/{$asset->path}" ] = $asset;
			}
		}
		return $assets;
	}

	/**
	 * Get the stored state of this client and origin.
	 *
	 * @return array<string, mixed>|null
	 * @phpstan-return State|null
	 */
	private function get_stored_state(): ?array {
		/**
		 * Only this class writes the option.
		 *
		 * @phpstan-var State|false $state
		 */
		$state = get_option( self::OPTION );
		return is_array( $state ) && $this->client_id === $state['client_id'] && $this->origin->get_files_url() === $state['origin'] ? $state : null;
	}

	/**
	 * Store the state, unless another process stored a newer routing meanwhile.
	 */
	private function save(): void {
		wp_cache_delete( self::OPTION, 'options' );
		$stored = $this->get_stored_state();
		if ( ! $stored || $stored['revision'] <= $this->state['revision'] ) {
			update_option( self::OPTION, $this->state, false );
		}
	}

	/**
	 * Encode a signed document for the database, which may not keep every character.
	 *
	 * @param string $json Document.
	 * @return string
	 */
	private static function pack( string $json ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( $json );
	}

	/**
	 * Decode a document stored with pack().
	 *
	 * @param string $text Stored text.
	 * @return string
	 */
	private static function unpack( string $text ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return (string) base64_decode( $text, true );
	}
}
