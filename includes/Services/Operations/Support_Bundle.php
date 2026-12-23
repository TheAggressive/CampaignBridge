<?php
/**
 * Redacted operational support bundle.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Services\Operations;

use CampaignBridge\Domain\Campaign\Audit_Event;
use CampaignBridge\Domain\Campaign\Provider_Error_Category;
use CampaignBridge\Domain\Job\Job;
use CampaignBridge\Domain\Job\Job_State;
use CampaignBridge\Providers\Mailchimp_Errors;
use CampaignBridge\Repository\Audit_Event_Repository;
use CampaignBridge\Repository\Job_Repository;
use CampaignBridge\Repository\Retention_Policy_Repository;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\Services\Health\Health_Snapshot;
use CampaignBridge\Workflow\Campaign\Campaign_Reconcile_Job;
use CampaignBridge\Workflow\Campaign\Campaign_Workflow_Error;
use CampaignBridge\Workflow\Campaign\Reconciliation_Sweep;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Creates a bounded, read-only diagnostic projection with export-local references. */
final class Support_Bundle {
	public const BUNDLE_VERSION      = 1;
	public const AUDIT_LIMIT         = 100;
	public const JOB_LIMIT_PER_STATE = 25;

	/** Every exported action is an application-authored name. */
	private const ACTIONS = array(
		'campaign_create',
		'campaign_read',
		'campaign_edit',
		'campaign_audience_select',
		'campaign_snapshot',
		'campaign_validate',
		'campaign_preview',
		'campaign_submit_review',
		'campaign_approve',
		'campaign_revoke_approval',
		'campaign_archive',
		'campaign_duplicate',
		'campaign_provider_draft',
		'campaign_test_send',
		'campaign_schedule',
		'campaign_unschedule',
		'campaign_send',
		'campaign_cancel',
		'campaign_reconcile',
		'campaign_report',
		'campaign_lock_takeover',
		'provider_lock_takeover',
		'connection_check',
		'job_retry',
		'job_cancel',
	);

	private const TARGETS   = array( 'campaign', 'job', 'provider', 'site' );
	private const JOB_TYPES = array( Campaign_Reconcile_Job::TYPE, Campaign_Reconcile_Job::HINT_TYPE, Reconciliation_Sweep::TYPE );

	/**
	 * Generate the safe export. Each call has a fresh correlation key, which is
	 * never serialized, so records can be linked only within this bundle.
	 *
	 * @return array<string, mixed>
	 */
	public function create(): array {
		global $wp_version;
		$health    = ( new Health_Snapshot() )->read();
		$key       = random_bytes( 32 );
		$available = $health['schema_current'];
		$since     = $health['failures']['since'];
		$errors    = self::error_codes();
		$events    = $available ? ( new Audit_Event_Repository() )->recent_since( $since, self::AUDIT_LIMIT ) : array();
		$jobs      = array();
		if ( $available ) {
			$repository = new Job_Repository();
			foreach ( array( Job_State::QUEUED, Job_State::CLAIMED, Job_State::FAILED, Job_State::DEAD ) as $state ) {
				foreach ( $repository->listing( $state, self::JOB_LIMIT_PER_STATE, 0 ) as $job ) {
					$jobs[] = self::job( $job, $key, $errors );
				}
			}
		}

		return array(
			'bundle_version' => self::BUNDLE_VERSION,
			'bundle_id'      => 'support-' . bin2hex( random_bytes( 16 ) ),
			'generated_at'   => $health['checked_at'],
			'runtime'        => array(
				'plugin_version'    => \CampaignBridge_Plugin::VERSION,
				'wordpress_version' => $wp_version,
				'php_version'       => PHP_VERSION,
				'expected_schema'   => Schema_Manager::SCHEMA_VERSION,
				'schema_current'    => $available,
			),
			'health'         => array(
				'published_templates' => $health['published_templates'],
				'campaign_states'     => $available ? $health['campaign_states'] : null,
				'campaign_total'      => $available ? $health['campaign_total'] : null,
				'unknown_campaigns'   => $available ? $health['unknown_campaigns'] : null,
				'mailchimp'           => array(
					'connected'        => $health['provider_connected'],
					'verified'         => $health['provider_verified'],
					'last_verified_at' => $health['last_verified_at'],
					'default_audience' => $health['default_audience'],
				),
				'background'          => array(
					'scheduled'       => $health['jobs']['scheduled'],
					'next_tick'       => $health['jobs']['next_tick'],
					'cron_disabled'   => $health['jobs']['cron_disabled'],
					'cron_overdue'    => $health['jobs']['cron_overdue'],
					'counts'          => $available ? $health['jobs']['counts'] : null,
					'overdue'         => $available ? $health['jobs']['overdue'] : null,
					'expired_leases'  => $available ? $health['jobs']['expired_leases'] : null,
					'oldest_overdue'  => $available ? $health['jobs']['oldest_overdue'] : null,
					'stopped_watches' => $available ? $health['jobs']['stopped_watches'] : null,
				),
				'failures'            => array(
					'since'                 => $since,
					'delivery'              => $available ? $health['failures']['delivery'] : null,
					'reconciliation'        => $available ? $health['failures']['reconciliation'] : null,
					'manual_reconciliation' => $available ? $health['failures']['manual_reconciliation'] : null,
				),
			),
			'retention'      => ( new Retention_Policy_Repository() )->current(),
			'recent_audit'   => array(
				'available' => $available,
				'since'     => $since,
				'limit'     => self::AUDIT_LIMIT,
				'events'    => array_map( static fn ( Audit_Event $event ): array => self::event( $event, $key, $errors ), $events ),
			),
			'recovery_jobs'  => array(
				'available'       => $available,
				'limit_per_state' => self::JOB_LIMIT_PER_STATE,
				'jobs'            => $jobs,
			),
		);
	}

	/**
	 * Project a normalized event, excluding actor identity and arbitrary context.
	 *
	 * @param Audit_Event        $event Stored event.
	 * @param string             $key Export-only HMAC key.
	 * @param array<int, string> $errors Known machine-readable error codes.
	 * @return array<string, mixed>
	 */
	private static function event( Audit_Event $event, string $key, array $errors ): array {
		$context = $event->context()->to_array();
		return array(
			'action'         => self::known( $event->action(), self::ACTIONS ),
			'target_kind'    => self::known( $event->target_type(), self::TARGETS ),
			'target_ref'     => self::reference( $key, $event->target_type(), $event->target_id() ),
			'result'         => $event->result(),
			'error_code'     => self::known( $context['error_code'] ?? null, $errors ),
			'error_category' => self::known( $context['error_category'] ?? null, Provider_Error_Category::all() ),
			'created_at'     => $event->created_at(),
		);
	}

	/**
	 * Project job state and timing, excluding payload, worker and dedupe identifiers.
	 *
	 * @param Job                $job Stored job.
	 * @param string             $key Export-only HMAC key.
	 * @param array<int, string> $errors Known machine-readable error codes.
	 * @return array<string, mixed>
	 */
	private static function job( Job $job, string $key, array $errors ): array {
		return array(
			'job_ref'          => self::reference( $key, 'job', $job->id() ),
			'job_type'         => self::known( $job->type(), self::JOB_TYPES ),
			'target_kind'      => self::known( $job->target_type(), self::TARGETS ),
			'target_ref'       => self::reference( $key, $job->target_type(), $job->target_id() ),
			'state'            => $job->state(),
			'attempts'         => $job->attempts(),
			'max_attempts'     => $job->max_attempts(),
			'run_after'        => $job->run_after(),
			'lease_expires_at' => $job->lease_expires_at(),
			'last_error'       => self::known( $job->last_error(), $errors ),
			'updated_at'       => $job->updated_at(),
		);
	}

	/**
	 * Link the same typed target inside this export without disclosing its ID.
	 *
	 * @param string $key Secret export-only key.
	 * @param string $kind Record kind.
	 * @param string $id Stored record identifier.
	 */
	private static function reference( string $key, string $kind, string $id ): string {
		return substr( hash_hmac( 'sha256', $kind . "\0" . $id, $key ), 0, 32 );
	}

	/**
	 * Return only known application-defined values. Unknown strings cannot be copied.
	 *
	 * @param mixed              $value Stored value.
	 * @param array<int, string> $allowed Closed vocabulary.
	 */
	private static function known( mixed $value, array $allowed ): ?string {
		return null === $value ? null : ( in_array( $value, $allowed, true ) ? $value : 'other' );
	}

	/**
	 * Canonical workflow codes, recovery reasons and normalized provider errors.
	 *
	 * @return array<int, string>
	 */
	private static function error_codes(): array {
		return array_merge(
			Campaign_Workflow_Error::codes(),
			Campaign_Workflow_Error::reasons(),
			array_map( static fn ( string $category ): string => Mailchimp_Errors::for_category( $category )->code(), Provider_Error_Category::all() ),
			array(
				Mailchimp_Errors::request_rejected()->code(),
				Mailchimp_Errors::unexpected_response()->code(),
				'no_handler',
				'attempts_exhausted',
				'abandoned',
				'handler_exception',
				'cancelled_by_operator',
				'reconciliation_unsupported',
				'reconciliation_failed',
			)
		);
	}
}
