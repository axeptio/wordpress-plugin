<?php
/**
 * Vendors Model
 *
 * The extensions and the WP Consent API categories that the consent banner lists.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Models;

defined( 'ABSPATH' ) || exit;

class Vendors {

	/**
	 * Get the extensions that wait for consent, as SDK v1 reads them.
	 *
	 * @return array<string, array<string, mixed>> Vendors by plugin ID.
	 */
	public static function get_extensions(): array {
		$cookies_version = self::get_configuration_id();
		$vendors         = array();

		foreach ( Plugins::all( $cookies_version ) as $plugin_id => $plugin_configuration ) {
			$configuration = 'all' !== $cookies_version && isset( $plugin_configuration['Metas']['Merged'] ) ? $plugin_configuration['Metas']['Merged'] : $plugin_configuration['Metas'];
			$consent_api   = $plugin_configuration['WPConsentAPI'] ?? null;

			if ( empty( $configuration['enabled'] ) || true === ( $consent_api['is_compliant'] ?? false ) ) {
				continue;
			}

			$vendors[ $plugin_id ] = array(
				'name'             => "wp_{$configuration['plugin']}",
				'title'            => isset( $configuration['vendor_title'] ) && '' !== $configuration['vendor_title'] ? $configuration['vendor_title'] : $plugin_configuration['Name'],
				'shortDescription' => isset( $configuration['vendor_shortDescription'] ) && '' !== $configuration['vendor_shortDescription'] ? wp_strip_all_tags( $configuration['vendor_shortDescription'] ) : $plugin_configuration['Description'],
				'longDescription'  => wp_strip_all_tags( $configuration['vendor_longDescription'] ?? '' ),
				'policyUrl'        => isset( $configuration['vendor_policyUrl'] ) && '' !== $configuration['vendor_policyUrl'] ? $configuration['vendor_policyUrl'] : $plugin_configuration['PluginURI'],
				'domain'           => $configuration['vendor_domain'] ?? '',
				'image'            => '' === $configuration['vendor_image'] && isset( $configuration['Merged']['vendor_image'] ) ? $configuration['Merged']['vendor_image'] : $configuration['vendor_image'],
				'type'             => 'wordpress plugin',
				'step'             => Purposes::get_v1_step( $configuration['cookie_widget_step'] ?? 'wordpress' ),
				'WPConsentAPI'     => $consent_api,
			);
		}

		return $vendors;
	}

	/**
	 * Get the vendors to add to the banner of SDK v2, as its configurations describe them.
	 *
	 * @return array<int, array<string, string>> Vendors with their purpose.
	 */
	public static function get_for_v2(): array {
		$vendors = array();

		if ( WP_Consent_API_Settings::is_active() ) {
			foreach ( WP_Consent_API_Settings::get_category_vendors() as $vendor ) {
				$vendors[] = self::to_v2( $vendor, Purposes::CATEGORIES[ $vendor['wpConsentCategory'] ] ?? '' );
			}
		}

		$plugins = Plugins::all( self::get_configuration_id() );
		foreach ( self::get_extensions() as $plugin_id => $vendor ) {
			$vendors[] = self::to_v2( $vendor, Purposes::get( (string) $plugin_id, $plugins[ $plugin_id ]['Metas'] ) );
		}

		return $vendors;
	}

	/**
	 * Get the configuration the extensions are set up for.
	 *
	 * @return string
	 */
	private static function get_configuration_id(): string {
		$cookies_version = Settings::get_option( 'version', false );

		return '' === $cookies_version ? 'all' : (string) $cookies_version;
	}

	/**
	 * Describe a vendor to SDK v2.
	 *
	 * @param array<string, mixed> $vendor  Vendor, as SDK v1 reads it.
	 * @param string               $purpose Purpose, empty when there is none.
	 * @return array<string, string>
	 */
	private static function to_v2( array $vendor, string $purpose ): array {
		return array_filter(
			array(
				'id'                => (string) $vendor['name'],
				'name'              => (string) $vendor['name'],
				'title'             => wp_strip_all_tags( (string) $vendor['title'] ),
				'shortDescription'  => wp_strip_all_tags( (string) $vendor['shortDescription'] ),
				'longDescription'   => (string) $vendor['longDescription'],
				'policyUrl'         => (string) $vendor['policyUrl'],
				'domain'            => (string) $vendor['domain'],
				'image'             => (string) $vendor['image'],
				'purpose'           => $purpose,
				'wpConsentCategory' => (string) ( $vendor['wpConsentCategory'] ?? '' ),
			),
			'strlen'
		);
	}
}
