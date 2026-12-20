<?php
/**
 * Required content controls for provider delivery.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Domain\Campaign;

use CampaignBridge\Domain\Email\Compile_Diagnostic;
use CampaignBridge\Domain\Email\Review_Input;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Checks successfully compiled review inputs for provider delivery readiness. */
final class Campaign_Compliance {
	/**
	 * Required controls for an artifact that passed the email compiler.
	 *
	 * The compiler already checks the footer's placement, address and link label.
	 * A provider campaign must additionally contain that footer and use its
	 * provider-resolved unsubscribe destination.
	 *
	 * @param Review_Input           $input    Frozen review input.
	 * @param Campaign_Envelope|null $envelope Frozen envelope.
	 * @return array<int, Compile_Diagnostic>
	 */
	public static function diagnostics( Review_Input $input, ?Campaign_Envelope $envelope ): array {
		$diagnostics = array();
		$problems    = null === $envelope ? array( 'envelope_missing' ) : $envelope->problems();
		if ( array() !== $problems ) {
			$diagnostics[] = Compile_Diagnostic::error(
				'compliance.envelope.incomplete',
				'envelope',
				'Fix the template subject, preview text, or sender settings (' . implode( ', ', $problems ) . ').'
			);
		}

		$has_footer = false;
		foreach ( $input->blocks() as $block ) {
			if ( 'campaignbridge/container' === ( $block['blockName'] ?? null ) ) {
				$children   = $block['innerBlocks'] ?? array();
				$has_footer = is_array( $children ) && in_array( 'campaignbridge/compliance-footer', array_column( $children, 'blockName' ), true );
			}
		}
		if ( ! $has_footer ) {
			$diagnostics[] = Compile_Diagnostic::error( 'compliance.footer.missing', 'document', 'Add a compliance footer with your physical postal address.' );
		}

		$unsubscribe = $input->context()->metadata( 'unsubscribe_url' );
		if ( null !== $unsubscribe && '' !== $unsubscribe ) {
			$diagnostics[] = Compile_Diagnostic::error( 'compliance.unsubscribe.provider_required', 'document', 'Clear the custom unsubscribe URL in template settings to use the provider unsubscribe link.' );
		}

		return $diagnostics;
	}

	/**
	 * Explain why a frozen artifact cannot proceed to provider delivery.
	 *
	 * @param Campaign_Snapshot $snapshot Integrity-checked snapshot.
	 */
	public static function problem( Campaign_Snapshot $snapshot ): ?string {
		$diagnostics = self::diagnostics( $snapshot->review_input(), $snapshot->envelope() );
		if ( array() === $diagnostics ) {
			return null;
		}

		return $diagnostics[0]->to_array()['message'] . ' Correct the template and review a fresh snapshot.';
	}
}
