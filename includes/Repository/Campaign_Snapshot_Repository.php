<?php // phpcs:disable CampaignBridge.Standard.Sniffs.Database -- Typed port signatures document repository operations; this class is the authorized custom-table boundary.
// phpcs:disable CampaignBridge.Standard.Sniffs.Database.DatabaseOperation.DirectWpdbManipulation,CampaignBridge.Standard.Sniffs.Database.DirectDatabaseQuery.DirectWpdbPropertyAccess,CampaignBridge.Standard.Sniffs.Database.DirectDatabaseQuery.DirectDatabaseMethod -- Direct access is confined to this repository implementation.
/**
 * Durable immutable campaign snapshot repository.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Repository;

use CampaignBridge\Domain\Campaign\Campaign_Snapshot;
use CampaignBridge\Domain\Campaign\Campaign_Snapshot_Source;
use CampaignBridge\Domain\Campaign\Campaign_State;
use CampaignBridge\Domain\Job\Job_State;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stores exact M1 inputs/artifacts with insert-only revision identities. */
final class Campaign_Snapshot_Repository implements Campaign_Snapshot_Source {
	/**
	 * {@inheritDoc}
	 */
	public function get( string $id ): ?Campaign_Snapshot {
		if ( ! Schema_Manager::is_current() ) {
			return null;
		}
		global $wpdb;
		$table = Schema_Manager::table( 'campaign_snapshots' );
		$row   = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Repository detail lookup.
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s LIMIT 1", $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted table.
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function add( Campaign_Snapshot $snapshot ): bool {
		if ( ! Schema_Manager::is_current() || ! Database_Values::campaign_exists( $snapshot->campaign_id() ) ) {
			return false;
		}

		global $wpdb;
		$artifact   = $snapshot->artifact();
		$envelope   = $snapshot->envelope();
		$suppressed = $wpdb->suppress_errors();
		$inserted   = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert-only repository write.
			Schema_Manager::table( 'campaign_snapshots' ),
			array(
				'id'                   => $snapshot->id(),
				'data_version'         => $snapshot->to_array()['schema_version'],
				'campaign_id'          => $snapshot->campaign_id(),
				'revision'             => $snapshot->revision(),
				'review_input'         => Database_Values::encode_json( $snapshot->review_input()->to_array() ),
				'artifact_html'        => $artifact->html(),
				'artifact_text'        => $artifact->text(),
				'assets_json'          => Database_Values::encode_json( $artifact->assets() ),
				'artifact_fingerprint' => $artifact->fingerprint(),
				'compiler_version'     => $artifact->compiler_version(),
				'profile_version'      => $artifact->profile_version(),
				'created_at'           => Database_Values::to_database_time( $snapshot->created_at() ),
				'envelope'             => null === $envelope ? null : Database_Values::encode_json( $envelope->to_array() ),
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		$wpdb->suppress_errors( $suppressed );
		return false !== $inserted;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int, Campaign_Snapshot>
	 */
	public function for_campaign( string $campaign_id, int $limit = 50 ): array {
		if ( ! Schema_Manager::is_current() ) {
			return array();
		}
		global $wpdb;
		$table = Schema_Manager::table( 'campaign_snapshots' );
		$limit = max( 1, min( 100, $limit ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded repository listing.
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE campaign_id = %s AND content_expired_at IS NULL ORDER BY revision DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Allowlisted table.
				$campaign_id,
				$limit
			),
			ARRAY_A
		);

		$records = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$record = $this->hydrate( $row );
			if ( null !== $record ) {
				$records[] = $record;
			}
		}
		return $records;
	}

	/**
	 * {@inheritDoc}
	 */
	public function content_expired( string $id, string $campaign_id ): bool {
		if ( ! Schema_Manager::is_current() ) {
			return false;
		}
		global $wpdb;
		return '1' === (string) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the scoped expiration marker.
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE id = %s AND campaign_id = %s AND content_expired_at IS NOT NULL',
				Schema_Manager::table( 'campaign_snapshots' ),
				$id,
				$campaign_id
			)
		);
	}

	/**
	 * Expire local archived content, preserving its revision and fingerprint.
	 * Eligibility and the expiration marker are checked in the same bounded write.
	 *
	 * @param string $before Strict UTC archive cutoff.
	 * @param string $now    UTC expiration time.
	 * @param int    $limit  Maximum number of snapshots.
	 */
	public function expire_archived( string $before, string $now, int $limit ): int {
		if ( ! Schema_Manager::is_current() || $limit < 1 ) {
			return 0;
		}
		global $wpdb;
		$expired = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded cleanup preserves identities and checks recovery evidence.
			$wpdb->prepare(
				"UPDATE %i SET review_input = '{}', artifact_html = '', artifact_text = '', assets_json = '[]', envelope = NULL, content_expired_at = %s
				 WHERE content_expired_at IS NULL AND campaign_id IN (
					SELECT c.id FROM %i c WHERE c.state = %s AND c.updated_at < %s
					AND NOT EXISTS (SELECT 1 FROM %i r WHERE r.campaign_id = c.id)
					AND NOT EXISTS (SELECT 1 FROM %i a WHERE a.campaign_id = c.id)
					AND NOT EXISTS (SELECT 1 FROM %i j WHERE j.target_type = 'campaign' AND j.target_id = c.id AND j.state <> %s)
					AND NOT EXISTS (SELECT 1 FROM %i l WHERE l.lock_name = CONCAT('campaign:', c.id) AND l.expires_at > %s)
				 ) ORDER BY created_at, id LIMIT %d",
				Schema_Manager::table( 'campaign_snapshots' ),
				Database_Values::to_database_time( $now ),
				Schema_Manager::table( 'campaigns' ),
				Campaign_State::ARCHIVED,
				Database_Values::to_database_time( $before ),
				Schema_Manager::table( 'remote_campaigns' ),
				Schema_Manager::table( 'delivery_attempts' ),
				Schema_Manager::table( 'jobs' ),
				Job_State::SUCCEEDED,
				Schema_Manager::table( 'locks' ),
				Database_Values::to_database_time( $now ),
				$limit
			)
		);
		return (int) $expired;
	}

	/**
	 * Rebuild a snapshot from a database row, or null when the row is malformed.
	 *
	 * @param array<string, mixed> $row Database row.
	 */
	private function hydrate( array $row ): ?Campaign_Snapshot {
		if ( null !== ( $row['content_expired_at'] ?? null ) ) {
			return null;
		}
		try {
			$review = Database_Values::decode_json( $row['review_input'] ?? null );
			$assets = Database_Values::decode_json( $row['assets_json'] ?? null );
			$stored = $row['envelope'] ?? null;
			$data   = array(
				'schema_version' => Database_Values::integer( $row['data_version'] ?? null, 'Snapshot data version' ),
				'id'             => $row['id'] ?? null,
				'campaign_id'    => $row['campaign_id'] ?? null,
				'revision'       => Database_Values::integer( $row['revision'] ?? null, 'Snapshot revision' ),
				'review_input'   => $review,
				'artifact'       => array(
					'schema_version'   => 1,
					'html'             => $row['artifact_html'] ?? null,
					'text'             => $row['artifact_text'] ?? null,
					'assets'           => $assets,
					'fingerprint'      => $row['artifact_fingerprint'] ?? null,
					'compiler_version' => $row['compiler_version'] ?? null,
					'profile_version'  => $row['profile_version'] ?? null,
				),
				'created_at'     => Database_Values::from_database_time( $row['created_at'] ?? null ),
			);
			if ( null !== $stored && '' !== $stored ) {
				$data['envelope'] = Database_Values::decode_json( $stored );
			}

			return Campaign_Snapshot::from_array( $data );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}
}
