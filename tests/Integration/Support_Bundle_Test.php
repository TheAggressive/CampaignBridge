<?php // phpcs:disable Squiz.Commenting.FunctionComment,Generic.Commenting.DocComment.MissingShort,Squiz.Commenting.VariableComment,CampaignBridge.Standard.Sniffs.Database
/**
 * Redacted support bundle tests.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Tests\Integration;

use CampaignBridge\Core\Encryption;
use CampaignBridge\Core\Storage;
use CampaignBridge\Domain\Campaign\Audit_Event;
use CampaignBridge\Domain\Campaign\Campaign;
use CampaignBridge\Domain\Campaign\Provider_Connection;
use CampaignBridge\Domain\Job\Job;
use CampaignBridge\Domain\Job\Job_State;
use CampaignBridge\Repository\Audit_Event_Repository;
use CampaignBridge\Repository\Campaign_Repository;
use CampaignBridge\Repository\Job_Repository;
use CampaignBridge\Repository\Provider_Connection_Repository;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\REST\Routes;
use CampaignBridge\Services\Operations\Support_Bundle;
use CampaignBridge\Tests\Helpers\Test_Case;
use WP_REST_Request;
use WP_REST_Response;

final class Support_Bundle_Test extends Test_Case {
	private const ROUTE = '/campaignbridge/v1/support-bundle';
	private const CAMPAIGN = 'private-campaign-reference';
	private const JOB = 'private-job-reference';

	private int $admin;
	private string $now;
	private int $requests = 0;
	private \Closure $http;

	public function setUp(): void {
		parent::setUp();
		self::assertTrue( Schema_Manager::migrate() );
		$this->clear_tables();
		$this->admin = $this->create_test_user( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->now = gmdate( 'Y-m-d\TH:i:s\Z' );
		$this->http = function (): \WP_Error {
			++$this->requests;
			return new \WP_Error( 'unexpected_support_request', 'Support bundles must not use the network.' );
		};
		add_filter( 'pre_http_request', $this->http );
		do_action( 'rest_api_init' );
		Routes::register();
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', $this->http );
		self::assertSame( 0, $this->requests );
		Storage::update_option( Schema_Manager::OPTION, Schema_Manager::SCHEMA_VERSION );
		( new Provider_Connection_Repository() )->delete( 'mailchimp' );
		$this->clear_tables();
		parent::tearDown();
	}

	public function test_download_requires_management_authority_and_prevents_caching(): void {
		$response = $this->download();
		self::assertSame( 200, $response->get_status() );
		$headers = $response->get_headers();
		self::assertSame( 'private, no-store', $headers['Cache-Control'] );
		self::assertSame( 'nosniff', $headers['X-Content-Type-Options'] );
		self::assertMatchesRegularExpression( '/^attachment; filename="campaignbridge-support-\d{4}-\d{2}-\d{2}\.json"$/', $headers['Content-Disposition'] );
		self::assertSame( Support_Bundle::BUNDLE_VERSION, $response->get_data()['bundle_version'] );

		$author = $this->create_test_user( array( 'role' => 'editor' ) );
		get_userdata( $author )->add_cap( \CampaignBridge\Core\Capabilities::VIEW_REPORTS );
		wp_set_current_user( $author );
		self::assertSame( 403, $this->download()->get_status() );
		wp_set_current_user( 0 );
		self::assertSame( 401, $this->download()->get_status() );
	}

	public function test_bundle_links_records_within_one_export_without_copying_private_data(): void {
		$connection = Provider_Connection::create( 'mailchimp', Encryption::encrypt( 'private-provider-credential' ), 'private-audience-reference' )
			->with_verification( true, $this->now, array( 'account_email' => 'subscriber@example.com' ) );
		self::assertTrue( ( new Provider_Connection_Repository() )->save( $connection ) );
		$campaign = Campaign::create( self::CAMPAIGN, $this->admin, 42, 'mailchimp', 'private-audience-reference', $this->now );
		self::assertTrue( ( new Campaign_Repository() )->add( $campaign ) );
		$job = Job::create( self::JOB, 'reconcile_campaign', 'campaign', self::CAMPAIGN, array( 'body' => 'private-job-body' ), 5, $this->now, $this->now, 'private-dedupe-value' );
		$jobs = new Job_Repository();
		self::assertTrue( $jobs->add( $job ) );
		$this->event( 'audit-one', 'campaign_send', 'campaign', self::CAMPAIGN, $this->now, array( 'error_code' => 'provider_failed', 'error_category' => 'timeout', 'note' => 'subscriber@example.com', 'remote_id' => 'private-remote-id' ) );
		$this->event( 'audit-two', 'job_retry', 'job', self::JOB, $this->now );
		$this->event( 'audit-three', 'private-action-name', 'private-target-kind', 'private-unexpected-id', $this->now, array( 'error_code' => 'private-error-code', 'error_category' => 'private-error-category' ) );

		$data = $this->download()->get_data();
		self::assertTrue( $data['runtime']['schema_current'] );
		self::assertSame( 1, $data['health']['campaign_total'] );
		self::assertTrue( $data['health']['mailchimp']['connected'] );
		self::assertSame( 1, $data['health']['background']['counts']['queued'] );
		$events = $data['recent_audit']['events'];
		self::assertCount( 3, $events );
		$sample = $data['recovery_jobs']['jobs'][0];
		self::assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $sample['target_ref'] );
		self::assertSame( 'other', $events[0]['action'] );
		self::assertSame( 'other', $events[0]['target_kind'] );
		self::assertSame( 'other', $events[0]['error_code'] );
		self::assertSame( 'other', $events[0]['error_category'] );
		self::assertSame( 'job_retry', $events[1]['action'] );
		self::assertSame( $sample['job_ref'], $events[1]['target_ref'] );
		self::assertSame( 'campaign_send', $events[2]['action'] );
		self::assertSame( 'provider_failed', $events[2]['error_code'] );
		self::assertSame( 'timeout', $events[2]['error_category'] );
		self::assertSame( $sample['target_ref'], $events[2]['target_ref'] );
		self::assertNotSame( $sample['target_ref'], $sample['job_ref'] );

		$json = wp_json_encode( $data );
		self::assertIsString( $json );
		foreach ( array( self::CAMPAIGN, self::JOB, 'private-', 'subscriber@example.com', 'actor_user_id', 'remote_id', 'account_details', 'context_json', 'payload', 'dedupe_key', 'api_key', 'lease_owner' ) as $private ) {
			self::assertStringNotContainsString( $private, $json );
		}
		$another = $this->download()->get_data();
		self::assertNotSame( $data['bundle_id'], $another['bundle_id'] );
		self::assertNotSame( $sample['target_ref'], $another['recovery_jobs']['jobs'][0]['target_ref'] );
		self::assertSame( $job->to_array(), $jobs->get( self::JOB )?->to_array() );
		self::assertSame( $connection->to_array(), ( new Provider_Connection_Repository() )->get( 'mailchimp' )?->to_array() );
		self::assertSame( 1, ( new Audit_Event_Repository() )->count_for_target( 'campaign', self::CAMPAIGN ) );
	}

	public function test_samples_are_bounded_and_exclude_out_of_window_audit_history(): void {
		$this->event( 'audit-old', 'campaign_archive', 'campaign', self::CAMPAIGN, gmdate( 'Y-m-d\TH:i:s\Z', time() - 2 * DAY_IN_SECONDS ) );
		for ( $i = 0; $i < Support_Bundle::AUDIT_LIMIT + 2; ++$i ) {
			$this->event( 'audit-recent-' . $i, 'campaign_read', 'campaign', self::CAMPAIGN, $this->now );
		}
		$jobs = new Job_Repository();
		for ( $i = 0; $i < Support_Bundle::JOB_LIMIT_PER_STATE + 1; ++$i ) {
			self::assertTrue( $jobs->add( Job::create( 'job-fixture-' . $i, 'reconcile_campaign', 'campaign', self::CAMPAIGN, array(), 5, $this->now, $this->now ) ) );
		}
		$stopped = Job::create( 'job-stopped', 'reconcile_campaign', 'campaign', self::CAMPAIGN, array(), 5, $this->now, $this->now )->to_array();
		$stopped['state'] = Job_State::FAILED;
		self::assertTrue( $jobs->add( Job::from_array( $stopped ) ) );

		$data = $this->download()->get_data();
		self::assertCount( Support_Bundle::AUDIT_LIMIT, $data['recent_audit']['events'] );
		self::assertSame( array( 'campaign_read' ), array_values( array_unique( array_column( $data['recent_audit']['events'], 'action' ) ) ) );
		self::assertCount( Support_Bundle::JOB_LIMIT_PER_STATE + 1, $data['recovery_jobs']['jobs'] );
		self::assertSame( Support_Bundle::JOB_LIMIT_PER_STATE + 1, $data['health']['background']['counts']['queued'] );
		self::assertSame( 1, $data['health']['background']['counts']['failed'] );
	}

	public function test_unavailable_schema_is_reported_without_inventing_operational_counts(): void {
		Storage::update_option( Schema_Manager::OPTION, Schema_Manager::SCHEMA_VERSION - 1 );
		$data = $this->download()->get_data();
		self::assertFalse( $data['runtime']['schema_current'] );
		self::assertNull( $data['health']['campaign_total'] );
		self::assertNull( $data['health']['background']['counts'] );
		self::assertNull( $data['health']['failures']['delivery'] );
		self::assertFalse( $data['recent_audit']['available'] );
		self::assertSame( array(), $data['recent_audit']['events'] );
		self::assertFalse( $data['recovery_jobs']['available'] );
		self::assertSame( array(), $data['recovery_jobs']['jobs'] );
	}

	private function event( string $id, string $action, string $kind, string $target, string $time, array $context = array( 'version' => 1 ) ): void {
		self::assertTrue(
			( new Audit_Event_Repository() )->add(
				Audit_Event::from_array(
					array(
						'schema_version' => Audit_Event::SCHEMA_VERSION,
						'id'             => $id,
						'actor_user_id'  => $this->admin,
						'action'         => $action,
						'target_type'    => $kind,
						'target_id'      => $target,
						'result'         => 'failure',
						'context'        => $context,
						'created_at'     => $time,
					)
				)
			)
		);
	}

	private function download(): WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );
	}

	private function clear_tables(): void {
		global $wpdb;
		foreach ( array_reverse( Schema_Manager::table_names() ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
		}
	}
}
