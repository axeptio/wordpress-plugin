<?php
/**
 * SDK v2
 *
 * Puts the SDK v2 on the pages in place of v1.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Frontend;

defined( 'ABSPATH' ) || exit;

use Axeptio\Plugin\Distribution\Delivery;
use Axeptio\Plugin\Models\Axeptio_Steps;
use Axeptio\Plugin\Models\I18n;
use Axeptio\Plugin\Models\Project_Versions;
use Axeptio\Plugin\Models\Settings;
use Axeptio\Plugin\Models\Vendors;
use Axeptio\Plugin\Module;
use Axeptio\Plugin\Third_Party\Wp_Rocket;
use function Axeptio\Plugin\script_url;

class Sdk_V2 extends Module {

	/**
	 * Attributes that keep cache and optimization plugins from delaying, combining
	 * or inlining the script.
	 */
	const ATTRIBUTES = array(
		'data-cfasync'            => 'false', // Cloudflare Rocket Loader.
		'data-no-optimize'        => '1',     // LiteSpeed Cache.
		'data-no-defer'           => '1',     // LiteSpeed Cache.
		'data-no-minify'          => '1',     // WP Rocket.
		'data-noptimize'          => '1',     // Autoptimize.
		'data-pagespeed-no-defer' => true,    // PageSpeed module.
		'nowprocket'              => true,    // WP Rocket.
	);

	/**
	 * Start of the name of the cookie that lists the accepted vendors of this
	 * plugin. The ID of the website follows, as the websites of a network share
	 * their cookies.
	 */
	const COOKIE_PREFIX = 'axeptio_wp_vendors_';

	/**
	 * Module can run within the current context.
	 *
	 * @return bool
	 */
	public function can_register() {
		return Delivery::is_on_page();
	}

	/**
	 * Register the script and the consent type.
	 *
	 * @return void
	 */
	public function register() {
		// Only the Google Consent Mode defaults of this plugin come before, when they are needed.
		add_action( 'wp_head', array( $this, 'print_vendors_script' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( $this, 'print_script' ), PHP_INT_MIN + 1 );

		add_filter( 'wp_get_consent_type', array( $this, 'get_consent_type' ) );
		// After WP Consent API registers its script.
		add_action( 'wp_enqueue_scripts', array( $this, 'set_consent_type' ), PHP_INT_MAX );
	}

	/**
	 * Print the bootstrap script. It runs before the next tag of the page.
	 *
	 * @return void
	 */
	public function print_script() {
		$query = array();

		$language = substr( str_replace( '_', '-', I18n::get_current_language() ), 0, 32 );
		if ( '' !== $language ) {
			$query['axlang'] = $language;
		}
		$version = Project_Versions::get_current_lang_version();
		if ( '' !== $version && 'all' !== $version ) {
			$query['axv'] = $version;
		}

		$this->print_script_tag(
			array(
				'src' => Delivery::get_bootstrap_url( $query ),
				'id'  => 'axeptio-sdk-v2',
			)
		);
	}

	/**
	 * Print the script that adds the vendors of this website to the banner and applies
	 * the choices. It runs before the SDK reads its vendors.
	 *
	 * @return void
	 */
	public function print_vendors_script() {
		$vendors = Vendors::get_for_v2();
		if ( ! $vendors ) {
			return;
		}

		$step = Axeptio_Steps::all()[0];
		$data = array(
			'cookie'  => self::get_cookie_name(),
			'vendors' => $vendors,
			'step'    => array(
				'title'        => $step['title'],
				'subtitle'     => $step['subTitle'],
				'message'      => $step['message'],
				'image'        => (string) Settings::get_option( 'widget_image', '' ),
				'disablePaint' => '1' === Settings::get_option( 'widget_disable_paint', '' ),
			),
		);

		$this->print_script_tag(
			array(
				'src'          => add_query_arg( 'ver', XPWP_VERSION, script_url( 'frontend/axeptio-v2', 'frontend' ) ),
				// Without &, WordPress does not take a part of a text for an HTML entity.
				'data-axeptio' => (string) wp_json_encode( $data, JSON_HEX_AMP ),
			)
		);
	}

	/**
	 * Whether the visitor accepted a vendor of this plugin.
	 *
	 * @param string $vendor Vendor ID.
	 * @return bool
	 */
	public static function is_accepted( string $vendor ): bool {
		return in_array( $vendor, explode( ',', self::get_cookie( self::get_cookie_name() ) ), true );
	}

	/**
	 * Whether the cookie that page caches read names the accepted vendors. The
	 * frontend script writes both.
	 *
	 * @return bool
	 */
	public static function is_identified(): bool {
		return hash( 'sha256', self::get_cookie( self::get_cookie_name() ) ) === self::get_cookie( Wp_Rocket::COOKIE_KEY );
	}

	/**
	 * Get the value of a cookie.
	 *
	 * @param string $name Cookie name.
	 * @return string Empty when there is none.
	 */
	private static function get_cookie( string $name ): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared with known values.
		$cookie = wp_unslash( $_COOKIE[ $name ] ?? '' );

		return is_string( $cookie ) ? $cookie : '';
	}

	/**
	 * Get the name of the cookie that lists the accepted vendors.
	 *
	 * @return string
	 */
	private static function get_cookie_name(): string {
		return self::COOKIE_PREFIX . get_current_blog_id();
	}

	/**
	 * Print the tag of a script that must run before the next tag of the page.
	 *
	 * @param array<string, string|bool> $attributes Attributes.
	 * @return void
	 */
	private function print_script_tag( array $attributes ) {
		$attributes += self::ATTRIBUTES;
		if ( function_exists( 'wp_print_script_tag' ) ) {
			wp_print_script_tag( $attributes );
			return;
		}

		// WordPress 5.6.
		$html = '';
		foreach ( $attributes as $name => $value ) {
			$html .= ' ' . $name . ( true === $value ? '' : '="' . esc_attr( (string) $value ) . '"' );
		}
		echo "<script{$html}></script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Escaped above. An enqueued script cannot be the first tag.
	}

	/**
	 * Tell WP Consent API that nothing is allowed before a choice. Without a
	 * consent type it allows everything.
	 *
	 * @return string
	 */
	public function get_consent_type() {
		return 'optin';
	}

	/**
	 * Tell the scripts that use WP Consent API the same.
	 *
	 * @return void
	 */
	public function set_consent_type() {
		wp_add_inline_script( 'wp-consent-api', "window.wp_consent_type='optin';document.dispatchEvent(new CustomEvent('wp_consent_type_defined'));" );
	}
}
