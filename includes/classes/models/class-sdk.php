<?php
/**
 * Plugins Model
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Models;

class Sdk {
	/**
	 * Check if SDK is active.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return (bool) Settings::get_option( 'sdk_active', false );
	}

	/**
	 * Whether the SDK is active and linked to an Axeptio project, so that the
	 * widget can actually collect consent.
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		return self::is_active() && '' !== (string) Settings::get_option( 'client_id', '' );
	}
}
