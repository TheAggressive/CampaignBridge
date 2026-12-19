<?php
/**
 * Production wiring for campaign reporting.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Services\Campaign;

use CampaignBridge\Domain\Provider\Provider_Report_Gateway;
use CampaignBridge\Providers\Mailchimp_Report_Gateway;
use CampaignBridge\Services\Provider\Provider_Discovery_Factory;
use CampaignBridge\Workflow\Campaign\Campaign_Report_Workflow;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Provides the report workflow and adapters for its supported providers. */
final class Campaign_Report_Factory {
	/**
	 * Get a provider's report adapter without contacting it.
	 *
	 * @param string|null $provider Provider slug.
	 */
	public static function gateway( ?string $provider ): ?Provider_Report_Gateway {
		return match ( $provider ) {
			'mailchimp' => new Mailchimp_Report_Gateway(),
			default     => null,
		};
	}

	/** Build the report workflow. */
	public static function create(): Campaign_Report_Workflow {
		return new Campaign_Report_Workflow(
			Campaign_History_Factory::create(),
			self::gateway( ... ),
			Provider_Discovery_Factory::settings( ... )
		);
	}
}
