<?php
/**
 * Authorized operational support bundle download.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\REST;

use CampaignBridge\Services\Operations\Support_Bundle;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Exposes the same read-only redacted projection as the CLI. */
final class Support_Bundle_Routes extends Abstract_Rest_Controller {
	public const PATH = '/support-bundle';

	/** Register the manager-only download. */
	public function register(): void {
		register_rest_route(
			Rest_Constants::API_NAMESPACE,
			self::PATH,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'download' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	/** Build the attachment without disclosing implementation errors. */
	public function download(): WP_REST_Response|WP_Error {
		try {
			$bundle = ( new Support_Bundle() )->create();
		} catch ( \Throwable ) {
			return new WP_Error(
				'campaignbridge_support_bundle_unavailable',
				__( 'The support bundle could not be generated. Check CampaignBridge Status and try again.', 'campaignbridge' ),
				array( 'status' => Rest_Constants::HTTP_INTERNAL_SERVER_ERROR )
			);
		}
		$response = new WP_REST_Response( $bundle );
		$response->header( 'Content-Disposition', 'attachment; filename="campaignbridge-support-' . gmdate( 'Y-m-d' ) . '.json"' );
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );

		return $response;
	}
}
