<?php
namespace Axeptio\Plugin\Frontend;

defined( 'ABSPATH' ) || exit;

use Axeptio\Plugin\Models\Sdk;
use Axeptio\Plugin\Models\WP_Consent_API_Settings;
use Axeptio\Plugin\Module;

/**
 * Keeps the SDK away from site editors when the merchant asks for it.
 *
 * Without the SDK, an editor can no longer withdraw a consent given before,
 * so every consent is treated as refused for them.
 */
class Site_Editor_Exclusion extends Module {

	/**
	 * Users who can write content: contributors, authors, editors and administrators,
	 * but not the customers logged into their account.
	 */
	const SITE_EDITOR_CAPABILITY = 'edit_posts';

	/**
	 * Module can run when the SDK collects consent and the merchant enabled the exclusion.
	 *
	 * @return bool
	 */
	public function can_register(): bool {
		return Sdk::is_configured() && Sdk::is_site_editor_exclusion_enabled();
	}

	/**
	 * Register the SDK skip and the consent refusals.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'axeptio/skip_sdk_loading', array( $this, 'skip_for_site_editors' ) );
		add_filter( 'axeptio/refuse_all_consents', array( $this, 'skip_for_site_editors' ) );
		add_filter( 'wp_has_consent', array( $this, 'deny_consent_to_site_editors' ) );
		// Runs after WP Consent API registers its script, at PHP_INT_MAX - 100.
		add_action( 'wp_enqueue_scripts', array( $this, 'deny_browser_consent_to_site_editors' ), PHP_INT_MAX );
	}

	/**
	 * Turn the SDK and the consents off for site editors.
	 *
	 * @param bool $already_skipped Whether a previous callback already turned them off.
	 * @return bool
	 */
	public function skip_for_site_editors( $already_skipped ): bool {
		return $already_skipped || $this->is_site_editor();
	}

	/**
	 * Refuse every WP Consent API category to site editors, server side.
	 *
	 * @param bool $has_consent Whether the visitor consented to the category.
	 * @return bool
	 */
	public function deny_consent_to_site_editors( $has_consent ): bool {
		return $has_consent && ! $this->is_site_editor();
	}

	/**
	 * Overwrite the WP Consent API cookies of site editors with a refusal, as the
	 * browser side reads the cookies and no server filter reaches it.
	 *
	 * @return void
	 */
	public function deny_browser_consent_to_site_editors(): void {
		if ( ! $this->should_deny_browser_consent() ) {
			return;
		}

		$categories = wp_json_encode( WP_Consent_API_Settings::get_consent_categories() );

		wp_add_inline_script(
			WP_Consent_API_Settings::SCRIPT_HANDLE,
			"if ( typeof window.wp_set_consent === 'function' ) { {$categories}.forEach( function ( category ) { window.wp_set_consent( category, 'deny' ); } ); }"
		);
	}

	/**
	 * Whether the current user is a site editor and WP Consent API runs on the page.
	 *
	 * @return bool
	 */
	private function should_deny_browser_consent(): bool {
		return $this->is_site_editor() && wp_script_is( WP_Consent_API_Settings::SCRIPT_HANDLE, 'enqueued' );
	}

	/**
	 * Whether the current user can write content on the site.
	 *
	 * @return bool
	 */
	private function is_site_editor(): bool {
		return current_user_can( self::SITE_EDITOR_CAPABILITY );
	}
}
