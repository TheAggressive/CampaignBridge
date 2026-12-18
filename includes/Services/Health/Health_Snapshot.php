<?php
/**
 * One lazy, request-local snapshot of stored operational health.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Services\Health;

use CampaignBridge\Cron\Job_Dispatcher;
use CampaignBridge\Domain\Campaign\Record_Validation;
use CampaignBridge\Post_Types\Post_Type_Email_Template;
use CampaignBridge\Repository\Campaign_Repository;
use CampaignBridge\Repository\Job_Repository;
use CampaignBridge\Repository\Operational_Health_Repository;
use CampaignBridge\Repository\Provider_Connection_Repository;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\Workflow\Campaign\Campaign_Reconcile_Job;
use CampaignBridge\Workflow\Campaign\Reconcile_Cadence;
use CampaignBridge\Workflow\Campaign\System_Clock;
use CampaignBridge\Workflow\Job\Job_Time;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared data for Status and Site Health; construction performs no work.
 *
 * @phpstan-type Health_Data array{checked_at: string, schema_current: bool, provider_connected: bool, provider_verified: bool, last_verified_at: string|null, default_audience: bool, published_templates: int, campaign_states: array<string, int>, campaign_total: int, unknown_campaigns: int, jobs: array{counts: array<string, int>, overdue: int, expired_leases: int, oldest_overdue: string|null, scheduled: bool, next_tick: string|null, cron_overdue: bool, cron_disabled: bool, stopped_watches: int}, failures: array{delivery: int, reconciliation: int, manual_reconciliation: int, since: string}}
 */
final class Health_Snapshot {
	public const GRACE_SECONDS     = 300;
	public const FAILURE_WINDOW    = 86400;
	public const FAILURE_THRESHOLD = 3;

	/**
	 * Immutable values reused across all tests in one Site Health evaluation.
	 *
	 * @var array<string, mixed>|null
	 * @phpstan-var Health_Data|null
	 */
	private ?array $data = null;

	/**
	 * Read the snapshot once; no provider call or credential decryption occurs.
	 *
	 * @return array<string, mixed>
	 * @phpstan-return Health_Data
	 */
	public function read(): array {
		if ( null !== $this->data ) {
			return $this->data;
		}
		$now           = ( new System_Clock() )->now();
		$since         = Job_Time::after( $now, -self::FAILURE_WINDOW );
		$schema        = Schema_Manager::is_current();
		$connection    = ( new Provider_Connection_Repository() )->get( 'mailchimp' );
		$counts        = $schema ? ( new Campaign_Repository() )->state_counts() : array();
		$jobs          = new Job_Repository();
		$operations    = new Operational_Health_Repository();
		$templates     = wp_count_posts( Post_Type_Email_Template::POST_TYPE );
		$next          = wp_next_scheduled( Job_Dispatcher::HOOK );
		$last_verified = null;
		if ( null !== $connection && null !== $connection->last_verified_at() ) {
			try {
				$last_verified = Record_Validation::timestamp( $connection->last_verified_at(), 'Verification time' );
			} catch ( \InvalidArgumentException ) {
				// Malformed stored values must not reach copied debug information.
				$last_verified = null;
			}
		}
		$stalled = $schema ? $jobs->stalled( Job_Time::after( $now, -self::GRACE_SECONDS ), $now ) : array(
			'overdue'        => 0,
			'expired_leases' => 0,
			'oldest_overdue' => null,
		);

		$this->data = array(
			'checked_at'          => $now,
			'schema_current'      => $schema,
			'provider_connected'  => null !== $connection,
			'provider_verified'   => null !== $connection && $connection->is_verified() && null !== $last_verified,
			'last_verified_at'    => $last_verified,
			'default_audience'    => null !== $connection && '' !== $connection->audience_id(),
			'published_templates' => (int) ( $templates->publish ?? 0 ),
			'campaign_states'     => $counts,
			'campaign_total'      => array_sum( $counts ),
			'unknown_campaigns'   => $counts['unknown'] ?? 0,
			'jobs'                => array(
				'counts'          => $schema ? $jobs->counts_by_state() : array(),
				'scheduled'       => false !== $next,
				'next_tick'       => false === $next ? null : gmdate( 'Y-m-d\TH:i:s\Z', $next ),
				'cron_overdue'    => false !== $next && $next < (int) strtotime( $now ) - self::GRACE_SECONDS,
				'cron_disabled'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'stopped_watches' => $schema ? $operations->stopped_watches( Reconcile_Cadence::WATCHED, Campaign_Reconcile_Job::TYPE ) : 0,
			) + $stalled,
			'failures'            => ( $schema ? $operations->failures( $since, Campaign_Reconcile_Job::TYPE, Campaign_Reconcile_Job::HINT_TYPE ) : array(
				'delivery'              => 0,
				'reconciliation'        => 0,
				'manual_reconciliation' => 0,
			) ) + array( 'since' => $since ),
		);

		return $this->data;
	}
}
