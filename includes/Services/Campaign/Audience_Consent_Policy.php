<?php
/**
 * Connection-bound audience permission declarations.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Services\Campaign;

use CampaignBridge\Core\Encryption;
use CampaignBridge\Domain\Campaign\Audience_Consent_Source;
use CampaignBridge\Domain\Provider\Discovery_Values;
use CampaignBridge\Repository\Audience_Consent_Repository;
use CampaignBridge\Repository\Provider_Connection_Repository;
use CampaignBridge\Services\Provider\Provider_Discovery_Factory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Evaluates current permission declarations without storing subscriber data. */
final class Audience_Consent_Policy implements Audience_Consent_Source {
	/** {@inheritDoc} */
	public function permits( string $provider, string $audience, ?array $settings = null ): bool {
		$binding = $this->binding( $provider, $settings );

		return in_array( $audience, ( new Audience_Consent_Repository() )->current( $provider, $binding ), true );
	}

	/**
	 * Current confirmed audience references.
	 *
	 * @param string $provider Provider slug.
	 * @return list<string>
	 */
	public function current( string $provider ): array {
		return ( new Audience_Consent_Repository() )->current( $provider, $this->binding( $provider ) );
	}

	/**
	 * A form token scoped to the current credential, to reject a stale screen after a connection change.
	 *
	 * @param string $provider Provider slug.
	 */
	public function confirmation_token( string $provider ): string {
		return wp_create_nonce( 'campaignbridge_audience_consent_' . $provider . $this->binding( $provider ) );
	}

	/**
	 * Replace declarations after explicit confirmation by a manager.
	 *
	 * @param string $provider  Provider slug.
	 * @param string $lines     Audience references, one per line.
	 * @param bool   $confirmed Explicit permission declaration.
	 * @param string $token     Connection-scoped form token.
	 */
	public function save( string $provider, string $lines, bool $confirmed, string $token ): bool {
		if ( ! current_user_can( \CampaignBridge\Core\Capabilities::MANAGE ) || ! in_array( $provider, Provider_Discovery_Factory::PROVIDERS, true ) ) {
			return false;
		}
		$binding = $this->binding( $provider );
		if ( ! wp_verify_nonce( $token, 'campaignbridge_audience_consent_' . $provider . $binding ) ) {
			return false;
		}

		$audiences = array();
		foreach ( explode( "\n", str_replace( "\r", "\n", $lines ) ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			try {
				$audiences[] = Discovery_Values::remote_id( $line, 'Audience' );
			} catch ( \InvalidArgumentException ) {
				return false;
			}
		}

		if ( array() !== $audiences && ( ! $confirmed || '' === $binding ) ) {
			return false;
		}

		return ( new Audience_Consent_Repository() )->replace( $provider, $binding, array_values( array_unique( $audiences ) ) );
	}

	/**
	 * Derive a site-keyed binding. Explicit settings must still match the current connection.
	 *
	 * @param string                    $provider Provider slug.
	 * @param array<string, mixed>|null $settings Credentials for the operation.
	 */
	private function binding( string $provider, ?array $settings = null ): string {
		if ( ! in_array( $provider, Provider_Discovery_Factory::PROVIDERS, true ) ) {
			return '';
		}
		$encrypted = ( new Provider_Connection_Repository() )->get( $provider )?->api_key() ?? '';
		if ( '' === $encrypted ) {
			return '';
		}
		try {
			$key = Encryption::decrypt( $encrypted );
		} catch ( \Throwable ) {
			return '';
		}
		if ( '' === $key || ( null !== $settings && ( ! is_string( $settings['api_key'] ?? null ) || ! hash_equals( $key, $settings['api_key'] ) ) ) ) {
			return '';
		}

		return hash_hmac( 'sha256', $provider . "\0" . $encrypted, wp_salt( 'auth' ) );
	}
}
