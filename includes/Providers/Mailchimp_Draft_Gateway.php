<?php
/**
 * Mailchimp remote draft adapter.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Providers;

use CampaignBridge\Core\Http_Client_Instance;
use CampaignBridge\Core\Http_Client_Interface;
use CampaignBridge\Domain\Campaign\Provider_Error;
use CampaignBridge\Domain\Campaign\Provider_Error_Category;
use CampaignBridge\Domain\Provider\Action_Outcome;
use CampaignBridge\Domain\Provider\Draft_Content;
use CampaignBridge\Domain\Provider\Draft_Outcome;
use CampaignBridge\Domain\Provider\Provider_Draft_Gateway;
use CampaignBridge\Domain\Provider\Remote_Draft_Matches;
use CampaignBridge\Domain\Provider\Remote_Draft_State;
use CampaignBridge\Domain\Provider\Provider_Operation;
use CampaignBridge\Domain\Provider\Provider_Retry_Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates, re-asserts, and inspects one regular Mailchimp campaign draft.
 *
 * The create request is never retried: Mailchimp has no idempotency key for
 * campaign creation, so a lost response may hide a created draft and is
 * reported as ambiguous. Re-asserting a draft is an idempotent PATCH of its
 * audience and envelope followed by an idempotent PUT of its content.
 * Inspection is a read-only GET of the status, send time, list, and
 * segment, plus the type and send count that prove a `paused` campaign (how
 * Mailchimp reports an unscheduled one) has sent nothing. Finding drafts is a read-only listing of campaigns created since
 * the request, matched on the exact correlation title. No schedule or send
 * endpoint is ever called. Response bodies are read only for
 * those fields and never leave this class.
 */
final class Mailchimp_Draft_Gateway implements Provider_Draft_Gateway {
	/** Seconds to wait for a draft mutation before the outcome is unknown. */
	private const TIMEOUT = 20;

	/** Mailchimp's maximum page size. */
	private const SEARCH_LIMIT = 1000;

	/** Bound the number of reads in one synchronous recovery request. */
	private const SEARCH_PAGES = 5;

	/**
	 * Injected HTTP transport.
	 *
	 * @var Http_Client_Interface
	 */
	private readonly Http_Client_Interface $http;

	/**
	 * Build the mailchimp draft gateway.
	 *
	 * @param Http_Client_Interface|null $http HTTP client.
	 */
	public function __construct( ?Http_Client_Interface $http = null ) {
		$this->http = $http ?? new Http_Client_Instance();
	}

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'mailchimp';
	}

	/**
	 * {@inheritDoc}
	 */
	public function create_draft( array $settings, Draft_Content $content ): Draft_Outcome {
		$api_key = $this->api_key( $settings );
		if ( null === $api_key ) {
			return Draft_Outcome::from_create_error( Mailchimp_Errors::for_category( Provider_Error_Category::VALIDATION ) );
		}

		$response = $this->http->post(
			Mailchimp_Provider::build_api_url( $api_key, '/campaigns' ),
			$this->json_request(
				$api_key,
				array(
					'type'       => 'regular',
					'recipients' => array( 'list_id' => $content->audience_id() ),
					'settings'   => array(
						'subject_line' => $content->subject(),
						'preview_text' => $content->preview_text(),
						'title'        => $content->correlation(),
						'from_name'    => $content->from_name(),
						'reply_to'     => $content->reply_to(),
					),
				),
				Provider_Retry_Policy::may_replay( Provider_Operation::CREATE_DRAFT )
			)
		);
		if ( is_wp_error( $response ) ) {
			return Draft_Outcome::from_create_error( Mailchimp_Errors::from_transport( $response ) );
		}
		$status = $response['status_code'] ?? 0;
		if ( ! is_int( $status ) || 200 !== $status ) {
			return Draft_Outcome::from_create_error( Mailchimp_Errors::from_response( $response ) );
		}

		$decoded   = json_decode( is_string( $response['body'] ?? null ) ? $response['body'] : '', true );
		$remote_id = is_array( $decoded ) ? ( $decoded['id'] ?? null ) : null;
		if ( ! is_string( $remote_id ) || 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $remote_id ) ) {
			// Mailchimp accepted the request but the draft ID is unreadable: it may exist.
			return Draft_Outcome::from_create_error( Mailchimp_Errors::unexpected_response() );
		}

		try {
			$error = $this->upload( $api_key, $remote_id, $content );
		} catch ( \Throwable ) {
			// The create succeeded and its identity is known, even when the upload fails unexpectedly.
			$error = Provider_Error::from_category( Provider_Error_Category::UNKNOWN, 'provider_call_failed', 'The provider content upload failed unexpectedly.', $this->slug() );
		}

		return null === $error ? Draft_Outcome::created( $remote_id ) : Draft_Outcome::content_pending( $remote_id, $error );
	}

	/**
	 * {@inheritDoc}
	 */
	public function sync_draft( array $settings, string $remote_id, Draft_Content $content ): Action_Outcome {
		$api_key = $this->api_key( $settings );
		if ( null === $api_key ) {
			return Action_Outcome::from_error( Mailchimp_Errors::for_category( Provider_Error_Category::VALIDATION ) );
		}

		$response = $this->http->patch(
			Mailchimp_Provider::build_api_url( $api_key, '/campaigns/' . rawurlencode( $remote_id ) ),
			$this->json_request(
				$api_key,
				array(
					'recipients' => array( 'list_id' => $content->audience_id() ),
					'settings'   => array(
						'subject_line' => $content->subject(),
						'preview_text' => $content->preview_text(),
						'from_name'    => $content->from_name(),
						'reply_to'     => $content->reply_to(),
					),
				),
				Provider_Retry_Policy::may_replay( Provider_Retry_Policy::DRAFT_UPDATE )
			)
		);
		$error    = $this->failure( $response );
		if ( null === $error ) {
			$error = $this->upload( $api_key, $remote_id, $content );
		}

		return null === $error ? Action_Outcome::accepted() : Action_Outcome::from_error( $error );
	}

	/**
	 * {@inheritDoc}
	 */
	public function inspect_draft( array $settings, string $remote_id ): Remote_Draft_State|Provider_Error {
		$api_key = $this->api_key( $settings );
		if ( null === $api_key ) {
			return Mailchimp_Errors::for_category( Provider_Error_Category::VALIDATION );
		}

		$response = $this->http->get(
			Mailchimp_Provider::build_api_url( $api_key, '/campaigns/' . rawurlencode( $remote_id ) ) . '?fields=type,status,emails_sent,send_time,recipients.list_id,recipients.segment_opts',
			array(
				'headers'               => array( 'Authorization' => 'Bearer ' . $api_key ),
				'timeout'               => self::TIMEOUT,
				'campaignbridge_retry'  => Provider_Retry_Policy::may_replay( Provider_Retry_Policy::DRAFT_UPDATE ),
				'campaignbridge_origin' => Mailchimp_Provider::origin(),
			)
		);
		$error    = $this->failure( $response );
		if ( null !== $error ) {
			return $error;
		}

		$decoded    = json_decode( is_array( $response ) && is_string( $response['body'] ?? null ) ? $response['body'] : '', true );
		$status     = is_array( $decoded ) ? ( $decoded['status'] ?? null ) : null;
		$recipients = is_array( $decoded ) && is_array( $decoded['recipients'] ?? null ) ? $decoded['recipients'] : null;
		$list_id    = $recipients['list_id'] ?? null;
		if ( ! is_string( $status ) || ! is_string( $list_id ) ) {
			return Mailchimp_Errors::unexpected_response();
		}

		// Mailchimp reports an unscheduled regular campaign as paused, but it also
		// pauses campaigns it halts, possibly mid-send. Paused counts as an unsent
		// draft only for a regular campaign that has sent nothing.
		$unsent_pause = 'paused' === $status && 'regular' === ( $decoded['type'] ?? null ) && 0 === ( $decoded['emails_sent'] ?? null );
		$state        = match ( true ) {
			'save' === $status || $unsent_pause => Remote_Draft_State::DRAFT,
			'schedule' === $status              => Remote_Draft_State::SCHEDULED,
			'sending' === $status               => Remote_Draft_State::SENDING,
			'sent' === $status                  => Remote_Draft_State::SENT,
			'canceled' === $status              => Remote_Draft_State::CANCELED,
			default                             => Remote_Draft_State::OTHER,
		};

		return Remote_Draft_State::create(
			$state,
			$list_id,
			self::is_segmented( $recipients['segment_opts'] ?? null ),
			// An unsent campaign's send_time is empty or a placeholder such as -001-11-30.
			in_array( $state, array( Remote_Draft_State::SCHEDULED, Remote_Draft_State::SENDING, Remote_Draft_State::SENT ), true ) ? self::utc( $decoded['send_time'] ?? null ) : null
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function find_drafts( array $settings, string $title, string $created_after ): Remote_Draft_Matches|Provider_Error {
		$api_key = $this->api_key( $settings );
		$since   = self::utc( $created_after );
		if ( null === $api_key || null === $since ) {
			return Mailchimp_Errors::for_category( Provider_Error_Category::VALIDATION );
		}

		$offset         = 0;
		$expected_total = null;
		$seen           = array();
		$matches        = array();

		for ( $page = 0; $page < self::SEARCH_PAGES; ++$page ) {
			$query    = http_build_query(
				array(
					'since_create_time' => $since,
					'count'             => self::SEARCH_LIMIT,
					'offset'            => $offset,
					'sort_field'        => 'create_time',
					'sort_dir'          => 'ASC',
					'fields'            => 'total_items,campaigns.id,campaigns.settings.title',
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			);
			$response = $this->http->get(
				Mailchimp_Provider::build_api_url( $api_key, '/campaigns' ) . '?' . $query,
				array(
					'headers'               => array( 'Authorization' => 'Bearer ' . $api_key ),
					'timeout'               => self::TIMEOUT,
					'campaignbridge_retry'  => Provider_Retry_Policy::may_replay( Provider_Retry_Policy::DRAFT_UPDATE ),
					'campaignbridge_origin' => Mailchimp_Provider::origin(),
				)
			);
			$error    = $this->failure( $response );
			if ( null !== $error ) {
				return $error;
			}

			$decoded   = json_decode( is_array( $response ) && is_string( $response['body'] ?? null ) ? $response['body'] : '' );
			$campaigns = is_object( $decoded ) ? ( $decoded->campaigns ?? null ) : null;
			$total     = is_object( $decoded ) ? ( $decoded->total_items ?? null ) : null;
			if ( ! is_array( $campaigns ) || ! is_int( $total ) || 0 > $total || self::SEARCH_LIMIT < count( $campaigns ) ) {
				return Mailchimp_Errors::unexpected_response();
			}
			if ( null !== $expected_total && $total !== $expected_total ) {
				// A changing collection cannot prove that a match is unique or absent.
				return Remote_Draft_Matches::create( $matches, false );
			}
			$expected_total = $total;
			if ( $total < $offset + count( $campaigns ) ) {
				return Mailchimp_Errors::unexpected_response();
			}

			foreach ( $campaigns as $campaign ) {
				$id             = is_object( $campaign ) ? ( $campaign->id ?? null ) : null;
				$campaign_title = is_object( $campaign ) && is_object( $campaign->settings ?? null ) ? ( $campaign->settings->title ?? null ) : null;
				if ( ! is_string( $id ) || 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $id ) || ! is_string( $campaign_title ) ) {
					return Mailchimp_Errors::unexpected_response();
				}
				if ( isset( $seen[ $id ] ) ) {
					// Overlapping pages may have skipped another campaign.
					return Remote_Draft_Matches::create( $matches, false );
				}
				$seen[ $id ] = true;
				if ( $campaign_title === $title ) {
					$matches[] = $id;
				}
			}

			$offset += count( $campaigns );
			if ( $offset === $total ) {
				return Remote_Draft_Matches::create( $matches, true );
			}
			if ( array() === $campaigns ) {
				break;
			}
		}

		return Remote_Draft_Matches::create( $matches, false );
	}

	/**
	 * Normalize a provider timestamp to UTC; null when absent, unreadable, or a placeholder before 2000.
	 *
	 * @param mixed $time Provider time value.
	 */
	private static function utc( mixed $time ): ?string {
		$parsed = is_string( $time ) && '' !== $time ? strtotime( $time ) : false;

		return false === $parsed || $parsed < 946684800 ? null : gmdate( 'Y-m-d\TH:i:s\Z', $parsed );
	}

	/**
	 * Upload content with an idempotent PUT; null on success.
	 *
	 * @param string        $api_key   The provider API key; used for this call only.
	 * @param string        $remote_id The provider's campaign ID.
	 * @param Draft_Content $content   The draft content.
	 */
	private function upload( #[\SensitiveParameter] string $api_key, string $remote_id, Draft_Content $content ): ?Provider_Error {
		return $this->failure(
			$this->http->put(
				Mailchimp_Provider::build_api_url( $api_key, '/campaigns/' . rawurlencode( $remote_id ) . '/content' ),
				$this->json_request(
					$api_key,
					array(
						'html'       => $content->html(),
						'plain_text' => $content->text(),
					),
					Provider_Retry_Policy::may_replay( Provider_Retry_Policy::DRAFT_UPDATE )
				)
			)
		);
	}

	/**
	 * Normalize a non-200 response; null on success.
	 *
	 * @param array<string, mixed>|\WP_Error $response Transport response.
	 */
	private function failure( array|\WP_Error $response ): ?Provider_Error {
		if ( is_wp_error( $response ) ) {
			return Mailchimp_Errors::from_transport( $response );
		}
		$status = $response['status_code'] ?? 0;

		return is_int( $status ) && 200 === $status ? null : Mailchimp_Errors::from_response( $response );
	}

	/**
	 * Whether any segment narrows or replaces the whole-list audience.
	 *
	 * Unreadable segment data counts as segmented, so it fails closed.
	 *
	 * @param mixed $options Mailchimp's segment options for the draft.
	 */
	private static function is_segmented( mixed $options ): bool {
		if ( null === $options || array() === $options ) {
			return false;
		}
		if ( ! is_array( $options ) ) {
			return true;
		}
		$saved      = $options['saved_segment_id'] ?? 0;
		$prebuilt   = $options['prebuilt_segment_id'] ?? '';
		$conditions = $options['conditions'] ?? array();

		return ! ( in_array( $saved, array( 0, '0' ), true ) && '' === $prebuilt && array() === $conditions );
	}

	/**
	 * Build an authenticated JSON request.
	 *
	 * @param string               $api_key   The provider API key; used for this call only.
	 * @param array<string, mixed> $body      JSON body.
	 * @param bool                 $may_retry Whether the request may be retried.
	 * @return array<string, mixed>
	 */
	private function json_request( #[\SensitiveParameter] string $api_key, array $body, bool $may_retry ): array {
		return array(
			'headers'               => array(
				'Authorization' => 'Bearer ' . $api_key,
				'Content-Type'  => 'application/json',
			),
			'body'                  => (string) wp_json_encode( $body ),
			'timeout'               => self::TIMEOUT,
			'campaignbridge_retry'  => $may_retry,
			'campaignbridge_origin' => Mailchimp_Provider::origin(),
		);
	}

	/**
	 * The API key from the settings, when it is well formed.
	 *
	 * @param array<string, mixed> $settings Decrypted settings.
	 */
	private function api_key( array $settings ): ?string {
		$api_key = $settings['api_key'] ?? null;

		return is_string( $api_key ) && ( new Mailchimp_Provider() )->is_valid_api_key( $api_key ) ? $api_key : null;
	}
}
