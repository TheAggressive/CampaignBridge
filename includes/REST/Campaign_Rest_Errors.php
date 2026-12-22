<?php
/**
 * Stable Campaign workflow-to-HTTP error mapping.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\REST;

use CampaignBridge\Workflow\Campaign\Campaign_Remote_Result;
use CampaignBridge\Workflow\Campaign\Campaign_Workflow_Error;
use CampaignBridge\Workflow\Campaign\Campaign_Workflow_Result;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Centralizes public campaign error codes, statuses, and safe details. */
final class Campaign_Rest_Errors {
	/**
	 * Convert a failed workflow result into the standard WordPress REST error envelope.
	 *
	 * @param Campaign_Workflow_Result $result Workflow outcome.
	 */
	public static function from_result( Campaign_Workflow_Result $result ): WP_Error {
		$error = $result->error();
		if ( null === $error ) {
			return self::unexpected();
		}

		$data = array( 'status' => self::status( $error ) );
		if ( Campaign_Workflow_Error::CONFLICT === $error->code() && null !== $result->campaign() ) {
			$data['current_version'] = $result->campaign()->version();
		}
		if ( null !== $result->compile_result() ) {
			$data['diagnostics'] = Campaign_Rest_Resource::diagnostics( $result->compile_result() );
		}

		return new WP_Error(
			'campaignbridge_campaign_' . $error->code(),
			$error->message(),
			$data
		);
	}

	/**
	 * Convert a failed remote operation (draft handoff, test send, schedule) into the same public envelope.
	 *
	 * After a partial or ambiguous provider outcome the envelope also reports
	 * what already exists: the remote reference and the attempt, plus the
	 * normalized provider error. Once the provider was contacted it also
	 * reports `current_version`, because a delivery claim consumed one. Raw
	 * provider detail is never included, and a denial never reveals the
	 * version.
	 *
	 * @param Campaign_Remote_Result $result Outcome of a remote operation.
	 */
	public static function from_remote( Campaign_Remote_Result $result ): WP_Error {
		$error = $result->error();
		if ( null === $error ) {
			return self::unexpected();
		}

		$data      = array( 'status' => self::status( $error ) );
		$versioned = array( Campaign_Workflow_Error::CONFLICT, Campaign_Workflow_Error::PROVIDER_FAILED, Campaign_Workflow_Error::RECONCILIATION_REQUIRED );
		if ( in_array( $error->code(), $versioned, true ) && null !== $result->campaign() ) {
			$data['current_version'] = $result->campaign()->version();
		}
		if ( null !== $result->reference() ) {
			$data['remote'] = Campaign_Rest_Resource::remote( $result->reference() );
		}
		if ( null !== $result->attempt() ) {
			$data['attempt'] = Campaign_Rest_Resource::attempt( $result->attempt() );
		}
		if ( null !== $error->reason() ) {
			$data['reason'] = $error->reason();
		}
		if ( null !== $error->retry_after() ) {
			$data['retry_after'] = $error->retry_after();
		}
		$provider = $result->provider_error();
		if ( null !== $provider ) {
			$data['provider_error'] = array(
				'code'      => $provider->code(),
				'category'  => $provider->category(),
				'retryable' => $provider->is_retryable(),
			);
			if ( null !== $provider->retry_after() ) {
				$data['provider_error']['retry_after'] = $provider->retry_after();
			}
		}

		return new WP_Error( 'campaignbridge_campaign_' . $error->code(), $error->message(), $data );
	}

	/**
	 * Convert a collection failure into the same public envelope.
	 *
	 * @param Campaign_Workflow_Error|null $error Why the operation was refused or failed, when it was.
	 */
	public static function from_error( ?Campaign_Workflow_Error $error ): WP_Error {
		if ( null === $error ) {
			return self::unexpected();
		}

		return new WP_Error(
			'campaignbridge_campaign_' . $error->code(),
			$error->message(),
			array( 'status' => self::status( $error ) )
		);
	}

	/**
	 * The generic error for a failure that carries no workflow error.
	 */
	private static function unexpected(): WP_Error {
		return new WP_Error(
			'campaignbridge_campaign_persistence_failed',
			__( 'The campaign request could not be completed.', 'campaignbridge' ),
			array( 'status' => Rest_Constants::HTTP_INTERNAL_SERVER_ERROR )
		);
	}

	/**
	 * The one documented workflow-code-to-HTTP-status contract (docs/api.md).
	 *
	 * @param Campaign_Workflow_Error $error Why the operation was refused or failed.
	 */
	private static function status( Campaign_Workflow_Error $error ): int {
		return match ( $error->code() ) {
			Campaign_Workflow_Error::INVALID_INPUT,
			Campaign_Workflow_Error::VALIDATION_FAILED => Rest_Constants::HTTP_BAD_REQUEST,
			Campaign_Workflow_Error::FORBIDDEN => Rest_Constants::HTTP_FORBIDDEN,
			Campaign_Workflow_Error::NOT_FOUND => Rest_Constants::HTTP_NOT_FOUND,
			Campaign_Workflow_Error::SNAPSHOT_EXPIRED => Rest_Constants::HTTP_GONE,
			Campaign_Workflow_Error::INVALID_STATE,
			Campaign_Workflow_Error::CONFLICT,
			Campaign_Workflow_Error::MISSING_SNAPSHOT,
			Campaign_Workflow_Error::APPROVAL_NOT_ALLOWED,
			Campaign_Workflow_Error::IDEMPOTENCY_CONFLICT,
			Campaign_Workflow_Error::LOCKED,
			Campaign_Workflow_Error::RECONCILIATION_REQUIRED => Rest_Constants::HTTP_CONFLICT,
			Campaign_Workflow_Error::PROVIDER_FAILED => Rest_Constants::HTTP_BAD_GATEWAY,
			Campaign_Workflow_Error::RATE_LIMITED => Rest_Constants::HTTP_TOO_MANY_REQUESTS,
			default => Rest_Constants::HTTP_INTERNAL_SERVER_ERROR,
		};
	}
}
