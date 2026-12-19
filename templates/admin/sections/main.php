<?php defined( 'ABSPATH' ) || exit; ?>
<div class="mt-6 lg:bg-[url('../../img/settings.svg')] bg-[length:50%_auto] bg-no-repeat bg-right-top">
	<form method="post"
			action="options.php"
			class="bg-[rgba(255,255,255,0.4)]  min-h-[500px]"
			x-data='accountIDComponent(
					<?php

					use Axeptio\Plugin\Models\Settings;

					echo esc_attr(
					wp_json_encode(
					array(
						'accountID'               => Settings::get_option( 'client_id', '' ),
						'optionsJson'             => Settings::get_option( 'xpwp_version_options', '', false ),
						'activeSDK'               => (bool) Settings::get_option( 'sdk_active', '0' ),
						'activeGoogleConsentMode' => (bool) Settings::get_option( 'google_consent_mode', '0' ),
						'googleConsentModeParams' => (array) Settings::get_option(
							'google_consent_params',
							array(
								'analytics_storage'  => false,
								'ad_storage'         => false,
								'ad_user_data'       => false,
								'ad_personalization' => false,
							)
						),
						'historizedVersions'      => get_option( 'axeptio_versions', array() ),
						'selectedOption'          => \Axeptio\Plugin\Models\Project_Versions::selected_versions(),
						'sendDatas'               => (bool) Settings::get_option( 'disable_send_datas', '0' ),
						'proxySdk'                => (bool) Settings::get_option( 'proxy_sdk', '0' ),
						'sdkV2'                   => \Axeptio\Plugin\Models\Sdk_Delivery::is_v2_enabled(),
						'sdkDelivery'             => \Axeptio\Plugin\Models\Sdk_Delivery::get_mode(),
					)
					)
					);
					?>
					)'
	>
		<?php echo \Axeptio\Plugin\get_main_admin_tabs(); // PHPCS:Ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<div>
			<?php
			settings_fields( 'xpwp_settings_group' );
			do_settings_sections( 'axeptio-wordpress-plugin' );
			?>
			<div class="flex items-center gap-3 py-4">
				<?php submit_button( null, 'primary', 'submit', false ); ?>
				<span x-show="isDirty" x-cloak class="inline-flex items-center gap-2 text-sm font-medium text-amber-700">
					<span class="size-2 shrink-0 rounded-full bg-amber-500" aria-hidden="true"></span>
					<?php esc_html_e( 'Unsaved changes', 'axeptio-sdk-integration' ); ?>
				</span>
			</div>
		</div>
	</form>
</div>
