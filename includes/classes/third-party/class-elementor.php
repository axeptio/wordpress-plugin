<?php
namespace Axeptio\Plugin\Third_Party;

defined( 'ABSPATH' ) || exit;

use Axeptio\Plugin\Module;

class Elementor extends Module {

	/**
	 * Module can run when Elementor is active.
	 *
	 * @return bool
	 */
	public function can_register(): bool {
		return did_action( 'elementor/loaded' ) > 0;
	}

	/**
	 * Hook into the SDK skip filter.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'axeptio/skip_sdk_loading', array( $this, 'skip_sdk_in_preview' ) );
	}

	/**
	 * Skip the SDK inside the Elementor editor preview, which is not a real visit.
	 *
	 * @param bool $skip_sdk_loading Whether a previous callback already skips the SDK.
	 * @return bool
	 */
	public function skip_sdk_in_preview( $skip_sdk_loading ): bool {
		return $skip_sdk_loading || $this->is_elementor_preview();
	}

	/**
	 * Whether the current request renders the Elementor editor preview.
	 *
	 * @return bool
	 */
	private function is_elementor_preview(): bool {
		return \Elementor\Plugin::$instance->preview->is_preview_mode();
	}
}
