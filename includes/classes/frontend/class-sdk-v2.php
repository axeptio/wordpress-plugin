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
use Axeptio\Plugin\Models\I18n;
use Axeptio\Plugin\Models\Project_Versions;
use Axeptio\Plugin\Module;

class Sdk_V2 extends Module {

	/**
	 * Attributes that keep cache and optimization plugins from delaying, combining
	 * or inlining the script.
	 */
	const ATTRIBUTES = array(
		'id'                      => 'axeptio-sdk-v2',
		'data-cfasync'            => 'false', // Cloudflare Rocket Loader.
		'data-no-optimize'        => '1',     // LiteSpeed Cache.
		'data-no-defer'           => '1',     // LiteSpeed Cache.
		'data-no-minify'          => '1',     // WP Rocket.
		'data-noptimize'          => '1',     // Autoptimize.
		'data-pagespeed-no-defer' => true,    // PageSpeed module.
		'nowprocket'              => true,    // WP Rocket.
	);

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

		$attributes = array( 'src' => Delivery::get_bootstrap_url( $query ) ) + self::ATTRIBUTES;
		if ( function_exists( 'wp_print_script_tag' ) ) {
			wp_print_script_tag( $attributes );
			return;
		}

		// WordPress 5.6.
		$html = '';
		foreach ( $attributes as $name => $value ) {
			$html .= ' ' . $name . ( true === $value ? '' : '="' . esc_attr( $value ) . '"' );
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
