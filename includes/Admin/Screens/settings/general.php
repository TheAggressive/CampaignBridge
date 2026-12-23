<?php
/**
 * General email settings dashboard.
 *
 * @package CampaignBridge
 */

use CampaignBridge\Admin\Core\Form;
use CampaignBridge\Core\Capabilities;
use CampaignBridge\Core\Storage;

global $screen;

$from_name           = (string) Storage::get_option( 'campaignbridge_from_name', '' );
$from_email          = (string) Storage::get_option( 'campaignbridge_from_email', '' );
$mailchimp_connected = (bool) ( $screen ? $screen->get( 'mailchimp_connected', false ) : false );
$providers_url       = add_query_arg( 'tab', 'providers' );
$integrations        = $screen ? (array) $screen->get( 'integrations', array() ) : array();
$mailchimp_status    = isset( $integrations['mailchimp']['status'] ) ? (string) $integrations['mailchimp']['status'] : __( 'Not configured', 'campaignbridge' );
$mailchimp_last_test = isset( $integrations['mailchimp']['checked_at'] ) && is_string( $integrations['mailchimp']['checked_at'] ) ? $integrations['mailchimp']['checked_at'] : null;

if ( $screen ) {
	$screen->asset_enqueue_script( 'campaignbridge-general-settings', 'dist/scripts/admin/general.asset.php' );
	$screen->localize_script(
		'campaignbridge-general-settings',
		'campaignbridgeGeneralSettings',
		array(
			'unsaved'      => __( 'Unsaved changes', 'campaignbridge' ),
			'saving'       => __( 'Saving…', 'campaignbridge' ),
			'resetConfirm' => __( 'Reset the default sender name and email?', 'campaignbridge' ),
		)
	);
}

$form = Form::make( 'general_settings' )
	->div()
	->success( __( 'General settings saved.', 'campaignbridge' ) )
	->save_to_options( 'campaignbridge_' )
	->text( 'from_name', __( 'From name', 'campaignbridge' ) )->default( $from_name )->required()->description( __( 'Default sender name copied into new email templates.', 'campaignbridge' ) )->autocomplete( 'organization' )->end()
	->email( 'from_email', __( 'From email', 'campaignbridge' ) )->default( $from_email )->required()->validation( 'email', true )->description( __( 'Default sender email copied into new templates. Mailchimp uses this as the reply-to address.', 'campaignbridge' ) )->autocomplete( 'email' )->end()
	->submit( __( 'Save settings', 'campaignbridge' ) );
?>
<div class="campaignbridge-general">
	<div class="campaignbridge-general__main">
		<?php $form->form_start(); ?>
		<section class="cb-admin-card campaignbridge-card campaignbridge-general__defaults" aria-labelledby="campaignbridge-defaults-title">
			<header class="cb-admin-card__header"><span class="dashicons dashicons-email" aria-hidden="true"></span><div><h2 id="campaignbridge-defaults-title"><?php esc_html_e( 'Sender identity', 'campaignbridge' ); ?></h2><p><?php esc_html_e( 'Set the default sender details used by new email templates.', 'campaignbridge' ); ?></p></div></header>
			<div class="campaignbridge-general__field-grid"><?php $form->render_field( 'from_name' ); ?><?php $form->render_field( 'from_email' ); ?></div>
		</section>
		<footer class="campaignbridge-general__save-bar"><span class="campaignbridge-general__save-status" role="status" aria-live="polite"><?php esc_html_e( 'All changes save together.', 'campaignbridge' ); ?></span><?php $form->render_submit(); ?></footer>
		<?php $form->form_end(); ?>
	</div>

	<div class="campaignbridge-general__rail">
		<section class="cb-admin-card campaignbridge-card campaignbridge-general__provider" aria-labelledby="campaignbridge-provider-title">
			<header class="cb-admin-card__header"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span><div><h2 id="campaignbridge-provider-title"><?php esc_html_e( 'Provider status', 'campaignbridge' ); ?></h2><p><?php esc_html_e( 'Manage your email service provider connections.', 'campaignbridge' ); ?></p></div></header>
			<div class="campaignbridge-general__provider-row">
				<span class="campaignbridge-general__provider-mark"><span class="dashicons dashicons-email-alt" aria-hidden="true"></span></span>
				<strong>Mailchimp</strong>
				<span class="cb-admin-badge campaignbridge-badge <?php echo $mailchimp_connected ? 'cb-admin-badge--success is-connected' : ''; ?>"><?php echo $mailchimp_connected ? esc_html__( 'Connected', 'campaignbridge' ) : esc_html__( 'Not connected', 'campaignbridge' ); ?></span>
				<span class="campaignbridge-general__provider-detail"><?php echo $mailchimp_connected && $mailchimp_last_test ? esc_html( sprintf( __( 'Verified · Last checked %s', 'campaignbridge' ), $mailchimp_last_test ) ) : esc_html( $mailchimp_status ); ?></span>
				<?php if ( current_user_can( Capabilities::MANAGE_CONNECTIONS ) ) : ?>
					<a class="button" href="<?php echo esc_url( $providers_url ); ?>"><?php esc_html_e( 'Manage', 'campaignbridge' ); ?></a>
				<?php endif; ?>
			</div>
		</section>
	</div>

	<details class="campaignbridge-general__advanced">
		<summary><?php esc_html_e( 'Advanced settings', 'campaignbridge' ); ?></summary>
		<section class="cb-admin-notice cb-admin-notice--error campaignbridge-general__danger" aria-labelledby="campaignbridge-danger-title"><div><span class="dashicons dashicons-warning" aria-hidden="true"></span><span><strong id="campaignbridge-danger-title"><?php esc_html_e( 'Reset sender defaults', 'campaignbridge' ); ?></strong><small><?php esc_html_e( 'Clear the saved sender defaults for new templates.', 'campaignbridge' ); ?></small></span></div><form method="post" data-reset-settings><?php wp_nonce_field( 'campaignbridge_reset_sender_defaults' ); ?><button class="button button-destructive" type="submit" name="reset_sender_defaults" value="1"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Reset sender defaults', 'campaignbridge' ); ?></button></form></section>
	</details>
</div>
