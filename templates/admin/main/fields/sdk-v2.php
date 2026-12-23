<?php defined( 'ABSPATH' ) || exit; ?>
<div>
	<?php \Axeptio\Plugin\get_template_part( 'admin/common/fields/toggle', $data->toggle ); ?>
	<?php if ( '' !== $data->notice ) : ?>
		<p id="xpwp_sdk_v2_notice" class="mt-2 text-sm text-red-600" x-show="sdkV2"><?php echo esc_html( $data->notice ); ?></p>
	<?php endif; ?>
	<fieldset class="mt-4" x-show="sdkV2" x-cloak>
		<legend class="text-sm font-medium leading-6 text-gray-900"><?php esc_html_e( 'SDK delivery', 'axeptio-sdk-integration' ); ?></legend>
		<?php foreach ( $data->modes as $axeptio_mode => $axeptio_mode_options ) : ?>
			<div class="mt-2">
				<label for="xpwp_sdk_delivery_<?php echo esc_attr( $axeptio_mode ); ?>" class="inline-flex items-center gap-1 text-sm text-gray-900">
					<input type="radio" id="xpwp_sdk_delivery_<?php echo esc_attr( $axeptio_mode ); ?>" name="axeptio_settings[sdk_delivery]" value="<?php echo esc_attr( $axeptio_mode ); ?>" x-model="sdkDelivery" <?php checked( $data->mode, $axeptio_mode ); ?>>
					<?php echo esc_html( $axeptio_mode_options['label'] ); ?>
				</label>
				<?php if ( isset( $axeptio_mode_options['input'] ) ) : ?>
					<div class="mt-2 ml-6 max-w-md" x-show="sdkDelivery === '<?php echo esc_attr( $axeptio_mode ); ?>'">
						<?php \Axeptio\Plugin\get_template_part( 'admin/common/fields/text', $axeptio_mode_options['input'] ); ?>
					</div>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
	</fieldset>
</div>
