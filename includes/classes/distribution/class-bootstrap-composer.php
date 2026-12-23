<?php
/**
 * Bootstrap Composer
 *
 * Builds the script that starts the SDK for one visitor: the first-party base
 * URL, the delivery envelope, then the verified bootstrap.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- The contract names these properties.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A refusal is data; whoever prints it escapes it.

class Bootstrap_Composer {

	/**
	 * Transient set for a minute when the origin does not answer, so that only one
	 * page in that minute waits for it.
	 */
	const OUTAGE_TRANSIENT = 'axeptio_sdk_outage';

	/**
	 * Optional fields of the delivery context that describe the visitor.
	 */
	const VISITOR_FIELDS = array(
		'regulation'  => '/^[a-z][a-z0-9_]{1,15}$/D',
		'country'     => '/^[A-Z]{2}$/D',
		'subdivision' => '/^[A-Z0-9]{1,3}$/D',
	);

	const LANGUAGE_PATTERN     = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D';
	const JURISDICTION_PATTERN = self::VISITOR_FIELDS['regulation'];

	/**
	 * Axeptio project ID.
	 *
	 * @var string
	 */
	private $client_id;

	/**
	 * Origin that selects the package of a visitor.
	 *
	 * @var Origin
	 */
	private $origin;

	/**
	 * Verified packages.
	 *
	 * @var Package_Reader
	 */
	private $packages;

	/**
	 * What was wrong in the last selection.
	 *
	 * @var array<int, array<string, string>>
	 */
	private $failures = array();

	/**
	 * Whether the last script serves the signed fallback, not the origin's choice.
	 *
	 * @var bool
	 */
	private $is_fallback = false;

	/**
	 * Whether the last call missed a package or a file.
	 *
	 * @var bool
	 */
	private $needs_refresh = false;

	/**
	 * Constructor.
	 *
	 * @param string         $client_id Axeptio project ID.
	 * @param Origin         $origin    Origin that selects the package of a visitor.
	 * @param Package_Reader $packages  Verified packages.
	 */
	public function __construct( string $client_id, Origin $origin, Package_Reader $packages ) {
		$this->client_id = $client_id;
		$this->origin    = $origin;
		$this->packages  = $packages;
	}

	/**
	 * Build the script of one visitor, from the packages already mirrored.
	 *
	 * @param string                $proxy_base_url First-party base URL of the SDK, without a trailing slash.
	 * @param array<string, string> $headers        Request headers describing the visitor, sent to the origin.
	 * @param array<string, string> $query          Language and configuration version, sent to the origin.
	 * @return string|null JavaScript, or null when there is no verified bootstrap to serve.
	 */
	public function compose( string $proxy_base_url, array $headers, array $query = array() ): ?string {
		$this->failures      = array();
		$this->is_fallback   = false;
		$this->needs_refresh = false;
		if ( 0 !== strpos( $proxy_base_url, 'https://' ) || ! Origin::is_base_url( $proxy_base_url . '/' ) ) {
			$this->failures[] = ( new Refusal( 'malformed', 'The proxy base URL is not a canonical https URL.' ) )->to_array();
			return null;
		}

		$visitor    = $this->ask_origin( $headers, $query );
		$descriptor = $visitor ? $this->select( $visitor ) : null;
		if ( ! $visitor || ! $descriptor ) {
			$this->is_fallback = true;

			$routing = $this->packages->get_routing();
			if ( ! $routing ) {
				return null;
			}
			$descriptor = $this->packages->select( $routing->get_fallback_entry( $query['axlang'] ?? '' ) );
			$visitor    = (object) array( 'fallback' => true );
			$allowed    = $routing->is_banner_allowed_without_country();
			if ( null !== $allowed ) {
				$visitor->bannerAllowed = $allowed;
			}
		}

		if ( ! isset( $descriptor->bootstrap ) || ! preg_match( self::LANGUAGE_PATTERN, $descriptor->language ) ) {
			return null;
		}
		$folder    = "{$this->client_id}/{$descriptor->language}/{$descriptor->jurisdiction}/";
		$bootstrap = $this->packages->get_asset( $folder . $descriptor->bootstrap->path );
		if ( null === $bootstrap ) {
			$this->needs_refresh = true;
			return null;
		}

		$context = array(
			'protocolVersion' => 1,
			'clientId'        => $this->client_id,
			'configurationId' => $descriptor->configurationId,
			'artifactVersion' => $descriptor->artifactVersion,
			'publicationId'   => $descriptor->publicationId,
			'language'        => $descriptor->language,
			'fallback'        => $visitor->fallback,
			'assetBaseUrl'    => "{$proxy_base_url}/sdk/{$folder}",
		);
		if ( preg_match( self::JURISDICTION_PATTERN, $descriptor->jurisdiction ) ) {
			$context['jurisdiction'] = $descriptor->jurisdiction;
		}
		$context += array_intersect_key( get_object_vars( $visitor ), self::VISITOR_FIELDS + array( 'bannerAllowed' => true ) );

		$envelope = array(
			'context' => $context,
			'sdk'     => array(
				'url'       => $context['assetBaseUrl'] . $descriptor->sdk->path,
				'integrity' => $descriptor->sdk->integrity,
			),
		);

		return '(window.axeptioSettings=window.axeptioSettings||{}).proxyBaseUrl=' . self::to_literal( $proxy_base_url ) . ";\n"
			. 'window.__axeptioDelivery=' . self::to_literal( $envelope ) . ";\n"
			. $bootstrap;
	}

	/**
	 * Get what was wrong in the last call of compose(), without visitor data.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function get_failures(): array {
		return $this->failures;
	}

	/**
	 * Whether the last script serves the signed fallback, not the origin's choice.
	 *
	 * @return bool
	 */
	public function is_fallback(): bool {
		return $this->is_fallback;
	}

	/**
	 * Whether the last call of compose() missed a package or a file that a refresh
	 * can bring.
	 *
	 * @return bool
	 */
	public function needs_refresh(): bool {
		return $this->needs_refresh;
	}

	/**
	 * Select the verified package the origin chose for a visitor.
	 *
	 * @param \stdClass $visitor Validated delivery context.
	 * @return \stdClass|null Verified descriptor: the chosen version, or the last good
	 *                        one of the same configuration.
	 */
	private function select( \stdClass $visitor ): ?\stdClass {
		$entry   = "{$visitor->language}/{$visitor->jurisdiction}";
		$version = $visitor->artifactVersion;

		$this->needs_refresh = ! $this->packages->has( $entry, $version );

		$descriptor = $this->packages->select( $entry, $version );
		if ( $descriptor && $descriptor->artifactVersion === $version && $descriptor->configurationId !== $visitor->configurationId ) {
			$this->failures[] = ( new Refusal( 'identity-mismatch', 'The answer names another configuration than the signed descriptor.' ) )->to_array();
			return null;
		}
		return $descriptor;
	}

	/**
	 * Ask the origin which package a visitor gets.
	 *
	 * @param array<string, string> $headers Request headers describing the visitor.
	 * @param array<string, string> $query   Language and configuration version.
	 * @return \stdClass|null Validated delivery context, null without a valid answer.
	 * @throws Refusal Caught here, to report the answer like any other failure.
	 */
	private function ask_origin( array $headers, array $query ): ?\stdClass {
		if ( false !== get_transient( self::OUTAGE_TRANSIENT ) ) {
			return null;
		}
		try {
			$context = self::read_context( $this->origin->ask_bootstrap( $this->client_id, $headers, $query ) );
			if ( ! $context || ! self::is_valid_context( $context, $this->client_id ) ) {
				throw new Refusal( 'malformed', 'The answer has no valid delivery context.', '', "{$this->client_id}/bootstrap.js" );
			}
		} catch ( Refusal $refusal ) {
			$failure = $refusal->to_array();
			if ( 'unavailable' === $failure['reason'] ) {
				set_transient( self::OUTAGE_TRANSIENT, 1, MINUTE_IN_SECONDS );
			}
			$this->failures[] = $failure;
			return null;
		}

		foreach ( self::VISITOR_FIELDS as $field => $pattern ) {
			if ( isset( $context->$field ) && ! ( is_string( $context->$field ) && preg_match( $pattern, $context->$field ) ) ) {
				$this->drop( $context, $field );
			}
		}
		if ( isset( $context->bannerAllowed ) && ! is_bool( $context->bannerAllowed ) ) {
			$this->drop( $context, 'bannerAllowed' );
		}
		return $context;
	}

	/**
	 * Whether an answer of the bootstrap endpoint is a bootstrap of a project.
	 *
	 * @param string $answer    Start of the answer.
	 * @param string $client_id Axeptio project ID.
	 * @return bool
	 */
	public static function is_bootstrap( string $answer, string $client_id ): bool {
		$context = self::read_context( $answer );
		return $context && self::is_valid_context( $context, $client_id );
	}

	/**
	 * Read the delivery context out of the first line of the answer.
	 *
	 * The line assigns an object literal whose keys are not quoted. Once they
	 * are, it has to be plain JSON: nothing is evaluated.
	 *
	 * @param string $answer Answer of the bootstrap endpoint.
	 * @return \stdClass|null
	 */
	private static function read_context( string $answer ): ?\stdClass {
		if ( ! preg_match( '/\Awindow\.__axeptioDelivery=(\{[^\n]*\});\n/', $answer, $matches ) ) {
			return null;
		}
		// Skips the strings, then quotes each name followed by a colon.
		$json = preg_replace( '/"(?:[^"\\\\]|\\\\.)*+"(*SKIP)(*FAIL)|[A-Za-z_$][A-Za-z0-9_$]*+(?=:)/', '"$0"', $matches[1] );
		try {
			$envelope = Canonical_Json::decode( (string) $json );
		} catch ( \JsonException $e ) {
			return null;
		}
		$context = $envelope instanceof \stdClass ? $envelope->context ?? null : null;
		return $context instanceof \stdClass ? $context : null;
	}

	/**
	 * Whether the required fields of a delivery context are valid, for this client.
	 *
	 * @param \stdClass $context   Delivery context.
	 * @param string    $client_id Axeptio project ID.
	 * @return bool
	 */
	private static function is_valid_context( \stdClass $context, string $client_id ): bool {
		return in_array( $context->protocolVersion ?? null, array( 1, 1.0 ), true )
			&& ( $context->clientId ?? null ) === $client_id
			&& Verifier::is_path_component( $context->configurationId ?? null )
			&& Verifier::is_path_component( $context->artifactVersion ?? null )
			&& Verifier::is_path_component( $context->publicationId ?? null )
			&& is_string( $context->language ?? null )
			&& preg_match( self::LANGUAGE_PATTERN, $context->language )
			// Optional on a page, but needed here to find the signed descriptor.
			&& is_string( $context->jurisdiction ?? null )
			&& preg_match( self::JURISDICTION_PATTERN, $context->jurisdiction )
			&& is_bool( $context->fallback ?? null )
			&& Origin::is_base_url( $context->assetBaseUrl ?? null );
	}

	/**
	 * Remove an invalid optional field, and report its name only.
	 *
	 * @param \stdClass $context Delivery context.
	 * @param string    $field   Field name.
	 */
	private function drop( \stdClass $context, string $field ): void {
		unset( $context->$field );
		$this->failures[] = ( new Refusal( 'malformed', "The field {$field} of the delivery context was dropped.", '', "{$this->client_id}/bootstrap.js" ) )->to_array();
	}

	/**
	 * Print data as a JavaScript literal that is safe inside an inline script.
	 *
	 * @param mixed $value Data.
	 * @return string
	 */
	private static function to_literal( $value ): string {
		return (string) wp_json_encode( $value, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES );
	}
}
