<?php
/**
 * Main Admin Page
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Frontend;

defined( 'ABSPATH' ) || exit;

use Axeptio\Plugin\Admin;
use Axeptio\Plugin\Models\Advanced_Settings;
use Axeptio\Plugin\Models\Axeptio_Steps;
use Axeptio\Plugin\Models\Plugins;
use Axeptio\Plugin\Models\Project_Versions;
use Axeptio\Plugin\Models\Sdk;
use Axeptio\Plugin\Models\Settings;
use Axeptio\Plugin\Models\i18n;
use Axeptio\Plugin\Models\WP_Consent_API_Settings;
use Axeptio\Plugin\Module;
use function Axeptio\Plugin\get_sdk_settings;
use function Axeptio\Plugin\script_url;
use function Axeptio\Plugin\style_url;

class Axeptio_Sdk extends Module {


	const OPTION_JSON_COOKIE_NAME = 'axeptio_cookies';

	const GOOGLE_CONSENT_DENIED = 'denied';

	/**
	 * Memoized SDK settings for the current request (null until resolved).
	 *
	 * @var array|false|null
	 */
	private $sdk_settings = null;

	/**
	 * Merchant-configured advanced settings, typed and free of plugin conflicts.
	 *
	 * Kept aside so the inline SDK script can re-inject them with correct JS types
	 * (wp_localize_script casts scalar values to strings).
	 *
	 * @var array<string, mixed>
	 */
	private array $advanced_overlay = array();

	/**
	 * Module can run within the current context.
	 *
	 * @return true
	 */
	public function can_register() {
		return true;
	}

	/**
	 * Registering the admin page.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

		// Negative priority so the Consent Mode default fires before any other wp_head tag.
		add_action( 'wp_head', array( $this, 'render_google_consent_mode' ), -1 );

		if ( Sdk::is_configured() ) {
			add_filter( 'wp_get_consent_type', array( $this, 'get_wp_consent_type' ) );
		}
	}

	/**
	 * Declare the consent type server side too, so that wp_has_consent() denies
	 * every category until the visitor accepts it, in PHP and wherever the
	 * frontend script does not load.
	 *
	 * @return string
	 */
	public function get_wp_consent_type(): string {
		return WP_Consent_API_Settings::CONSENT_TYPE;
	}

	/**
	 * Render the Google Consent Mode default snippet in <head>.
	 *
	 * @return void
	 */
	public function render_google_consent_mode() {
		$settings = $this->get_sdk_settings();

		if ( ! $settings || empty( $settings['enableGoogleConsentMode'] ) ) {
			return;
		}

		\Axeptio\Plugin\get_template_part(
			'frontend/google-consent-mode',
			array(
				'active_google_consent_mode' => (bool) $settings['enableGoogleConsentMode'],
				'google_consent_mode_params' => $this->get_google_consent_defaults( $settings['googleConsentMode']['default'] ?? array() ),
			)
		);
	}

	/**
	 * Without the SDK nobody can update the Consent Mode signals later, so the
	 * merchant defaults only apply when the SDK loads.
	 *
	 * @param array<string, string> $merchant_defaults Consent Mode defaults set in the settings.
	 * @return array<string, string>
	 */
	private function get_google_consent_defaults( array $merchant_defaults ): array {
		if ( self::is_sdk_loading_skipped() ) {
			return array_fill_keys( array_keys( $merchant_defaults ), self::GOOGLE_CONSENT_DENIED );
		}

		return $merchant_defaults;
	}

	/**
	 * Whether the SDK must not load on the current request.
	 *
	 * @return bool
	 */
	public static function is_sdk_loading_skipped(): bool {
		/**
		 * Filters whether to skip loading the Axeptio SDK on the current request.
		 *
		 * @since 2.7.0
		 *
		 * @param bool $skip_sdk_loading Whether to skip loading the SDK. Default false.
		 */
		return (bool) apply_filters( 'axeptio/skip_sdk_loading', false );
	}

	/**
	 * Enqueue the style of the placeholders that replace blocked plugin content.
	 *
	 * @return void
	 */
	private function enqueue_placeholder_style(): void {
		wp_enqueue_style(
			'axeptio/main',
			style_url( 'frontend/main', 'frontend' ),
			array(),
			XPWP_VERSION,
		);
	}

	/**
	 * Enqueue the SDK scripts.
	 *
	 * @return void
	 */
	public function enqueue_scripts() {
		$settings = $this->get_sdk_settings();

		if ( ! $settings ) {
			return;
		}

		$this->enqueue_placeholder_style();

		if ( self::is_sdk_loading_skipped() ) {
			return;
		}

		$cookies_version = Settings::get_option( 'version', false );
		$cookies_version = '' === $cookies_version ? 'all' : $cookies_version;

		$wordpress_vendors = array_values(
			array_filter(
				array_map(
					function ( $plugin_configuration ) use ( $cookies_version ) {

						$configuration = 'all' !== $cookies_version && isset( $plugin_configuration['Metas']['Merged'] ) ? $plugin_configuration['Metas']['Merged'] : $plugin_configuration['Metas'];

						if ( ( ! isset( $configuration['enabled'] ) || ! (bool) $configuration['enabled'] ) || true === $plugin_configuration['WPConsentAPI']['is_compliant'] ) {
							return false;
						}

						return array(
							'name'             => "wp_{$configuration['plugin']}" ?? '',
							'title'            => isset( $configuration['vendor_title'] ) && '' !== $configuration['vendor_title'] ? $configuration['vendor_title'] : $plugin_configuration['Name'],
							'shortDescription' => isset( $configuration['vendor_shortDescription'] ) && '' !== $configuration['vendor_shortDescription'] ? wp_strip_all_tags( $configuration['vendor_shortDescription'] ) : $plugin_configuration['Description'],
							'longDescription'  => wp_strip_all_tags( $configuration['vendor_longDescription'] ?? '' ),
							'policyUrl'        => isset( $configuration['vendor_policyUrl'] ) && '' !== $configuration['vendor_policyUrl'] ? $configuration['vendor_policyUrl'] : $plugin_configuration['PluginURI'],
							'domain'           => $configuration['vendor_domain'] ?? '',
							'image'            => '' === $configuration['vendor_image'] && isset( $configuration['Merged']['vendor_image'] ) ? $configuration['Merged']['vendor_image'] : $configuration['vendor_image'],
							'type'             => 'wordpress plugin',
							'step'             => $configuration['cookie_widget_step'] ?? 'wordpress',
							'WPConsentAPI'     => $plugin_configuration['WPConsentAPI'],
						);
					},
					Plugins::all( $cookies_version )
				)
			)
		);

		$script_dependencies = array();

		if ( WP_Consent_API_Settings::is_active() ) {
			$wp_consent_categories = WP_Consent_API_Settings::get_category_vendors();
			$wordpress_vendors     = array_merge( $wp_consent_categories, $wordpress_vendors );
			$script_dependencies[] = WP_Consent_API_Settings::SCRIPT_HANDLE;
		}

		wp_enqueue_script(
			'axeptio/sdk-script',
			script_url( 'frontend/axeptio', 'frontend' ),
			$script_dependencies,
			XPWP_VERSION,
			true
		);

		wp_localize_script( 'axeptio/sdk-script', 'Axeptio_SDK', $settings );
		wp_localize_script( 'axeptio/sdk-script', 'axeptioWordpressVendors', $wordpress_vendors );
		wp_localize_script( 'axeptio/sdk-script', 'axeptioWordpressSteps', Axeptio_Steps::all() );
		wp_localize_script( 'axeptio/sdk-script', 'axeptioWpConsentCategories', WP_Consent_API_Settings::get_consent_categories() );

		$sdk_script = \Axeptio\Plugin\get_template_part( 'frontend/sdk', array( 'advanced_settings' => $this->advanced_overlay ), false );
		preg_match( '/<script[^>]*>(.*?)<\/script>/is', $sdk_script, $matches );
		wp_add_inline_script( 'axeptio/sdk-script', $matches[1] ?? '' );
	}

	/**
	 * Get widget fields for current language
	 *
	 * @return array Widget fields configuration
	 */
	private function get_widget_fields(): array {
		$current_language = i18n::get_current_language();
		$suffix           = $current_language ? "_{$current_language}" : '';

		$fields = array(
			'widget_title'       => Settings::get_option( "widget_title{$suffix}", '' ),
			'widget_subtitle'    => Settings::get_option( "widget_subtitle{$suffix}", '' ),
			'widget_description' => Settings::get_option( "widget_description{$suffix}", '' ),
		);

		return array_filter(
			$fields,
			function ( $value ) {
				return ! empty( $value );
			}
			);
	}

	/**
	 * Retrieve the SDK settings.
	 *
	 * @return array|false Settings of the SDK.
	 */
	private function get_sdk_settings() {
		if ( null === $this->sdk_settings ) {
			$this->sdk_settings = $this->resolve_sdk_settings();
		}

		return $this->sdk_settings;
	}

	/**
	 * Resolve the SDK settings from the stored options.
	 *
	 * @return array|false Settings of the SDK.
	 */
	private function resolve_sdk_settings() {
		$sdk_active         = Sdk::is_active();
		$disable_send_datas = (bool) Settings::get_option( 'disable_send_datas', false );

		$client_id       = Settings::get_option( 'client_id', false );
		$cookie_domain   = Settings::get_option( 'cookie_domain', false );
		$api_url         = Settings::get_option( 'api_url', false );
		$cookies_version = Project_Versions::get_current_lang_version();

		$widget_image            = Settings::get_option( 'widget_image', '' );
		$widget_disable_bg_image = Settings::get_option( 'widget_disable_paint', '' );

		if ( 'disabled' === $widget_image ) {
			$widget_image_settings = false;
		} elseif ( '' !== $widget_image ) {
			$widget_image_settings = $widget_image;
		} else {
			$widget_image_settings = $widget_image;
		}

		$google_consent_mode        = Settings::get_option( 'google_consent_mode', '0' );
		$google_consent_mode_params = Settings::get_option(
			'google_consent_params',
			array(
				'analytics_storage'       => false,
				'ad_storage'              => false,
				'ad_user_data'            => false,
				'ad_personalization'      => false,
				'functionality_storage'   => false,
				'personalization_storage' => false,
				'security_storage'        => false,
			)
		);

		$gtm_events = Settings::get_option( 'gtm_events', 'true' );

		if ( ! $sdk_active || ( ! $client_id && ! $cookies_version ) ) {
			return false;
		}

		$sdk_settings = array(
			'clientId'                => $client_id,
			'platform'                => 'plugin-wordpress',
			'sendDatas'               => $disable_send_datas,
			'enableGoogleConsentMode' => $google_consent_mode,
			'triggerGTMEvents'        => $gtm_events,
			'googleConsentMode'       => array(
				'default' => array(
					'analytics_storage'       => isset( $google_consent_mode_params['analytics_storage'] ) && '1' === $google_consent_mode_params['analytics_storage'] ? 'granted' : 'denied',
					'ad_storage'              => isset( $google_consent_mode_params['ad_storage'] ) && '1' === $google_consent_mode_params['ad_storage'] ? 'granted' : 'denied',
					'ad_user_data'            => isset( $google_consent_mode_params['ad_user_data'] ) && '1' === $google_consent_mode_params['ad_user_data'] ? 'granted' : 'denied',
					'ad_personalization'      => isset( $google_consent_mode_params['ad_personalization'] ) && '1' === $google_consent_mode_params['ad_personalization'] ? 'granted' : 'denied',
					'functionality_storage'   => isset( $google_consent_mode_params['functionality_storage'] ) && '1' === $google_consent_mode_params['functionality_storage'] ? 'granted' : 'denied',
					'personalization_storage' => isset( $google_consent_mode_params['personalization_storage'] ) && '1' === $google_consent_mode_params['personalization_storage'] ? 'granted' : 'denied',
					'security_storage'        => isset( $google_consent_mode_params['security_storage'] ) && '1' === $google_consent_mode_params['security_storage'] ? 'granted' : 'denied',
				),
			),
		);

		$sdk_settings = array_merge( $sdk_settings, $this->get_widget_fields() );

		if ( '' !== $cookies_version ) {
			$sdk_settings['cookiesVersion'] = $cookies_version;
		}

		if ( '' !== $widget_image_settings ) {
			$sdk_settings['image'] = $widget_image_settings;
		}

		if ( '1' === $widget_disable_bg_image ) {
			$sdk_settings['disablePaint'] = $widget_disable_bg_image;
		}

		if ( $cookie_domain && '' !== $cookie_domain ) {
			$sdk_settings['userCookiesDomain'] = $cookie_domain;
		}

		if ( $api_url && '' !== $api_url ) {
			$sdk_settings['postConsentUrl'] = $api_url;
		}

		$advanced     = array_diff_key( Advanced_Settings::get_typed(), $sdk_settings );
		$sdk_settings = apply_filters(
			'axeptio/sdk_settings',
			array_merge( $advanced, $sdk_settings )
		);

		$this->advanced_overlay = array_intersect_key( $sdk_settings, $advanced );

		return $sdk_settings;
	}
}
