<?php
/**
 * Status Screen.
 *
 * Displays system status and information.
 * Controller auto-discovered: Status_Controller (if exists).
 *
 * @package CampaignBridge\Admin\Screens
 */

// Get data from controller.
global $screen;
if ( ! isset( $screen ) ) {
	$screen = null; // Fallback for PHPStan.
}
$system_info = $screen ? $screen->get( 'system_info', array() ) : array();
$plugin_info = $screen ? $screen->get( 'plugin_info', array() ) : array();
$encryption  = $screen ? $screen->get( 'encryption', array() ) : array();
$health      = $screen ? $screen->get( 'health', array() ) : array();

$campaignbridge_yes_no          = static fn ( $value ): string => true === $value ? __( 'Yes', 'campaignbridge' ) : __( 'No', 'campaignbridge' );
$campaignbridge_state_names     = array(
	'draft'            => __( 'Draft', 'campaignbridge' ),
	'ready_for_review' => __( 'Ready for review', 'campaignbridge' ),
	'approved'         => __( 'Approved', 'campaignbridge' ),
	'provider_draft'   => __( 'In provider', 'campaignbridge' ),
	'scheduled'        => __( 'Scheduled', 'campaignbridge' ),
	'sending'          => __( 'Sending', 'campaignbridge' ),
	'sent'             => __( 'Sent', 'campaignbridge' ),
	'failed'           => __( 'Failed', 'campaignbridge' ),
	'cancelled'        => __( 'Cancelled', 'campaignbridge' ),
	'unknown'          => __( 'Needs reconciliation', 'campaignbridge' ),
	'archived'         => __( 'Archived', 'campaignbridge' ),
);
$campaignbridge_jobs            = is_array( $health['jobs'] ?? null ) ? $health['jobs'] : array();
$campaignbridge_job_counts      = is_array( $campaignbridge_jobs['counts'] ?? null ) ? $campaignbridge_jobs['counts'] : array();
$campaignbridge_verified_at     = is_string( $health['last_verified_at'] ?? null ) ? strtotime( $health['last_verified_at'] ) : false;
$campaignbridge_campaign_total  = (int) ( $health['campaign_total'] ?? 0 );
$campaignbridge_campaign_states = is_array( $health['campaign_states'] ?? null ) ? $health['campaign_states'] : array();
$campaignbridge_waiting         = (int) ( $campaignbridge_job_counts['queued'] ?? 0 ) + (int) ( $campaignbridge_job_counts['claimed'] ?? 0 );
$campaignbridge_stopped         = (int) ( $campaignbridge_job_counts['failed'] ?? 0 ) + (int) ( $campaignbridge_job_counts['dead'] ?? 0 );
$campaignbridge_overdue         = (int) ( $campaignbridge_jobs['overdue'] ?? 0 ) + (int) ( $campaignbridge_jobs['expired_leases'] ?? 0 );
$campaignbridge_checks          = array_filter(
	is_array( $health['checks'] ?? null ) ? $health['checks'] : array(),
	static fn ( $check ): bool => is_array( $check ) && 'good' !== ( $check['status'] ?? '' )
);
$campaignbridge_metrics         = array(
	array( __( 'Total campaigns', 'campaignbridge' ), $campaignbridge_campaign_total, 'dashicons-email-alt2', 'neutral' ),
	array( __( 'Ready for review', 'campaignbridge' ), (int) ( $campaignbridge_campaign_states['ready_for_review'] ?? 0 ), 'dashicons-visibility', 'warning' ),
	array( __( 'Sent', 'campaignbridge' ), (int) ( $campaignbridge_campaign_states['sent'] ?? 0 ), 'dashicons-yes-alt', 'success' ),
	array( __( 'Background jobs waiting', 'campaignbridge' ), $campaignbridge_waiting, 'dashicons-clock', 'neutral' ),
);

$key_sources       = array(
	'external' => __( 'Defined outside the database (CAMPAIGNBRIDGE_ENCRYPTION_KEY)', 'campaignbridge' ),
	'database' => __( 'Stored in the database (fallback)', 'campaignbridge' ),
	'invalid'  => __( 'Invalid: CAMPAIGNBRIDGE_ENCRYPTION_KEY must be the base64 encoding of 32 bytes. Credentials cannot be used.', 'campaignbridge' ),
);
$credential_states = array(
	'none'        => __( 'No stored credential', 'campaignbridge' ),
	'current'     => __( 'Protected by the current key', 'campaignbridge' ),
	'previous'    => __( 'Protected by a previous key. Save Settings → Providers to re-encrypt it.', 'campaignbridge' ),
	'unavailable' => __( 'Cannot be decrypted with the configured keys', 'campaignbridge' ),
);

if ( $screen ) {
	$screen->asset_enqueue_style( 'campaignbridge-status', 'dist/styles/admin/screens/status.asset.php' );
}
?>

<div class="campaignbridge-status">
	<div class="cb-admin-card campaignbridge-status__support">
		<div>
			<h2><?php esc_html_e( 'Support bundle', 'campaignbridge' ); ?></h2>
			<p><?php esc_html_e( 'Download a redacted JSON snapshot of operational health, recent audit events and background jobs.', 'campaignbridge' ); ?></p>
		</div>
		<a class="button" href="<?php echo esc_url( wp_nonce_url( rest_url( \CampaignBridge\REST\Rest_Constants::API_NAMESPACE . \CampaignBridge\REST\Support_Bundle_Routes::PATH ), 'wp_rest' ) ); ?>">
			<span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e( 'Download support bundle', 'campaignbridge' ); ?>
		</a>
	</div>
	<div class="campaignbridge-status__content">
		<section class="campaignbridge-status__metrics" aria-label="<?php esc_attr_e( 'Campaign and job totals', 'campaignbridge' ); ?>">
			<?php foreach ( $campaignbridge_metrics as $campaignbridge_metric ) : ?>
				<div class="cb-admin-card campaignbridge-status__metric">
					<span class="campaignbridge-status__metric-icon campaignbridge-status__metric-icon--<?php echo esc_attr( $campaignbridge_metric[3] ); ?>"><span class="dashicons <?php echo esc_attr( $campaignbridge_metric[2] ); ?>" aria-hidden="true"></span></span>
					<span class="campaignbridge-status__metric-label"><?php echo esc_html( $campaignbridge_metric[0] ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $campaignbridge_metric[1] ) ); ?></strong>
				</div>
			<?php endforeach; ?>
		</section>

		<section class="cb-admin-card campaignbridge-status__section campaignbridge-status__health" aria-labelledby="campaignbridge-health-heading">
			<div class="cb-admin-card__header campaignbridge-status__section-header">
				<span class="dashicons dashicons-heart" aria-hidden="true"></span>
				<div>
					<h2 id="campaignbridge-health-heading"><?php esc_html_e( 'CampaignBridge Health', 'campaignbridge' ); ?></h2>
					<p><?php esc_html_e( 'Connection, storage and delivery readiness.', 'campaignbridge' ); ?></p>
				</div>
				<?php if ( array() !== $campaignbridge_checks ) : ?>
					<span class="cb-admin-badge cb-admin-badge--warning"><?php echo esc_html( sprintf( /* translators: %d: number of health checks needing attention. */ _n( '%d issue', '%d issues', count( $campaignbridge_checks ), 'campaignbridge' ), count( $campaignbridge_checks ) ) ); ?></span>
				<?php elseif ( true === ( $health['schema_current'] ?? null ) ) : ?>
					<span class="cb-admin-badge cb-admin-badge--success"><?php esc_html_e( 'Checks passed', 'campaignbridge' ); ?></span>
				<?php endif; ?>
			</div>

			<?php foreach ( $campaignbridge_checks as $campaignbridge_check ) : ?>
				<div class="cb-admin-notice <?php echo esc_attr( 'critical' === ( $campaignbridge_check['status'] ?? '' ) ? 'cb-admin-notice--error' : 'cb-admin-notice--warning' ); ?>">
					<p><strong><?php echo esc_html( (string) ( $campaignbridge_check['label'] ?? '' ) ); ?></strong></p>
					<?php echo wp_kses_post( (string) ( $campaignbridge_check['description'] ?? '' ) ); ?>
					<?php echo wp_kses_post( (string) ( $campaignbridge_check['actions'] ?? '' ) ); ?>
				</div>
			<?php endforeach; ?>

			<div class="campaignbridge-status__info-grid">
				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Database tables:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( true === ( $health['schema_current'] ?? null ) ? __( 'Up to date', 'campaignbridge' ) : __( 'Not installed or out of date. Deactivate and reactivate CampaignBridge.', 'campaignbridge' ) ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Mailchimp connected:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $campaignbridge_yes_no( $health['provider_connected'] ?? null ) ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Mailchimp connection verified:', 'campaignbridge' ); ?></strong>
					<span>
						<?php
						if ( true !== ( $health['provider_connected'] ?? null ) ) {
							esc_html_e( 'No connection', 'campaignbridge' );
						} elseif ( false === $campaignbridge_verified_at ) {
							esc_html_e( 'Not checked yet. Open Settings → Providers to check the connection.', 'campaignbridge' );
						} else {
							echo esc_html(
								sprintf(
									/* translators: %s: how long ago the connection was last checked, such as "3 hours". */
									true === ( $health['provider_verified'] ?? null ) ? __( 'Yes, checked %s ago', 'campaignbridge' ) : __( 'No: Mailchimp refused the stored API key %s ago', 'campaignbridge' ),
									human_time_diff( $campaignbridge_verified_at )
								)
							);
						}
						?>
					</span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Default audience chosen:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $campaignbridge_yes_no( $health['default_audience'] ?? null ) ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Published templates:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( number_format_i18n( (int) ( $health['published_templates'] ?? 0 ) ) ); ?></span>
				</div>
			</div>
		</section>

		<section class="cb-admin-card campaignbridge-status__section campaignbridge-status__flow" aria-labelledby="campaignbridge-flow-heading">
			<div class="cb-admin-card__header campaignbridge-status__section-header">
				<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>
				<div><h2 id="campaignbridge-flow-heading"><?php esc_html_e( 'Campaign states', 'campaignbridge' ); ?></h2><p><?php esc_html_e( 'Distribution across the campaign lifecycle.', 'campaignbridge' ); ?></p></div>
			</div>
			<div class="campaignbridge-status__distribution">
				<?php foreach ( $campaignbridge_state_names as $campaignbridge_state => $campaignbridge_state_name ) : ?>
					<?php if ( isset( $campaignbridge_campaign_states[ $campaignbridge_state ] ) ) : ?>
						<div class="campaignbridge-status__distribution-row">
							<span><?php echo esc_html( $campaignbridge_state_name ); ?></span>
							<meter class="campaignbridge-status__meter campaignbridge-status__meter--<?php echo esc_attr( $campaignbridge_state ); ?>" min="0" max="<?php echo esc_attr( (string) max( 1, $campaignbridge_campaign_total ) ); ?>" value="<?php echo esc_attr( (string) (int) $campaignbridge_campaign_states[ $campaignbridge_state ] ); ?>" aria-hidden="true"></meter>
							<strong><?php echo esc_html( number_format_i18n( (int) $campaignbridge_campaign_states[ $campaignbridge_state ] ) ); ?></strong>
						</div>
					<?php endif; ?>
				<?php endforeach; ?>
				<?php if ( array() === $campaignbridge_campaign_states ) : ?>
					<p><?php esc_html_e( 'No campaign state data available.', 'campaignbridge' ); ?></p>
				<?php endif; ?>
			</div>
		</section>

		<section class="cb-admin-card campaignbridge-status__section campaignbridge-status__jobs" aria-labelledby="campaignbridge-jobs-heading">
			<div class="cb-admin-card__header campaignbridge-status__section-header">
				<span class="dashicons dashicons-clock" aria-hidden="true"></span>
				<div><h2 id="campaignbridge-jobs-heading"><?php esc_html_e( 'Background processing', 'campaignbridge' ); ?></h2><p><?php esc_html_e( 'Queued work and jobs that may need recovery.', 'campaignbridge' ); ?></p></div>
			</div>
			<div class="campaignbridge-status__job-grid">
				<div><span><?php esc_html_e( 'Waiting', 'campaignbridge' ); ?></span><strong><?php echo esc_html( number_format_i18n( $campaignbridge_waiting ) ); ?></strong></div>
				<div><span><?php esc_html_e( 'Stopped', 'campaignbridge' ); ?></span><strong class="<?php echo esc_attr( $campaignbridge_stopped > 0 ? 'campaignbridge-status__number--attention' : '' ); ?>"><?php echo esc_html( number_format_i18n( $campaignbridge_stopped ) ); ?></strong></div>
				<div><span><?php esc_html_e( 'Overdue', 'campaignbridge' ); ?></span><strong class="<?php echo esc_attr( $campaignbridge_overdue > 0 ? 'campaignbridge-status__number--attention' : '' ); ?>"><?php echo esc_html( number_format_i18n( $campaignbridge_overdue ) ); ?></strong></div>
			</div>
		</section>

		<!-- System Information Section -->
		<div class="cb-admin-card campaignbridge-status__section">
			<div class="cb-admin-card__header campaignbridge-status__section-header">
				<h2><?php esc_html_e( 'System Information', 'campaignbridge' ); ?></h2>
			</div>

			<div class="campaignbridge-status__info-grid">
				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'WordPress Version:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $system_info['wordpress_version'] ?? 'Unknown' ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'PHP Version:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $system_info['php_version'] ?? 'Unknown' ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Server Software:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $system_info['server_software'] ?? 'Unknown' ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Memory Limit:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $system_info['memory_limit'] ?? 'Unknown' ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Max Execution Time:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $system_info['max_execution_time'] ?? 'Unknown' ); ?>s</span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Upload Max Size:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $system_info['upload_max_size'] ?? 'Unknown' ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Post Max Size:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $system_info['post_max_size'] ?? 'Unknown' ); ?></span>
				</div>
			</div>
		</div>

		<!-- Plugin Information Section -->
		<div class="cb-admin-card campaignbridge-status__section">
			<div class="cb-admin-card__header campaignbridge-status__section-header">
				<h2><?php esc_html_e( 'Plugin Information', 'campaignbridge' ); ?></h2>
			</div>

			<div class="campaignbridge-status__info-grid">
				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Plugin Name:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $plugin_info['name'] ?? 'Unknown' ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Version:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $plugin_info['version'] ?? 'Unknown' ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Author:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $plugin_info['author'] ?? 'Unknown' ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Text Domain:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $plugin_info['text_domain'] ?? 'Unknown' ); ?></span>
				</div>
			</div>
		</div>

		<!-- Credential Encryption Section -->
		<div class="cb-admin-card campaignbridge-status__section">
			<div class="cb-admin-card__header campaignbridge-status__section-header">
				<h2><?php esc_html_e( 'Credential Encryption', 'campaignbridge' ); ?></h2>
			</div>

			<div class="campaignbridge-status__info-grid">
				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Encryption key:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $key_sources[ $encryption['source'] ?? '' ] ?? __( 'Unknown', 'campaignbridge' ) ); ?></span>
				</div>

				<div class="campaignbridge-status__info-item">
					<strong><?php esc_html_e( 'Mailchimp credential:', 'campaignbridge' ); ?></strong>
					<span><?php echo esc_html( $credential_states[ $encryption['credential'] ?? '' ] ?? __( 'Unknown', 'campaignbridge' ) ); ?></span>
				</div>
			</div>
		</div>

	</div>
</div>
