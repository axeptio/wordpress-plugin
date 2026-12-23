<?php
/**
 * Runs callbacks of other plugins the way Hook_Modifier does, and checks that nothing
 * reaches the page before consent.
 *
 * @package Axeptio
 */

use Axeptio\Plugin\Frontend\Blocked_Output;

beforeEach(
	function () {
		$GLOBALS['wp_filter']  = array();
		$GLOBALS['wp_scripts'] = new WP_Dependencies();
	}
);

/**
 * Get what reaches the page and what is kept for later.
 *
 * @param callable $callback Callback of another plugin.
 * @return string[]
 */
function xpwp_capture( callable $callback ): array {
	ob_start();
	$kept = Blocked_Output::capture( $callback, array() );
	return array( ob_get_clean(), $kept );
}

it(
	'keeps the output, however the callback buffers it',
	function ( array $steps, string $expected ) {
		$level = ob_get_level();
		$sent  = xpwp_capture(
			function () use ( $steps ) {
				foreach ( $steps as $step ) {
					function_exists( $step ) ? $step() : print( $step );
				}
			}
		);
		expect( $sent )->toBe( array( '', $expected ) );
		expect( ob_get_level() )->toBe( $level );
	}
)->with(
	array(
		'plain'          => array( array( '<b>a</b>' ), '<b>a</b>' ),
		'flushed'        => array( array( '<a>', 'ob_flush', '<b>' ), '<a><b>' ),
		'erased'         => array( array( '<a>', 'ob_clean', '<b>' ), '<b>' ),
		'left open'      => array( array( '<a>', 'ob_start', '<b>' ), '<a><b>' ),
		'closed too far' => array( array( '<a>', 'ob_end_flush' ), '<a>' ),
	)
);

it(
	'drops the scripts and hooks the callback adds',
	function () {
		$GLOBALS['wp_scripts']->registered['jquery'] = (object) array( 'extra' => array() );
		xpwp_capture(
			function () {
				$GLOBALS['wp_scripts']->queue[]                       = 'tracker';
				$GLOBALS['wp_scripts']->registered['jquery']->extra[] = 'track()';
				$GLOBALS['wp_filter']['wp_footer']                    = (object) array( 'callbacks' => array( 10 => array( 'track' => array( 'function' => 'track' ) ) ) );
			}
		);

		expect( $GLOBALS['wp_scripts']->queue )->toBe( array() );
		expect( $GLOBALS['wp_scripts']->registered['jquery']->extra )->toBe( array() );
		expect( $GLOBALS['wp_filter']['wp_footer']->callbacks[10] )->toBe( array() );
	}
);

it(
	'restores the page when the callback fails',
	function () {
		$scripts = $GLOBALS['wp_scripts'];
		$level   = ob_get_level();
		ob_start();
		try {
			Blocked_Output::capture(
				function () {
					echo 'a';
					throw new RuntimeException();
				},
				array()
			);
		} catch ( RuntimeException $exception ) {
			expect( ob_get_clean() )->toBe( '' );
		}
		expect( ob_get_level() )->toBe( $level );
		expect( $GLOBALS['wp_scripts'] )->toBe( $scripts );
	}
);

it(
	'prints text that cannot end its own tag',
	function () {
		// GtmEventsTest declares it too, when both files run.
		if ( ! function_exists( 'esc_attr' ) ) {
			function esc_attr( $text ) { // phpcs:ignore Universal.NamingConventions, Squiz.Commenting.FunctionComment
				return $text;
			}
		}
		$html = '<script>a && b</script><!-- </SCRIPT> -->é';
		ob_start();
		Blocked_Output::print_as_text(
			function () use ( $html ) {
				echo $html;
			},
			array(),
			'demo'
		);
		preg_match( '~^<script type="application/json" data-axeptio-blocked="demo">([^<>&]*)</script>$~D', trim( ob_get_clean() ), $matches );
		expect( json_decode( $matches[1] ) )->toBe( $html );
	}
);
