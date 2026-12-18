<?php
/**
 * Shared operational health results for Status and WordPress Site Health.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Admin;

use CampaignBridge\Core\Capabilities;
use CampaignBridge\Services\Health\Health_Snapshot;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders only aggregate values and application-authored explanations.
 *
 * @phpstan-import-type Health_Data from Health_Snapshot
 * @phpstan-type Health_Result array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
 */
final class Health_Checks {
	/**
	 * Stable check names with translated labels for WordPress registration.
	 *
	 * @return array<string, string>
	 */
	public static function definitions(): array {
		return array(
			'cron'       => __( 'CampaignBridge background cron', 'campaignbridge' ),
			'jobs'       => __( 'CampaignBridge background jobs', 'campaignbridge' ),
			'connection' => __( 'CampaignBridge Mailchimp connection', 'campaignbridge' ),
			'failures'   => __( 'CampaignBridge repeated failures', 'campaignbridge' ),
			'campaigns'  => __( 'CampaignBridge campaigns needing attention', 'campaignbridge' ),
			'schema'     => __( 'CampaignBridge database schema', 'campaignbridge' ),
		);
	}

	/**
	 * Evaluate the same stored signals for both operator surfaces.
	 *
	 * @param array<string, mixed> $health Stored snapshot.
	 * @phpstan-param Health_Data $health
	 * @return array<string, array<string, mixed>>
	 * @phpstan-return array<string, Health_Result>
	 */
	public static function evaluate( array $health ): array {
		$jobs            = $health['jobs'];
		$results         = array();
		$cron_good       = $jobs['scheduled'] && ! $jobs['cron_overdue'];
		$results['cron'] = self::result(
			'cron',
			$cron_good ? 'good' : 'recommended',
			$cron_good ? __( 'Background cron has a scheduled tick', 'campaignbridge' ) : __( 'Background cron needs attention', 'campaignbridge' ),
			$cron_good ? __( 'The CampaignBridge tick is scheduled and is not more than five minutes overdue. This is stored scheduling information, not a live cron probe.', 'campaignbridge' ) : __( 'The CampaignBridge tick is missing or more than five minutes overdue. Check site traffic or the system cron that calls wp-cron.php. Disabling WP-Cron alone is not a failure when a system cron runs it.', 'campaignbridge' )
		);
		$stopped         = ( $jobs['counts']['failed'] ?? 0 ) + ( $jobs['counts']['dead'] ?? 0 );
		$jobs_good       = 0 === $jobs['overdue'] && 0 === $jobs['expired_leases'] && 0 === $stopped;
		$results['jobs'] = self::result(
			'jobs',
			$jobs_good ? 'good' : 'recommended',
			$jobs_good ? __( 'Background jobs have no recorded delays or stopped work', 'campaignbridge' ) : __( 'Background jobs need attention', 'campaignbridge' ),
			sprintf( /* translators: 1: overdue queued jobs, 2: expired worker leases, 3: failed or dead jobs. */ __( '%1$d overdue queued jobs, %2$d expired worker leases, and %3$d failed or dead jobs. Inspect stopped work before retrying; claimed jobs remain under worker recovery.', 'campaignbridge' ), $jobs['overdue'], $jobs['expired_leases'], $stopped )
		);
		if ( ! $health['provider_connected'] ) {
			$results['connection'] = self::result( 'connection', 'good', __( 'Mailchimp is not configured', 'campaignbridge' ), __( 'No Mailchimp connection is stored. HTML export remains available; no provider request was made.', 'campaignbridge' ), 'providers' );
		} else {
			$verified              = $health['provider_verified'];
			$connection_label      = $verified ? __( 'Mailchimp has a stored successful verification', 'campaignbridge' ) : ( null === $health['last_verified_at'] ? __( 'Mailchimp connection needs verification', 'campaignbridge' ) : __( 'The last stored Mailchimp verification failed', 'campaignbridge' ) );
			$results['connection'] = self::result(
				'connection',
				$verified ? 'good' : 'recommended',
				$connection_label,
				null === $health['last_verified_at'] ? __( 'The stored credential has not been verified. A connection manager can check it in Settings → Providers. Site Health never contacts Mailchimp.', 'campaignbridge' ) : sprintf( /* translators: %s: UTC time of the last stored connection verification. */ __( 'Last stored verification: %s. This is historical evidence, not a live connection check. Open Settings → Providers to verify the current connection.', 'campaignbridge' ), $health['last_verified_at'] ),
				'providers'
			);
		}
		$failures             = $health['failures'];
		$failure_good         = $failures['delivery'] < Health_Snapshot::FAILURE_THRESHOLD && $failures['reconciliation'] < Health_Snapshot::FAILURE_THRESHOLD && $failures['manual_reconciliation'] < Health_Snapshot::FAILURE_THRESHOLD;
		$results['failures']  = self::result(
			'failures',
			$failure_good ? 'good' : 'recommended',
			$failure_good ? __( 'No repeated delivery or reconciliation failure threshold was reached', 'campaignbridge' ) : __( 'Repeated delivery or reconciliation failures need attention', 'campaignbridge' ),
			sprintf( /* translators: 1: failed or uncertain delivery attempts updated in the last day, 2: unsuccessful attempts on recently updated reconciliation jobs, 3: failed or contradictory manual reconciliation checks in the last day. */ __( '%1$d failed or uncertain delivery records were updated in the last 24 hours. %2$d unsuccessful attempts are recorded on unresolved reconciliation jobs updated in that window; those attempt counters may include earlier attempts. %3$d failed or contradictory manual reconciliation checks were recorded in the last 24 hours. Three in any group triggers a warning. Expected waits, permission refusals, and operator cancellations do not count.', 'campaignbridge' ), $failures['delivery'], $failures['reconciliation'], $failures['manual_reconciliation'] ),
			'campaigns'
		);
		$campaign_good        = 0 === $health['unknown_campaigns'] && 0 === $jobs['stopped_watches'];
		$results['campaigns'] = self::result(
			'campaigns',
			$campaign_good ? 'good' : 'recommended',
			$campaign_good ? __( 'No campaigns are flagged for operator action', 'campaignbridge' ) : __( 'Campaigns need reconciliation or operator action', 'campaignbridge' ),
			sprintf( /* translators: 1: campaigns with uncertain outcomes, 2: campaigns whose automatic checks stopped. */ __( '%1$d campaigns have an uncertain provider outcome and %2$d campaigns have stopped automatic checks. These groups can overlap. Open each affected campaign for its next step; never repeat an uncertain send.', 'campaignbridge' ), $health['unknown_campaigns'], $jobs['stopped_watches'] ),
			'campaigns'
		);
		$results['schema']    = self::result(
			'schema',
			$health['schema_current'] ? 'good' : 'critical',
			$health['schema_current'] ? __( 'CampaignBridge database tables are current', 'campaignbridge' ) : __( 'CampaignBridge database tables need an upgrade or repair', 'campaignbridge' ),
			$health['schema_current'] ? __( 'The installed schema version and required tables match this plugin.', 'campaignbridge' ) : __( 'CampaignBridge storage is missing or out of date. Open the administration area to run the normal upgrade, then inspect Status. Recovery cannot run until storage is current.', 'campaignbridge' )
		);
		if ( ! $health['schema_current'] ) {
			foreach ( array( 'jobs', 'failures', 'campaigns' ) as $key ) {
				$results[ $key ] = self::result( $key, 'recommended', __( 'Operational check is waiting for current storage', 'campaignbridge' ), __( 'The stored data cannot be checked while the CampaignBridge schema is missing or out of date. Repair storage before relying on operational counts.', 'campaignbridge' ) );
			}
		}

		return $results;
	}

	/**
	 * Build the documented WordPress result envelope with an authorized recovery link.
	 *
	 * @param string $key Check identifier.
	 * @param string $status WordPress health status.
	 * @param string $label Operator-facing result.
	 * @param string $description Safe plain text.
	 * @param string $destination Recovery screen.
	 * @return array<string, mixed>
	 * @phpstan-return Health_Result
	 */
	private static function result( string $key, string $status, string $label, string $description, string $destination = 'status' ): array {
		$page = 'campaignbridge-status';
		$link = __( 'Open CampaignBridge Status', 'campaignbridge' );
		if ( 'providers' === $destination && current_user_can( Capabilities::MANAGE_CONNECTIONS ) ) {
			$page = 'campaignbridge-settings&tab=providers';
			$link = __( 'Open provider settings', 'campaignbridge' );
		} elseif ( 'campaigns' === $destination ) {
			$page = 'campaignbridge-campaigns';
			$link = __( 'Go to Campaigns', 'campaignbridge' );
		}

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'CampaignBridge', 'campaignbridge' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . $page ) ) . '">' . esc_html( $link ) . '</a></p>',
			'test'        => 'campaignbridge_' . $key,
		);
	}
}
