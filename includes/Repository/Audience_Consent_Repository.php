<?php
/**
 * Audience permission declaration storage.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Repository;

use CampaignBridge\Core\Storage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stores only audience references and an opaque connection binding. */
final class Audience_Consent_Repository {
	/**
	 * Read the declarations for the specified connection.
	 *
	 * @param string $provider Provider slug.
	 * @param string $binding  Current connection binding.
	 * @return list<string>
	 */
	public function current( string $provider, string $binding ): array {
		$stored = Storage::get_option( 'campaignbridge_audience_consent_' . $provider, array() );
		if ( '' === $binding || ! is_array( $stored ) || ! is_string( $stored['binding'] ?? null ) || ! hash_equals( $binding, $stored['binding'] ) || ! is_array( $stored['audiences'] ?? null ) ) {
			return array();
		}
		$audiences = $stored['audiences'];
		foreach ( $audiences as $audience ) {
			if ( ! is_string( $audience ) || 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $audience ) ) {
				return array();
			}
		}

		return array_values( $audiences );
	}

	/**
	 * Atomically replace declarations for a provider.
	 *
	 * @param string        $provider  Provider slug.
	 * @param string        $binding   Connection binding.
	 * @param array<string> $audiences Confirmed audience references.
	 */
	public function replace( string $provider, string $binding, array $audiences ): bool {
		$value = array(
			'binding'   => $binding,
			'audiences' => $audiences,
		);
		$key   = 'campaignbridge_audience_consent_' . $provider;

		return Storage::update_option( $key, $value ) || Storage::get_option( $key ) === $value;
	}
}
