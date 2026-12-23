<?php
/**
 * Routing Manifest
 *
 * The verified routing of one client: which version each configuration serves.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- The contract names these properties.

class Routing_Manifest {

	const MAX_SCHEMA = 3;

	/**
	 * Verified manifest.
	 *
	 * @var \stdClass
	 */
	private $manifest;

	/**
	 * Configurations by `{locale}/{framework}`, in document order.
	 *
	 * @var array<string, \stdClass>
	 */
	private $entries = array();

	/**
	 * Constructor.
	 *
	 * @param \stdClass $manifest Manifest of a verified snapshot.
	 */
	public function __construct( \stdClass $manifest ) {
		$this->manifest = $manifest;
		/**
		 * The manifest is valid, so each value is an object.
		 *
		 * @var array<string, \stdClass> $entries
		 */
		$entries = get_object_vars( $manifest->entries );
		foreach ( $entries as $key => $entry ) {
			$this->entries += array( self::normalize_key( (string) $key ) => $entry );
		}
	}

	/**
	 * Whether a value is a routing manifest.
	 *
	 * @param mixed $manifest Value.
	 * @return bool
	 * @phpstan-assert-if-true \stdClass $manifest
	 */
	public static function is_valid( $manifest ): bool {
		if ( ! $manifest instanceof \stdClass || ! self::is_number( $manifest->schema ?? null ) || $manifest->schema > self::MAX_SCHEMA ) {
			return false;
		}
		if ( ! Verifier::is_path_component( $manifest->clientId ?? null ) || ! ( $manifest->entries ?? null ) instanceof \stdClass ) {
			return false;
		}
		if ( property_exists( $manifest, 'revision' ) && ! Verifier::is_whole_number( $manifest->revision ) ) {
			return false;
		}
		if ( property_exists( $manifest, 'publication' ) && ! self::is_publication( $manifest->publication ) ) {
			return false;
		}
		if ( property_exists( $manifest, 'geolocation' ) && ! self::is_geolocation( $manifest->geolocation ) ) {
			return false;
		}
		foreach ( get_object_vars( $manifest->entries ) as $key => $entry ) {
			if ( null === self::normalize_key( (string) $key ) || ! self::is_entry( $entry ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Get the versions each configuration can serve: live, A/B and named.
	 *
	 * @return array<string, string[]> Versions by `{locale}/{framework}`, live first.
	 */
	public function get_served_versions(): array {
		$versions = array();
		foreach ( $this->entries as $key => $entry ) {
			$served = array_merge( array( $entry->live ), array_column( $entry->split ?? array(), 'version' ), array_values( (array) ( $entry->named ?? array() ) ) );

			$versions[ $key ] = array_values( array_unique( array_diff( $served, array( '' ) ) ) );
		}
		return $versions;
	}

	/**
	 * Get every version the routing names, the previous ones included.
	 *
	 * @param string $key `{locale}/{framework}` of one configuration, empty for all of them.
	 * @return string[]
	 */
	public function get_named_versions( string $key = '' ): array {
		$versions = array();
		foreach ( $this->get_served_versions() as $entry => $served ) {
			if ( '' === $key || $key === $entry ) {
				$versions = array_merge( $versions, $served, array( $this->entries[ $entry ]->previous ?? '' ) );
			}
		}
		return array_values( array_unique( array_diff( $versions, array( '' ) ) ) );
	}

	/**
	 * Get the version a configuration serves by default.
	 *
	 * @param string $key `{locale}/{framework}`.
	 * @return string Empty when the configuration serves none.
	 */
	public function get_live_version( string $key ): string {
		return $this->entries[ $key ]->live ?? '';
	}

	/**
	 * Get the configuration to serve when the visitor's location is unknown.
	 *
	 * @param string $language Language of the page, empty when it is unknown.
	 * @return string `{locale}/{framework}`, empty when no configuration is live.
	 */
	public function get_fallback_entry( string $language = '' ): string {
		$geolocation = $this->manifest->geolocation ?? null;
		if ( $geolocation && $geolocation->enabled && isset( $geolocation->fallbackEntry ) ) {
			$key = (string) self::normalize_key( $geolocation->fallbackEntry );
			if ( '' !== $this->get_live_version( $key ) ) {
				return $key;
			}
		}

		$keys      = array_keys( array_filter( $this->entries, array( self::class, 'is_live' ) ) );
		$default   = array_filter( array( $this->manifest->defaultLocale ?? '', $this->manifest->defaultFramework ?? '' ), 'is_string' ) + array( '', '' );
		$locale    = self::normalize_locale( $default[0] );
		$framework = self::normalize_framework( $default[1] );

		$same_framework = preg_grep( '#/' . preg_quote( $framework, '#' ) . '$#D', $keys );
		if ( ! $same_framework && $keys ) {
			$framework      = explode( '/', $keys[0] )[1];
			$same_framework = preg_grep( '#/' . preg_quote( $framework, '#' ) . '$#D', $keys );
		}
		if ( ! $same_framework ) {
			return '';
		}
		$wanted = self::normalize_locale( $language );
		if ( in_array( "{$wanted}/{$framework}", $same_framework, true ) ) {
			return "{$wanted}/{$framework}";
		}
		foreach ( $same_framework as $key ) {
			if ( self::get_primary_language( explode( '/', $key )[0] ) === self::get_primary_language( $wanted ) ) {
				return $key;
			}
		}
		return in_array( "{$locale}/{$framework}", $same_framework, true ) ? "{$locale}/{$framework}" : reset( $same_framework );
	}

	/**
	 * Whether the banner may show to a visitor whose country is unknown.
	 *
	 * @return bool|null Null when the routing does not limit the banner by country.
	 */
	public function is_banner_allowed_without_country(): ?bool {
		$gate = $this->manifest->geolocation->bannerVisibility ?? null;
		return $gate ? ! $gate->enabled : null;
	}

	/**
	 * Whether a configuration serves a version by default.
	 *
	 * @param \stdClass $entry Routing entry.
	 * @return bool
	 */
	private static function is_live( \stdClass $entry ): bool {
		return '' !== $entry->live;
	}

	/**
	 * Whether a value is a routing entry.
	 *
	 * @param mixed $entry Value.
	 * @return bool
	 */
	private static function is_entry( $entry ): bool {
		if ( ! $entry instanceof \stdClass || ( '' !== ( $entry->live ?? null ) && ! self::is_version( $entry->live ?? null ) ) ) {
			return false;
		}
		if ( property_exists( $entry, 'previous' ) && ! self::is_version( $entry->previous ) ) {
			return false;
		}
		if ( property_exists( $entry, 'named' ) ) {
			if ( ! $entry->named instanceof \stdClass ) {
				return false;
			}
			foreach ( get_object_vars( $entry->named ) as $version ) {
				if ( ! self::is_version( $version ) ) {
					return false;
				}
			}
		}
		if ( property_exists( $entry, 'split' ) ) {
			if ( ! is_array( $entry->split ) || array() === $entry->split ) {
				return false;
			}
			foreach ( $entry->split as $leg ) {
				if ( ! $leg instanceof \stdClass || ! self::is_version( $leg->version ?? null ) || ! self::is_number( $leg->weight ?? null ) || $leg->weight < 0 ) {
					return false;
				}
			}
		}
		return ! property_exists( $entry, 'splitEndDate' ) || is_string( $entry->splitEndDate );
	}

	/**
	 * Whether a value is the geolocation block of a manifest.
	 *
	 * @param mixed $geolocation Value.
	 * @return bool
	 */
	private static function is_geolocation( $geolocation ): bool {
		if ( ! $geolocation instanceof \stdClass || ! is_bool( $geolocation->enabled ?? null ) ) {
			return false;
		}
		if ( property_exists( $geolocation, 'fallbackEntry' ) && ! is_string( $geolocation->fallbackEntry ) ) {
			return false;
		}
		if ( ! property_exists( $geolocation, 'bannerVisibility' ) ) {
			return true;
		}
		$gate = $geolocation->bannerVisibility;
		return $gate instanceof \stdClass
			&& is_bool( $gate->enabled ?? null )
			&& is_array( $gate->allowedCountries ?? null )
			&& array_filter( $gate->allowedCountries, 'is_string' ) === $gate->allowedCountries;
	}

	/**
	 * Whether a value is the publication block of a manifest.
	 *
	 * @param mixed $publication Value.
	 * @return bool
	 */
	private static function is_publication( $publication ): bool {
		return $publication instanceof \stdClass
			&& Verifier::is_path_component( $publication->id ?? null )
			&& strlen( $publication->id ) <= 64
			&& Verifier::is_whole_number( $publication->manifestRevision ?? null );
	}

	/**
	 * Whether routing can name a version. `v1:<hex>` versions are still routed but
	 * have no signed package.
	 *
	 * @param mixed $version Value.
	 * @return bool
	 */
	private static function is_version( $version ): bool {
		return Verifier::is_path_component( $version ) || ( is_string( $version ) && 1 === preg_match( '/^v1:[0-9a-f]{64}$/D', $version ) );
	}

	/**
	 * Whether a value is a finite number.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_number( $value ): bool {
		return is_int( $value ) || ( is_float( $value ) && is_finite( $value ) );
	}

	/**
	 * Get the canonical spelling of an entry key.
	 *
	 * @param string $key Entry key.
	 * @return string|null Null when the key is not `{locale}/{framework}`.
	 */
	private static function normalize_key( string $key ): ?string {
		$parts = explode( '/', $key );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		$locale    = self::normalize_locale( $parts[0] );
		$framework = self::normalize_framework( $parts[1] );

		return Verifier::is_path_component( $locale ) && Verifier::is_path_component( $framework ) ? "{$locale}/{$framework}" : null;
	}

	/**
	 * Get the canonical spelling of a framework.
	 *
	 * @param string $framework Framework.
	 * @return string
	 */
	private static function normalize_framework( string $framework ): string {
		$framework = strtolower( trim( $framework ) );
		return 'gpdr' === $framework ? 'gdpr' : $framework;
	}

	/**
	 * Get the language of a locale, without its region. `nb` and `no` are both Norwegian.
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	private static function get_primary_language( string $locale ): string {
		$language = strtolower( explode( '-', $locale )[0] );
		return 'nb' === $language ? 'no' : $language;
	}

	/**
	 * Get the canonical spelling of a locale: `pt-BR`, `zh-Hant-TW`.
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	private static function normalize_locale( string $locale ): string {
		$parts    = explode( '-', trim( $locale ) );
		$parts[0] = strtolower( $parts[0] );
		$region   = 1;
		if ( preg_match( '/^[A-Za-z]{4}$/D', $parts[1] ?? '' ) ) {
			$parts[1] = ucfirst( strtolower( $parts[1] ) );
			$region   = 2;
		}
		if ( preg_match( '/^([A-Za-z]{2}|[0-9]{3})$/D', $parts[ $region ] ?? '' ) ) {
			$parts[ $region ] = strtoupper( $parts[ $region ] );
		}
		return implode( '-', $parts );
	}
}
