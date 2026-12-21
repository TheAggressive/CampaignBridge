<?php
/**
 * Manager-only audience permission form.
 *
 * @package CampaignBridge
 */

use CampaignBridge\Admin\Core\Form;
use CampaignBridge\Services\Campaign\Audience_Consent_Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$campaignbridge_consent      = new Audience_Consent_Policy();
$campaignbridge_consent_form = Form::make( 'audience_consent', array( 'data_source' => 'custom' ) )
	->div()
	->on(
		'load_data',
		static fn (): array => array(
			'consent_audiences' => implode( "\n", $campaignbridge_consent->current( 'mailchimp' ) ),
			'consent_confirmed' => false,
			'consent_token'     => $campaignbridge_consent->confirmation_token( 'mailchimp' ),
		)
	)
	->on(
		'before_validate',
		static function ( array $data ): array {
			if ( ! is_string( $data['consent_token'] ?? null ) || ! is_string( $data['consent_audiences'] ?? null ) ) {
				throw new \RuntimeException( __( 'Reload the audience permission form and try again.', 'campaignbridge' ) );
			}
			return $data;
		}
	)
	->textarea( 'consent_audiences', __( 'Mailchimp audience references', 'campaignbridge' ) )
		->rows( 4 )
		->description( __( 'Enter one exact audience ID per line, as shown in Mailchimp. Clear the list to revoke all declarations.', 'campaignbridge' ) )
		->end()
	->switch( 'consent_confirmed', __( 'I confirm these audiences have permission to receive our marketing emails', 'campaignbridge' ) )
		->description( __( 'Maintain subscriber permission, unsubscribes, and suppression records in Mailchimp. Confirm again after changing the provider credential.', 'campaignbridge' ) )
		->end()
	->hidden( 'consent_token', $campaignbridge_consent->confirmation_token( 'mailchimp' ) )
		->end()
	->save_to_custom(
		static fn ( array $data ): bool => $campaignbridge_consent->save(
			'mailchimp',
			(string) ( $data['consent_audiences'] ?? '' ),
			in_array( $data['consent_confirmed'] ?? false, array( true, 1, '1' ), true ),
			(string) ( $data['consent_token'] ?? '' )
		)
	)
	->success( __( 'Audience permission policy saved.', 'campaignbridge' ) )
	->error( __( 'Could not save audience permission. Verify the connection, enter valid audience IDs, and confirm permission. Reload the page if the connection changed.', 'campaignbridge' ) )
	->submit( __( 'Save audience permission', 'campaignbridge' ) );
?>
	<?php $campaignbridge_consent_form->form_start(); ?>
	<section class="cb-admin-card campaignbridge-card" aria-labelledby="campaignbridge-policy-consent-title">
		<header class="cb-admin-card__header"><span class="dashicons dashicons-shield" aria-hidden="true"></span><div><h2 id="campaignbridge-policy-consent-title"><?php esc_html_e( 'Audience permission', 'campaignbridge' ); ?></h2><p><?php esc_html_e( 'Provider approval and new delivery require a manager declaration for the exact audience on the current connection.', 'campaignbridge' ); ?></p></div></header>
		<?php $campaignbridge_consent_form->render_field( 'consent_audiences' ); ?>
		<?php $campaignbridge_consent_form->render_field( 'consent_confirmed' ); ?>
		<?php $campaignbridge_consent_form->render_field( 'consent_token' ); ?>
	</section>
	<?php $campaignbridge_consent_form->render_submit(); ?>
	<?php $campaignbridge_consent_form->form_end(); ?>
