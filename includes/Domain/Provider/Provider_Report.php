<?php
/**
 * Provider-neutral aggregate campaign report.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Domain\Provider;

use CampaignBridge\Domain\Campaign\Record_Validation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Only aggregate provider-reported counts and event times; null means unavailable. */
final class Provider_Report {
	public const METRICS = array(
		'emails_sent',
		'hard_bounces',
		'soft_bounces',
		'opens',
		'unique_opens',
		'clicks',
		'unique_clickers',
		'unsubscribed',
		'abuse_reports',
	);

	/**
	 * Build a report from normalized, provider-reported values.
	 *
	 * @param string                  $provider Slug identifying the data source.
	 * @param string                  $sent_at  Provider-reported send time in UTC.
	 * @param string|null             $last_open_at Last reported open in UTC, when known.
	 * @param string|null             $last_click_at Last reported click in UTC, when known.
	 * @param array<string, int|null> $metrics Aggregate counts.
	 * @throws \InvalidArgumentException When a value is invalid.
	 */
	public function __construct(
		private readonly string $provider,
		private readonly string $sent_at,
		private readonly ?string $last_open_at,
		private readonly ?string $last_click_at,
		private readonly array $metrics
	) {
		Record_Validation::identifier( $provider, 'Report provider' );
		Record_Validation::timestamp( $sent_at, 'Report send time' );
		foreach ( array( $last_open_at, $last_click_at ) as $time ) {
			if ( null !== $time ) {
				Record_Validation::timestamp( $time, 'Report activity time' );
			}
		}
		Record_Validation::known_keys( $metrics, self::METRICS );
		foreach ( $metrics as $value ) {
			if ( null !== $value && ( ! is_int( $value ) || 0 > $value ) ) {
				throw new \InvalidArgumentException( 'Report counts must be non-negative integers or null.' );
			}
		}
	}

	/**
	 * The bounded report, retaining nulls for unavailable provider metrics.
	 *
	 * @return array{provider: string, sent_at: string, last_open_at: string|null, last_click_at: string|null, metrics: array<string, int|null>}
	 */
	public function to_array(): array {
		return array(
			'provider'      => $this->provider,
			'sent_at'       => $this->sent_at,
			'last_open_at'  => $this->last_open_at,
			'last_click_at' => $this->last_click_at,
			'metrics'       => array_replace( array_fill_keys( self::METRICS, null ), $this->metrics ),
		);
	}
}
