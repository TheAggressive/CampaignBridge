<?php
/**
 * Authorized read of one sent campaign's aggregate provider report.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Workflow\Campaign;

use CampaignBridge\Domain\Campaign\Campaign_State;
use CampaignBridge\Domain\Campaign\Provider_Error;
use CampaignBridge\Domain\Provider\Provider_Report;
use CampaignBridge\Domain\Provider\Provider_Report_Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Read-only reporting over the existing campaign authority and remote identity. */
final class Campaign_Report_Workflow {
	/**
	 * Build the workflow.
	 *
	 * @param Campaign_History $history Authoritative campaign and reference read.
	 * @param \Closure         $gateways Report gateway for the campaign provider, when supported.
	 * @param \Closure         $settings Decrypted connection settings for a single request.
	 * @phpstan-param \Closure(string): ?Provider_Report_Gateway $gateways
	 * @phpstan-param \Closure(string): array<string, mixed> $settings
	 */
	public function __construct(
		private readonly Campaign_History $history,
		private readonly \Closure $gateways,
		private readonly \Closure $settings
	) {}

	/**
	 * Retrieve a report for a sent campaign without changing campaign state.
	 *
	 * @param Campaign_Actor $actor Authorized reader.
	 * @param string         $campaign_id Local campaign ID.
	 */
	public function fetch( Campaign_Actor $actor, string $campaign_id ): Provider_Report|Provider_Error|Campaign_Workflow_Error {
		$read     = $this->history->remote( $actor, $campaign_id );
		$campaign = $read->campaign();
		if ( null === $campaign ) {
			return $read->error() ?? new Campaign_Workflow_Error( Campaign_Workflow_Error::NOT_FOUND, 'Campaign was not found.' );
		}
		if ( ! $actor->can_report( $campaign ) ) {
			return new Campaign_Workflow_Error( Campaign_Workflow_Error::FORBIDDEN, 'Campaign report access is not allowed.' );
		}
		$reference = $read->reference();
		$provider  = $campaign->provider();
		$audience  = $campaign->audience_reference();
		if ( Campaign_State::SENT !== $campaign->state() || null === $reference || null === $provider || null === $audience ) {
			return new Campaign_Workflow_Error( Campaign_Workflow_Error::INVALID_STATE, 'A sent campaign with a provider reference is required to view a report.' );
		}
		$gateway = ( $this->gateways )( $provider );
		if ( null === $gateway ) {
			return new Campaign_Workflow_Error( Campaign_Workflow_Error::INVALID_INPUT, 'This provider does not support campaign reports.' );
		}
		$settings = ( $this->settings )( $provider );
		if ( array() === $settings ) {
			return new Campaign_Workflow_Error( Campaign_Workflow_Error::PROVIDER_FAILED, 'The provider connection is unavailable. Ask a connection manager to verify it.' );
		}

		return $gateway->fetch( $settings, $reference->remote_id(), $audience );
	}
}
