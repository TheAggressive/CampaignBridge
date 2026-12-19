<?php
/**
 * Mailchimp aggregate campaign reporting.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Providers;

use CampaignBridge\Core\Http_Client_Instance;
use CampaignBridge\Core\Http_Client_Interface;
use CampaignBridge\Domain\Campaign\Provider_Error;
use CampaignBridge\Domain\Campaign\Provider_Error_Category;
use CampaignBridge\Domain\Provider\Provider_Operation;
use CampaignBridge\Domain\Provider\Provider_Report;
use CampaignBridge\Domain\Provider\Provider_Report_Gateway;
use CampaignBridge\Domain\Provider\Provider_Retry_Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads a narrow field projection of Mailchimp's campaign aggregate report. */
final class Mailchimp_Report_Gateway implements Provider_Report_Gateway {
	private const FIELDS = 'id,list_id,type,send_time,emails_sent,abuse_reports,unsubscribed,bounces.hard_bounces,bounces.soft_bounces,opens.opens_total,opens.unique_opens,opens.last_open,clicks.clicks_total,clicks.unique_subscriber_clicks,clicks.last_click';

	/**
	 * Build the gateway with the shared HTTP transport.
	 *
	 * @param Http_Client_Interface $http Transport.
	 */
	public function __construct( private readonly Http_Client_Interface $http = new Http_Client_Instance() ) {}

	/** {@inheritDoc} */
	public function fetch( array $settings, string $remote_id, string $audience_id ): Provider_Report|Provider_Error {
		$api_key = $settings['api_key'] ?? null;
		if ( ! is_string( $api_key ) || ! ( new Mailchimp_Provider() )->is_valid_api_key( $api_key ) || 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $remote_id ) || '' === $audience_id ) {
			return Mailchimp_Errors::for_category( Provider_Error_Category::VALIDATION );
		}

		$response = $this->http->get(
			Mailchimp_Provider::build_api_url( $api_key, '/reports/' . rawurlencode( $remote_id ) ) . '?fields=' . self::FIELDS,
			array(
				'headers'               => array( 'Authorization' => 'Bearer ' . $api_key ),
				'timeout'               => 3,
				'limit_response_size'   => 64 * 1024,
				'campaignbridge_retry'  => Provider_Retry_Policy::may_replay( Provider_Operation::REPORTS ),
				'campaignbridge_origin' => Mailchimp_Provider::origin(),
			)
		);
		if ( is_wp_error( $response ) ) {
			return Mailchimp_Errors::from_transport( $response );
		}
		if ( 200 !== ( $response['status_code'] ?? null ) ) {
			return Mailchimp_Errors::from_response( $response );
		}

		$body = json_decode( is_string( $response['body'] ?? null ) ? $response['body'] : '', true );
		if ( ! is_array( $body ) || ( $body['id'] ?? null ) !== $remote_id || ( $body['list_id'] ?? null ) !== $audience_id || 'regular' !== ( $body['type'] ?? null ) ) {
			return Mailchimp_Errors::unexpected_response();
		}
		$sent_at = self::utc( $body['send_time'] ?? null );
		if ( null === $sent_at ) {
			// An unsent draft can return a successful report containing zero counts.
			return Mailchimp_Errors::unexpected_response();
		}
		$bounces = is_array( $body['bounces'] ?? null ) ? $body['bounces'] : array();
		$opens   = is_array( $body['opens'] ?? null ) ? $body['opens'] : array();
		$clicks  = is_array( $body['clicks'] ?? null ) ? $body['clicks'] : array();

		// Mailchimp's delivery_status describes send progress, not inbox delivery.
		return new Provider_Report(
			'mailchimp',
			$sent_at,
			self::utc( $opens['last_open'] ?? null ),
			self::utc( $clicks['last_click'] ?? null ),
			array(
				'emails_sent'     => self::count( $body['emails_sent'] ?? null ),
				'hard_bounces'    => self::count( $bounces['hard_bounces'] ?? null ),
				'soft_bounces'    => self::count( $bounces['soft_bounces'] ?? null ),
				'opens'           => self::count( $opens['opens_total'] ?? null ),
				'unique_opens'    => self::count( $opens['unique_opens'] ?? null ),
				'clicks'          => self::count( $clicks['clicks_total'] ?? null ),
				'unique_clickers' => self::count( $clicks['unique_subscriber_clicks'] ?? null ),
				'unsubscribed'    => self::count( $body['unsubscribed'] ?? null ),
				'abuse_reports'   => self::count( $body['abuse_reports'] ?? null ),
			)
		);
	}

	/**
	 * Keep a provider count only when it is a non-negative integer.
	 *
	 * @param mixed $value Provider response value.
	 */
	private static function count( mixed $value ): ?int {
		return is_int( $value ) && 0 <= $value ? $value : null;
	}

	/**
	 * Normalize valid, explicitly zoned provider timestamps; empty or malformed values are unavailable.
	 *
	 * @param mixed $value Provider response value.
	 */
	private static function utc( mixed $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/D', $value ) ) {
			return null;
		}
		$time   = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $value );
		$errors = \DateTimeImmutable::getLastErrors();
		if ( false === $time || ( false !== $errors && ( 0 < $errors['warning_count'] || 0 < $errors['error_count'] ) ) || 946684800 > $time->getTimestamp() ) {
			return null;
		}
		return gmdate( 'Y-m-d\TH:i:s\Z', $time->getTimestamp() );
	}
}
