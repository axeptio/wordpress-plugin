<?php
/**
 * Plugins Model
 *
 * @package Axeptio
 */

namespace Axeptio\Plugin\Models;

class Sdk {

	const SITE_EDITORS_OPTION = 'exclude_site_editors';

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

	/**
	 * Whether the merchant chose not to load the SDK for site editors.
	 *
	 * @return bool
	 */
	public static function is_site_editor_exclusion_enabled(): bool {
		return (bool) Settings::get_option( self::SITE_EDITORS_OPTION, false );
	}
}
