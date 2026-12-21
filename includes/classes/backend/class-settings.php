<?php
/**
 * Class Settings
 *
 * This class extends the Module class and provides functionality related to cookies.
 *
 * @package Axeptio\Plugin\Backend
 */

namespace Axeptio\Plugin\Backend;

defined( 'ABSPATH' ) || exit;

use Axeptio\Plugin\Models\Advanced_Settings;
use Axeptio\Plugin\Models\Project_Versions;
use Axeptio\Plugin\Models\Sdk_Delivery;
use Axeptio\Plugin\Module;

class Settings extends Module {

	/**
	 * Keys of the SDK v2 settings in the `axeptio_settings` option.
	 */
	const SDK_V2_KEYS = array( 'sdk_v2', 'sdk_delivery', 'sdk_proxy_path', 'sdk_proxy_domain' );

	/**
	 * Setting that each delivery mode needs.
	 */
	const SDK_V2_MODE_KEYS = array(
		Sdk_Delivery::MODE_PROXY         => 'sdk_proxy_path',
		Sdk_Delivery::MODE_AXEPTIO_PROXY => 'sdk_proxy_domain',
	);

	/**
	 * First segments of the WordPress paths that cannot serve the SDK.
	 */
	const RESERVED_PATHS = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'wp-login' );

	/**
	 * Module can run within the current context.
	 *
	 * @return true
	 */
	public function can_register(): bool {
		return true;
	}

	/**
	 * Method register
	 *
	 * Registers the updated option action
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'update_option_axeptio_settings', array( $this, 'historize_version' ), 20, 2 );
		add_action( 'pre_update_option_axeptio_settings', array( $this, 'sanitize_domain' ), 20, 2 );
		add_filter( 'pre_update_option_axeptio_settings', array( $this, 'sanitize_sdk_delivery' ), 20, 2 );
	}

	/**
	 * Sanitizes the cookie domain in the settings.
	 *
	 * This function removes common URL prefixes ('https://', 'http://', '//') from the cookie domain
	 * to ensure it's in the correct format.
	 *
	 * @param array $new_value The new settings value being saved.
	 * @param array $old_value The old settings value before update.
	 * @return array The sanitized settings value.
	 */
	public function sanitize_domain( $new_value, $old_value ) {
		if ( isset( $new_value['cookie_domain'] ) ) {
			$new_value['cookie_domain'] = str_replace( array( 'https://', 'http://', '//' ), '', $new_value['cookie_domain'] );
		}

		// Sanitize api_url if provided.
		if ( isset( $new_value['api_url'] ) && ! empty( $new_value['api_url'] ) ) {
			$new_value['api_url'] = esc_url_raw( $new_value['api_url'] );
		}

		if ( isset( $new_value[ Advanced_Settings::OPTION_KEY ] ) ) {
			$new_value[ Advanced_Settings::OPTION_KEY ] = Advanced_Settings::sanitize( $new_value[ Advanced_Settings::OPTION_KEY ] );
			$this->warn_about_rejected_settings();
		}

		return $new_value;
	}

	/**
	 * Warn the merchant about the custom SDK settings dropped on save.
	 *
	 * Registering a settings error suppresses the native "Settings saved."
	 * notice, hence the message carrying both pieces of information.
	 *
	 * @return void
	 */
	private function warn_about_rejected_settings() {
		$rejected = Advanced_Settings::get_rejected();

		if ( empty( $rejected ) || ! $this->is_settings_form_post() ) {
			return;
		}

		add_settings_error(
			'axeptio_settings',
			'xpwp_advanced_settings_rejected',
			sprintf(
				/* translators: %s: comma-separated list of setting keys. */
				__(
					'Settings saved. The following custom SDK settings were ignored because their value is empty or invalid: %s.',
					'axeptio-sdk-integration'
				),
				implode( ', ', $rejected )
			),
			'warning'
		);
	}

	/**
	 * Sanitizes the SDK v2 settings.
	 *
	 * A wrong value in a setting the selected delivery mode uses leaves all the
	 * SDK v2 settings as they were, so the website never switches to a delivery
	 * the merchant did not choose. In an unused setting, only that setting keeps
	 * its previous value.
	 *
	 * @param mixed $new_value The new settings value being saved.
	 * @param mixed $old_value The old settings value before update.
	 * @return mixed The sanitized settings value.
	 */
	public function sanitize_sdk_delivery( $new_value, $old_value ) {
		if ( ! is_array( $new_value ) || ! array_intersect_key( $new_value, array_flip( self::SDK_V2_KEYS ) ) ) {
			return $new_value;
		}

		$old_value = is_array( $old_value ) ? $old_value : array();
		$mode      = $new_value['sdk_delivery'] ?? Sdk_Delivery::DEFAULT_MODE;
		$errors    = array();

		if ( ! in_array( $mode, Sdk_Delivery::MODES, true ) ) {
			$mode                   = '';
			$errors['sdk_delivery'] = __( 'Choose one of the listed SDK delivery options.', 'axeptio-sdk-integration' );
		}

		$new_value['sdk_proxy_path'] = $this->normalize_path( $new_value['sdk_proxy_path'] ?? Sdk_Delivery::DEFAULT_BASE_PATH );
		$errors['sdk_proxy_path']    = $this->get_path_error( $new_value['sdk_proxy_path'] );

		$new_value['sdk_proxy_domain'] = $this->normalize_domain( $new_value['sdk_proxy_domain'] ?? '' );
		$errors['sdk_proxy_domain']    = '' === $new_value['sdk_proxy_domain']
			? __( 'Enter a domain name only, for example consent.example.com: no path, port, user name, IP address or localhost.', 'axeptio-sdk-integration' )
			: '';

		$errors     = array_filter( $errors );
		$used_error = '';

		if ( ! empty( $new_value['sdk_v2'] ) ) {
			$used_error = $errors['sdk_delivery'] ?? $errors[ self::SDK_V2_MODE_KEYS[ $mode ] ?? '' ] ?? '';

			if ( '' === $used_error && Sdk_Delivery::MODE_AXEPTIO_PROXY === $mode && ! $this->is_serving_sdk_v2( $new_value['sdk_proxy_domain'], (string) ( $new_value['client_id'] ?? '' ) ) ) {
				$used_error = sprintf(
					/* translators: %s: domain name. */
					__( '%s does not serve SDK v2 for this project. Check the domain, or choose another SDK delivery option.', 'axeptio-sdk-integration' ),
					esc_html( $new_value['sdk_proxy_domain'] )
				);
			}
		}

		if ( '' !== $used_error && $this->is_settings_form_post() ) {
			add_settings_error(
				'axeptio_settings',
				'xpwp_sdk_v2_rejected',
				__( 'Settings saved, except the SDK v2 settings.', 'axeptio-sdk-integration' ) . ' ' . $used_error
			);
		}

		foreach ( '' !== $used_error ? self::SDK_V2_KEYS : array_keys( $errors ) as $key ) {
			unset( $new_value[ $key ] );
			if ( isset( $old_value[ $key ] ) ) {
				$new_value[ $key ] = $old_value[ $key ];
			}
		}

		return $new_value;
	}

	/**
	 * Normalize a path to one leading slash and no trailing slash.
	 *
	 * @param mixed $path Submitted path.
	 * @return string
	 */
	private function normalize_path( $path ): string {
		return '/' . trim( is_string( $path ) ? $path : '', " \t\r\n/" );
	}

	/**
	 * Explain why a path cannot serve the SDK.
	 *
	 * @param string $path Normalized path.
	 * @return string Message for the merchant, empty when the path is valid.
	 */
	private function get_path_error( string $path ): string {
		if ( ! preg_match( '~^(/[A-Za-z0-9_-]+)+$~D', $path ) ) {
			return __( 'Enter a base path made of letters, digits, hyphens and underscores, for example /manage-consent.', 'axeptio-sdk-integration' );
		}

		if ( in_array( strtolower( explode( '/', $path )[1] ), self::RESERVED_PATHS, true ) ) {
			/* translators: %s: URL path. */
			return sprintf( __( 'WordPress uses the base path %s. Enter another one.', 'axeptio-sdk-integration' ), esc_html( $path ) );
		}

		$posts = get_posts(
			array(
				'name'        => basename( $path ),
				'post_type'   => array( 'page', 'post' ),
				'post_status' => 'publish',
				'numberposts' => -1,
			)
		);
		foreach ( $posts as $post ) {
			if ( 0 === strcasecmp( untrailingslashit( (string) get_permalink( $post ) ), home_url( $path ) ) ) {
				/* translators: %s: URL path. */
				return sprintf( __( 'A published page or post uses the base path %s. Enter another one.', 'axeptio-sdk-integration' ), esc_html( $path ) );
			}
		}

		return '';
	}

	/**
	 * Get the host name out of a domain name or an https URL without a path.
	 *
	 * The last label starts with a letter, which leaves IP addresses out.
	 *
	 * @param mixed $domain Submitted domain.
	 * @return string Lowercase host name, empty when the value is something else.
	 */
	private function normalize_domain( $domain ): string {
		$label   = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
		$pattern = "~^(?:https://)?((?:{$label}\\.)+(?=[a-z]){$label})/?$~iD";

		if ( ! is_string( $domain ) || ! preg_match( $pattern, trim( $domain ), $matches ) ) {
			return '';
		}

		$host = strtolower( $matches[1] );

		return strlen( $host ) > 253 || '.localhost' === substr( $host, -10 ) ? '' : $host;
	}

	/**
	 * Check that a domain publishes the SDK v2 routing of a project.
	 *
	 * @param string $domain    Host name.
	 * @param string $client_id Axeptio project ID.
	 * @return bool
	 */
	private function is_serving_sdk_v2( string $domain, string $client_id ): bool {
		$response = wp_safe_remote_get(
			'https://' . $domain . '/sdk/' . rawurlencode( $client_id ) . '/routing.json',
			array(
				'timeout'     => 5,
				'redirection' => 0,
			)
		);

		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$routing = json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $routing ) && is_int( $routing['revision'] ?? null );
	}

	/**
	 * Determine whether the current request is the settings form submission.
	 *
	 * The sanitizing hook runs for every writer of the option, but only a form
	 * submission has a merchant waiting for an answer.
	 *
	 * @return bool
	 */
	private function is_settings_form_post(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verifies the nonce before this hook runs.
		return isset( $_POST['option_page'] ) && 'xpwp_settings_group' === $_POST['option_page'];
	}

	/**
	 * Method historize_version
	 *
	 * Saves the previous version of the settings when the settings are updated.
	 *
	 * @param mixed $old_value The old version of the settings.
	 * @param mixed $new_value The new version of the settings.
	 * @return void
	 */
	public function historize_version( $old_value, $new_value ) {
		$axeptio_localized_version = Project_Versions::get_localized_versions();

		$datas = array();
		foreach ( $axeptio_localized_version as $option_key ) {
			$datas[ $option_key ] = $old_value[ $option_key ];
		}

		$axeptio_versions                            = get_option( 'axeptio_versions' );
		$axeptio_versions[ $old_value['client_id'] ] = $datas;
		update_option( 'axeptio_versions', $axeptio_versions );
	}
}
