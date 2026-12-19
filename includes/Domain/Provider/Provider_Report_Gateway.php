<?php
/**
 * Read-only provider reporting port.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Domain\Provider;

use CampaignBridge\Domain\Campaign\Provider_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The adapter reads one aggregate report for an existing campaign and audience. */
interface Provider_Report_Gateway {
	/**
	 * Fetch aggregate report data; never request subscriber-level details.
	 *
	 * @param array<string, mixed> $settings Decrypted provider settings for this call.
	 * @param string               $remote_id Stored provider campaign ID.
	 * @param string               $audience_id Stored audience reference.
	 */
	public function fetch( array $settings, string $remote_id, string $audience_id ): Provider_Report|Provider_Error;
}
