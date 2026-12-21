<?php // phpcs:disable CampaignBridge.Standard.Sniffs.Database -- Authorized storage projections for WordPress privacy requests.
// phpcs:disable CampaignBridge.Standard.Sniffs.Database.DatabaseOperation.DirectWpdbManipulation,CampaignBridge.Standard.Sniffs.Database.DirectDatabaseQuery.DirectWpdbPropertyAccess,CampaignBridge.Standard.Sniffs.Database.DirectDatabaseQuery.DirectDatabaseMethod -- Privacy reads stay within the repository boundary.
/**
 * Personal-data projections and removal of private operator preferences.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Repository;

use CampaignBridge\Core\Storage;
use CampaignBridge\Core\Storage_Prefixes;
use CampaignBridge\Post_Types\Post_Type_Email_Template;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads only fields linked to the subject's account or explicit sender email. */
final class Privacy_Repository {
	public const PAGE_SIZE = 50;

	private const USER_META = array( Onboarding_Dismissal_Repository::META_KEY, Storage_Prefixes::NOTICE_USER_META_KEY );

	/**
	 * A bounded page in each local operational data source.
	 *
	 * @param int    $user_id Subject's WordPress user ID, or zero for a non-account sender.
	 * @param string $email   Normalized subject email.
	 * @param int    $offset  Starting offset within each source.
	 * @return array{campaigns: array<int, array<string, mixed>>, audits: array<int, array<string, mixed>>, templates: array<int, array<string, mixed>>, snapshots: array<int, array<string, mixed>>, done: bool}
	 * @throws \RuntimeException When storage is unavailable or a candidate record is malformed.
	 */
	public function records( int $user_id, string $email, int $offset ): array {
		if ( ! Schema_Manager::is_current() ) {
			throw new \RuntimeException( 'CampaignBridge storage unavailable.' );
		}
		global $wpdb;
		$campaigns = array();
		$audits    = array();
		if ( 0 < $user_id ) {
			$campaigns = $this->rows(
				$wpdb->prepare(
					'SELECT id, state, created_at, updated_at, owner_user_id = %d AS is_owner, approved_by_user_id = %d AS is_approver FROM %i WHERE owner_user_id = %d OR approved_by_user_id = %d ORDER BY id LIMIT %d OFFSET %d',
					$user_id,
					$user_id,
					Schema_Manager::table( 'campaigns' ),
					$user_id,
					$user_id,
					self::PAGE_SIZE,
					$offset
				)
			);
			$audits    = $this->rows(
				$wpdb->prepare(
					'SELECT id, action, target_type, result, created_at FROM %i WHERE actor_user_id = %d ORDER BY sequence_number LIMIT %d OFFSET %d',
					Schema_Manager::table( 'audit_events' ),
					$user_id,
					self::PAGE_SIZE,
					$offset
				)
			);
		}

		// Include revisions of email templates, including previously authored sender metadata.
		$templates = $this->rows(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID, p.post_parent, p.post_type, p.post_date_gmt, (%d > 0 AND p.post_author = %d) AS is_author
				FROM %i p LEFT JOIN %i parent ON parent.ID = p.post_parent
				LEFT JOIN %i sender_meta ON sender_meta.post_id = p.ID AND sender_meta.meta_key = 'campaignbridge_sender_email' AND LOWER(TRIM(sender_meta.meta_value)) = %s
				WHERE (p.post_type = %s OR (p.post_type = 'revision' AND parent.post_type = %s))
				AND ((%d > 0 AND p.post_author = %d) OR sender_meta.post_id IS NOT NULL)
				ORDER BY p.ID LIMIT %d OFFSET %d",
				$user_id,
				$user_id,
				$wpdb->posts,
				$wpdb->posts,
				$wpdb->postmeta,
				$email,
				Post_Type_Email_Template::POST_TYPE,
				Post_Type_Email_Template::POST_TYPE,
				$user_id,
				$user_id,
				self::PAGE_SIZE,
				$offset
			)
		);
		// The envelope is a small canonical JSON value. Never load the review input or compiled artifact.
		$snapshots = $this->rows(
			$wpdb->prepare(
				'SELECT id, created_at, envelope FROM %i WHERE LOWER(envelope) LIKE %s ORDER BY id LIMIT %d OFFSET %d',
				Schema_Manager::table( 'campaign_snapshots' ),
				'%' . $wpdb->esc_like( $email ) . '%',
				self::PAGE_SIZE,
				$offset
			)
		);
		$done      = max( count( $campaigns ), count( $audits ), count( $templates ), count( $snapshots ) ) < self::PAGE_SIZE;

		$matching_templates = array();
		foreach ( $templates as $template ) {
			$id = (int) $template['ID'];
			// Confirm exact identity after the database's collation-based candidate search.
			$emails = Storage::get_post_meta( $id, 'campaignbridge_sender_email' );
			$match  = array_filter( is_array( $emails ) ? $emails : array(), static fn ( $value ): bool => self::matches( $value, $email ) );
			if ( array() !== $match ) {
				$template['sender_email'] = $email;
				$template['sender_name']  = self::matches( Storage::get_post_meta( $id, 'campaignbridge_sender_email', true ), $email )
					? Storage::get_post_meta( $id, 'campaignbridge_sender_name', true )
					: '';
			}
			if ( array() !== $match || ( 0 < $user_id && 1 === (int) $template['is_author'] ) ) {
				$matching_templates[] = $template;
			}
		}

		$matching_snapshots = array();
		foreach ( $snapshots as $snapshot ) {
			try {
				$envelope = Database_Values::decode_json( $snapshot['envelope'] );
			} catch ( \InvalidArgumentException $exception ) {
				throw new \RuntimeException( 'CampaignBridge privacy envelope is malformed.', 0, $exception );
			}
			if ( self::matches( $envelope['from_email'] ?? null, $email ) ) {
				$matching_snapshots[] = array(
					'id'           => $snapshot['id'],
					'created_at'   => $snapshot['created_at'],
					'sender_email' => $email,
					'sender_name'  => $envelope['from_name'] ?? '',
				);
			}
		}

		return array(
			'campaigns' => $campaigns,
			'audits'    => $audits,
			'templates' => $matching_templates,
			'snapshots' => $matching_snapshots,
			'done'      => $done,
		);
	}

	/**
	 * Site sender/reply-to settings explicitly saved for this email.
	 *
	 * @param string $email Normalized subject email.
	 * @return array<string, string>
	 */
	public function sender_defaults( string $email ): array {
		$matches = array();
		if ( self::matches( Storage::get_option( 'from_email' ), $email ) ) {
			$matches['from_email'] = $email;
			$name                  = Storage::get_option( 'from_name' );
			if ( is_string( $name ) ) {
				$matches['from_name'] = $name;
			}
		}
		if ( self::matches( Storage::get_option( 'reply_to' ), $email ) ) {
			$matches['reply_to'] = $email;
		}
		return $matches;
	}

	/**
	 * Whether the account has a stored onboarding preference.
	 *
	 * @param int $user_id Subject's account.
	 */
	public function onboarding( int $user_id ): ?bool {
		if ( 1 > $user_id || array() === Storage::get_user_meta( $user_id, Onboarding_Dismissal_Repository::META_KEY ) ) {
			return null;
		}
		return in_array( Storage::get_user_meta( $user_id, Onboarding_Dismissal_Repository::META_KEY, true ), array( '1', 1 ), true );
	}

	/**
	 * Persisted notices addressed to the account, without generating new notices.
	 *
	 * @param int $user_id Subject's account.
	 * @param int $offset  Page offset.
	 * @return array{notices: array<int, array<string, mixed>>, done: bool}
	 */
	public function notices( int $user_id, int $offset ): array {
		$notices = array();
		if ( 0 < $user_id ) {
			$stored = Storage::get_user_meta( $user_id, Storage_Prefixes::NOTICE_USER_META_KEY );
			foreach ( is_array( $stored ) ? $stored : array() as $collection ) {
				foreach ( is_array( $collection ) ? $collection : array() as $notice ) {
					if ( is_array( $notice ) && is_string( $notice['message'] ?? null ) ) {
						$notices[] = $notice;
					}
				}
			}
		}
		return array(
			'notices' => array_slice( $notices, $offset, self::PAGE_SIZE ),
			'done'    => count( $notices ) <= $offset + self::PAGE_SIZE,
		);
	}

	/**
	 * Erase only private CampaignBridge user metadata owned by the subject.
	 *
	 * @param int $user_id Subject's account.
	 * @return array{removed: bool, retained: bool}
	 */
	public function erase_preferences( int $user_id ): array {
		$removed  = false;
		$retained = false;
		if ( 0 < $user_id ) {
			foreach ( self::USER_META as $key ) {
				if ( array() === Storage::get_user_meta( $user_id, $key ) ) {
					continue;
				}
				$deleted       = Storage::delete_user_meta( $user_id, $key );
				$still_present = array() !== Storage::get_user_meta( $user_id, $key );
				$removed       = ( $deleted && ! $still_present ) || $removed;
				$retained      = $still_present || $retained;
			}
		}
		return array(
			'removed'  => $removed,
			'retained' => $retained,
		);
	}

	/**
	 * Compare an explicit stored contact field to the normalized request email.
	 *
	 * @param mixed  $value Stored contact.
	 * @param string $email Subject email.
	 */
	private static function matches( mixed $value, string $email ): bool {
		return is_string( $value ) && strtolower( trim( $value ) ) === $email;
	}

	/**
	 * Read a prepared projection; a database failure must not appear as no data.
	 *
	 * @param string $query Prepared SQL.
	 * @return array<int, array<string, mixed>>
	 * @throws \RuntimeException When the read fails.
	 */
	private function rows( string $query ): array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors();
		try {
			$rows = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Callers prepare fixed projections above.
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				throw new \RuntimeException( 'CampaignBridge privacy read failed.' );
			}
			return $rows;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}
}
