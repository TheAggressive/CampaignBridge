<?php
/**
 * Delivery attempt persistence port.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Domain\Campaign;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Stores mutation attempts and provider-neutral outcomes. */
interface Delivery_Attempt_Source {
	/**
	 * One attempt by ID.
	 *
	 * @param string $id Record ID.
	 */
	public function get( string $id ): ?Delivery_Attempt;

	/**
	 * The attempt recorded for one campaign, operation, and idempotency key.
	 *
	 * @param string $campaign_id     Campaign ID.
	 * @param string $operation       Delivery operation.
	 * @param string $idempotency_key Client retry key; the same key replays the first outcome.
	 */
	public function find_idempotency( string $campaign_id, string $operation, string $idempotency_key ): ?Delivery_Attempt;

	/**
	 * Insert one attempt; duplicate idempotency identities fail.
	 *
	 * @param Delivery_Attempt $attempt The delivery attempt.
	 */
	public function add( Delivery_Attempt $attempt ): bool;

	/**
	 * Settle an unresolved attempt or replay an identical result. Settled outcomes are immutable.
	 *
	 * @param Delivery_Attempt $attempt The delivery attempt.
	 */
	public function update_result( Delivery_Attempt $attempt ): bool;

	/**
	 * A page of one campaign's attempts, newest first.
	 *
	 * @param string $campaign_id Campaign ID.
	 * @param int    $limit       Maximum number of records.
	 * @param int    $offset      Number of records to skip.
	 * @return array<int, Delivery_Attempt>
	 */
	public function for_campaign( string $campaign_id, int $limit = 50, int $offset = 0 ): array;

	/**
	 * Find all attempts matching the given operations and statuses, oldest first.
	 *
	 * @param string        $campaign_id Campaign ID.
	 * @param array<string> $operations  Delivery operations.
	 * @param array<string> $statuses    Attempt statuses.
	 * @return array<int, Delivery_Attempt>|null Null when the evidence could not be read.
	 */
	public function matching_attempts( string $campaign_id, array $operations, array $statuses ): ?array;

	/**
	 * Evidence that a remote campaign may already exist, when its local reference is missing.
	 *
	 * @param string $campaign_id Campaign ID.
	 * @return array<int, Delivery_Attempt>|null One blocking attempt, an empty array when absent, or null when unreadable.
	 */
	public function remote_evidence( string $campaign_id ): ?array;

	/**
	 * Count attempts for an operation in a rolling time window.
	 *
	 * @param string $campaign_id Campaign ID.
	 * @param string $operation   Delivery operation.
	 * @param string $since       Inclusive UTC timestamp.
	 * @return int|null Null when the count could not be read.
	 */
	public function count_operation_since( string $campaign_id, string $operation, string $since ): ?int;

	/**
	 * Number of attempts recorded for one campaign.
	 *
	 * @param string $campaign_id Campaign ID.
	 */
	public function count_for_campaign( string $campaign_id ): int;
}
