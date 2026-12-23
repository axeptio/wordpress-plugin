<?php
/**
 * Delivery
 *
 * Keeps the SDK v2 packages up to date, and decides whether the website can use
 * them.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Distribution;

defined( 'ABSPATH' ) || exit;

use Axeptio\Plugin\Models\Sdk;
use Axeptio\Plugin\Models\Sdk_Delivery;
use Axeptio\Plugin\Models\Settings;
use Axeptio\Plugin\Module;

class Delivery extends Module {

	/**
	 * WP-Cron event and schedule that refresh the packages.
	 */
	const CRON_HOOK     = 'axeptio_sdk_refresh';
	const CRON_SCHEDULE = 'axeptio_sdk_refresh';
	const CRON_INTERVAL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Argument of the event that runs once, as soon as possible.
	 */
	const NOW = array( 'now' );

	/**
	 * Transient that limits those events to one a minute.
	 */
	const NOW_TRANSIENT = 'axeptio_sdk_refresh_now';

	/**
	 * Option holding the outcome of the last refresh.
	 */
	const STATUS_OPTION = 'axeptio/sdk_status';

	/**
	 * Start of the fragment that issues the Google Consent Mode defaults in a bootstrap.
	 */
	const GOOGLE_FRAGMENT = 'r.run("connectors/google-consent-mode:defaults"';

	const GOOGLE_CONSENT_TYPES = array( 'ad_storage', 'ad_user_data', 'ad_personalization', 'analytics_storage' );

	/**
	 * Module can run within the current context.
	 *
	 * @return true
	 */
	public function can_register() {
		return true;
	}

	/**
	 * Register the refreshes.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'cron_schedules', array( $this, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval -- A refresh costs one small request when nothing changed.
		add_action( self::CRON_HOOK, array( self::class, 'refresh' ) );
		add_action( 'update_option_axeptio_settings', array( $this, 'on_settings_change' ), 30, 2 );
		add_action( 'add_option_axeptio_settings', array( $this, 'on_settings_creation' ), 30, 2 );

		if ( is_admin() && self::is_proxy_enabled() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * Add the interval of the refreshes to the WP-Cron schedules.
	 *
	 * @param array<string, array<string, mixed>> $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_schedule( $schedules ) {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => self::CRON_INTERVAL,
			'display'  => 'Axeptio SDK v2',
		);
		return $schedules;
	}

	/**
	 * Handle the first save of the settings.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Settings.
	 * @return void
	 */
	public function on_settings_creation( $option, $value ) {
		$this->on_settings_change( array(), $value );
	}

	/**
	 * Remove the folder that is no longer used, then refresh or stop.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $new_value Saved settings.
	 * @return void
	 */
	public function on_settings_change( $old_value, $new_value ) {
		Settings::reset();

		$old_path = self::get_served_path( $old_value );
		$new_path = self::get_served_path( $new_value );
		if ( '' !== $old_path && $old_path !== $new_path ) {
			self::remove_files( $old_path );
		}

		wp_unschedule_hook( self::CRON_HOOK );
		if ( self::is_proxy_enabled() ) {
			wp_schedule_event( time() + self::CRON_INTERVAL, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
		self::refresh();
	}

	/**
	 * Stop the refreshes and remove the files.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_unschedule_hook( self::CRON_HOOK );
		self::remove_files( Sdk_Delivery::get_base_path() );
		delete_option( self::STATUS_OPTION );
	}

	/**
	 * Whether the plugin serves the SDK v2 from this website.
	 *
	 * @return bool
	 */
	public static function is_proxy_enabled(): bool {
		return self::is_enabled() && Sdk_Delivery::MODE_PROXY === Sdk_Delivery::get_mode();
	}

	/**
	 * Whether the SDK v2 works with the current settings.
	 *
	 * @return bool
	 */
	public static function is_ready(): bool {
		return self::is_enabled() && '' === self::get_problem();
	}

	/**
	 * Whether the current page uses the SDK v2. If not, it uses v1.
	 *
	 * Browsers do not load the mirrored files from a page of another domain, such
	 * as a website with one domain per language.
	 *
	 * @return bool
	 */
	public static function is_on_page(): bool {
		if ( ! self::is_ready() || Sdk_Delivery::MODE_CDN === Sdk_Delivery::get_mode() ) {
			return self::is_ready();
		}
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) : '';
		return 0 === strpos( Sdk_Delivery::get_base_url(), "https://{$host}/" );
	}

	/**
	 * Get the reason why the pages keep v1 although the SDK v2 is on.
	 *
	 * @return string Empty when there is none, `unknown` before the first refresh.
	 */
	public static function get_problem(): string {
		return self::get_status()['problem'] ?? 'unknown';
	}

	/**
	 * Explain to the merchant why the pages keep v1. Asks for a new check too, so
	 * the settings page shows soon that a problem is solved.
	 *
	 * @return string Empty when the SDK v2 is off or on the pages.
	 */
	public static function get_problem_message(): string {
		if ( ! self::is_enabled() || self::is_ready() ) {
			return '';
		}
		self::request_refresh();

		$messages = array(
			'mode'        => __( 'This delivery option does not serve SDK v2 yet.', 'axeptio-sdk-integration' ),
			'openssl'     => __( 'The OpenSSL extension of PHP is missing, so the signature of the SDK files cannot be verified.', 'axeptio-sdk-integration' ),
			'https'       => __( 'The address of your website does not start with https://.', 'axeptio-sdk-integration' ),
			'permalinks'  => __( 'Pretty permalinks are off. Choose any structure other than "Plain" in Settings > Permalinks.', 'axeptio-sdk-integration' ),
			'storage'     => __( 'WordPress cannot write files in the website folder nor in the uploads folder.', 'axeptio-sdk-integration' ),
			'package'     => __( 'Axeptio has no SDK v2 package for this project, or could not be reached.', 'axeptio-sdk-integration' ),
			'unreachable' => __( 'The SDK files cannot be reached at the base path of your website. A security plugin, a password or a server rule may block them.', 'axeptio-sdk-integration' ),
		);
		return __( 'Your website still uses the current version of the SDK.', 'axeptio-sdk-integration' ) . ' '
			. ( $messages[ self::get_problem() ] ?? __( 'SDK v2 is being prepared.', 'axeptio-sdk-integration' ) );
	}

	/**
	 * Whether the bootstrap of every configuration denies the Google consent types
	 * by default, so the plugin must not issue defaults too.
	 *
	 * @return bool
	 */
	public static function has_google_defaults(): bool {
		return self::get_status()['google_defaults'] ?? false;
	}

	/**
	 * Get the URL of the bootstrap script.
	 *
	 * @param array<string, string> $query Language and configuration version.
	 * @return string
	 */
	public static function get_bootstrap_url( array $query ): string {
		if ( Sdk_Delivery::MODE_CDN === Sdk_Delivery::get_mode() ) {
			return Origin::current()->get_bootstrap_url( self::get_client_id(), $query );
		}
		return Sdk_Delivery::get_base_url() . '/sdk/' . self::get_client_id() . '/bootstrap' . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	/**
	 * Get the Axeptio project ID.
	 *
	 * @return string
	 */
	public static function get_client_id(): string {
		$client_id = Settings::get_option( 'client_id', '' );
		return is_string( $client_id ) ? $client_id : '';
	}

	/**
	 * Get the folder of the files.
	 *
	 * @return File_Cache|null Null when no folder can be written.
	 */
	public static function get_files(): ?File_Cache {
		return File_Cache::open( File_Cache::get_folders( Sdk_Delivery::get_base_path() ) );
	}

	/**
	 * Get the mirrored packages.
	 *
	 * @return Package_Reader|null Null when no folder can hold them.
	 */
	public static function get_packages(): ?Package_Reader {
		$files = self::get_files();
		return $files ? new Package_Reader( self::get_client_id(), Origin::current(), $files ) : null;
	}

	/**
	 * Ask for a refresh in the background, at most once a minute.
	 *
	 * @return void
	 */
	public static function request_refresh() {
		if ( false === get_transient( self::NOW_TRANSIENT ) ) {
			set_transient( self::NOW_TRANSIENT, 1, MINUTE_IN_SECONDS );
			wp_schedule_single_event( time(), self::CRON_HOOK, self::NOW );
			spawn_cron();
		}
	}

	/**
	 * Read the packages again, then check that this website serves them.
	 *
	 * @return void
	 */
	public static function refresh() {
		if ( ! self::is_enabled() ) {
			delete_option( self::STATUS_OPTION );
			return;
		}

		$was_ready       = self::is_ready();
		$google_defaults = false;
		try {
			self::check( $google_defaults );
			$problem = '';
		} catch ( Refusal $refusal ) {
			$problem = $refusal->to_array()['reason'];
		}

		// One request that fails does not bring v1 back to all the visitors: the next one decides.
		$is_doubtful = 'unreachable' === $problem && $was_ready && empty( self::get_status()['is_doubtful'] );
		if ( $is_doubtful ) {
			$problem = '';
			self::request_refresh();
		}

		update_option(
			self::STATUS_OPTION,
			array(
				'settings'        => self::get_fingerprint(),
				'problem'         => $problem,
				'google_defaults' => $google_defaults,
				'is_doubtful'     => $is_doubtful,
				'checked_at'      => time(),
			)
		);
	}

	/**
	 * Check what the delivery mode needs.
	 *
	 * @param bool $google_defaults Set to whether every bootstrap denies the Google consent types.
	 * @return void
	 * @throws Refusal When something is missing. Its reason is the problem.
	 */
	private static function check( bool &$google_defaults ) {
		if ( Sdk_Delivery::MODE_CDN === Sdk_Delivery::get_mode() ) {
			try {
				$answer = Origin::current()->ask_bootstrap( self::get_client_id(), array(), array() );
			} catch ( Refusal $refusal ) {
				$answer = '';
			}
			if ( ! Bootstrap_Composer::is_bootstrap( $answer, self::get_client_id() ) ) {
				throw new Refusal( 'package', 'The endpoint does not answer with a bootstrap.' );
			}
			return;
		}
		if ( Sdk_Delivery::MODE_PROXY !== Sdk_Delivery::get_mode() ) {
			throw new Refusal( 'mode', 'The delivery mode has no SDK v2 yet.' );
		}

		$base_url = Sdk_Delivery::get_base_url();
		if ( ! Verifier::is_available() ) {
			throw new Refusal( 'openssl', 'PHP cannot verify signatures.' );
		}
		if ( 0 !== strpos( $base_url, 'https://' ) || ! Origin::is_base_url( $base_url . '/' ) ) {
			throw new Refusal( 'https', 'The home URL is not a plain https URL.' );
		}
		if ( ! get_option( 'permalink_structure' ) ) {
			throw new Refusal( 'permalinks', 'Pretty permalinks are off.' );
		}

		$files    = self::get_files();
		$packages = self::get_packages();
		if ( ! $files || ! $packages ) {
			throw new Refusal( 'storage', 'No folder can hold the files.' );
		}
		$files->prune_media();
		$packages->refresh();

		$bootstraps = $packages->get_bootstraps();
		if ( ! $bootstraps ) {
			throw new Refusal( 'package', 'No package is verified.' );
		}
		$google_defaults = array_filter( $bootstraps, array( self::class, 'denies_google_types' ) ) === $bootstraps;

		// The answer is three parts: the base URL, the envelope on one line, the bootstrap.
		$script   = explode( "\n", self::request_public_url( self::get_bootstrap_url( array() ) ), 3 );
		$envelope = preg_match( '/^window\.__axeptioDelivery=(\{.*\});$/D', $script[1] ?? '', $matches ) ? json_decode( $matches[1], true ) : null;
		$sdk      = is_array( $envelope ) ? $envelope['sdk'] ?? array() : array();
		if ( ! in_array( $script[2] ?? '', $bootstraps, true ) || ! isset( $sdk['url'], $sdk['integrity'] ) || 0 !== strpos( $sdk['url'], $base_url . '/sdk/' ) ) {
			throw new Refusal( 'unreachable', 'The bootstrap URL does not answer with a verified bootstrap.' );
		}
		if ( Verifier::integrity( self::request_public_url( $sdk['url'] ) ) !== $sdk['integrity'] ) {
			throw new Refusal( 'unreachable', 'The SDK URL does not answer with the verified file.' );
		}
	}

	/**
	 * Request a URL of this website, as a browser would.
	 *
	 * @param string $url URL.
	 * @return string Body, empty when the answer is not a 200.
	 */
	private static function request_public_url( string $url ): string {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => Origin::TIMEOUT,
				'redirection' => 0,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress filter for the requests a website sends to itself.
			)
		);
		return 200 === wp_remote_retrieve_response_code( $response ) ? wp_remote_retrieve_body( $response ) : '';
	}

	/**
	 * Whether a verified bootstrap denies the Google consent types by default, on
	 * the data layer this plugin uses and in every country.
	 *
	 * The fragment alone does not prove it: a project without defaults gets one
	 * that sends none.
	 *
	 * @param string $bootstrap Verified bootstrap.
	 * @return bool
	 */
	public static function denies_google_types( string $bootstrap ): bool {
		$start = strpos( $bootstrap, self::GOOGLE_FRAGMENT );
		if ( false === $start ) {
			return false;
		}
		$fragment = explode( 'r.run(', substr( $bootstrap, $start + strlen( 'r.run(' ) ), 2 )[0];
		if ( ! preg_match( '/queues:\[[^\]]*"dataLayer"/', $fragment ) ) {
			return false;
		}

		preg_match_all( '/\{[^{}]*\}/', $fragment, $commands );
		foreach ( $commands[0] as $command ) {
			$denied = array_filter(
				self::GOOGLE_CONSENT_TYPES,
				function ( string $type ) use ( $command ): bool {
					return 1 === preg_match( '/[{,]' . $type . ':"denied"/', $command );
				}
			);
			if ( self::GOOGLE_CONSENT_TYPES === $denied && ! preg_match( '/[{,]region:/', $command ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the SDK v2 is on, for a project that can have it.
	 *
	 * @return bool
	 */
	private static function is_enabled(): bool {
		return Sdk::is_active() && Sdk_Delivery::is_v2_enabled() && 1 === preg_match( '/^[0-9a-f]{24}$/D', self::get_client_id() );
	}

	/**
	 * Get the outcome of the last refresh, when it was made with the current settings.
	 *
	 * @return array{settings?: string, problem?: string, google_defaults?: bool, is_doubtful?: bool, checked_at?: int}
	 */
	private static function get_status(): array {
		$status = get_option( self::STATUS_OPTION );
		return is_array( $status ) && self::get_fingerprint() === $status['settings'] ? $status : array();
	}

	/**
	 * Get a text that changes with the settings an outcome depends on.
	 *
	 * @return string
	 */
	private static function get_fingerprint(): string {
		return implode( ' ', array( Sdk_Delivery::get_mode(), self::get_client_id(), Sdk_Delivery::get_base_url() ) );
	}

	/**
	 * Get the base path that saved settings serve the SDK from.
	 *
	 * @param mixed $settings Settings.
	 * @return string Empty when they do not serve it from this website.
	 */
	private static function get_served_path( $settings ): string {
		if ( ! is_array( $settings ) || empty( $settings['sdk_v2'] ) || Sdk_Delivery::MODE_PROXY !== ( $settings['sdk_delivery'] ?? Sdk_Delivery::DEFAULT_MODE ) ) {
			return '';
		}
		return (string) ( $settings['sdk_proxy_path'] ?? Sdk_Delivery::DEFAULT_BASE_PATH );
	}

	/**
	 * Remove the folders of a base path that this plugin created.
	 *
	 * @param string $base_path Base path.
	 * @return void
	 */
	private static function remove_files( string $base_path ) {
		array_map( array( File_Cache::class, 'remove' ), File_Cache::get_folders( $base_path ) );
	}
}
