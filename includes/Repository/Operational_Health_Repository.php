<?php // phpcs:disable CampaignBridge.Standard.Sniffs.Database -- Aggregate health reads are confined to this repository.
// phpcs:disable CampaignBridge.Standard.Sniffs.Database.DatabaseOperation.DirectWpdbManipulation,CampaignBridge.Standard.Sniffs.Database.DirectDatabaseQuery.DirectWpdbPropertyAccess,CampaignBridge.Standard.Sniffs.Database.DirectDatabaseQuery.DirectDatabaseMethod
/**
 * Aggregate operational health without loading campaigns, credentials, or payloads.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Repository;

use CampaignBridge\Domain\Campaign\Campaign_State;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads site-wide counts for privileged operational health surfaces. */
final class Operational_Health_Repository {
	/**
	 * Count stopped watches across every eligible campaign, without a page limit.
	 *
	 * @param array<int, string> $states Watched campaign states.
	 * @param string             $job_type Watch job type.
	 */
	public function stopped_watches( array $states, string $job_type ): int {
		$states = array_values( array_filter( $states, array( Campaign_State::class, 'is_valid' ) ) );
		if ( ! Schema_Manager::is_current() || array() === $states ) {
			return 0;
		}
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $states ), '%s' ) );
		// Match the sweep's active-first, latest-finished-watch selection.
		$sql = 'SELECT COUNT(*) FROM %i c WHERE c.state IN (' . $placeholders . ") AND COALESCE((
			SELECT CASE WHEN j.dedupe_key IS NULL AND j.state IN ('failed', 'dead') AND j.updated_at >= c.updated_at THEN 1 ELSE 0 END
			FROM %i j WHERE j.target_type = 'campaign' AND j.target_id = c.id AND j.job_type = %s
			ORDER BY (j.dedupe_key IS NOT NULL) DESC, j.updated_at DESC, j.id DESC LIMIT 1
		), 0) = 1";

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Live aggregate health, with no row hydration or candidate limit.
			$wpdb->prepare( $sql, ...array_merge( array( Schema_Manager::table( 'campaigns' ) ), $states, array( Schema_Manager::table( 'jobs' ), $job_type ) ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL and generated placeholders; all values and identifiers are prepared.
		);
	}

	/**
	 * Failed/uncertain delivery records and unsuccessful attempts on recently errored jobs.
	 *
	 * Job attempts are lifetime counters since the last successful recurring run;
	 * the window applies to the job's last update, not to every attempt's date.
	 *
	 * @param string $since Earliest update time, UTC.
	 * @param string $watch_type Reconciliation watch type.
	 * @param string $hint_type Reconciliation hint type.
	 * @return array{delivery: int, reconciliation: int, manual_reconciliation: int}
	 */
	public function failures( string $since, string $watch_type, string $hint_type ): array {
		if ( ! Schema_Manager::is_current() ) {
			return array(
				'delivery'              => 0,
				'reconciliation'        => 0,
				'manual_reconciliation' => 0,
			);
		}
		global $wpdb;
		$since_db  = Database_Values::to_database_time( $since );
		$delivery  = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate stored attempt results, never provider traffic.
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('failed', 'unknown') AND updated_at >= %s", Schema_Manager::table( 'delivery_attempts' ), $since_db )
		);
		$reconcile = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Count only recorded unsuccessful attempts; a current claim is not a failure yet.
			$wpdb->prepare(
				"SELECT COALESCE(SUM(CASE WHEN state = 'claimed' THEN GREATEST(attempts - 1, 0) ELSE attempts END), 0) FROM %i WHERE job_type IN (%s, %s) AND state IN ('queued', 'claimed', 'failed', 'dead') AND last_error IS NOT NULL AND last_error <> 'cancelled_by_operator' AND updated_at >= %s",
				Schema_Manager::table( 'jobs' ),
				$watch_type,
				$hint_type,
				$since_db
			)
		);

		// Audit_Event_Repository writes canonical compact JSON through Database_Values.
		// Match exact normalized error-code tokens without requiring vendor-specific JSON functions.
		$manual = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Count named-actor reconciliation errors; automatic failures are represented by jobs above.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE action = 'campaign_reconcile' AND actor_user_id IS NOT NULL AND created_at >= %s AND (result = 'unknown' OR (result = 'failure' AND (context_json LIKE %s OR context_json LIKE %s)))",
				Schema_Manager::table( 'audit_events' ),
				$since_db,
				'%' . $wpdb->esc_like( '"error_code":"provider_failed"' ) . '%',
				'%' . $wpdb->esc_like( '"error_code":"persistence_failed"' ) . '%'
			)
		);

		return array(
			'delivery'              => (int) $delivery,
			'reconciliation'        => (int) $reconcile,
			'manual_reconciliation' => (int) $manual,
		);
	}
}
