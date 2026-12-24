<?php
/**
 * Reconcile a campaign with what its provider reports.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Workflow\Campaign;

use CampaignBridge\Workflow\Lock\Lock_Manager;
use CampaignBridge\Domain\Campaign\Audit_Context;
use CampaignBridge\Domain\Campaign\Audit_Event;
use CampaignBridge\Domain\Campaign\Audit_Event_Source;
use CampaignBridge\Domain\Campaign\Campaign;
use CampaignBridge\Domain\Campaign\Campaign_Source;
use CampaignBridge\Domain\Campaign\Campaign_State;
use CampaignBridge\Domain\Campaign\Campaign_Transaction;
use CampaignBridge\Domain\Campaign\Delivery_Attempt;
use CampaignBridge\Domain\Campaign\Delivery_Attempt_Source;
use CampaignBridge\Domain\Campaign\Delivery_Attempt_Status;
use CampaignBridge\Domain\Campaign\Delivery_Operation;
use CampaignBridge\Domain\Campaign\Provider_Error;
use CampaignBridge\Domain\Campaign\Provider_Error_Category;
use CampaignBridge\Domain\Campaign\Remote_Campaign_Reference;
use CampaignBridge\Domain\Campaign\Remote_Campaign_Reference_Source;
use CampaignBridge\Domain\Campaign\Retryability;
use CampaignBridge\Domain\Provider\Provider_Capabilities;
use CampaignBridge\Domain\Provider\Provider_Draft_Gateway;
use CampaignBridge\Domain\Provider\Provider_Operation;
use CampaignBridge\Domain\Provider\Remote_Draft_State;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settles unconfirmed outcomes and follows the provider's campaign state.
 *
 * Protocol:
 *
 * 1. Read only. The provider is inspected; nothing is created, scheduled,
 *    sent, or changed there, so repeating reconciliation is always safe.
 * 2. Evidence only. An attempt is settled as succeeded or failed only from
 *    what the provider reports, never from a timeout. A `pending` attempt
 *    younger than SETTLE_SECONDS may still be in flight and is left alone.
 *    Evidence that a request took effect settles it at once, but "not
 *    applied" is accepted only once the attempt is SETTLE_SECONDS old: a
 *    provider may still be applying a request whose response was lost.
 * 3. A create whose outcome was not confirmed is found by its correlation
 *    title. One match records the draft; none, when the search was complete
 *    and the settle time has passed, proves it was not created. Several
 *    matches, or an incomplete search, stay unresolved.
 * 4. With a remote reference, the campaign follows the provider's status
 *    (draft, scheduled with its send time, sending, sent, canceled), and
 *    each unresolved schedule, unschedule, or send is settled by whether
 *    that status shows it took effect.
 * 5. Contradictions are never papered over: a missing remote campaign, an
 *    untracked status, or a status the local state cannot follow is
 *    recorded and returned as `reconciliation_required`.
 * 6. Writes claim the campaign version in the same transaction, so they
 *    serialize with delivery requests and with each other.
 */
final class Campaign_Reconciler {
	/** Seconds a pending request may still be in flight, and a missing draft must stay missing. */
	public const SETTLE_SECONDS = 300;

	/** How far before the attempt the draft search starts, allowing for clock skew. */
	private const SEARCH_MARGIN_SECONDS = 3600;

	/** Observed state when the provider no longer has the campaign. */
	public const OBSERVED_MISSING = 'missing';

	/** Observed state for a provider status CampaignBridge does not track. */
	public const OBSERVED_OTHER = 'other';

	private const ACTION = 'campaign_reconcile';

	/** Operations whose outcome the provider's campaign state can prove. Test sends cannot be observed. */
	private const RECONCILABLE = array( Delivery_Operation::CREATE_DRAFT, Delivery_Operation::SCHEDULE, Delivery_Operation::UNSCHEDULE, Delivery_Operation::SEND );

	/**
	 * Provider progress that follows from a request that already succeeded: a
	 * scheduled campaign starting or finishing its send, and a send finishing.
	 * These are expected, not changes made outside CampaignBridge.
	 */
	private const PROGRESSIONS = array(
		Campaign_State::SCHEDULED => array( Campaign_State::SENDING, Campaign_State::SENT ),
		Campaign_State::SENDING   => array( Campaign_State::SENT ),
	);

	/** Local states that follow the provider's delivery lifecycle. */
	private const DELIVERY_STATES = array( Campaign_State::PROVIDER_DRAFT, Campaign_State::SCHEDULED, Campaign_State::SENDING, Campaign_State::UNKNOWN );

	/** Local state, and recorded observation, for each provider status. */
	private const EVIDENCE = array(
		Remote_Draft_State::DRAFT     => array( Campaign_State::PROVIDER_DRAFT, Campaign_Draft_Handoff::OBSERVED_DRAFT ),
		Remote_Draft_State::SCHEDULED => array( Campaign_State::SCHEDULED, Campaign_Scheduler::OBSERVED_SCHEDULED ),
		Remote_Draft_State::SENDING   => array( Campaign_State::SENDING, Campaign_Scheduler::OBSERVED_SENDING ),
		Remote_Draft_State::SENT      => array( Campaign_State::SENT, 'sent' ),
		Remote_Draft_State::CANCELED  => array( Campaign_State::CANCELLED, 'canceled' ),
	);

	/**
	 * Build the campaign reconciler.
	 *
	 * @param Campaign_Source                  $campaigns    Campaign storage.
	 * @param Remote_Campaign_Reference_Source $references   Remote reference storage.
	 * @param Delivery_Attempt_Source          $attempts     Delivery attempt storage.
	 * @param Audit_Event_Source               $audits       Audit event storage.
	 * @param Campaign_Transaction             $transaction  Runs writes atomically.
	 * @param Campaign_Id_Generator            $ids          Identifier generator.
	 * @param Campaign_Clock                   $clock        Source of the current time.
	 * @param Provider_Draft_Gateway           $drafts       Provider draft gateway.
	 * @param Provider_Capabilities            $capabilities What the provider supports.
	 * @param Lock_Manager|null                $locks        Lock manager; null runs without locking.
	 */
	public function __construct(
		private readonly Campaign_Source $campaigns,
		private readonly Remote_Campaign_Reference_Source $references,
		private readonly Delivery_Attempt_Source $attempts,
		private readonly Audit_Event_Source $audits,
		private readonly Campaign_Transaction $transaction,
		private readonly Campaign_Id_Generator $ids,
		private readonly Campaign_Clock $clock,
		private readonly Provider_Draft_Gateway $drafts,
		private readonly Provider_Capabilities $capabilities,
		private readonly ?Lock_Manager $locks = null
	) {}

	/**
	 * Reconcile one campaign with its provider.
	 *
	 * @param Campaign_Actor       $actor       Who is acting, with their resolved campaign authority.
	 * @param string               $campaign_id Campaign ID.
	 * @param array<string, mixed> $settings    Decrypted provider settings for this call only.
	 */
	public function reconcile( Campaign_Actor $actor, string $campaign_id, array $settings ): Campaign_Reconcile_Result {
		if ( null === $this->locks ) {
			return $this->reconcile_unlocked( $actor, $campaign_id, $settings );
		}

		return $this->locks->campaign(
			$campaign_id,
			Delivery_Operation::RECONCILE,
			fn (): Campaign_Reconcile_Result => $this->reconcile_unlocked( $actor, $campaign_id, $settings ),
			fn ( Campaign_Workflow_Error $locked ): Campaign_Reconcile_Result => Campaign_Reconcile_Result::failure( $locked )
		);
	}

	/**
	 * Reconcile one campaign as an automatic background check.
	 *
	 * Acts for no user, so it skips the user-authority check; it is reachable
	 * only from the reconciliation job, never from a request. It holds the
	 * same campaign lock, reads the provider, and records what it reports,
	 * exactly like an operator's reconcile, and never sends or schedules.
	 *
	 * @param string               $campaign_id Campaign ID.
	 * @param array<string, mixed> $settings    Decrypted provider settings for this call only.
	 */
	public function reconcile_in_background( string $campaign_id, array $settings ): Campaign_Reconcile_Result {
		if ( null === $this->locks ) {
			return $this->reconcile_unlocked( null, $campaign_id, $settings );
		}

		return $this->locks->campaign(
			$campaign_id,
			Delivery_Operation::RECONCILE,
			fn (): Campaign_Reconcile_Result => $this->reconcile_unlocked( null, $campaign_id, $settings ),
			fn ( Campaign_Workflow_Error $locked ): Campaign_Reconcile_Result => Campaign_Reconcile_Result::failure( $locked )
		);
	}

	/**
	 * The operation itself, run while the campaign lock is held.
	 *
	 * @param Campaign_Actor|null  $actor       Who is acting; null for an automatic background check.
	 * @param string               $campaign_id Campaign ID.
	 * @param array<string, mixed> $settings    Decrypted provider settings for this call only.
	 */
	private function reconcile_unlocked( ?Campaign_Actor $actor, string $campaign_id, array $settings ): Campaign_Reconcile_Result {
		$campaign = $this->campaigns->get( $campaign_id );
		if ( null === $campaign ) {
			return $this->refuse( Campaign_Workflow_Error::NOT_FOUND, 'Campaign was not found.', $actor, $campaign_id );
		}
		// A background check acts for no user: it only reads the provider and records what it reports.
		if ( null !== $actor && ! $actor->can_deliver( $campaign ) ) {
			return $this->refuse( Campaign_Workflow_Error::FORBIDDEN, 'Campaign operation is not allowed.', $actor, $campaign_id, $campaign, 'denied' );
		}
		if ( ! $this->capabilities->supports( Provider_Operation::RECONCILE ) || $this->drafts->slug() !== $campaign->provider() ) {
			return $this->refuse( Campaign_Workflow_Error::INVALID_INPUT, 'The campaign must target a provider that supports reconciliation.', $actor, $campaign_id, $campaign );
		}

		$unresolved = $this->attempts->matching_attempts( $campaign_id, self::RECONCILABLE, array( Delivery_Attempt_Status::PENDING, Delivery_Attempt_Status::UNKNOWN ) );
		if ( null === $unresolved ) {
			return $this->refuse( Campaign_Workflow_Error::PERSISTENCE_FAILED, 'Earlier delivery requests could not be verified.', $actor, $campaign_id, $campaign );
		}
		foreach ( $unresolved as $attempt ) {
			$age = $this->age( $attempt );
			if ( Delivery_Attempt_Status::PENDING === $attempt->status() && $age < self::SETTLE_SECONDS ) {
				return $this->refuse(
					Campaign_Workflow_Error::RECONCILIATION_REQUIRED,
					sprintf( 'A %s request is still in progress. Reconcile again in %d seconds.', str_replace( '_', ' ', $attempt->operation() ), self::SETTLE_SECONDS - $age ),
					$actor,
					$campaign_id,
					$campaign,
					'failure',
					$attempt,
					null,
					Campaign_Workflow_Error::REASON_IN_PROGRESS,
					self::SETTLE_SECONDS - $age
				);
			}
		}

		$reference = $this->references->get( $campaign_id, $this->drafts->slug() );
		foreach ( $unresolved as $attempt ) {
			if ( Delivery_Operation::CREATE_DRAFT === $attempt->operation() && ( null === $reference || $reference->remote_id() !== $attempt->remote_correlation() ) ) {
				return $this->recover_draft( $actor, $campaign, $attempt, $settings, $reference );
			}
		}
		if ( null !== $reference ) {
			return $this->follow_provider( $actor, $campaign, $reference, $unresolved, $settings );
		}
		$evidence = $this->attempts->remote_evidence( $campaign_id );
		if ( null === $evidence ) {
			return $this->refuse( Campaign_Workflow_Error::PERSISTENCE_FAILED, 'Earlier provider requests could not be verified.', $actor, $campaign_id, $campaign );
		}
		if ( array() !== $evidence ) {
			return $this->refuse( Campaign_Workflow_Error::RECONCILIATION_REQUIRED, 'An earlier provider request has lost its remote campaign reference. Check the provider and ask a manager to investigate before further delivery.', $actor, $campaign_id, $campaign, 'unknown', $evidence[0], null, Campaign_Workflow_Error::REASON_MISSING );
		}

		return Campaign_Reconcile_Result::success( $campaign, null, array() );
	}

	/**
	 * Find the draft an unconfirmed create may have made, by its correlation title.
	 *
	 * @param Campaign_Actor|null            $actor    Who is acting; null for an automatic background check.
	 * @param Campaign                       $campaign The campaign as read.
	 * @param Delivery_Attempt               $attempt  The delivery attempt.
	 * @param array<string, mixed>           $settings Decrypted provider settings.
	 * @param Remote_Campaign_Reference|null $existing A reference already associated with the campaign.
	 */
	private function recover_draft( ?Campaign_Actor $actor, Campaign $campaign, Delivery_Attempt $attempt, array $settings, ?Remote_Campaign_Reference $existing ): Campaign_Reconcile_Result {
		$since = gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $attempt->created_at() ) - self::SEARCH_MARGIN_SECONDS );
		try {
			$found = $this->drafts->find_drafts( $settings, Campaign_Draft_Content_Builder::title( $attempt->id() ), $since );
		} catch ( \Throwable ) {
			$found = Provider_Error::from_category( Provider_Error_Category::UNKNOWN, 'provider_call_failed', 'The provider call failed unexpectedly.', $this->drafts->slug() );
		}
		if ( $found instanceof Provider_Error ) {
			return $this->refuse( Campaign_Workflow_Error::PROVIDER_FAILED, 'The provider could not be searched for the draft. Nothing changed.', $actor, $campaign->id(), $campaign, 'failure', $attempt, $found );
		}

		$remote_ids = $found->remote_ids();
		if ( 1 < count( $remote_ids ) ) {
			return $this->refuse( Campaign_Workflow_Error::RECONCILIATION_REQUIRED, sprintf( 'The provider holds %d drafts for this request. Delete all but one in the provider, then reconcile again.', count( $remote_ids ) ), $actor, $campaign->id(), $campaign, 'unknown', $attempt, null, Campaign_Workflow_Error::REASON_DUPLICATE_DRAFTS );
		}

		if ( ! $found->is_complete() ) {
			return $this->refuse( Campaign_Workflow_Error::RECONCILIATION_REQUIRED, 'The provider search is incomplete. A unique draft or its absence could not be confirmed. Reconcile again later.', $actor, $campaign->id(), $campaign, 'unknown', $attempt, null, Campaign_Workflow_Error::REASON_IN_PROGRESS );
		}

		if ( 1 === count( $remote_ids ) ) {
			if ( null !== $existing && $existing->remote_id() !== $remote_ids[0] ) {
				return $this->refuse( Campaign_Workflow_Error::RECONCILIATION_REQUIRED, 'The provider holds a draft for the earlier request that differs from the linked campaign. Resolve the duplicate in the provider, then reconcile again.', $actor, $campaign->id(), $campaign, 'unknown', $attempt, null, Campaign_Workflow_Error::REASON_DUPLICATE_DRAFTS );
			}
			if ( null !== $attempt->remote_correlation() && $attempt->remote_correlation() !== $remote_ids[0] ) {
				return $this->refuse( Campaign_Workflow_Error::RECONCILIATION_REQUIRED, 'The draft found in the provider conflicts with the ID recorded on the earlier request. Check the provider before continuing.', $actor, $campaign->id(), $campaign, 'unknown', $attempt, null, Campaign_Workflow_Error::REASON_CONTRADICTION );
			}
			// The draft exists; keep the existing observation, or record the new identity for content upload.
			$reference = $existing ?? Remote_Campaign_Reference::from_array(
				array(
					'schema_version' => Remote_Campaign_Reference::SCHEMA_VERSION,
					'campaign_id'    => $campaign->id(),
					'provider'       => $this->drafts->slug(),
					'remote_id'      => $remote_ids[0],
					'observed_state' => Campaign_Draft_Handoff::OBSERVED_CONTENT_PENDING,
					'cursor'         => null,
					'observed_at'    => $this->clock->now(),
					'reconciled_at'  => $this->clock->now(),
				)
			);
			$succeeded = $this->settled( $attempt, Delivery_Attempt_Status::SUCCEEDED, Retryability::NOT_RETRYABLE, $remote_ids[0] );
			$written   = $this->transaction->run(
				fn (): bool => ( null !== $existing || $this->references->add( $reference ) )
					&& $this->attempts->update_result( $succeeded )
					&& $this->audits->add( $this->event( $actor, $campaign->id(), 'success', $this->context( $campaign, $campaign, $reference->remote_id(), 'found', array( $succeeded ), false ) ) )
			);

			return $written
				? Campaign_Reconcile_Result::success( $campaign, $reference, array( $succeeded ) )
				: $this->refuse( Campaign_Workflow_Error::CONFLICT, 'The draft was found, but the campaign changed while it was being recorded. Reconcile again.', $actor, $campaign->id(), $campaign, 'failure', $attempt );
		}

		if ( null !== $attempt->remote_correlation() ) {
			return $this->refuse( Campaign_Workflow_Error::RECONCILIATION_REQUIRED, 'The earlier request has a recorded remote ID, but the provider search could not confirm its draft. Check the provider before continuing.', $actor, $campaign->id(), $campaign, 'unknown', $attempt, null, Campaign_Workflow_Error::REASON_INCONCLUSIVE );
		}
		if ( $this->age( $attempt ) < self::SETTLE_SECONDS ) {
			return $this->refuse( Campaign_Workflow_Error::RECONCILIATION_REQUIRED, 'The draft has not been found, but its absence cannot be confirmed yet. Reconcile again later.', $actor, $campaign->id(), $campaign, 'unknown', $attempt, null, Campaign_Workflow_Error::REASON_IN_PROGRESS );
		}

		$failed  = $this->settled( $attempt, Delivery_Attempt_Status::FAILED, Retryability::RETRYABLE, null );
		$written = $this->transaction->run(
			fn (): bool => $this->attempts->update_result( $failed )
				&& $this->audits->add( $this->event( $actor, $campaign->id(), 'success', $this->context( $campaign, $campaign, null, 'absent', array( $failed ), false ) ) )
		);

		return $written
			? Campaign_Reconcile_Result::success( $campaign, $existing, array( $failed ) )
			: $this->refuse( Campaign_Workflow_Error::CONFLICT, 'The draft request could not be settled. Reconcile again.', $actor, $campaign->id(), $campaign, 'failure', $attempt );
	}

	/**
	 * Move the campaign and its unresolved attempts to what the provider reports.
	 *
	 * @param Campaign_Actor|null          $actor      Who is acting; null for an automatic background check.
	 * @param Campaign                     $campaign   The campaign as read.
	 * @param Remote_Campaign_Reference    $reference  The campaign's remote reference.
	 * @param array<int, Delivery_Attempt> $unresolved Settled-eligible attempts.
	 * @param array<string, mixed>         $settings   Decrypted provider settings.
	 */
	private function follow_provider( ?Campaign_Actor $actor, Campaign $campaign, Remote_Campaign_Reference $reference, array $unresolved, array $settings ): Campaign_Reconcile_Result {
		try {
			$remote = $this->drafts->inspect_draft( $settings, $reference->remote_id() );
		} catch ( \Throwable ) {
			$remote = Provider_Error::from_category( Provider_Error_Category::UNKNOWN, 'provider_call_failed', 'The provider call failed unexpectedly.', $this->drafts->slug() );
		}
		if ( $remote instanceof Provider_Error ) {
			return Provider_Error_Category::NOT_FOUND === $remote->category()
				? $this->contradiction( $actor, $campaign, $reference, self::OBSERVED_MISSING, 'The provider no longer has this campaign; it may have been deleted there. Nothing was changed locally. Check the provider before any further delivery.', $unresolved, $remote, Campaign_Workflow_Error::REASON_MISSING )
				: $this->refuse( Campaign_Workflow_Error::PROVIDER_FAILED, 'The provider status could not be read. Nothing changed.', $actor, $campaign->id(), $campaign, 'failure', $unresolved[0] ?? null, $remote );
		}

		$evidence = self::EVIDENCE[ $remote->status() ] ?? null;
		if ( null === $evidence ) {
			return $this->contradiction( $actor, $campaign, $reference, self::OBSERVED_OTHER, 'The provider reports a status CampaignBridge does not track, such as a cancellation in progress or an archived campaign. Resolve it in the provider, then reconcile again.', $unresolved, null, Campaign_Workflow_Error::REASON_UNTRACKED );
		}
		list( $target, $observed ) = $evidence;
		if (
			in_array( $target, array( Campaign_State::SCHEDULED, Campaign_State::SENDING, Campaign_State::SENT ), true )
			&& ( $remote->audience_id() !== $campaign->audience_reference() || $remote->is_segmented() )
		) {
			return $this->contradiction( $actor, $campaign, $reference, $observed, 'The provider reports delivery to a different audience or segment than the approved campaign. Check the provider before any further delivery.', $unresolved, null, Campaign_Workflow_Error::REASON_CONTRADICTION );
		}

		// Cancellation proves the campaign's terminal state, but cannot prove whether an uncertain delivery request took effect.
		$cancelled_unconfirmed = Campaign_State::CANCELLED === $target && array() !== $unresolved;
		$resolved              = array();
		foreach ( $cancelled_unconfirmed ? array() : $unresolved as $attempt ) {
			if ( $reference->remote_id() !== $attempt->remote_correlation() ) {
				return $this->contradiction( $actor, $campaign, $reference, $observed, 'The earlier delivery request identifies a different remote campaign. Check the provider before further delivery.', $unresolved, null, Campaign_Workflow_Error::REASON_CONTRADICTION );
			}
			$applied = $this->applied( $attempt->operation(), $target );
			if ( null === $applied ) {
				return $this->contradiction( $actor, $campaign, $reference, $observed, sprintf( 'The provider reports the campaign as %s, which does not show whether the earlier %s request took effect. Check the provider.', $remote->status(), str_replace( '_', ' ', $attempt->operation() ) ), $unresolved, null, Campaign_Workflow_Error::REASON_INCONCLUSIVE );
			}
			$age = $this->age( $attempt );
			if ( ! $applied && $age < self::SETTLE_SECONDS ) {
				// The provider may still be applying a request that timed out; only time makes "not applied" evidence.
				return $this->refuse(
					Campaign_Workflow_Error::RECONCILIATION_REQUIRED,
					sprintf( 'The provider does not show the %s request yet, but it may still be applying it. Reconcile again in %d seconds.', str_replace( '_', ' ', $attempt->operation() ), self::SETTLE_SECONDS - $age ),
					$actor,
					$campaign->id(),
					$campaign,
					'failure',
					$attempt,
					null,
					Campaign_Workflow_Error::REASON_IN_PROGRESS,
					self::SETTLE_SECONDS - $age
				);
			}
			$resolved[] = $this->settled(
				$attempt,
				$applied ? Delivery_Attempt_Status::SUCCEEDED : Delivery_Attempt_Status::FAILED,
				$applied || ! in_array( $target, array( Campaign_State::PROVIDER_DRAFT, Campaign_State::SCHEDULED ), true ) ? Retryability::NOT_RETRYABLE : Retryability::RETRYABLE,
				$attempt->remote_correlation()
			);
		}

		$after = $this->follow( $campaign, $target, $remote->send_time() );
		if ( is_string( $after ) ) {
			return $this->contradiction( $actor, $campaign, $reference, $observed, $after, $unresolved, null, Campaign_Workflow_Error::REASON_CONTRADICTION );
		}
		if ( ! in_array( $campaign->state(), self::DELIVERY_STATES, true ) && Campaign_State::PROVIDER_DRAFT === $target ) {
			// The draft handoff has not finished; keep its content observation for it.
			$observed = $reference->observed_state();
		}

		$observation = $this->observation( $reference, $observed, ! $cancelled_unconfirmed );
		$unexplained = $after->state() !== $campaign->state()
			&& ! in_array( $after->state(), self::PROGRESSIONS[ $campaign->state() ] ?? array(), true )
			&& array() === array_filter( $resolved, static fn ( Delivery_Attempt $attempt ): bool => Delivery_Attempt_Status::SUCCEEDED === $attempt->status() );
		$context     = $this->context( $campaign, $after, $observation->remote_id(), $remote->status(), $resolved, $unexplained );
		if ( $cancelled_unconfirmed ) {
			$context['error_code'] = Campaign_Workflow_Error::RECONCILIATION_REQUIRED;
		}
		$written = $this->transaction->run(
			function () use ( $resolved, $observation, $after, $campaign, $actor, $context, $cancelled_unconfirmed ): bool {
				foreach ( $resolved as $attempt ) {
					if ( ! $this->attempts->update_result( $attempt ) ) {
						return false;
					}
				}

				return $this->references->update_observation( $observation )
					&& $this->campaigns->compare_and_swap( $after, $campaign->version() )
					&& $this->audits->add( $this->event( $actor, $campaign->id(), $cancelled_unconfirmed ? 'unknown' : 'success', $context ) );
			}
		);

		if ( ! $written ) {
			return $this->refuse( Campaign_Workflow_Error::CONFLICT, 'The campaign changed while it was being reconciled. Reconcile again.', $actor, $campaign->id(), $this->campaigns->get( $campaign->id() ) ?? $campaign );
		}
		if ( $cancelled_unconfirmed ) {
			return Campaign_Reconcile_Result::failure( new Campaign_Workflow_Error( Campaign_Workflow_Error::RECONCILIATION_REQUIRED, 'The provider reports the campaign as cancelled. The outcome of the earlier delivery request remains unconfirmed.', Campaign_Workflow_Error::REASON_INCONCLUSIVE ), $after, $observation, $unresolved[0] );
		}
		return Campaign_Reconcile_Result::success( $after, $observation, $resolved );
	}

	/**
	 * The campaign after following the provider, or why it cannot follow.
	 *
	 * @param Campaign    $campaign  The campaign as read.
	 * @param string      $target    Local state the campaign moves to.
	 * @param string|null $send_time Provider send time, required for a scheduled campaign.
	 */
	private function follow( Campaign $campaign, string $target, ?string $send_time ): Campaign|string {
		$now = $this->clock->now();
		if ( ! in_array( $campaign->state(), self::DELIVERY_STATES, true ) ) {
			// Only a draft still being handed off, or a matching settled state, needs no transition.
			return $target === $campaign->state() || ( Campaign_State::PROVIDER_DRAFT === $target && Campaign_State::APPROVED === $campaign->state() )
				? $campaign->claim( $now )
				: sprintf( 'The provider reports the campaign as %s, which contradicts its local %s state. Nothing was changed; check the provider.', $target, $campaign->state() );
		}

		try {
			if ( Campaign_State::SCHEDULED === $target ) {
				return null === $send_time
					? 'The provider reports the campaign as scheduled but not when. Check the provider, then reconcile again.'
					: ( $campaign->scheduled_for() === $send_time && Campaign_State::SCHEDULED === $campaign->state() ? $campaign->claim( $now ) : $campaign->schedule_for( $send_time, $now ) );
			}

			return $target === $campaign->state() ? $campaign->claim( $now ) : $campaign->transition_to( $target, $now );
		} catch ( \InvalidArgumentException ) {
			return sprintf( 'The provider reports the campaign as %s, which the local %s state cannot follow. Nothing was changed; check the provider.', $target, $campaign->state() );
		}
	}

	/**
	 * Whether the provider's state shows an operation took effect; null when it cannot tell.
	 *
	 * @param string $operation Delivery operation.
	 * @param string $target    Local state the provider's status maps to.
	 */
	private function applied( string $operation, string $target ): ?bool {
		return match ( $operation ) {
			Delivery_Operation::CREATE_DRAFT => true,
			Delivery_Operation::SCHEDULE     => match ( $target ) {
				Campaign_State::PROVIDER_DRAFT => false,
				default                        => true,
			},
			Delivery_Operation::UNSCHEDULE   => Campaign_State::PROVIDER_DRAFT === $target,
			Delivery_Operation::SEND         => match ( $target ) {
				Campaign_State::PROVIDER_DRAFT => false,
				Campaign_State::SCHEDULED      => null,
				default                        => true,
			},
			default                          => null,
		};
	}

	/**
	 * Record what the provider reports, keep the campaign where it is, and refuse.
	 *
	 * The observation is stored with the campaign version claimed, so delivery
	 * that requires a draft or scheduled observation stays blocked.
	 *
	 * @param Campaign_Actor|null          $actor      Who is acting; null for an automatic background check.
	 * @param Campaign                     $campaign   The campaign as read.
	 * @param Remote_Campaign_Reference    $reference  The campaign's remote reference.
	 * @param string                       $observed   State the provider reported.
	 * @param string                       $message    Operator-safe message.
	 * @param array<int, Delivery_Attempt> $unresolved Attempts that remain unresolved.
	 * @param Provider_Error|null          $error      Normalized provider error, when there is one.
	 * @param string                       $reason     Why reconciliation could not settle the campaign.
	 */
	private function contradiction( ?Campaign_Actor $actor, Campaign $campaign, Remote_Campaign_Reference $reference, string $observed, string $message, array $unresolved, ?Provider_Error $error, string $reason ): Campaign_Reconcile_Result {
		$observation = $this->observation( $reference, $observed, false );
		$claimed     = $campaign->claim( $this->clock->now() );
		$written     = $this->transaction->run(
			fn (): bool => $this->references->update_observation( $observation )
				&& $this->campaigns->compare_and_swap( $claimed, $campaign->version() )
				&& $this->audits->add(
					$this->event(
						$actor,
						$campaign->id(),
						'unknown',
						array_merge(
							$this->context( $campaign, $campaign, $reference->remote_id(), $observed, array(), false ),
							array(
								'error_code'          => Campaign_Workflow_Error::RECONCILIATION_REQUIRED,
								'provider_error_code' => $error?->code(),
							) 
						) 
					) 
				)
		);
		if ( ! $written ) {
			return $this->refuse( Campaign_Workflow_Error::CONFLICT, 'The campaign changed while it was being reconciled. Reconcile again.', $actor, $campaign->id(), $this->campaigns->get( $campaign->id() ) ?? $campaign );
		}

		return Campaign_Reconcile_Result::failure( new Campaign_Workflow_Error( Campaign_Workflow_Error::RECONCILIATION_REQUIRED, $message, $reason ), $claimed, $observation, $unresolved[0] ?? null, $error );
	}

	/**
	 * Seconds since the attempt was recorded.
	 *
	 * @param Delivery_Attempt $attempt The delivery attempt.
	 */
	private function age( Delivery_Attempt $attempt ): int {
		return max( 0, (int) strtotime( $this->clock->now() ) - (int) strtotime( $attempt->created_at() ) );
	}

	/**
	 * The reference updated with what the provider now reports.
	 *
	 * @param Remote_Campaign_Reference $reference  The campaign's remote reference.
	 * @param string                    $observed   State the provider reported.
	 * @param bool                      $reconciled Whether this observation settles reconciliation.
	 */
	private function observation( Remote_Campaign_Reference $reference, string $observed, bool $reconciled ): Remote_Campaign_Reference {
		return Remote_Campaign_Reference::from_array(
			array_merge(
				$reference->to_array(),
				array(
					'observed_state' => $observed,
					'observed_at'    => $this->clock->now(),
					'reconciled_at'  => $reconciled ? $this->clock->now() : null,
				)
			)
		);
	}

	/**
	 * Audit a reconciliation that could not settle the campaign and return it.
	 *
	 * @param string                $code        Stable error code.
	 * @param string                $message     Operator-safe message.
	 * @param Campaign_Actor|null   $actor       Who is acting; null for an automatic background check.
	 * @param string                $campaign_id Campaign ID.
	 * @param Campaign|null         $campaign    The campaign as read.
	 * @param string                $result      Audit result: success, failure, denied, or unknown.
	 * @param Delivery_Attempt|null $attempt     The delivery attempt.
	 * @param Provider_Error|null   $error       Normalized provider error, when there is one.
	 * @param string|null           $reason      Why reconciliation could not settle the campaign.
	 * @param int|null              $retry_after Seconds until reconciling again can settle it.
	 */
	private function refuse( string $code, string $message, ?Campaign_Actor $actor, string $campaign_id, ?Campaign $campaign = null, string $result = 'failure', ?Delivery_Attempt $attempt = null, ?Provider_Error $error = null, ?string $reason = null, ?int $retry_after = null ): Campaign_Reconcile_Result {
		try {
			$this->audits->add(
				$this->event(
					$actor,
					$campaign_id,
					$result,
					array(
						'error_code'          => $code,
						'attempt_id'          => $attempt?->id(),
						'provider_error_code' => $error?->code(),
					)
				)
			);
		} catch ( \InvalidArgumentException ) {
			// A malformed external identifier cannot become an unsafe audit record.
			unset( $result );
		}

		return Campaign_Reconcile_Result::failure( new Campaign_Workflow_Error( $code, $message, $reason, $retry_after ), $campaign, null === $campaign ? null : $this->references->get( $campaign->id(), $this->drafts->slug() ), $attempt, $error );
	}

	/**
	 * Provenance of a reconciliation: what the provider reported and what changed.
	 *
	 * @param Campaign                     $before        The campaign before the change.
	 * @param Campaign                     $after         The campaign after the change.
	 * @param string|null                  $remote_id     The provider's campaign ID.
	 * @param string                       $remote_status Status the provider reported.
	 * @param array<int, Delivery_Attempt> $resolved      Attempts settled by this reconciliation.
	 * @param bool                         $unexplained   Whether the change has no CampaignBridge request behind it.
	 * @return array<string, mixed>
	 */
	private function context( Campaign $before, Campaign $after, ?string $remote_id, string $remote_status, array $resolved, bool $unexplained ): array {
		return array(
			'provider'       => $this->drafts->slug(),
			'remote_id'      => $remote_id,
			'remote_status'  => $remote_status,
			'from_state'     => $before->state(),
			'to_state'       => $after->state(),
			'scheduled_for'  => $after->scheduled_for(),
			'attempt_id'     => ( $resolved[0] ?? null )?->id(),
			'attempt_status' => ( $resolved[0] ?? null )?->status(),
			'resolved_count' => count( $resolved ),
			// The provider changed state with no CampaignBridge request explaining it.
			'unexplained'    => $unexplained,
		);
	}

	/**
	 * Build one reconciliation audit event.
	 *
	 * @param Campaign_Actor|null  $actor       Who is acting; null for an automatic background check.
	 * @param string               $campaign_id Campaign ID.
	 * @param string               $result      Audit result: success, failure, denied, or unknown.
	 * @param array<string, mixed> $context     Safe audit context.
	 */
	private function event( ?Campaign_Actor $actor, string $campaign_id, string $result, array $context ): Audit_Event {
		return Audit_Event::from_array(
			array(
				'schema_version' => Audit_Event::SCHEMA_VERSION,
				'id'             => $this->ids->generate( 'audit' ),
				'actor_user_id'  => $actor?->user_id(),
				'action'         => self::ACTION,
				'target_type'    => 'campaign',
				'target_id'      => $campaign_id,
				'result'         => $result,
				'context'        => Audit_Context::from_array( null === $actor ? $context + array( 'automatic' => true ) : $context )->to_array(),
				'created_at'     => $this->clock->now(),
			)
		);
	}

	/**
	 * The attempt with its settled status and retryability.
	 *
	 * @param Delivery_Attempt $attempt      The delivery attempt.
	 * @param string           $status       Attempt status.
	 * @param string           $retryability Whether a new attempt may be made.
	 * @param string|null      $correlation  The provider's correlation ID, when known.
	 */
	private function settled( Delivery_Attempt $attempt, string $status, string $retryability, ?string $correlation ): Delivery_Attempt {
		return Delivery_Attempt::from_array(
			array_merge(
				$attempt->to_array(),
				array(
					'status'             => $status,
					'retryability'       => $retryability,
					'remote_correlation' => $correlation,
					// Reconciliation runs in a later request, possibly on a machine
					// whose clock is a moment behind the one that recorded the attempt.
					'updated_at'         => max( $this->clock->now(), $attempt->updated_at() ),
				)
			)
		);
	}
}
