<?php // phpcs:disable Squiz.Commenting.FunctionComment,Generic.Commenting.DocComment.MissingShort,Squiz.Commenting.VariableComment,CampaignBridge.Standard.Sniffs.Database
/**
 * Site Health signals, wiring, redaction, and parity with the Status screen.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Tests\Integration;

use CampaignBridge\Admin\Controllers\Status_Controller;
use CampaignBridge\Admin\Health_Checks;
use CampaignBridge\Admin\Site_Health;
use CampaignBridge\Core\Encryption;
use CampaignBridge\Core\Storage;
use CampaignBridge\Cron\Job_Dispatcher;
use CampaignBridge\Domain\Campaign\Campaign;
use CampaignBridge\Domain\Campaign\Delivery_Attempt;
use CampaignBridge\Domain\Campaign\Provider_Connection;
use CampaignBridge\Domain\Job\Job;
use CampaignBridge\Domain\Job\Job_State;
use CampaignBridge\Repository\Campaign_Repository;
use CampaignBridge\Repository\Delivery_Attempt_Repository;
use CampaignBridge\Repository\Job_Repository;
use CampaignBridge\Repository\Provider_Connection_Repository;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\Services\Health\Health_Snapshot;
use CampaignBridge\Tests\Helpers\Test_Case;

final class Site_Health_Test extends Test_Case {
	private int $admin;
	private string $now;
	private int $requests = 0;
	private \Closure $http;
	private object|false $original_tick;

	public function setUp(): void {
		parent::setUp();
		self::assertTrue( Schema_Manager::migrate() );
		$this->clear_tables();
		( new Provider_Connection_Repository() )->delete( 'mailchimp' );
		$this->admin = $this->create_test_user( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->now = gmdate( 'Y-m-d\TH:i:s\Z' );
		$this->original_tick = wp_get_scheduled_event( Job_Dispatcher::HOOK );
		$this->schedule( time() + 60 );
		$this->http = function (): \WP_Error {
			++$this->requests;
			return new \WP_Error( 'unexpected_health_request', 'Site Health must not use the network.' );
		};
		add_filter( 'pre_http_request', $this->http );
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', $this->http );
		self::assertSame( 0, $this->requests, 'Health reporting must never contact a provider.' );
		( new Provider_Connection_Repository() )->delete( 'mailchimp' );
		Storage::update_option( Schema_Manager::OPTION, Schema_Manager::SCHEMA_VERSION );
		$this->clear_tables();
		Job_Dispatcher::unschedule();
		if ( false !== $this->original_tick ) {
			wp_schedule_event( $this->original_tick->timestamp, $this->original_tick->schedule, Job_Dispatcher::HOOK, $this->original_tick->args );
		}
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		parent::tearDown();
	}

	public function test_hooks_register_six_lazy_read_only_tests_and_preserve_other_plugins(): void {
		self::assertNotFalse( has_filter( 'site_status_tests', array( Site_Health::class, 'tests' ) ) );
		self::assertNotFalse( has_filter( 'debug_information', array( Site_Health::class, 'debug_information' ) ) );
		$original = array( 'direct' => array( 'other_plugin' => array( 'label' => 'Other' ) ), 'async' => array( 'external' => array() ) );
		$tests = apply_filters( 'site_status_tests', $original );
		self::assertCount( 7, $tests['direct'] );
		self::assertSame( $original['async'], $tests['async'] );
		foreach ( Health_Checks::definitions() as $key => $label ) {
			self::assertIsCallable( $tests['direct'][ 'campaignbridge_' . $key ]['test'] );
			self::assertTrue( $tests['direct'][ 'campaignbridge_' . $key ]['skip_cron'] );
		}
	}

	public function test_a_healthy_site_reports_good_states_and_recovery_links(): void {
		foreach ( $this->results() as $key => $result ) {
			self::assertSame( 'good', $result['status'], $key );
			self::assertSame( 'campaignbridge_' . $key, $result['test'] );
			self::assertSame( 'CampaignBridge', $result['badge']['label'] );
			self::assertStringContainsString( '<a href=', $result['actions'] );
		}
	}

	public function test_a_missing_or_overdue_cron_tick_is_reported(): void {
		Job_Dispatcher::unschedule();
		self::assertSame( 'recommended', $this->results()['cron']['status'] );
		$this->schedule( time() - 600 );
		self::assertSame( 'recommended', $this->results()['cron']['status'] );
		$this->schedule( time() - 60 );
		self::assertSame( 'good', $this->results()['cron']['status'], 'One delayed tick is within the grace period.' );
	}

	public function test_disabled_wp_cron_does_not_flag_a_timely_external_cron(): void {
		// The WordPress test bootstrap already disables traffic-triggered cron.
		self::assertTrue( ( new Health_Snapshot() )->read()['jobs']['cron_disabled'] );
		self::assertSame( 'good', $this->results()['cron']['status'] );
	}

	public function test_overdue_jobs_expired_leases_and_dead_jobs_are_reported_from_storage(): void {
		$ago = gmdate( 'Y-m-d\TH:i:s\Z', time() - 600 );
		$this->job( 'job-held', 'queued', 0, null, $ago, 'health_job' );
		$this->job( 'job-waiting', 'queued', 0, null, $ago, 'health_job' );
		$jobs = new Job_Repository();
		self::assertCount( 1, $jobs->claim( 'worker-stopped', $ago, $ago, 1 ) );
		$this->job( 'job-dead', 'dead', 3, 'attempts_exhausted', null, 'health_job' );
		$health = ( new Health_Snapshot() )->read();
		self::assertSame( 1, $health['jobs']['overdue'] );
		self::assertSame( 1, $health['jobs']['expired_leases'] );
		self::assertSame( 1, $health['jobs']['counts']['dead'] );
		self::assertSame( 'recommended', $this->results()['jobs']['status'] );
	}

	public function test_connection_state_distinguishes_unchecked_failed_and_successful_verification(): void {
		$connection = Provider_Connection::create( 'mailchimp', Encryption::encrypt( 'private-credential' ) );
		$store = new Provider_Connection_Repository();
		self::assertTrue( $store->save( $connection ) );
		self::assertSame( 'recommended', $this->results()['connection']['status'] );
		self::assertTrue( $store->save( $connection->with_verification( false, $this->now ) ) );
		self::assertSame( 'recommended', $this->results()['connection']['status'] );
		self::assertTrue( $store->save( $connection->with_verification( true, $this->now ) ) );
		self::assertSame( 'good', $this->results()['connection']['status'] );
		self::assertStringContainsString( $this->now, $this->results()['connection']['description'] );
		self::assertStringContainsString( 'tab=providers', $this->results()['connection']['actions'] );
	}

	public function test_repeated_delivery_failures_have_a_time_window_and_threshold(): void {
		$this->campaign( 'campaign-delivery', 'draft' );
		$this->attempt( 'attempt-one', 'failed', $this->now );
		$this->attempt( 'attempt-two', 'unknown', $this->now );
		$this->attempt( 'attempt-success', 'succeeded', $this->now );
		$this->attempt( 'attempt-old', 'failed', gmdate( 'Y-m-d\TH:i:s\Z', time() - 90000 ) );
		self::assertSame( 'good', $this->results()['failures']['status'] );
		$this->attempt( 'attempt-three', 'failed', $this->now );
		self::assertSame( 3, ( new Health_Snapshot() )->read()['failures']['delivery'] );
		self::assertSame( 'recommended', $this->results()['failures']['status'] );
	}

	public function test_repeated_reconciliation_failures_exclude_current_claims_waits_and_operator_cancellations(): void {
		$this->job( 'job-repeated', 'claimed', 3, 'provider_failed' );
		self::assertSame( 2, ( new Health_Snapshot() )->read()['failures']['reconciliation'] );
		self::assertSame( 'good', $this->results()['failures']['status'] );
		$this->job( 'job-wait', 'queued', 0, null );
		$this->job( 'job-cancelled', 'failed', 5, 'cancelled_by_operator' );
		$this->job( 'job-old', 'dead', 5, 'provider_failed', gmdate( 'Y-m-d\TH:i:s\Z', time() - 90000 ) );
		self::assertSame( 2, ( new Health_Snapshot() )->read()['failures']['reconciliation'] );
		$this->job( 'job-retry', 'queued', 1, 'provider_failed' );
		self::assertSame( 'recommended', $this->results()['failures']['status'] );
	}

	public function test_unknown_campaigns_need_attention_but_normal_sending_campaigns_do_not(): void {
		$this->campaign( 'campaign-sending', 'sending' );
		self::assertSame( 'good', $this->results()['campaigns']['status'] );
		$this->campaign( 'campaign-unknown', 'unknown' );
		self::assertSame( 'recommended', $this->results()['campaigns']['status'] );
		self::assertSame( 1, ( new Health_Snapshot() )->read()['unknown_campaigns'] );
	}

	public function test_manual_reconciliation_errors_count_but_expected_refusals_do_not(): void {
		$cases = array(
			array( 'failure', 'reconciliation_required', $this->now, $this->admin ),
			array( 'failure', 'conflict', $this->now, $this->admin ),
			array( 'denied', 'forbidden', $this->now, $this->admin ),
			array( 'failure', 'provider_failed', gmdate( 'Y-m-d\TH:i:s\Z', time() - 90000 ), $this->admin ),
			array( 'failure', 'provider_failed', $this->now, null ),
			array( 'failure', 'provider_failed', $this->now, $this->admin ),
			array( 'failure', 'persistence_failed', $this->now, $this->admin ),
		);
		foreach ( $cases as $index => list( $result, $code, $time, $actor ) ) {
			self::assertTrue( ( new \CampaignBridge\Repository\Audit_Event_Repository() )->add( \CampaignBridge\Domain\Campaign\Audit_Event::from_array( array(
				'schema_version' => 1, 'id' => 'audit-manual-' . $index, 'actor_user_id' => $actor,
				'action' => 'campaign_reconcile', 'target_type' => 'campaign', 'target_id' => 'campaign-one',
				'result' => $result, 'context' => array( 'error_code' => $code ), 'created_at' => $time,
			) ) ) );
		}
		self::assertSame( 2, ( new Health_Snapshot() )->read()['failures']['manual_reconciliation'] );
		self::assertSame( 'good', $this->results()['failures']['status'] );
		self::assertTrue( ( new \CampaignBridge\Repository\Audit_Event_Repository() )->add( \CampaignBridge\Domain\Campaign\Audit_Event::from_array( array(
			'schema_version' => 1, 'id' => 'audit-contradiction', 'actor_user_id' => $this->admin,
			'action' => 'campaign_reconcile', 'target_type' => 'campaign', 'target_id' => 'campaign-one',
			'result' => 'unknown', 'context' => array( 'error_code' => 'reconciliation_required' ), 'created_at' => $this->now,
		) ) ) );
		self::assertSame( 3, ( new Health_Snapshot() )->read()['failures']['manual_reconciliation'] );
		self::assertSame( 'recommended', $this->results()['failures']['status'] );
	}

	public function test_stopped_watch_counts_are_not_limited_to_the_first_200_campaigns(): void {
		for ( $i = 0; $i < 201; ++$i ) {
			$id = sprintf( 'campaign-%03d', $i );
			$this->campaign( $id, 'sending' );
			$this->job( 'job-' . $id, 200 === $i ? 'failed' : 'queued', 200 === $i ? 1 : 0, 200 === $i ? 'missing' : null, null, 'reconcile_campaign', $id );
		}
		self::assertSame( 1, ( new Health_Snapshot() )->read()['jobs']['stopped_watches'] );
		self::assertSame( 'recommended', $this->results()['campaigns']['status'] );
	}

	public function test_an_active_watch_takes_precedence_and_a_campaign_change_releases_a_stopped_watch(): void {
		$this->campaign( 'campaign-watched', 'sending' );
		$this->job( 'job-failed', 'failed', 1, 'missing', null, 'reconcile_campaign', 'campaign-watched' );
		self::assertSame( 1, ( new Health_Snapshot() )->read()['jobs']['stopped_watches'] );
		$this->job( 'job-active', 'queued', 0, null, null, 'reconcile_campaign', 'campaign-watched' );
		self::assertSame( 0, ( new Health_Snapshot() )->read()['jobs']['stopped_watches'] );
		$this->campaign( 'campaign-changed', 'sending', gmdate( 'Y-m-d\TH:i:s\Z', time() + 10 ) );
		$this->job( 'job-before-change', 'failed', 1, 'missing', null, 'reconcile_campaign', 'campaign-changed' );
		self::assertSame( 0, ( new Health_Snapshot() )->read()['jobs']['stopped_watches'] );
	}

	public function test_schema_drift_is_critical_and_unreadable_counts_are_not_reported_healthy(): void {
		Storage::update_option( Schema_Manager::OPTION, Schema_Manager::SCHEMA_VERSION - 1 );
		$results = $this->results();
		self::assertSame( 'critical', $results['schema']['status'] );
		foreach ( array( 'jobs', 'failures', 'campaigns' ) as $key ) {
			self::assertSame( 'recommended', $results[ $key ]['status'] );
		}
		$info = apply_filters( 'debug_information', array() )['campaignbridge']['fields'];
		self::assertSame( 'Unavailable', $info['overdue_jobs']['value'] );
	}

	public function test_status_screen_uses_the_same_results_and_displays_recovery_links(): void {
		Job_Dispatcher::unschedule();
		$this->campaign( 'campaign-uncertain', 'unknown' );
		$data = ( new Status_Controller() )->get_data();
		$results = $this->results();
		foreach ( $results as $key => $result ) {
			self::assertSame( $result['status'], $data['health']['checks'][ $key ]['status'] );
		}
		global $screen;
		$previous = $screen;
		$screen = new class( $data ) {
			public function __construct( private readonly array $data ) {}
			public function get( string $key, mixed $default ): mixed { return $this->data[ $key ] ?? $default; }
			public function asset_enqueue_style( string $handle, string $path ): void {}
		};
		ob_start();
		try {
			require \CampaignBridge_Plugin::path() . 'includes/Admin/Screens/status.php';
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			$screen = $previous;
		}
		self::assertStringContainsString( esc_html( $results['cron']['label'] ), $html );
		self::assertStringContainsString( esc_html( $results['campaigns']['label'] ), $html );
		self::assertStringContainsString( 'page=campaignbridge-campaigns', $html );
	}

	public function test_debug_information_uses_an_allowlist_even_when_stored_records_contain_private_values(): void {
		$connection = Provider_Connection::create( 'mailchimp', Encryption::encrypt( 'private-credential' ), 'subscriber@example.com' )
			->with_verification( true, $this->now, array( 'email' => 'subscriber@example.com', 'raw_response' => 'private-body' ) );
		self::assertTrue( ( new Provider_Connection_Repository() )->save( $connection ) );
		$job = Job::create( 'job-private', 'health_job', 'private_target', 'subscriber@example.com', array( 'body' => 'private-body' ), 5, $this->now, $this->now );
		self::assertTrue( ( new Job_Repository() )->add( $job ) );
		$info = apply_filters( 'debug_information', array( 'third-party' => array( 'label' => 'Existing' ) ) );
		self::assertArrayHasKey( 'third-party', $info );
		$encoded = wp_json_encode( $info['campaignbridge'] );
		foreach ( array( 'private-credential', $connection->api_key(), 'subscriber@example.com', 'private-body', 'raw_response', 'job-private', 'Authorization' ) as $private ) {
			self::assertStringNotContainsString( $private, $encoded );
		}
		self::assertArrayNotHasKey( 'payload', $info['campaignbridge']['fields'] );
	}

	public function test_malformed_verification_timestamps_are_not_copied_into_debug_output(): void {
		$connection = Provider_Connection::create( 'mailchimp', Encryption::encrypt( 'private-credential' ) )->with_verification( true, 'subscriber@example.com' );
		self::assertTrue( ( new Provider_Connection_Repository() )->save( $connection ) );
		self::assertSame( 'recommended', $this->results()['connection']['status'] );
		self::assertStringNotContainsString( 'subscriber@example.com', wp_json_encode( apply_filters( 'debug_information', array() ) ) );
	}

	public function test_unprivileged_users_cannot_read_aggregates_or_reuse_a_privileged_callback(): void {
		$tests = apply_filters( 'site_status_tests', array() );
		$callback = $tests['direct']['campaignbridge_jobs']['test'];
		wp_set_current_user( $this->create_test_user( array( 'role' => 'subscriber' ) ) );
		self::assertSame( array(), apply_filters( 'site_status_tests', array() ) );
		self::assertSame( array(), apply_filters( 'debug_information', array() ) );
		self::assertSame( array(), $callback() );
	}

	public function test_checks_share_one_snapshot_and_have_a_bounded_query_budget(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		$tests = apply_filters( 'site_status_tests', array() );
		foreach ( $tests['direct'] as $test ) { ( $test['test'] )(); }
		self::assertLessThanOrEqual( 25, $wpdb->num_queries - $before );
		$after = $wpdb->num_queries;
		foreach ( $tests['direct'] as $test ) { ( $test['test'] )(); }
		self::assertSame( $after, $wpdb->num_queries, 'The same evaluation reuses its snapshot.' );
	}

	private function results(): array {
		$tests = apply_filters( 'site_status_tests', array() );
		$results = array();
		foreach ( Health_Checks::definitions() as $key => $label ) {
			$results[ $key ] = ( $tests['direct'][ 'campaignbridge_' . $key ]['test'] )();
		}
		return $results;
	}

	private function schedule( int $timestamp ): void {
		Job_Dispatcher::unschedule();
		self::assertNotWPError( wp_schedule_event( $timestamp, Job_Dispatcher::SCHEDULE, Job_Dispatcher::HOOK, array(), true ) );
	}

	private function campaign( string $id, string $state, ?string $updated = null ): void {
		$campaign = Campaign::from_array( array_merge( Campaign::create( $id, $this->admin, 1, 'mailchimp', 'audience', $this->now )->to_array(), array( 'state' => $state, 'updated_at' => $updated ?? $this->now ) ) );
		self::assertTrue( ( new Campaign_Repository() )->add( $campaign ) );
	}

	private function job( string $id, string $state, int $attempts, ?string $error, ?string $time = null, string $type = 'reconcile_campaign', string $target = '' ): void {
		$target = '' === $target ? $id : $target;
		$time ??= $this->now;
		$job = Job::from_array( array_merge( Job::create( $id, $type, 'campaign', $target, array(), 5, $time, $time )->to_array(), array(
			'state' => $state, 'attempts' => $attempts, 'last_error' => $error,
			'dedupe_key' => Job_State::is_active( $state ) ? $type . ':campaign:' . $target : null,
			'lease_owner' => 'claimed' === $state ? 'worker' : null,
			'lease_expires_at' => 'claimed' === $state ? $time : null,
		) ) );
		self::assertTrue( ( new Job_Repository() )->add( $job ) );
		// add() stores queued-work metadata; these fields represent subsequent worker results.
		global $wpdb;
		$wpdb->update( Schema_Manager::table( 'jobs' ), array(
			'last_error' => $job->last_error(), 'lease_owner' => $job->lease_owner(),
			'lease_expires_at' => null === $job->lease_expires_at() ? null : str_replace( array( 'T', 'Z' ), array( ' ', '' ), $job->lease_expires_at() ),
		), array( 'id' => $id ) );
	}

	private function attempt( string $id, string $status, string $time ): void {
		$attempt = Delivery_Attempt::from_array( array( 'schema_version' => 1, 'id' => $id, 'campaign_id' => 'campaign-delivery', 'operation' => 'send', 'idempotency_key' => $id, 'status' => $status, 'retryability' => 'not_retryable', 'remote_correlation' => null, 'created_at' => $time, 'updated_at' => $time ) );
		self::assertTrue( ( new Delivery_Attempt_Repository() )->add( $attempt ) );
	}

	private function clear_tables(): void {
		global $wpdb;
		foreach ( array_reverse( Schema_Manager::table_names() ) as $table ) {
			$wpdb->query( "DELETE FROM {$table}" );
		}
	}
}
