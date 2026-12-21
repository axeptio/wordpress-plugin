<?php
/**
 * SDK Delivery Model
 *
 * Where the website loads the SDK v2 files from.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Models;

defined( 'ABSPATH' ) || exit;

class Sdk_Delivery {

	/**
	 * The plugin serves the SDK from a path of this website.
	 */
	const MODE_PROXY = 'proxy';

	/**
	 * The page loads the SDK from the Axeptio CDN.
	 */
	const MODE_CDN = 'cdn';

	/**
	 * The page loads the SDK from a customer domain served by Axeptio.
	 */
	const MODE_AXEPTIO_PROXY = 'axeptio_proxy';

	const MODES = array( self::MODE_CDN, self::MODE_PROXY, self::MODE_AXEPTIO_PROXY );

	const DEFAULT_MODE = self::MODE_CDN;

	const DEFAULT_BASE_PATH = '/manage-consent';

	/**
	 * Whether the website uses SDK v2.
	 *
	 * @return bool
	 */
	public static function is_v2_enabled(): bool {
		return (bool) Settings::get_option( 'sdk_v2', false );
	}

	/**
	 * Get the delivery mode.
	 *
	 * @return string One of the MODE_* constants.
	 */
	public static function get_mode(): string {
		return (string) Settings::get_option( 'sdk_delivery', self::DEFAULT_MODE );
	}

	/**
	 * Get the path the plugin serves the SDK from, in `proxy` mode.
	 *
	 * @return string Path with a leading slash and no trailing slash.
	 */
	public static function get_base_path(): string {
		return (string) Settings::get_option( 'sdk_proxy_path', self::DEFAULT_BASE_PATH );
	}

	/**
	 * Get the public URL the plugin serves the SDK from, in `proxy` mode.
	 *
	 * Built on the `home` option: translation plugins add a language to `home_url()`.
	 *
	 * @return string URL without a trailing slash, its host in lower case as browsers write it.
	 */
	public static function get_base_url(): string {
		$home = untrailingslashit( (string) get_option( 'home' ) );
		$host = strcspn( $home, '/', strlen( 'https://' ) ) + strlen( 'https://' );

		return strtolower( substr( $home, 0, $host ) ) . substr( $home, $host ) . self::get_base_path();
	}

	/**
	 * Get the domain that serves the SDK, in `axeptio_proxy` mode.
	 *
	 * @return string Host name, empty when none is saved.
	 */
	public static function get_proxy_domain(): string {
		return (string) Settings::get_option( 'sdk_proxy_domain', '' );
	}
}
