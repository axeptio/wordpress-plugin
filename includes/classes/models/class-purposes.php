<?php
/**
 * Purposes Model
 *
 * What the extensions use cookies for. With SDK v2 the consent banner has one step
 * per purpose, and lists each extension in the step of its purpose.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Models;

defined( 'ABSPATH' ) || exit;

class Purposes {

	/**
	 * Start of the `cookie_widget_step` values that hold a purpose chosen by the
	 * merchant. Any other value is a step name of SDK v1.
	 */
	const PREFIX = 'purpose:';

	/**
	 * Purposes of the extensions Axeptio knows.
	 */
	const EXTENSIONS = array(
		'contact-form-7'                        => 'experience',
		'disqus-comment-system'                 => 'social_networks',
		'facebook-conversion-pixel'             => 'targeted_ads',
		'ga-google-analytics'                   => 'analytics',
		'google-analytics-dashboard-for-wp'     => 'analytics',
		'google-analytics-for-wordpress'        => 'analytics',
		'jetpack'                               => 'analytics',
		'leadin'                                => 'crm',
		'mailchimp-for-wp'                      => 'email',
		'matomo'                                => 'analytics',
		'nextend-facebook-connect'              => 'social_networks',
		'onesignal-free-web-push-notifications' => 'marketing',
		'wp-analytify'                          => 'analytics',
		'wp-google-maps'                        => 'experience',
		'youtube-embed-plus'                    => 'experience',
	);

	/**
	 * Purposes of the WP Consent API categories.
	 */
	const CATEGORIES = array(
		'functional'           => 'experience',
		'preferences'          => 'experience',
		'statistics'           => 'analytics',
		'statistics-anonymous' => 'analytics',
		'marketing'            => 'targeted_ads',
	);

	/**
	 * Get the purposes, keyed by the names the steps of the Axeptio banners use.
	 *
	 * @return array<string, string> Labels.
	 */
	public static function all(): array {
		return array(
			'analytics'       => __( 'Analytics', 'axeptio-sdk-integration' ),
			'targeted_ads'    => __( 'Targeted advertising', 'axeptio-sdk-integration' ),
			'marketing'       => __( 'Marketing', 'axeptio-sdk-integration' ),
			'experience'      => __( 'User experience', 'axeptio-sdk-integration' ),
			'social_networks' => __( 'Social networks', 'axeptio-sdk-integration' ),
			'chat'            => __( 'Chat', 'axeptio-sdk-integration' ),
			'email'           => __( 'Email', 'axeptio-sdk-integration' ),
			'crm'             => __( 'Customer relationship (CRM)', 'axeptio-sdk-integration' ),
			'monitoring'      => __( 'Monitoring', 'axeptio-sdk-integration' ),
			'testing'         => __( 'Testing', 'axeptio-sdk-integration' ),
			'other'           => __( 'Other', 'axeptio-sdk-integration' ),
		);
	}

	/**
	 * Get the purpose of an extension.
	 *
	 * @param string               $plugin Plugin ID.
	 * @param array<string, mixed> $metas  Settings of the extension for one configuration.
	 * @return string Empty when nobody chose one.
	 */
	public static function get( string $plugin, array $metas ): string {
		$purpose = self::get_choice( $metas );

		return '' !== $purpose ? $purpose : self::get_automatic( $plugin, $metas );
	}

	/**
	 * Get the purpose of an extension when the merchant chose none for the configuration.
	 *
	 * @param string               $plugin Plugin ID.
	 * @param array<string, mixed> $metas  Settings of the extension for one configuration.
	 * @return string Empty when there is none.
	 */
	public static function get_automatic( string $plugin, array $metas ): string {
		$parent  = isset( $metas['Parent'] ) && is_array( $metas['Parent'] ) ? $metas['Parent'] : array();
		$purpose = self::get_choice( $parent );

		return '' !== $purpose ? $purpose : ( self::EXTENSIONS[ $plugin ] ?? '' );
	}

	/**
	 * Get the step name for SDK v1, which does not use the purposes.
	 *
	 * @param mixed $step Value of `cookie_widget_step`.
	 * @return mixed
	 */
	public static function get_v1_step( $step ) {
		return is_string( $step ) && 0 === strpos( $step, self::PREFIX ) ? 'wordpress' : $step; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Step name.
	}

	/**
	 * Get the purpose the merchant chose.
	 *
	 * @param array<string, mixed> $metas Settings of the extension.
	 * @return string Empty when there is none.
	 */
	private static function get_choice( array $metas ): string {
		$step = $metas['cookie_widget_step'] ?? '';
		if ( ! is_string( $step ) || 0 !== strpos( $step, self::PREFIX ) ) {
			return '';
		}
		$purpose = substr( $step, strlen( self::PREFIX ) );

		return array_key_exists( $purpose, self::all() ) ? $purpose : '';
	}
}
