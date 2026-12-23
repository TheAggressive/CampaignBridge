<?php // phpcs:disable Squiz.Commenting.FunctionComment,Generic.Commenting.DocComment.MissingShort,CampaignBridge.Standard.Sniffs.Database
/**
 * Operational history retention integration tests.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Tests\Integration;

use CampaignBridge\Core\Storage;
use CampaignBridge\Cron\Job_Dispatcher;
use CampaignBridge\Domain\Campaign\Audit_Event;
use CampaignBridge\Domain\Campaign\Campaign;
use CampaignBridge\Domain\Job\Job;
use CampaignBridge\Domain\Job\Job_State;
use CampaignBridge\Repository\Audit_Event_Repository;
use CampaignBridge\Repository\Campaign_Repository;
use CampaignBridge\Repository\Job_Repository;
use CampaignBridge\Repository\Retention_Policy_Repository;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\Tests\Helpers\Test_Case;

final class Retention_Policy_Test extends Test_Case {
	private Retention_Policy_Repository $policy;
	private Audit_Event_Repository $audits;
	private Job_Repository $jobs;

	public function set_up(): void {
		parent::set_up();
		self::assertTrue( Schema_Manager::migrate() );
		global $wpdb;
		foreach ( array( 'jobs', 'audit_events' ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema_Manager::table( $suffix ) ) );
		}
		Storage::delete_option( Retention_Policy_Repository::OPTION );
		$this->policy = new Retention_Policy_Repository();
		$this->audits = new Audit_Event_Repository();
		$this->jobs   = new Job_Repository();
	}

	public function tear_down(): void {
		Storage::delete_option( Retention_Policy_Repository::OPTION );
		parent::tear_down();
	}

	public function test_existing_defaults_preserve_audit_history_and_expire_successful_jobs(): void {
		self::assertSame(
			array(
				'job_days'               => '7d',
				'audit_days'             => 'forever',
				'archived_artifact_days' => 'forever',
			),
			$this->policy->current()
		);
		$this->job( 'old-success', Job_State::SUCCEEDED, $this->days_ago( 8 ) );
		$this->job( 'recent-success', Job_State::SUCCEEDED, $this->days_ago( 6 ) );
		$this->audit( 'old-audit', $this->days_ago( 400 ) );

		Job_Dispatcher::run_batch();
		self::assertNull( $this->jobs->get( 'old-success' ) );
		self::assertNotNull( $this->jobs->get( 'recent-success' ) );
		self::assertNotNull( $this->audits->get( 'old-audit' ) );
	}

	public function test_manager_choices_expire_only_old_successes_and_audits_in_bounded_batches(): void {
		$old       = $this->days_ago( 60 );
		$campaign  = Campaign::create( 'retention-campaign', 7, 42, null, null, $old );
		$campaigns = new Campaign_Repository();
		self::assertTrue( $campaigns->add( $campaign ) );
		for ( $i = 0; $i < 51; ++$i ) {
			$suffix = str_pad( (string) $i, 2, '0', STR_PAD_LEFT );
			$this->job( 'success-' . $suffix, Job_State::SUCCEEDED, $old );
			$this->audit( 'audit-' . $suffix, $old );
		}
		$this->job( 'recent-success', Job_State::SUCCEEDED, $this->days_ago( 20 ) );
		$this->audit( 'recent-audit', $this->days_ago( 20 ) );
		foreach ( array( Job_State::FAILED, Job_State::DEAD, Job_State::CLAIMED, Job_State::QUEUED ) as $state ) {
			$this->job( 'recovery-' . $state, $state, $old );
		}

		self::assertTrue(
			$this->policy->save(
				array(
					'job_days'   => '30d',
					'audit_days' => '30d',
				)
			)
		);
		self::assertNotNull( $this->jobs->get( 'success-00' ), 'Saving only updates settings.' );
		self::assertNotNull( $this->audits->get( 'audit-00' ) );

		Job_Dispatcher::run_batch();
		self::assertNull( $this->jobs->get( 'success-00' ) );
		self::assertNull( $this->jobs->get( 'success-49' ) );
		self::assertNull( $this->audits->get( 'audit-00' ) );
		self::assertNull( $this->audits->get( 'audit-49' ) );
		self::assertNotNull( $this->jobs->get( 'success-50' ) );
		self::assertNotNull( $this->audits->get( 'audit-50' ) );

		Job_Dispatcher::run_batch();
		self::assertNull( $this->jobs->get( 'success-50' ) );
		self::assertNull( $this->audits->get( 'audit-50' ) );
		self::assertNotNull( $this->jobs->get( 'recent-success' ) );
		self::assertNotNull( $this->audits->get( 'recent-audit' ) );
		foreach ( array( Job_State::FAILED, Job_State::DEAD, Job_State::CLAIMED, Job_State::QUEUED ) as $state ) {
			self::assertSame( $state, $this->jobs->get( 'recovery-' . $state )?->state() );
		}
		self::assertSame( $campaign->to_array(), $campaigns->get( $campaign->id() )?->to_array() );
	}

	public function test_explicit_hold_and_malformed_policy_disable_cleanup(): void {
		$this->job( 'old-success', Job_State::SUCCEEDED, $this->days_ago( 400 ) );
		$this->audit( 'old-audit', $this->days_ago( 400 ) );
		self::assertTrue(
			$this->policy->save(
				array(
					'job_days'               => 'forever',
					'audit_days'             => 'forever',
					'archived_artifact_days' => 'forever',
				)
			)
		);
		self::assertFalse(
			$this->policy->save(
				array(
					'job_days'   => '1',
					'audit_days' => '1',
				)
			)
		);
		Job_Dispatcher::run_batch();
		self::assertNotNull( $this->jobs->get( 'old-success' ) );
		self::assertNotNull( $this->audits->get( 'old-audit' ) );

		Storage::update_option(
			Retention_Policy_Repository::OPTION,
			array(
				'job_days'   => '-7',
				'audit_days' => true,
			)
		);
		self::assertSame(
			array(
				'job_days'               => 'forever',
				'audit_days'             => 'forever',
				'archived_artifact_days' => 'forever',
			),
			$this->policy->current()
		);
		Job_Dispatcher::run_batch();
		self::assertNotNull( $this->jobs->get( 'old-success' ) );
		self::assertNotNull( $this->audits->get( 'old-audit' ) );
	}

	public function test_cleanup_is_strictly_before_the_utc_cutoff(): void {
		$cutoff = '2026-09-01T00:00:00Z';
		$older  = '2026-08-31T23:59:59Z';
		$this->job( 'older', Job_State::SUCCEEDED, $older );
		$this->job( 'at-cutoff', Job_State::SUCCEEDED, $cutoff, $older );
		$this->audit( 'older', $older );
		$this->audit( 'at-cutoff', $cutoff );
		self::assertSame( 1, $this->jobs->purge_succeeded( $cutoff, 10 ) );
		self::assertSame( 1, $this->audits->purge_before( $cutoff, 10 ) );
		self::assertNotNull( $this->jobs->get( 'at-cutoff' ) );
		self::assertNotNull( $this->audits->get( 'at-cutoff' ) );
	}

	private function audit( string $id, string $created_at ): void {
		self::assertTrue(
			$this->audits->add(
				Audit_Event::from_array(
					array(
						'schema_version' => Audit_Event::SCHEMA_VERSION,
						'id'             => $id,
						'actor_user_id'  => 7,
						'action'         => 'campaign_create',
						'target_type'    => 'campaign',
						'target_id'      => 'retention-campaign',
						'result'         => 'success',
						'context'        => array( 'version' => 1 ),
						'created_at'     => $created_at,
					)
				)
			)
		);
	}

	private function job( string $id, string $state, string $updated_at, ?string $created_at = null ): void {
		$future             = gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS );
		$data               = Job::create( $id, 'fixture', 'campaign', 'retention-campaign', array(), 5, $future, $created_at ?? $updated_at )->to_array();
		$data['state']      = $state;
		$data['updated_at'] = $updated_at;
		if ( Job_State::CLAIMED === $state ) {
			$data['lease_owner']      = 'fixture-worker';
			$data['lease_expires_at'] = $future;
		}
		self::assertTrue( $this->jobs->add( Job::from_array( $data ) ) );
		if ( Job_State::CLAIMED === $state ) {
			global $wpdb;
			$wpdb->update(
				Schema_Manager::table( 'jobs' ),
				array(
					'lease_owner'      => 'fixture-worker',
					'lease_expires_at' => str_replace( array( 'T', 'Z' ), array( ' ', '' ), $future ),
				),
				array( 'id' => $id )
			);
		}
	}

	private function days_ago( int $days ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', time() - $days * DAY_IN_SECONDS );
	}
}
