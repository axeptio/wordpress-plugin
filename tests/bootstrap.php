<?php
/**
 * Test bootstrap.
 *
 * Plugin constants come from tests/constants.php, prepended before the
 * Composer autoloader. What is left to set up here is the class autoloader and
 * stubs for the few WordPress functions the tested classes call.
 *
 * @package Axeptio
 */

require_once __DIR__ . '/constants.php';
require_once XPWP_PATH . 'includes/wpcs-autoload.php';

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Minimal stand-in for the WordPress sanitizer.
	 *
	 * @param mixed $str Raw value.
	 * @return string
	 */
	function sanitize_text_field( $str ) {
		return trim( strip_tags( (string) $str ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Minimal stand-in for the WordPress URL parser.
	 *
	 * @param string $url       URL to parse.
	 * @param int    $component Component to retrieve.
	 * @return mixed
	 */
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	/**
	 * Minimal stand-in for the WordPress path helper.
	 *
	 * @param string $value Path.
	 * @return string
	 */
	function trailingslashit( $value ) {
		return rtrim( $value, '/\\' ) . '/';
	}
}

/*
 * Settings_Reference falls back to the bundled JSON when the remote fetch does
 * not answer 200, so these stubs let the tests resolve types against the copy
 * actually shipped with the plugin.
 */
if ( ! function_exists( 'get_transient' ) ) {
	/**
	 * Stand-in returning an always-cold cache.
	 *
	 * @param string $key Transient key.
	 * @return false
	 */
	function get_transient( $key ) {
		return false;
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	/**
	 * Stand-in returning an unusable response.
	 *
	 * @param string $url  Requested URL.
	 * @param array  $args Request arguments.
	 * @return array
	 */
	function wp_remote_get( $url, $args = array() ) {
		return array();
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * Stand-in for the WordPress error check.
	 *
	 * @param mixed $thing Value to check.
	 * @return false
	 */
	function is_wp_error( $thing ) {
		return false;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	/**
	 * Stand-in returning a non-200 status, forcing the bundled fallback.
	 *
	 * @param array $response Response.
	 * @return int
	 */
	function wp_remote_retrieve_response_code( $response ) {
		return 0;
	}
}

/*
 * Time constants, options and file helpers used by the SDK distribution classes.
 */
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
defined( 'WEEK_IN_SECONDS' ) || define( 'WEEK_IN_SECONDS', 604800 );

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Stand-in reading the options kept in memory.
	 *
	 * @param string $name          Option name.
	 * @param mixed  $default_value Value of a missing option.
	 * @return mixed
	 */
	function get_option( $name, $default_value = false ) {
		return $GLOBALS['xpwp_test_options'][ $name ] ?? $default_value;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * Stand-in keeping the options in memory.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 * @return true
	 */
	function update_option( $name, $value ) {
		$GLOBALS['xpwp_test_options'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	/**
	 * Stand-in for the object cache, which the tests do not have.
	 *
	 * @return true
	 */
	function wp_cache_delete() {
		return true;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	/**
	 * Stand-in keeping nothing, as get_transient() never returns a value.
	 *
	 * @return true
	 */
	function set_transient() {
		return true;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Minimal stand-in for the WordPress JSON encoder.
	 *
	 * @param mixed $value Value.
	 * @param int   $flags Options.
	 * @return string|false
	 */
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	/**
	 * Minimal stand-in for the WordPress recursive mkdir.
	 *
	 * @param string $target Path.
	 * @return bool
	 */
	function wp_mkdir_p( $target ) {
		return is_dir( $target ) || mkdir( $target, 0755, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
	}
}

/*
 * The parts of WordPress that Blocked_Output protects from the callbacks it runs.
 */
if ( ! class_exists( 'WP_Dependencies' ) ) {
	/**
	 * Minimal stand-in for the queue of scripts or styles.
	 */
	class WP_Dependencies { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound
		/**
		 * Registered dependencies.
		 *
		 * @var array
		 */
		public $registered = array();

		/**
		 * Handles to print.
		 *
		 * @var array
		 */
		public $queue = array();
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	/**
	 * Minimal stand-in, for callbacks whose ID is their function name.
	 *
	 * @param string $name     Hook.
	 * @param string $callback Callback.
	 * @param int    $priority Priority.
	 * @return true
	 */
	function remove_filter( $name, $callback, $priority = 10 ) {
		unset( $GLOBALS['wp_filter'][ $name ]->callbacks[ $priority ][ $callback ] );
		return true;
	}
}
