<?php
/**
 * Site-local retention settings.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Repository;

use CampaignBridge\Core\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stores the two cleanup windows together as one manager-controlled option. */
final class Retention_Policy_Repository {
	public const OPTION        = 'campaignbridge_retention_policy';
	public const FOREVER       = 'forever';
	public const JOB_PERIODS   = array(
		'7d'          => 7,
		'30d'         => 30,
		'90d'         => 90,
		'365d'        => 365,
		self::FOREVER => null,
	);
	public const AUDIT_PERIODS = array(
		'30d'         => 30,
		'90d'         => 90,
		'365d'        => 365,
		self::FOREVER => null,
	);

	/**
	 * The effective retention windows. Unrecognized stored settings suspend
	 * the affected cleanup until a manager saves a valid choice.
	 *
	 * @return array{job_days: string, audit_days: string}
	 */
	public function current(): array {
		$stored = Storage::get_option(
			self::OPTION,
			array(
				'job_days'   => '7d',
				'audit_days' => self::FOREVER,
			)
		);
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'job_days'   => in_array( $stored['job_days'] ?? null, array_keys( self::JOB_PERIODS ), true ) ? $stored['job_days'] : self::FOREVER,
			'audit_days' => in_array( $stored['audit_days'] ?? null, array_keys( self::AUDIT_PERIODS ), true ) ? $stored['audit_days'] : self::FOREVER,
		);
	}

	/**
	 * Save valid choices supplied by the manager-only Policies form.
	 *
	 * @param array<string, mixed> $data Submitted retention windows.
	 */
	public function save( array $data ): bool {
		if (
			! in_array( $data['job_days'] ?? null, array_keys( self::JOB_PERIODS ), true )
			|| ! in_array( $data['audit_days'] ?? null, array_keys( self::AUDIT_PERIODS ), true )
		) {
			return false;
		}

		$policy = array(
			'job_days'   => $data['job_days'],
			'audit_days' => $data['audit_days'],
		);
		return Storage::update_option( self::OPTION, $policy ) || Storage::get_option( self::OPTION ) === $policy;
	}
}
