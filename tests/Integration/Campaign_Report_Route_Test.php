<?php // phpcs:disable Squiz.Commenting.FunctionComment,Generic.Commenting.DocComment.MissingShort,Squiz.Commenting.VariableComment,CampaignBridge.Standard.Sniffs.Database
/**
 * Aggregate campaign reporting through the registered REST route.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Tests\Integration;

use CampaignBridge\Core\Capabilities;
use CampaignBridge\Core\Encryption;
use CampaignBridge\Core\Http_Client;
use CampaignBridge\Domain\Campaign\Campaign;
use CampaignBridge\Domain\Campaign\Provider_Connection;
use CampaignBridge\Domain\Campaign\Remote_Campaign_Reference;
use CampaignBridge\Post_Types\Post_Type_Email_Template;
use CampaignBridge\Repository\Campaign_Repository;
use CampaignBridge\Repository\Provider_Connection_Repository;
use CampaignBridge\Repository\Remote_Campaign_Reference_Repository;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\REST\Campaign_Report_Routes;
use CampaignBridge\REST\Routes;
use CampaignBridge\Tests\Helpers\Test_Case;
use WP_REST_Request;
use WP_REST_Response;

/** Exercises the live-recorded report body through the production gateway, workflow and REST wiring. */
final class Campaign_Report_Route_Test extends Test_Case {
	private const COLLECTION = '/campaignbridge/v1/campaigns';
	private const SENT = 'report-sent';
	private const NOW  = '2026-10-17T12:00:00Z';
	private int $admin;
	private int $template;
	private array|\WP_Error $reply;
	private array $requests = array();
	private $filter;

	public function setUp(): void {
		parent::setUp();
		self::assertTrue( Schema_Manager::migrate() );
		$this->truncate();
		do_action( 'rest_api_init' );
		Routes::register();
		$this->admin = $this->create_test_user( array( 'role' => 'administrator' ) );
		$this->template = $this->factory->post->create( array( 'post_type' => Post_Type_Email_Template::POST_TYPE, 'post_status' => 'publish', 'post_author' => $this->admin ) );
		wp_set_current_user( $this->admin );
		self::assertTrue( ( new Provider_Connection_Repository() )->save( Provider_Connection::create( 'mailchimp', Encryption::encrypt( str_repeat( '0', 32 ) . '-us1' ), '' ) ) );
		$this->campaign( self::SENT, $this->admin );

		$this->reply = $this->fixture( 'report' );
		$this->filter = function ( mixed $preempt, array $args, string $url ): array|\WP_Error {
			$this->requests[] = $url;
			self::assertSame( 'GET', $args['method'] );
			self::assertStringStartsWith( 'https://us1.api.mailchimp.com/3.0/reports/', $url );
			return $this->reply;
		};
		add_filter( 'pre_http_request', $this->filter, 10, 3 );
		Http_Client::use_sleeper( static function ( float $seconds ): void {} );
	}

	public function tearDown(): void {
		global $wpdb;
		Http_Client::use_sleeper( null );
		remove_filter( 'pre_http_request', $this->filter );
		( new Provider_Connection_Repository() )->delete( 'mailchimp' );
		wp_delete_post( $this->template, true );
		$this->truncate();
		$wpdb->query( 'COMMIT' );
		wp_cache_flush();
		parent::tearDown();
	}

	public function test_a_sent_report_is_explicit_authorized_and_preserves_provider_counts_without_changing_state(): void {
		$before = ( new Campaign_Repository() )->get( self::SENT );
		$remote = ( new Remote_Campaign_Reference_Repository() )->get( self::SENT, 'mailchimp' );
		$detail = $this->request( self::COLLECTION . '/' . self::SENT );
		self::assertContains( 'view_report', $detail->get_data()['campaign']['actions'] );
		self::assertSame( 200, $this->request( self::COLLECTION )->get_status() );
		self::assertSame( array(), $this->requests, 'Listing or opening a campaign does not fetch a report.' );

		$now = time();
		$response = $this->report();
		self::assertSame( 200, $response->get_status() );
		$valid = rest_validate_value_from_schema( $response->get_data(), Campaign_Report_Routes::schema(), 'response' );
		self::assertTrue( true === $valid, is_wp_error( $valid ) ? $valid->get_error_message() : '' );
		self::assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$data = $response->get_data();
		self::assertSame( 'mailchimp', $data['provider'] );
		self::assertSame( '2026-10-04T06:06:21Z', $data['sent_at'] );
		self::assertGreaterThanOrEqual( $now, strtotime( $data['fetched_at'] ) );
		self::assertLessThanOrEqual( time(), strtotime( $data['fetched_at'] ) );
		self::assertNull( $data['last_open_at'] );
		self::assertNull( $data['last_click_at'] );
		self::assertSame( array( 'emails_sent' => 1, 'hard_bounces' => 0, 'soft_bounces' => 1, 'opens' => 0, 'unique_opens' => 0, 'clicks' => 0, 'unique_clickers' => 0, 'unsubscribed' => 0, 'abuse_reports' => 0 ), $data['metrics'] );
		self::assertArrayNotHasKey( 'delivered', $data['metrics'], 'The live fixture says delivered but the recipient soft-bounced.' );
		self::assertCount( 1, $this->requests );
		self::assertStringStartsWith( 'https://us1.api.mailchimp.com/3.0/reports/mc0042?fields=', $this->requests[0] );
		self::assertStringNotContainsString( 'share_report', $this->requests[0] );
		self::assertStringNotContainsString( 'timeseries', $this->requests[0] );
		self::assertSame( $before->to_array(), ( new Campaign_Repository() )->get( self::SENT )->to_array() );
		self::assertSame( $remote->to_array(), ( new Remote_Campaign_Reference_Repository() )->get( self::SENT, 'mailchimp' )->to_array() );
	}

	public function test_partial_metrics_are_unavailable_and_response_fields_are_allowlisted(): void {
		$body = json_decode( $this->reply['body'], true );
		unset( $body['emails_sent'], $body['bounces']['hard_bounces'], $body['unsubscribed'] );
		$body['bounces']['soft_bounces'] = -1;
		$body['opens']['opens_total'] = '12';
		$body['opens']['last_open'] = '2026-10-05T01:00:00-07:00';
		$body['clicks']['unique_subscriber_clicks'] = 2;
		$body['clicks']['unique_clicks'] = 9;
		$body['clicks']['last_click'] = '2026-02-30T10:00:00Z';
		$body['share_report'] = array( 'share_password' => 'secret-report-password' );
		$body['recipient'] = 'private@example.test';
		$this->reply['body'] = wp_json_encode( $body );
		$result = $this->report();
		self::assertSame( 200, $result->get_status() );
		$data = $result->get_data();
		foreach ( array( 'emails_sent', 'hard_bounces', 'soft_bounces', 'opens', 'unsubscribed' ) as $missing ) {
			self::assertNull( $data['metrics'][ $missing ] );
		}
		self::assertSame( 2, $data['metrics']['unique_clickers'] );
		self::assertSame( '2026-10-05T08:00:00Z', $data['last_open_at'] );
		self::assertNull( $data['last_click_at'] );
		$encoded = wp_json_encode( $data );
		self::assertStringNotContainsString( 'secret-report-password', $encoded );
		self::assertStringNotContainsString( 'private@example.test', $encoded );
	}

	public function test_wrong_identity_unsent_reports_and_missing_provider_reports_fail_closed(): void {
		$sent = $this->reply;
		foreach ( array( 'id', 'list_id' ) as $field ) {
			$body = json_decode( $sent['body'], true );
			$body[ $field ] = 'wrong-identity';
			$this->reply['body'] = wp_json_encode( $body );
			self::assertSame( 502, $this->report()->get_status() );
		}
		$this->campaign( 'report-inconsistent', $this->admin, 'sent', 'mc0043' );
		$this->reply = $this->fixture( 'draft-report' );
		self::assertSame( 502, $this->report( 'report-inconsistent' )->get_status(), 'A 200 report for a draft must not be presented as a sent report.' );
		$this->reply = $this->fixture( 'missing-report' );
		$error = $this->report();
		self::assertSame( 502, $error->get_status() );
		self::assertSame( 'not_found', $error->get_data()['data']['provider_error']['category'] );
		self::assertArrayNotHasKey( 'metrics', $error->get_data() );
	}

	public function test_the_report_capability_and_campaign_ownership_are_both_required(): void {
		$owner = $this->create_test_user( array( 'role' => 'subscriber' ) );
		get_userdata( $owner )->add_cap( Capabilities::CREATE_CAMPAIGNS );
		$this->campaign( 'report-owned', $owner, 'sent', 'mc0001' );
		wp_set_current_user( $owner );
		self::assertSame( 403, $this->report( 'report-owned' )->get_status() );
		self::assertNotContains( 'view_report', $this->request( self::COLLECTION . '/report-owned' )->get_data()['campaign']['actions'] );
		get_userdata( $owner )->add_cap( Capabilities::VIEW_REPORTS );
		wp_set_current_user( 0 );
		wp_set_current_user( $owner );
		self::assertSame( 403, $this->report()->get_status(), 'A report capability does not grant access to another owner’s campaign.' );
		self::assertSame( array(), $this->requests );
		self::assertContains( 'view_report', $this->request( self::COLLECTION . '/report-owned' )->get_data()['campaign']['actions'] );
		$body = json_decode( $this->reply['body'], true );
		$body['id'] = 'mc0001';
		$this->reply['body'] = wp_json_encode( $body );
		self::assertSame( 200, $this->report( 'report-owned' )->get_status() );
		wp_set_current_user( 0 );
		self::assertSame( 401, $this->report()->get_status() );
		self::assertCount( 1, $this->requests );
	}

	public function test_unsent_and_unconnected_campaigns_are_refused_before_provider_access(): void {
		$this->campaign( 'report-draft', $this->admin, 'provider_draft', 'mc0043' );
		self::assertSame( 409, $this->report( 'report-draft' )->get_status() );
		self::assertNotContains( 'view_report', $this->request( self::COLLECTION . '/report-draft' )->get_data()['campaign']['actions'] );
		( new Provider_Connection_Repository() )->delete( 'mailchimp' );
		self::assertSame( 502, $this->report()->get_status() );
		self::assertSame( array(), $this->requests );
	}

	public function test_provider_rate_limit_and_timeout_are_safe_errors(): void {
		$this->reply = array( 'headers' => array( 'retry-after' => '90' ), 'body' => '{"detail":"private provider error"}', 'response' => array( 'code' => 429 ) );
		$error = $this->report();
		self::assertSame( 429, $error->get_status() );
		self::assertSame( 'campaignbridge_campaign_rate_limited', $error->get_data()['code'] );
		self::assertSame( 90, $error->get_data()['data']['retry_after'] );
		self::assertCount( 1, $this->requests );
		self::assertStringNotContainsString( 'private provider error', wp_json_encode( $error->get_data() ) );
		$this->reply = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		$error = $this->report();
		self::assertSame( 502, $error->get_status() );
		self::assertSame( 'timeout', $error->get_data()['data']['provider_error']['category'] );
		self::assertStringNotContainsString( 'cURL', wp_json_encode( $error->get_data() ) );
		self::assertSame( 'sent', ( new Campaign_Repository() )->get( self::SENT )->state() );
	}

	public function test_report_reads_are_bounded_per_authenticated_user(): void {
		self::start_in_one_rate_window( 15 );
		for ( $i = 0; $i < 10; ++$i ) {
			self::assertSame( 200, $this->report()->get_status() );
		}
		$limited = $this->report();
		self::assertSame( 429, $limited->get_status() );
		self::assertSame( 'rate_limit_exceeded', $limited->get_data()['code'] );
		self::assertCount( 10, $this->requests );
		wp_set_current_user( $this->create_test_user( array( 'role' => 'administrator' ) ) );
		self::assertSame( 200, $this->report()->get_status() );
	}

	private function fixture( string $name ): array {
		$fixture = json_decode( file_get_contents( dirname( __DIR__ ) . '/Fixtures/Mailchimp/reports.json' ), true );
		$record = array_column( $fixture['exchanges'], null, 'name' )[ $name ];
		return array( 'headers' => array(), 'body' => wp_json_encode( $record['body'] ), 'response' => array( 'code' => $record['status'], 'message' => '' ) );
	}

	private function campaign( string $id, int $owner, string $state = 'sent', string $remote = 'mc0042' ): void {
		$data = Campaign::create( $id, $owner, $this->template, 'mailchimp', 'abc123', self::NOW )->to_array();
		$data['state'] = $state;
		self::assertTrue( ( new Campaign_Repository() )->add( Campaign::from_array( $data ) ) );
		self::assertTrue( ( new Remote_Campaign_Reference_Repository() )->add( Remote_Campaign_Reference::from_array( array(
			'schema_version' => Remote_Campaign_Reference::SCHEMA_VERSION,
			'campaign_id' => $id, 'provider' => 'mailchimp', 'remote_id' => $remote, 'observed_state' => $state,
			'cursor' => null, 'observed_at' => self::NOW, 'reconciled_at' => self::NOW,
		) ) ) );
	}

	private function report( string $id = self::SENT ): WP_REST_Response {
		return $this->request( self::COLLECTION . '/' . $id . '/report' );
	}

	private function request( string $path ): WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', $path ) );
	}

	private function truncate(): void {
		global $wpdb;
		foreach ( array_reverse( Schema_Manager::table_names() ) as $table ) {
			$wpdb->query( "DELETE FROM {$table}" );
		}
	}
}
