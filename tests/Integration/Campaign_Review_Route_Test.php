<?php // phpcs:disable Squiz.Commenting.FunctionComment,Generic.Commenting.DocComment.MissingShort,Squiz.Commenting.VariableComment,CampaignBridge.Standard.Sniffs.Database
/**
 * Reviewed snapshot route and review-stage actions.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Tests\Integration;

use CampaignBridge\Core\Capabilities;
use CampaignBridge\Core\Storage;
use CampaignBridge\Cron\Job_Dispatcher;
use CampaignBridge\Domain\Job\Job;
use CampaignBridge\Repository\Campaign_Snapshot_Repository;
use CampaignBridge\Repository\Job_Repository;
use CampaignBridge\Repository\Retention_Policy_Repository;
use CampaignBridge\Post_Types\Post_Type_Email_Template;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\REST\Campaign_Rest_Schema;
use CampaignBridge\REST\Routes;
use CampaignBridge\Tests\Helpers\Test_Case;
use WP_REST_Request;
use WP_REST_Response;

/** Proves the review screen sees exactly the reviewed artifact and the review actions the workflow allows. */
final class Campaign_Review_Route_Test extends Test_Case {
	private const COLLECTION = '/campaignbridge/v1/campaigns';

	private const CONTENT = '<!-- wp:campaignbridge/container --><!-- wp:campaignbridge/section --><!-- wp:paragraph --><p>%s, {{cb:subscriber.first_name}}</p><!-- /wp:paragraph --><!-- /wp:campaignbridge/section --><!-- /wp:campaignbridge/container -->';

	private int $admin_id;
	private int $template_id;

	public function setUp(): void {
		parent::setUp();
		self::assertTrue( Schema_Manager::migrate() );

		global $wpdb;
		foreach ( array_reverse( Schema_Manager::table_names() ) as $table ) {
			$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted isolated test tables.
		}

		do_action( 'rest_api_init' );
		Routes::register();

		$this->admin_id = $this->create_test_user( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		$this->template_id = $this->factory->post->create(
			array(
				'post_type'    => Post_Type_Email_Template::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Review template',
				'post_content' => sprintf( self::CONTENT, 'Reviewed words' ),
				'post_author'  => $this->admin_id,
			)
		);
	}

	public function test_the_reviewed_snapshot_is_the_frozen_artifact_not_live_content(): void {
		$campaign = $this->create();
		$missing  = $this->request( 'GET', $this->route( $campaign['id'], '/reviewed-snapshot' ) );
		self::assertSame( 409, $missing->get_status() );
		self::assertSame( 'campaignbridge_campaign_missing_snapshot', $missing->get_data()['code'] );

		$snapshot = $this->request( 'POST', $this->route( $campaign['id'], '/snapshot' ), array( 'expected_version' => 1 ) );
		self::assertSame( 200, $snapshot->get_status() );

		wp_update_post(
			array(
				'ID'           => $this->template_id,
				'post_content' => sprintf( self::CONTENT, 'Later live edit' ),
			)
		);

		$reviewed = $this->request( 'GET', $this->route( $campaign['id'], '/reviewed-snapshot' ) );
		self::assertSame( 200, $reviewed->get_status() );
		$this->assert_schema( Campaign_Rest_Schema::reviewed_snapshot_result(), $reviewed );
		self::assertSame( 'no-store', $reviewed->get_headers()['Cache-Control'] );
		$artifact = $reviewed->get_data()['artifact'];
		self::assertStringContainsString( 'Reviewed words', $artifact['html'] );
		self::assertStringNotContainsString( 'Later live edit', $artifact['html'] );
		self::assertSame( $snapshot->get_data()['snapshot']['fingerprint'], $artifact['fingerprint'] );
		self::assertSame( $snapshot->get_data()['snapshot']['id'], $reviewed->get_data()['snapshot']['id'] );
		self::assertStringContainsString( '{{cb:subscriber.first_name}}', $artifact['html'], 'The artifact keeps canonical tokens.' );
		self::assertNotNull( $artifact['sample'] );
		self::assertStringNotContainsString( '{{cb:', $artifact['sample']['html'], 'The sample shows synthetic values instead.' );

		$live = $this->request( 'POST', $this->route( $campaign['id'], '/preview' ) );
		self::assertStringContainsString( 'Later live edit', $live->get_data()['preview']['html'], 'The live preview is a different, unreviewed view.' );
	}

	public function test_review_actions_follow_the_state_machine_and_approval_authority(): void {
		$campaign = $this->create();
		self::assertSame( array( 'edit', 'snapshot', 'archive', 'duplicate' ), $campaign['actions'] );

		$snapshot = $this->request( 'POST', $this->route( $campaign['id'], '/snapshot' ), array( 'expected_version' => 1 ) )->get_data()['campaign'];
		self::assertSame( array( 'edit', 'snapshot', 'submit', 'archive', 'duplicate' ), $snapshot['actions'] );

		$submitted = $this->request( 'POST', $this->route( $campaign['id'], '/submit' ), array( 'expected_version' => $snapshot['version'] ) )->get_data()['campaign'];
		self::assertSame( 'ready_for_review', $submitted['state'] );
		self::assertSame( array( 'edit', 'snapshot', 'approve', 'archive', 'duplicate' ), $submitted['actions'] );

		$approved = $this->request( 'POST', $this->route( $campaign['id'], '/approve' ), array( 'expected_version' => $submitted['version'] ) )->get_data()['campaign'];
		self::assertSame( 'approved', $approved['state'] );
		self::assertSame( array( 'edit', 'snapshot', 'revoke_approval', 'archive', 'duplicate' ), $approved['actions'] );

		$revoked = $this->request( 'POST', $this->route( $campaign['id'], '/revoke-approval' ), array( 'expected_version' => $approved['version'] ) )->get_data()['campaign'];
		self::assertSame( 'ready_for_review', $revoked['state'] );
	}

	public function test_approve_is_not_offered_without_approval_authority(): void {
		$author = $this->create_test_user( array( 'role' => 'subscriber' ) );
		$user   = get_userdata( $author );
		$user->add_cap( Capabilities::CREATE_CAMPAIGNS );
		$user->add_cap( Capabilities::EDIT_TEMPLATES );
		wp_set_current_user( $author );
		$template  = $this->factory->post->create(
			array(
				'post_type'    => Post_Type_Email_Template::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => sprintf( self::CONTENT, 'Author words' ),
				'post_author'  => $author,
			)
		);
		$campaign  = $this->request( 'POST', self::COLLECTION, array( 'template_id' => $template ) )->get_data()['campaign'];
		$snapshot  = $this->request( 'POST', $this->route( $campaign['id'], '/snapshot' ), array( 'expected_version' => 1 ) )->get_data()['campaign'];
		$submitted = $this->request( 'POST', $this->route( $campaign['id'], '/submit' ), array( 'expected_version' => $snapshot['version'] ) )->get_data()['campaign'];

		self::assertSame( 'ready_for_review', $submitted['state'] );
		self::assertNotContains( 'approve', $submitted['actions'] );
		self::assertSame( 403, $this->request( 'POST', $this->route( $campaign['id'], '/approve' ), array( 'expected_version' => $submitted['version'] ) )->get_status() );

		wp_set_current_user( $this->admin_id );
		$other = $this->create_test_user( array( 'role' => 'subscriber' ) );
		get_userdata( $other )->add_cap( Capabilities::CREATE_CAMPAIGNS );
		wp_set_current_user( $other );
		self::assertSame( 403, $this->request( 'GET', $this->route( $campaign['id'], '/reviewed-snapshot' ) )->get_status(), 'Another author cannot read the reviewed artifact.' );
	}

	/** A manager's explicit policy controls expiration after an additive upgrade. */
	public function test_archived_content_expires_only_on_a_background_tick(): void {
		global $wpdb;
		$campaign = $this->snapshot_campaign( true );
		$id       = $campaign['active_snapshot_id'];
		$repo     = new Campaign_Snapshot_Repository();
		$policy   = new Retention_Policy_Repository();
		$raw      = $repo->get( $id );
		self::assertNotNull( $raw );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX expired_created, DROP COLUMN content_expired_at', Schema_Manager::table( 'campaign_snapshots' ) ) );
		Storage::update_option( Schema_Manager::OPTION, 11 );
		self::assertTrue( Schema_Manager::migrate() );
		self::assertSame( $raw->to_array(), $repo->get( $id )?->to_array() );
		self::assertFalse( $repo->content_expired( $id, $campaign['id'] ) );

		Storage::update_option(
			Retention_Policy_Repository::OPTION,
			array(
				'job_days'   => 'forever',
				'audit_days' => 'forever',
			)
		);
		Job_Dispatcher::run_batch();
		self::assertNotNull( $repo->get( $id ), 'Legacy settings retain archived content.' );
		self::assertTrue(
			$policy->save(
				array(
					'job_days'               => 'forever',
					'audit_days'             => 'forever',
					'archived_artifact_days' => '30d',
				)
			)
		);
		self::assertFalse(
			$policy->save(
				array(
					'job_days'               => 'forever',
					'audit_days'             => 'forever',
					'archived_artifact_days' => null,
				)
			)
		);
		self::assertNotNull( $repo->get( $id ), 'Saving settings does not expire content.' );

		Job_Dispatcher::run_batch();
		self::assertNull( $repo->get( $id ) );
		self::assertTrue( $repo->content_expired( $id, $campaign['id'] ) );
		self::assertFalse( $repo->content_expired( $id, 'another-campaign' ) );
		self::assertSame( array(), $repo->for_campaign( $campaign['id'] ) );
		self::assertFalse( $repo->add( $raw ), 'Expired revision identities cannot be reused.' );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', Schema_Manager::table( 'campaign_snapshots' ), $id ), ARRAY_A );
		self::assertSame( $raw->artifact()->fingerprint(), $row['artifact_fingerprint'] );
		self::assertSame( '{}', $row['review_input'] );
		self::assertSame( '', $row['artifact_html'] );
		self::assertSame( '', $row['artifact_text'] );
		self::assertSame( '[]', $row['assets_json'] );
		self::assertNull( $row['envelope'] );
		self::assertNotNull( $row['content_expired_at'] );
		$expired = $this->request( 'GET', $this->route( $campaign['id'], '/reviewed-snapshot' ) );
		self::assertSame( 410, $expired->get_status() );
		self::assertSame( 'campaignbridge_campaign_snapshot_expired', $expired->get_data()['code'] );
		self::assertSame( $campaign, $this->request( 'GET', $this->route( $campaign['id'], '' ) )->get_data()['campaign'] );
		Storage::delete_option( Retention_Policy_Repository::OPTION );
	}

	/** Retain active campaigns, recent archives, and any campaign with recovery evidence. */
	public function test_expiration_is_bounded_and_preserves_delivery_and_recovery_evidence(): void {
		global $wpdb;
		$repo     = new Campaign_Snapshot_Repository();
		$eligible = array( $this->snapshot_campaign( true ), $this->snapshot_campaign( true ) );
		$active   = $this->snapshot_campaign( false );
		$boundary = $this->snapshot_campaign( true );
		$remote   = $this->snapshot_campaign( true );
		$attempt  = $this->snapshot_campaign( true );
		$job      = $this->snapshot_campaign( true );
		$lock     = $this->snapshot_campaign( true );
		$cutoff   = '2025-01-01T00:00:00Z';
		$now      = '2026-01-01T00:00:00Z';
		$wpdb->update( Schema_Manager::table( 'campaigns' ), array( 'updated_at' => '2025-01-01 00:00:00' ), array( 'id' => $boundary['id'] ) );
		self::assertSame(
			1,
			$wpdb->insert(
				Schema_Manager::table( 'remote_campaigns' ),
				array(
					'campaign_id'    => $remote['id'],
					'provider'       => 'mailchimp',
					'remote_id'      => 'remote-fixture',
					'observed_state' => 'draft',
					'observed_at'    => '2024-01-01 00:00:00',
				)
			)
		);
		self::assertSame(
			1,
			$wpdb->insert(
				Schema_Manager::table( 'delivery_attempts' ),
				array(
					'id'           => 'attempt-fixture',
					'campaign_id'  => $attempt['id'],
					'operation'    => 'create_draft',
					'status'       => 'failed',
					'retryability' => 'retryable',
					'created_at'   => '2024-01-01 00:00:00',
					'updated_at'   => '2024-01-01 00:00:00',
				)
			)
		);
		self::assertTrue( ( new Job_Repository() )->add( Job::create( 'retention-recovery', 'fixture', 'campaign', $job['id'], array(), 5, $now, $now ) ) );
		self::assertSame(
			1,
			$wpdb->insert(
				Schema_Manager::table( 'locks' ),
				array(
					'lock_name'   => 'campaign:' . $lock['id'],
					'owner'       => 'fixture-worker',
					'purpose'     => 'reconcile',
					'acquired_at' => '2026-01-01 00:00:00',
					'expires_at'  => '2026-01-01 00:01:00',
				)
			)
		);

		self::assertSame( 1, $repo->expire_archived( $cutoff, $now, 1 ) );
		self::assertSame( 1, $repo->expire_archived( $cutoff, $now, 1 ) );
		self::assertSame( 0, $repo->expire_archived( $cutoff, $now, 1 ) );
		foreach ( $eligible as $campaign ) {
			self::assertTrue( $repo->content_expired( $campaign['active_snapshot_id'], $campaign['id'] ) );
		}
		foreach ( array( $active, $boundary, $remote, $attempt, $job, $lock ) as $campaign ) {
			self::assertNotNull( $repo->get( $campaign['active_snapshot_id'] ), $campaign['id'] );
		}
	}

	/** @return array<string, mixed> */
	private function snapshot_campaign( bool $archive ): array {
		global $wpdb;
		$campaign = $this->create();
		$response = $this->request( 'POST', $this->route( $campaign['id'], '/snapshot' ), array( 'expected_version' => 1 ) );
		self::assertSame( 200, $response->get_status() );
		$campaign = $response->get_data()['campaign'];
		if ( $archive ) {
			$response = $this->request( 'POST', $this->route( $campaign['id'], '/archive' ), array( 'expected_version' => $campaign['version'] ) );
			self::assertSame( 200, $response->get_status() );
		}
		$wpdb->update(
			Schema_Manager::table( 'campaigns' ),
			array(
				'created_at' => '2024-01-01 00:00:00',
				'updated_at' => '2024-01-01 00:00:00',
			),
			array( 'id' => $campaign['id'] )
		);
		return $this->request( 'GET', $this->route( $campaign['id'], '' ) )->get_data()['campaign'];
	}

	public function test_the_route_publishes_its_schema(): void {
		$campaign = $this->create();
		self::assertSame( 'campaignbridge-campaign-reviewed-snapshot', $this->request( 'OPTIONS', $this->route( $campaign['id'], '/reviewed-snapshot' ) )->get_data()['schema']['title'] ?? null );
		self::assertSame( 'campaignbridge-campaign-snapshot-result', $this->request( 'OPTIONS', $this->route( $campaign['id'], '/snapshot' ) )->get_data()['schema']['title'] ?? null, 'The snapshot action keeps its own schema.' );
	}

	/** @return array<string, mixed> */
	private function create(): array {
		$response = $this->request( 'POST', self::COLLECTION, array( 'template_id' => $this->template_id ) );
		self::assertSame( 201, $response->get_status() );

		return $response->get_data()['campaign'];
	}

	private function route( string $id, string $suffix ): string {
		return self::COLLECTION . '/' . $id . $suffix;
	}

	/** @param array<string, mixed> $schema Published response schema. */
	private function assert_schema( array $schema, WP_REST_Response $response ): void {
		$valid = rest_validate_value_from_schema( $response->get_data(), $schema, 'response' );
		self::assertTrue( true === $valid, is_wp_error( $valid ) ? $valid->get_error_message() : '' );
	}

	/** @param array<string, mixed> $params Request parameters. */
	private function request( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}
}
