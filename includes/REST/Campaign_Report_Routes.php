<?php
/**
 * Read-only campaign reporting REST endpoint.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\REST;

use CampaignBridge\Core\Campaign_Authorizer;
use CampaignBridge\Core\Capabilities;
use CampaignBridge\Domain\Campaign\Provider_Error;
use CampaignBridge\Domain\Campaign\Provider_Error_Category;
use CampaignBridge\Domain\Provider\Provider_Report;
use CampaignBridge\Services\Campaign\Campaign_Report_Factory;
use CampaignBridge\Workflow\Campaign\Campaign_Workflow_Error;
use CampaignBridge\Workflow\Campaign\System_Clock;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads and publishes aggregate reporting only on an authorized explicit request. */
final class Campaign_Report_Routes {
	private const LIMIT = 10;

	/**
	 * Register the campaign report route.
	 */
	public function register(): void {
		\register_rest_route(
			Rest_Constants::API_NAMESPACE,
			'/campaigns/(?P<id>[a-z0-9][a-z0-9_-]{0,63})/report',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_report' ),
					'permission_callback' => array( self::class, 'can_read_reports' ),
					'args'                => array( 'id' => Campaign_Rest_Schema::campaign_id() ),
				),
				'schema' => array( self::class, 'schema' ),
			)
		);
	}

	/** Coarse report permission; the workflow also enforces campaign ownership. */
	public static function can_read_reports(): bool {
		return Campaign_Routes::can_access_campaigns() && current_user_can( Capabilities::VIEW_REPORTS );
	}

	/**
	 * Read one sent campaign's report.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function get_report( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$limited = Rate_Limiter::check_rate_limit_authenticated( 'campaign_report', Rest_Constants::CACHE_KEY_PREFIX_GENERAL, self::LIMIT, Rest_Constants::RATE_LIMIT_WINDOW );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$actor  = ( new Campaign_Authorizer() )->actor( get_current_user_id() );
		$report = Campaign_Report_Factory::create()->fetch( $actor, (string) $request->get_param( 'id' ) );
		if ( $report instanceof Campaign_Workflow_Error ) {
			return Campaign_Rest_Errors::from_error( $report );
		}
		if ( $report instanceof Provider_Error ) {
			return $this->provider_error( $report );
		}

		$response = new WP_REST_Response( $report->to_array() + array( 'fetched_at' => ( new System_Clock() )->now() ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Publish only normalized provider error information.
	 *
	 * @param Provider_Error $error Read failure.
	 */
	private function provider_error( Provider_Error $error ): WP_Error {
		$rate_limited = Provider_Error_Category::RATE_LIMITED === $error->category();
		$data         = array(
			'status'         => $rate_limited ? Rest_Constants::HTTP_TOO_MANY_REQUESTS : Rest_Constants::HTTP_BAD_GATEWAY,
			'provider_error' => array(
				'code'      => $error->code(),
				'category'  => $error->category(),
				'retryable' => $error->is_retryable() || Provider_Error_Category::PROVIDER_ERROR === $error->category(),
			),
		);
		if ( null !== $error->retry_after() ) {
			$data['retry_after']                   = $error->retry_after();
			$data['provider_error']['retry_after'] = $error->retry_after();
		}
		return new WP_Error( $rate_limited ? 'campaignbridge_campaign_rate_limited' : 'campaignbridge_campaign_provider_failed', $error->message(), $data );
	}

	/**
	 * JSON Schema for the normalized report response.
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		$timestamp = array(
			'type'   => 'string',
			'format' => 'date-time',
		);
		$optional  = array(
			'type'   => array( 'string', 'null' ),
			'format' => 'date-time',
		);
		return array(
			'$schema'              => 'http://json-schema.org/draft-04/schema#',
			'title'                => 'campaignbridge-campaign-report',
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'provider', 'sent_at', 'last_open_at', 'last_click_at', 'fetched_at', 'metrics' ),
			'properties'           => array(
				'provider'      => array( 'type' => 'string' ),
				'sent_at'       => $timestamp,
				'last_open_at'  => $optional,
				'last_click_at' => $optional,
				'fetched_at'    => $timestamp,
				'metrics'       => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => Provider_Report::METRICS,
					'properties'           => array_fill_keys(
						Provider_Report::METRICS,
						array(
							'type'    => array( 'integer', 'null' ),
							'minimum' => 0,
						)
					),
				),
			),
		);
	}
}
