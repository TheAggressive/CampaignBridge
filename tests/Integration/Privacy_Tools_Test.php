<?php // phpcs:disable Squiz.Commenting.FunctionComment,Generic.Commenting.DocComment.MissingShort,CampaignBridge.Standard.Sniffs.Database
/**
 * Native WordPress privacy request integration tests.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Tests\Integration;

use CampaignBridge\Admin\Privacy_Tools;
use CampaignBridge\Core\Storage;
use CampaignBridge\Core\Storage_Prefixes;
use CampaignBridge\Domain\Campaign\Audit_Event;
use CampaignBridge\Domain\Campaign\Campaign;
use CampaignBridge\Domain\Campaign\Campaign_Snapshot;
use CampaignBridge\Domain\Campaign\Campaign_State;
use CampaignBridge\Domain\Email\Compiled_Artifact;
use CampaignBridge\Domain\Email\Review_Input;
use CampaignBridge\Post_Types\Post_Type_Email_Template;
use CampaignBridge\Repository\Audit_Event_Repository;
use CampaignBridge\Repository\Campaign_Repository;
use CampaignBridge\Repository\Campaign_Snapshot_Repository;
use CampaignBridge\Repository\Onboarding_Dismissal_Repository;
use CampaignBridge\Repository\Post_Snapshot_Repository;
use CampaignBridge\Repository\Privacy_Repository;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\Tests\Helpers\Test_Case;
use CampaignBridge\Workflow\Email\Template_Preview;

final class Privacy_Tools_Test extends Test_Case {
	private const EMAIL = 'subject@example.test';
	private const OTHER = 'other@example.test';
	private const NOW   = '2026-10-01T00:00:00Z';

	private int $subject;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		self::assertTrue( Schema_Manager::migrate() );
		global $wpdb;
		foreach ( array_reverse( Schema_Manager::table_names() ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
		}
		$this->subject = self::factory()->user->create(
			array(
				'user_email' => self::EMAIL,
				'role'       => 'editor',
			)
		);
		$this->other   = self::factory()->user->create(
			array(
				'user_email' => self::OTHER,
				'role'       => 'administrator',
			)
		);
		wp_set_current_user( $this->other );
	}

	public function test_plugin_registers_native_privacy_callbacks(): void {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		self::assertSame( array( Privacy_Tools::class, 'export' ), $exporters['campaignbridge']['callback'] );
		self::assertSame( array( Privacy_Tools::class, 'erase' ), $erasers['campaignbridge']['callback'] );
		self::assertNotFalse( has_action( 'admin_init', array( Privacy_Tools::class, 'policy_content' ) ) );
	}

	public function test_the_privacy_policy_guide_describes_provider_and_erasure_boundaries(): void {
		set_current_screen( 'privacy' );
		// Exercise admin_init in PHPUnit without emitting HTTP response headers.
		$referrer = remove_action( 'admin_init', 'wp_admin_headers' );
		$frame    = remove_action( 'admin_init', 'send_frame_options_header' );
		try {
			do_action( 'admin_init' );
			$property = new \ReflectionProperty( \WP_Privacy_Policy_Content::class, 'policy_content' );
			$content  = array_column( $property->getValue(), 'policy_text', 'plugin_name' );
			self::assertArrayHasKey( 'CampaignBridge', $content );
			self::assertStringContainsString( 'Connected email providers manage audiences', $content['CampaignBridge'] );
			self::assertStringContainsString( 'remove private CampaignBridge preferences and notices', $content['CampaignBridge'] );
		} finally {
			if ( $referrer ) {
				add_action( 'admin_init', 'wp_admin_headers' );
			}
			if ( $frame ) {
				add_action( 'admin_init', 'send_frame_options_header', 10, 0 );
			}
			set_current_screen( 'front' );
		}
	}

	public function test_exports_only_subject_relationships_and_matching_sender_contacts(): void {
		$owned_template  = $this->template( $this->subject, self::OTHER, 'Other sender private' );
		$sender_template = $this->template( $this->other, strtoupper( self::EMAIL ), 'Subject sender' );
		$unrelated       = $this->template( $this->other, self::OTHER, 'Other sender private' );
		$revision        = self::factory()->post->create(
			array(
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => $sender_template,
				'post_author' => $this->subject,
			)
		);
		add_metadata( 'post', $revision, 'campaignbridge_sender_email', self::EMAIL );
		add_metadata( 'post', $revision, 'campaignbridge_sender_name', 'Historical subject sender' );

		$campaigns = new Campaign_Repository();
		$owned     = Campaign::create( 'privacy-owned', $this->subject, $owned_template, 'mailchimp', 'private-audience', self::NOW );
		$approved  = Campaign::create( 'privacy-approved', $this->other, $sender_template, 'mailchimp', 'private-audience', self::NOW );
		self::assertTrue( $campaigns->add( $owned ) );
		self::assertTrue( $campaigns->add( $approved ) );
		$artifact = $this->snapshot( 'privacy-matching-snapshot', $approved->id(), self::EMAIL );
		foreach ( array(
			$approved->select_snapshot( $artifact->id(), self::NOW ),
			$approved->select_snapshot( $artifact->id(), self::NOW )->transition_to( Campaign_State::READY_FOR_REVIEW, self::NOW ),
			$approved->select_snapshot( $artifact->id(), self::NOW )->transition_to( Campaign_State::READY_FOR_REVIEW, self::NOW )->approve_by( $this->subject, self::NOW ),
		) as $replacement ) {
			self::assertTrue( $campaigns->compare_and_swap( $replacement, $replacement->version() - 1 ) );
		}
		self::assertTrue( $campaigns->add( Campaign::create( 'privacy-unrelated', $this->other, $unrelated, 'mailchimp', 'private-audience', self::NOW ) ) );
		$this->snapshot( 'privacy-decoy-snapshot', 'privacy-unrelated', self::OTHER, 'Only the subject line mentions ' . self::EMAIL );

		$this->audit( 'privacy-subject-audit', $this->subject );
		$this->audit( 'privacy-other-audit', $this->other );
		$this->preferences( $this->subject, 'Subject private notice' );
		$this->preferences( $this->other, 'Other private notice' );
		Storage::update_option( 'from_email', self::EMAIL );
		Storage::update_option( 'from_name', 'Subject site sender' );
		Storage::update_option( 'reply_to', self::OTHER );

		$result = Privacy_Tools::export( strtoupper( self::EMAIL ) );
		self::assertIsArray( $result );
		self::assertTrue( $result['done'] );
		$items = array_column( $result['data'], null, 'item_id' );
		self::assertArrayHasKey( 'campaign-privacy-owned', $items );
		self::assertArrayHasKey( 'campaign-privacy-approved', $items );
		self::assertSame( 'Approver', array_column( $items['campaign-privacy-approved']['data'], 'value', 'name' )['Your role'] );
		self::assertArrayHasKey( 'audit-privacy-subject-audit', $items );
		self::assertArrayHasKey( 'template-' . $owned_template, $items );
		self::assertArrayHasKey( 'template-' . $sender_template, $items );
		self::assertArrayHasKey( 'template-' . $revision, $items );
		self::assertArrayHasKey( 'snapshot-privacy-matching-snapshot', $items );
		self::assertArrayHasKey( 'sender-defaults', $items );
		self::assertArrayHasKey( 'onboarding', $items );
		self::assertArrayHasKey( 'notice-0', $items );

		$encoded = (string) wp_json_encode( $result );
		foreach ( array( 'private-audience', 'Other sender private', 'Other private notice', 'privacy-other-audit', 'privacy-unrelated', 'privacy-decoy-snapshot', 'secret-audit-context', 'private-subject', self::OTHER ) as $private ) {
			self::assertStringNotContainsString( $private, $encoded );
		}
		self::assertStringContainsString( 'Historical subject sender', $encoded );
		self::assertStringContainsString( 'Subject private notice', $encoded );
	}

	public function test_eraser_removes_only_private_meta_and_reports_retained_authority_and_artifact(): void {
		$template  = $this->template( $this->subject, self::EMAIL, 'Subject sender' );
		$campaign  = Campaign::create( 'privacy-erasure', $this->subject, $template, null, null, self::NOW );
		$campaigns = new Campaign_Repository();
		self::assertTrue( $campaigns->add( $campaign ) );
		$snapshot = $this->snapshot( 'privacy-erasure-snapshot', $campaign->id(), self::EMAIL );
		$selected = $campaign->select_snapshot( $snapshot->id(), self::NOW );
		self::assertTrue( $campaigns->compare_and_swap( $selected, 1 ) );
		$event = $this->audit( 'privacy-erasure-audit', $this->subject );
		$this->preferences( $this->subject, 'Subject private notice' );
		$this->preferences( $this->other, 'Other private notice' );
		Storage::update_user_meta( $this->subject, 'unrelated_setting', 'preserve-me' );

		$result = Privacy_Tools::erase( self::EMAIL );
		self::assertIsArray( $result );
		self::assertTrue( $result['items_removed'] );
		self::assertTrue( $result['items_retained'] );
		self::assertNotEmpty( $result['messages'] );
		self::assertTrue( $result['done'] );
		self::assertSame( array(), Storage::get_user_meta( $this->subject, Onboarding_Dismissal_Repository::META_KEY ) );
		self::assertSame( array(), Storage::get_user_meta( $this->subject, Storage_Prefixes::NOTICE_USER_META_KEY ) );
		self::assertTrue( ( new Onboarding_Dismissal_Repository() )->is_dismissed( $this->other ) );
		self::assertNotEmpty( Storage::get_user_meta( $this->other, Storage_Prefixes::NOTICE_USER_META_KEY ) );
		self::assertSame( 'preserve-me', Storage::get_user_meta( $this->subject, 'unrelated_setting', true ) );
		self::assertSame( $selected->to_array(), $campaigns->get( $campaign->id() )?->to_array() );
		self::assertSame( $snapshot->to_array(), ( new Campaign_Snapshot_Repository() )->get( $snapshot->id() )?->to_array() );
		self::assertSame( $event->to_array(), ( new Audit_Event_Repository() )->get( $event->id() )?->to_array() );
		$again = Privacy_Tools::erase( self::EMAIL );
		self::assertFalse( $again['items_removed'] );
		self::assertTrue( $again['items_retained'] );
	}

	public function test_non_account_sender_is_matched_exactly_without_anonymous_authorship(): void {
		$email    = 'sender_%tag@example.test';
		$template = $this->template( 0, strtoupper( $email ), 'Guest contact' );
		$this->template( $this->other, 'sender_xxtag@example.test', 'Decoy contact' );
		$campaign = Campaign::create( 'privacy-guest', $this->other, $template, null, null, self::NOW );
		self::assertTrue( ( new Campaign_Repository() )->add( $campaign ) );
		$this->snapshot( 'privacy-guest-snapshot', $campaign->id(), $email );
		$result = Privacy_Tools::export( $email );
		self::assertIsArray( $result );
		self::assertCount( 2, $result['data'] );
		self::assertSame( array( 'template-' . $template, 'snapshot-privacy-guest-snapshot' ), array_column( $result['data'], 'item_id' ) );
		self::assertArrayNotHasKey( 'Your role', array_column( $result['data'][0]['data'], 'value', 'name' ) );
		$erase = Privacy_Tools::erase( $email );
		self::assertTrue( $erase['items_retained'] );
		self::assertFalse( $erase['items_removed'] );
		self::assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			Privacy_Tools::export( 'nobody@example.test' )
		);
	}

	public function test_preferences_only_erasure_reports_full_removal_and_is_idempotent(): void {
		$this->preferences( $this->subject, 'Only private notice' );
		$filter = static fn ( $check, $object_id, $meta_key ): mixed => $meta_key === Storage_Prefixes::get_user_meta_key( Storage_Prefixes::NOTICE_USER_META_KEY ) ? false : $check;
		add_filter( 'delete_user_metadata', $filter, 10, 3 );
		try {
			$partial = Privacy_Tools::erase( self::EMAIL );
			self::assertTrue( $partial['items_removed'] );
			self::assertTrue( $partial['items_retained'] );
			self::assertNotEmpty( $partial['messages'] );
		} finally {
			remove_filter( 'delete_user_metadata', $filter, 10 );
		}
		$completed = Privacy_Tools::erase( self::EMAIL );
		self::assertTrue( $completed['items_removed'] );
		self::assertFalse( $completed['items_retained'] );
		self::assertTrue( $completed['done'] );
		$again = Privacy_Tools::erase( self::EMAIL );
		self::assertFalse( $again['items_removed'] );
		self::assertFalse( $again['items_retained'] );
	}

	public function test_pages_do_not_duplicate_or_drop_matching_audit_rows(): void {
		for ( $i = 0; $i <= Privacy_Repository::PAGE_SIZE; ++$i ) {
			$this->audit( 'privacy-page-' . $i, $this->subject );
		}
		$this->audit( 'privacy-page-other', $this->other );
		$first = Privacy_Tools::export( self::EMAIL, 1 );
		$next  = Privacy_Tools::export( self::EMAIL, 2 );
		self::assertFalse( $first['done'] );
		self::assertCount( Privacy_Repository::PAGE_SIZE, $first['data'] );
		self::assertTrue( $next['done'] );
		self::assertSame( array( 'audit-privacy-page-' . Privacy_Repository::PAGE_SIZE ), array_column( $next['data'], 'item_id' ) );
		self::assertSame( array(), array_intersect( array_column( $first['data'], 'item_id' ), array_column( $next['data'], 'item_id' ) ) );
	}

	public function test_snapshot_candidate_pages_continue_until_an_exact_sender_match(): void {
		$email    = 'former-sender@example.test';
		$template = $this->template( $this->other, self::OTHER, 'Other contact' );
		$campaign = Campaign::create( 'privacy-scan', $this->other, $template, null, null, self::NOW );
		self::assertTrue( ( new Campaign_Repository() )->add( $campaign ) );
		for ( $i = 1; $i <= Privacy_Repository::PAGE_SIZE; ++$i ) {
			$this->snapshot( 'privacy-scan-' . $i, $campaign->id(), self::OTHER, 'Mention ' . $email, $i );
		}
		$this->snapshot( 'privacy-scan-z', $campaign->id(), $email, 'Private subject', Privacy_Repository::PAGE_SIZE + 1 );
		self::assertSame(
			array(
				'data' => array(),
				'done' => false,
			),
			Privacy_Tools::export( $email, 1 )
		);
		$first = Privacy_Tools::erase( $email, 1 );
		self::assertFalse( $first['done'] );
		self::assertFalse( $first['items_retained'] );

		$next = Privacy_Tools::export( $email, 2 );
		self::assertTrue( $next['done'] );
		self::assertSame( array( 'snapshot-privacy-scan-z' ), array_column( $next['data'], 'item_id' ) );
		$last = Privacy_Tools::erase( $email, 2 );
		self::assertTrue( $last['done'] );
		self::assertTrue( $last['items_retained'] );
		self::assertFalse( $last['items_removed'] );
	}

	public function test_unavailable_storage_fails_visibly_and_does_not_erase_preferences(): void {
		$this->preferences( $this->subject, 'Private notice' );
		Storage::update_option( Schema_Manager::OPTION, Schema_Manager::SCHEMA_VERSION + 1 );
		try {
			self::assertWPError( Privacy_Tools::export( self::EMAIL ) );
			self::assertWPError( Privacy_Tools::erase( self::EMAIL ) );
			self::assertTrue( ( new Onboarding_Dismissal_Repository() )->is_dismissed( $this->subject ) );
		} finally {
			Storage::update_option( Schema_Manager::OPTION, Schema_Manager::SCHEMA_VERSION );
		}
		self::assertWPError( Privacy_Tools::export( 'not-an-email' ) );
		self::assertWPError( Privacy_Tools::erase( self::EMAIL, 0 ) );
	}

	private function template( int $author, string $email, string $name ): int {
		$id = self::factory()->post->create(
			array(
				'post_type'   => Post_Type_Email_Template::POST_TYPE,
				'post_author' => $author,
				'post_status' => 'publish',
				'post_title'  => 'Private template',
			)
		);
		update_post_meta( $id, 'campaignbridge_sender_email', $email );
		update_post_meta( $id, 'campaignbridge_sender_name', $name );
		return $id;
	}

	private function snapshot( string $id, string $campaign_id, string $email, string $subject = 'private-subject', int $revision = 1 ): Campaign_Snapshot {
		$preview  = new Template_Preview( new Post_Snapshot_Repository() );
		$input    = $preview->capture( '<!-- wp:campaignbridge/container /-->' );
		$input    = Review_Input::from_array( array_merge( $input->to_array(), array( 'revision' => $revision ) ) );
		$snapshot = Campaign_Snapshot::from_array(
			array(
				'schema_version' => Campaign_Snapshot::SCHEMA_VERSION,
				'id'             => $id,
				'campaign_id'    => $campaign_id,
				'revision'       => $revision,
				'review_input'   => $input->to_array(),
				'artifact'       => Compiled_Artifact::from_result( $preview->compile_frozen( $input ) )->to_array(),
				'created_at'     => self::NOW,
				'envelope'       => array(
					'subject'      => $subject,
					'preview_text' => 'private preview',
					'from_name'    => 'Frozen sender',
					'from_email'   => $email,
				),
			)
		);
		self::assertTrue( ( new Campaign_Snapshot_Repository() )->add( $snapshot ) );
		return $snapshot;
	}

	private function audit( string $id, int $user_id ): Audit_Event {
		$event = Audit_Event::from_array(
			array(
				'schema_version' => Audit_Event::SCHEMA_VERSION,
				'id'             => $id,
				'actor_user_id'  => $user_id,
				'action'         => 'campaign_approve',
				'target_type'    => 'campaign',
				'target_id'      => 'privacy-approved',
				'result'         => 'success',
				'context'        => array( 'detail' => 'secret-audit-context' ),
				'created_at'     => self::NOW,
			)
		);
		self::assertTrue( ( new Audit_Event_Repository() )->add( $event ) );
		return $event;
	}

	private function preferences( int $user_id, string $message ): void {
		( new Onboarding_Dismissal_Repository() )->dismiss( $user_id );
		Storage::update_user_meta(
			$user_id,
			Storage_Prefixes::NOTICE_USER_META_KEY,
			array(
				array(
					'message' => $message,
					'type'    => 'info',
					'expires' => time() + HOUR_IN_SECONDS,
				),
			)
		);
	}
}
