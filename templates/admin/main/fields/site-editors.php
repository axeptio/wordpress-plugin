<?php defined( 'ABSPATH' ) || exit; ?>
<div class="flex flex-col gap-3">
	<?php
	\Axeptio\Plugin\get_template_part(
		'admin/common/fields/toggle',
		array(
			'id'           => 'xpwp_exclude_site_editors',
			'name'         => 'axeptio_settings[' . \Axeptio\Plugin\Models\Sdk::SITE_EDITORS_OPTION . ']',
			'alpine_state' => 'excludeSiteEditors',
			'checked'      => \Axeptio\Plugin\Models\Sdk::is_site_editor_exclusion_enabled(),
			'label'        => __( 'Do not load Axeptio for site editors', 'axeptio-sdk-integration' ),
			'description'  => __( 'Logged-in contributors, authors, editors and administrators. Their consent is treated as refused.', 'axeptio-sdk-integration' ),
		)
	);
	?>
	<div x-show="excludeSiteEditors" x-cloak class="flex gap-3 border-l-4 border-yellow-400 bg-yellow-50 p-4" role="note">
		<img src="<?php echo esc_url( \Axeptio\Plugin\get_img( 'warning.svg' ) ); ?>" class="size-5 shrink-0" alt="">
		<p class="text-sm text-yellow-700">
			<?php esc_html_e( 'To stay compliant, make sure no other script tracks these users, for example one added in your theme or Google Tag Manager.', 'axeptio-sdk-integration' ); ?>
		</p>
	</div>
</div>
