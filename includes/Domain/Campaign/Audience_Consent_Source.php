<?php
/**
 * Audience permission policy contract.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Domain\Campaign;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Manager declarations for the current provider connection. */
interface Audience_Consent_Source {
	/**
	 * Whether this audience has a current permission declaration.
	 *
	 * @param string                    $provider Provider slug.
	 * @param string                    $audience Exact audience reference.
	 * @param array<string, mixed>|null $settings Credentials used for this operation, or null to check the current connection.
	 */
	public function permits( string $provider, string $audience, ?array $settings = null ): bool;
}
