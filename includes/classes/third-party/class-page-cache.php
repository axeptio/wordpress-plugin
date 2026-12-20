<?php
/**
 * Page Cache
 *
 * Keeps page caches from serving the extensions a visitor accepted to the visitors
 * who did not.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Third_Party;

defined( 'ABSPATH' ) || exit;

use Axeptio\Plugin\Models\Sdk_Delivery;
use Axeptio\Plugin\Module;

class Page_Cache extends Module {

	/**
	 * Transient that limits the updates of the LiteSpeed rules.
	 */
	const LITESPEED_TRANSIENT = 'axeptio_litespeed_rules';

	/**
	 * Whether the current page is already kept out of the shared copies.
	 *
	 * @var bool
	 */
	private static $is_private = false;

	/**
	 * Module can run within the current context.
	 *
	 * @return bool
	 */
	public function can_register() {
		return Sdk_Delivery::is_v2_enabled();
	}

	/**
	 * Ask the caches for one copy of the pages per set of choices. Wp_Rocket does it
	 * for WP Rocket.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'update_caches' ) );
		add_filter( 'litespeed_vary_cookies', array( $this, 'add_cookie_to_litespeed' ) );
	}

	/**
	 * Write the cookie in the configuration of the caches, when it is missing.
	 *
	 * @return void
	 */
	public function update_caches() {
		// WP Super Cache checks by itself whether it has the cookie.
		do_action( 'wpsc_add_cookie', Wp_Rocket::COOKIE_KEY ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action of WP Super Cache.

		// LiteSpeed Cache reads the filter when it writes its rules. Once a day at most, as it may not be able to.
		if ( defined( 'LITESPEED_ON' ) && ! self::is_used_by_litespeed() && false === get_transient( self::LITESPEED_TRANSIENT ) ) {
			set_transient( self::LITESPEED_TRANSIENT, 1, DAY_IN_SECONDS );
			do_action( 'litespeed_save_conf' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action of LiteSpeed Cache.
		}
	}

	/**
	 * Add the cookie to the ones LiteSpeed Cache names in its rules.
	 *
	 * @param mixed $cookies Cookie names.
	 * @return array
	 */
	public function add_cookie_to_litespeed( $cookies ) {
		$cookies   = (array) $cookies;
		$cookies[] = Wp_Rocket::COOKIE_KEY;

		return array_unique( $cookies );
	}

	/**
	 * Keep the current page, which contains extensions the visitor accepted, out of
	 * the copies that other visitors get.
	 *
	 * @param bool $is_identified Whether the cookie that names the choices is the right one.
	 * @return void
	 */
	public static function keep_private( bool $is_identified ) {
		if ( self::$is_private ) {
			return;
		}
		self::$is_private = true;

		// For the caches outside WordPress.
		if ( ! headers_sent() ) {
			header( 'Cache-Control: private', false );
		}

		if ( ! ( $is_identified && self::has_copy_per_choice() ) && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constant the cache plugins share.
		}
	}

	/**
	 * Whether the active page cache keeps one copy of the pages per set of choices.
	 *
	 * @return bool
	 */
	private static function has_copy_per_choice(): bool {
		return defined( 'WP_ROCKET_VERSION' )
			|| ( defined( 'LITESPEED_ON' ) && self::is_used_by_litespeed() )
			|| in_array( Wp_Rocket::COOKIE_KEY, (array) ( $GLOBALS['wpsc_cookies'] ?? array() ), true );
	}

	/**
	 * Whether the LiteSpeed server uses the cookie. OpenLiteSpeed only reads new rules
	 * when it restarts, so the rules alone do not tell.
	 *
	 * @return bool
	 */
	private static function is_used_by_litespeed(): bool {
		$cookies = isset( $_SERVER['LSCACHE_VARY_COOKIE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['LSCACHE_VARY_COOKIE'] ) ) : '';

		return in_array( Wp_Rocket::COOKIE_KEY, array_map( 'trim', explode( ',', $cookies ) ), true );
	}
}
