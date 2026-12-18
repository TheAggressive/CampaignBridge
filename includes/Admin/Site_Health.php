<?php
/**
 * WordPress Site Health adapter over stored CampaignBridge health.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Admin;

use CampaignBridge\Core\Capabilities;
use CampaignBridge\Services\Health\Health_Snapshot;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Registers read-only tests and explicitly allowlisted, copy-safe debug fields. */
final class Site_Health {
	/** Register filters without reading storage or contacting a provider. */
	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'tests' ) );
		add_filter( 'debug_information', array( self::class, 'debug_information' ) );
	}

	/**
	 * Add direct tests sharing one lazy snapshot for this evaluation.
	 *
	 * @param array<string, mixed> $tests Core and third-party tests.
	 * @return array<string, mixed>
	 */
	public static function tests( array $tests ): array {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return $tests;
		}
		$tests['direct'] = is_array( $tests['direct'] ?? null ) ? $tests['direct'] : array();
		$snapshot        = new Health_Snapshot();
		foreach ( Health_Checks::definitions() as $key => $label ) {
			$tests['direct'][ 'campaignbridge_' . $key ] = array(
				'label'     => $label,
				'test'      => static function () use ( $snapshot, $key ): array {
					if ( ! current_user_can( Capabilities::MANAGE ) ) {
						return array();
					}

					return Health_Checks::evaluate( $snapshot->read() )[ $key ];
				},
				'skip_cron' => true,
			);
		}

		return $tests;
	}

	/**
	 * Add status flags, normalized timestamps, and counts; never raw stored records.
	 *
	 * @param array<string, mixed> $info Existing debug sections.
	 * @return array<string, mixed>
	 */
	public static function debug_information( array $info ): array {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return $info;
		}
		$health = ( new Health_Snapshot() )->read();
		$fields = array();
		$labels = Health_Checks::definitions();
		$states = array(
			'good'        => __( 'Good', 'campaignbridge' ),
			'recommended' => __( 'Needs attention', 'campaignbridge' ),
			'critical'    => __( 'Critical', 'campaignbridge' ),
		);
		foreach ( Health_Checks::evaluate( $health ) as $key => $result ) {
			$fields[ $key ] = array(
				'label' => $labels[ $key ],
				'value' => $states[ $result['status'] ],
				'debug' => $result['status'],
			);
		}
		$values = array(
			'checked_at'                     => array( __( 'Snapshot time (UTC)', 'campaignbridge' ), $health['checked_at'] ),
			'last_verified_at'               => array( __( 'Last stored verification (UTC)', 'campaignbridge' ), $health['last_verified_at'] ?? __( 'Not recorded', 'campaignbridge' ) ),
			'next_tick'                      => array( __( 'Next background tick (UTC)', 'campaignbridge' ), $health['jobs']['next_tick'] ?? __( 'Not scheduled', 'campaignbridge' ) ),
			'cron_disabled'                  => array( __( 'Traffic-triggered WP-Cron disabled', 'campaignbridge' ), $health['jobs']['cron_disabled'] ? __( 'Yes', 'campaignbridge' ) : __( 'No', 'campaignbridge' ) ),
			'failed_jobs'                    => array( __( 'Failed background jobs', 'campaignbridge' ), $health['schema_current'] ? ( $health['jobs']['counts']['failed'] ?? 0 ) : __( 'Unavailable', 'campaignbridge' ) ),
			'dead_jobs'                      => array( __( 'Dead background jobs', 'campaignbridge' ), $health['schema_current'] ? ( $health['jobs']['counts']['dead'] ?? 0 ) : __( 'Unavailable', 'campaignbridge' ) ),
			'overdue_jobs'                   => array( __( 'Overdue queued jobs', 'campaignbridge' ), $health['schema_current'] ? $health['jobs']['overdue'] : __( 'Unavailable', 'campaignbridge' ) ),
			'expired_leases'                 => array( __( 'Expired worker leases', 'campaignbridge' ), $health['schema_current'] ? $health['jobs']['expired_leases'] : __( 'Unavailable', 'campaignbridge' ) ),
			'unknown_campaigns'              => array( __( 'Campaigns needing reconciliation', 'campaignbridge' ), $health['schema_current'] ? $health['unknown_campaigns'] : __( 'Unavailable', 'campaignbridge' ) ),
			'stopped_watches'                => array( __( 'Stopped campaign watches', 'campaignbridge' ), $health['schema_current'] ? $health['jobs']['stopped_watches'] : __( 'Unavailable', 'campaignbridge' ) ),
			'manual_reconciliation_failures' => array( __( 'Recent failed or contradictory manual reconciliation checks', 'campaignbridge' ), $health['schema_current'] ? $health['failures']['manual_reconciliation'] : __( 'Unavailable', 'campaignbridge' ) ),
			'delivery_failures'              => array( __( 'Recent failed or uncertain delivery records', 'campaignbridge' ), $health['schema_current'] ? $health['failures']['delivery'] : __( 'Unavailable', 'campaignbridge' ) ),
			'reconciliation_failures'        => array( __( 'Unsuccessful attempts on recently errored reconciliation jobs', 'campaignbridge' ), $health['schema_current'] ? $health['failures']['reconciliation'] : __( 'Unavailable', 'campaignbridge' ) ),
		);
		foreach ( $values as $key => list( $label, $value ) ) {
			$fields[ $key ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info['campaignbridge'] = array(
			'label'       => __( 'CampaignBridge', 'campaignbridge' ),
			'description' => __( 'Aggregate stored state only. No credentials, account details, subscriber data, job payloads, or provider response bodies are included. Connection verification is historical; no provider request is made.', 'campaignbridge' ),
			'fields'      => $fields,
		);

		return $info;
	}
}
