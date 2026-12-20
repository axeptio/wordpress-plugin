<?php
/**
 * Blocked Output
 *
 * Runs the callback of an extension that waits for consent, and puts what it prints
 * in the page as text. The frontend script turns the text into HTML after consent.
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Frontend;

defined( 'ABSPATH' ) || exit;

class Blocked_Output {

	/**
	 * Actions whose only effect is to print HTML, where the page can add it later.
	 */
	const HOOKS = array( 'wp_head', 'wp_body_open', 'wp_footer' );

	/**
	 * Globals that hold the scripts and styles WordPress is going to print.
	 */
	const QUEUES = array( 'wp_scripts', 'wp_styles', 'wp_script_modules' );

	/**
	 * Run a callback and print its output as text.
	 *
	 * @param callable          $callback Callback of the extension.
	 * @param array<int, mixed> $args     Its arguments.
	 * @param string            $plugin   Plugin ID.
	 * @return void
	 */
	public static function print_as_text( callable $callback, array $args, string $plugin ) {
		// Without <, > and &, the text cannot end the tag it is in.
		$json = wp_json_encode( self::capture( $callback, $args ), JSON_HEX_TAG | JSON_HEX_AMP );
		if ( false !== $json && '""' !== $json ) {
			printf( '<script type="application/json" data-axeptio-blocked="%s">%s</script>' . "\n", esc_attr( $plugin ), $json ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON without any HTML character.
		}
	}

	/**
	 * Run a callback and return what it prints. The scripts, styles and hooks it adds
	 * are dropped: WordPress would print them in the page before consent.
	 *
	 * @param callable          $callback Callback of the extension.
	 * @param array<int, mixed> $args     Its arguments.
	 * @return string
	 */
	public static function capture( callable $callback, array $args ): string {
		$queues = array();
		foreach ( self::QUEUES as $name ) {
			$queues[ $name ]  = $GLOBALS[ $name ] ?? null;
			$GLOBALS[ $name ] = self::copy_queue( $queues[ $name ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Put back below.
		}
		$hooks = self::get_callbacks();
		$level = ob_get_level();
		$html  = '';

		// Nothing reaches the page, even when the callback flushes or ends the request.
		ob_start(
			function ( string $buffer, int $phase ) use ( &$html ): string {
				if ( ! ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
					$html .= $buffer;
				}
				return '';
			}
		);
		try {
			call_user_func_array( $callback, $args );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_flush();
			}
			foreach ( $queues as $name => $queue ) {
				$GLOBALS[ $name ] = $queue; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Put back.
			}
			self::remove_new_callbacks( $hooks );
		}

		return trim( $html );
	}

	/**
	 * Copy a queue of scripts or styles.
	 *
	 * @param object|null $queue Queue.
	 * @return object|null
	 */
	private static function copy_queue( $queue ) {
		if ( ! is_object( $queue ) ) {
			return null;
		}
		$copy = clone $queue;
		if ( $copy instanceof \WP_Dependencies ) {
			foreach ( $copy->registered as $handle => $dependency ) {
				$copy->registered[ $handle ] = clone $dependency;
			}
		}
		return $copy;
	}

	/**
	 * Get the callbacks of every hook.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private static function get_callbacks(): array {
		return array_map(
			function ( $hook ) {
				return $hook->callbacks;
			},
			$GLOBALS['wp_filter']
		);
	}

	/**
	 * Remove the callbacks added since.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $hooks Callbacks to keep.
	 * @return void
	 */
	private static function remove_new_callbacks( array $hooks ) {
		foreach ( self::get_callbacks() as $name => $priorities ) {
			if ( ( $hooks[ $name ] ?? array() ) === $priorities ) {
				continue;
			}
			foreach ( $priorities as $priority => $callbacks ) {
				foreach ( array_diff_key( $callbacks, $hooks[ $name ][ $priority ] ?? array() ) as $callback ) {
					remove_filter( (string) $name, $callback['function'], $priority );
				}
			}
		}
	}
}
