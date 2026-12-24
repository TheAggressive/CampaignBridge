# Campaign workflows

Issue #74 adds the canonical provider-neutral application layer for local
campaign lifecycle mutations. Future REST, Abilities, CLI, and admin adapters
call `Campaign_Workflow`; they do not write campaign repositories or reproduce
transition rules.

The workflow composes the #73 ports and implementations:

- `Campaign_Source` for current campaign state and compare-and-swap versions;
- `Campaign_Snapshot_Source` for immutable review revisions and artifacts;
- `Audit_Event_Source` for append-only bounded/redacted history;
- `Campaign_Review_Input_Source` for one live capture before freezing;
- `Campaign_Template_Authority` for WordPress-native template object access;
- `Campaign_Transaction` for atomic multi-repository mutations.

`Campaign_Workflow_Factory` builds the production graph. No operation in this
layer creates a provider campaign, invokes Mailchimp, schedules, sends, cancels,
or reconciles remote state.

Live capture keeps the dependency direction explicit. The Repository layer
implements the Domain `Campaign_Template_Input_Source` port and returns only
typed template content and metadata. The Workflow
`Campaign_Review_Input_Capture` coordinator combines that value with post and
Brand Kit sources and the canonical email preview/compiler service. Repository
classes never import or instantiate Workflow classes; the CI repository-boundary
guard enforces that rule.

## Operations

The application service owns these operations:

- create a local draft;
- change the selected template;
- select normalized provider/audience references without audience PII;
- capture and persist a new immutable snapshot revision;
- validate or preview through the production compiler;
- submit a valid selected artifact for review;
- approve the exact selected snapshot and artifact fingerprint;
- revoke approval;
- archive through the state machine;
- duplicate reusable authoring references into a new draft.

A duplicate copies template, provider, and audience references. It does not copy
the active snapshot, state, delivery attempts, remote references, or audit
history. Its required idempotency key and source campaign ID produce a
deterministic duplicate campaign ID. The campaign primary key is the local
idempotency boundary: a compatible replay resolves the existing draft, while a
reused key whose current source references no longer match returns
`idempotency_conflict`. Duplication does not create a delivery-attempt row;
that table is reserved for provider mutations and their remote outcomes. The
duplicate campaign and its single creation audit are one transaction.

Validation records an audit event because it is an explicit operational review
action. Preview remains ephemeral and is not audited or persisted. Neither
operation stores arbitrary preview HTML.

## State and approval

`Campaign_State_Machine` is the one transition authority. #74 adds `archived` as
a terminal local state. Draft, ready-for-review, approved, and failed campaigns
may be archived; active or ambiguous provider states cannot be archived by the
local workflow.

Template edits invalidate the selected artifact and return the campaign to
`draft`. Audience/reference changes and snapshot refreshes preserve the
immutable historical snapshot but move an approved campaign back to
`ready_for_review`. Explicit revocation uses that same approved-to-review
transition.

Provider and audience references are optional during local review and approval,
so an HTML-export-only campaign can reach `approved`. Adding, changing, or
removing those references on an approved campaign still revokes approval and
returns it to `ready_for_review` while preserving the immutable selected
snapshot. Submission requires a selected snapshot that recompiles successfully
to its stored fingerprint. Approval also requires separate approval authority,
the legal `ready_for_review` state, the selected snapshot, a successful
canonical compile, and an exact stored fingerprint match. The approved campaign
therefore identifies frozen HTML, plain text, assets, design/content inputs,
compiler version, and profile; it never means live WordPress content later.

A snapshot also freezes the template's authored envelope: subject, preview
text, sender name, and sender email. It is read in the same template load as
the content, so both come from the same edit. The envelope is captured as
authored, even when incomplete, so HTML-export-only review and approval are
supported. `Campaign_Envelope::problems()` reports incomplete or invalid
envelope fields, and the snapshot audit records only whether the envelope is
complete, never its values. Provider handoff (#77) uses the approved
snapshot's envelope, never the live template.

Provider-targeted campaigns additionally require a compliance footer and a
complete envelope at approval. The compiler validates the footer's placement,
nonempty postal address and visible unsubscribe label. The template's custom
unsubscribe URL must be empty so the footer uses the canonical provider token.
Mailchimp translates it into its native unsubscribe link, which helps preserve
the reviewed content ([Mailchimp footer requirements](https://mailchimp.com/help/about-campaign-footers/)).
Validation checks these requirements against the live capture. Snapshot
creation and submission support review of incomplete campaigns, and
approval checks the frozen snapshot. A correction requires a refreshed
snapshot and approval. The reviewed-snapshot response exposes the frozen
provider requirements as structured diagnostics.

Draft handoff, test delivery, schedule, and send repeat the same checks before
provider access, including for snapshots approved before this gate existed.
Historical snapshots and their fingerprints remain readable. For an existing
incomplete provider draft, correct the template, duplicate the campaign, and
review the new snapshot. Retire the old unsent draft through the provider.
Reconciliation and unscheduling remain available for existing remote campaigns.
These checks establish the presence of required authored controls. Actual
postal address accuracy and verified sender identity remain operational
responsibilities.

A manager must confirm permission for the exact provider audience through
**Settings → Policies → Audience permission** before approval or new provider
draft, test, schedule, or send requests. The declaration is bound to the
stored encrypted connection. Replacing or re-encrypting credentials, changing
WordPress authentication salts, or removing an audience from the policy
requires renewed confirmation. Historical approvals are subject to this
live policy. Reconciliation, idempotent replays, and unscheduling can still
proceed. A revoked declaration does not cancel a schedule already accepted
by the provider. Subscriber permission and suppression evidence remain in
Mailchimp ([Mailchimp permission guidance](https://mailchimp.com/help/the-importance-of-permission/)).

## Concurrency and results

Every mutable operation after creation accepts the campaign's expected integer
version. The workflow builds version `expected + 1` and delegates the atomic
write to `Campaign_Source::compare_and_swap()`. A stale actor receives the
stable `conflict` result; the workflow never retries or overwrites the newer
record.

Application results contain typed campaign, snapshot, and compiler values where
relevant. Stable provider-neutral errors are limited to:

- `not_found`;
- `invalid_state`;
- `conflict`;
- `invalid_input`;
- `validation_failed`;
- `missing_snapshot`;
- `approval_not_allowed`;
- `forbidden`;
- `persistence_failed`;
- `idempotency_conflict`.

No result contains SQL, raw database errors, HTTP responses, provider payloads,
credentials, or stack traces.

## Authorization and audit

Adapters resolve a `Campaign_Actor` before invocation. The WordPress adapter
maps `campaignbridge_create_campaigns` to owned-campaign creation/editing,
`campaignbridge_manage` to cross-owner management, and
`campaignbridge_send_campaigns` to approval, provider draft creation, and
scheduling, and
`campaignbridge_test_campaigns` to test sends. Campaign authority and template
authority are independent: operations that introduce or read template content
also require WordPress object authorization for that exact `cb_templates`
post through `user_can( $actor_id, 'edit_post', $template_id )`. The mapped
post-type capabilities therefore remain authoritative for create, template
change, snapshot, live validation/preview, review submission, approval, and
duplication. A broad campaign capability cannot bypass a template-specific
denial.

Template authorization runs before capture or compilation. Denials return the
stable `forbidden` code without compiler output and without disclosing template
content or metadata in the result or audit context. Approval authority stays
separate from authoring and template authority. The #75 REST adapter adds
WordPress authentication, `wp_rest` nonce handling, and coarse capability
permission callbacks in front of these checks. It does not replace them.

Successful mutations append actor/action/target/result context in the same
transaction as the state change. Rejected transitions, conflicts, and denied
operations append failure/denial events when the target can be represented
safely. Context continues to use #73's size, depth, field, and redaction limits.

## Atomicity

`Database_Transaction` wraps every multi-repository mutation:

- campaign creation plus audit;
- snapshot insert, campaign pointer/version change, and audit;
- state/version change plus audit;
- duplicate campaign plus its creation audit.

A false repository result or exception rolls the unit back. The implementation
uses the current WordPress database connection and assumes CampaignBridge tables
run on a transactional MySQL-compatible engine such as InnoDB, which is the
supported production/test configuration. CampaignBridge does not provide a
custom transaction framework or emulate transactions on non-transactional
engines.

## Provider draft handoff

`Campaign_Draft_Handoff` creates exactly one remote draft from an approved
campaign through a `Provider_Draft_Gateway`. It requires approval authority
and never schedules or sends. Its protocol uses only the #73 records:

1. **One draft per campaign and provider.** A remote reference that already
   exists is a replay; nothing new is created. The `(provider, remote_id)`
   uniqueness means one remote draft can never map to two campaigns.
2. **Write-ahead.** A `pending` `create_draft` attempt is stored before the
   remote create. The remote draft's title carries the attempt ID, so
   reconciliation can find a draft whose response was lost.
3. **Never retry blindly.** While any create attempt is `pending` or
   `unknown`, further creates are refused with `reconciliation_required`,
   whatever idempotency key is sent.
4. **Record what is known.** A provider refusal before creation marks the
   attempt `failed`. A timeout, lost connection, server error, or unreadable
   response marks it `unknown`.
5. **Resume partial work.** If the draft was created but its content upload
   failed, the reference is stored as `content_pending`. The next request
   re-asserts the draft (`sync_draft`) and creates nothing.
6. **Never trust an existing draft.** Approval may have been revoked and
   given again with another audience or snapshot since the draft was
   created. Whenever a request relies on an existing draft, its audience,
   envelope, and content are re-asserted from the currently approved
   snapshot with idempotent updates before the campaign moves to
   `provider_draft`.

On success, one transaction stores the reference, marks the attempt
`succeeded`, moves the campaign `approved → provider_draft`, and audits it.
If the campaign changed concurrently, the reference and attempt are still
stored and the result is `conflict`; the concurrent change is not
overwritten.

Content is the approved snapshot's artifact and frozen envelope, verified by
`Campaign_Snapshot_Verifier`, the same check used for review and approval.
Tokens are translated with the provider's `Token_Mapping`; the stored
artifact is never altered. Audit events record identifiers, states, and
normalized error categories, never content or provider payloads.

## Test delivery

`Campaign_Test_Delivery` sends one test of a campaign's existing remote draft
through a `Provider_Test_Gateway`. It requires the test capability plus
management of the campaign; approval authority does not grant it. A test
never changes the campaign's state or version. Its protocol:

1. **Test only the approved remote draft.** The campaign must be
   `provider_draft` with a confirmed remote reference.
   `Campaign_Remote_Draft_Guard` requires the remote draft to be unsent and
   re-asserts the approved audience, envelope, and content first, so the test
   shows exactly what would be delivered. Editor HTML is never sent.
2. **Bound the request first.** `Test_Delivery` accepts 1–5 normalized
   addresses and a format. A durable quota of 10 `test_send` attempts per
   campaign in a rolling 24 hours is counted from the attempt records, so it
   holds across users and transport windows.
3. **Never store recipients.** The attempt records the remote draft ID as its
   correlation. The audit event records the remote ID, attempt ID, snapshot
   ID and fingerprint, format, and recipient count. Neither records an
   address.
4. **Write-ahead, one send per key.** A `pending` `test_send` attempt is
   stored before the provider call. A repeated idempotency key returns the
   recorded outcome and never sends again.
5. **Never retry an unconfirmed test.** An ambiguous result marks the attempt
   `unknown` and returns `reconciliation_required` for that key. Unlike an
   unconfirmed draft, it does not block tests with a new key, because a
   duplicate test reaches only named test addresses.

## Scheduling and sending

`Campaign_Scheduler` schedules, unschedules, or immediately sends a confirmed
remote draft through a `Provider_Delivery_Gateway`. All three require
delivery authority plus management of the campaign. Its protocol:

1. **Check everything first.** Delivery authority, the audience
   confirmation (schedule and send), state, version, the confirmed remote
   reference, the schedule time (`Schedule_Time`: explicit offset, provider
   interval, at least 10 minutes ahead, within a year), and the approved
   snapshot and envelope, via `Campaign_Snapshot_Verifier` and
   `Campaign_Draft_Content_Builder`.
2. **Never trust the remote draft.** `Campaign_Remote_Draft_Guard` reads
   the draft and requires it to be unsent, re-asserts the approved
   audience, envelope, and content, and reads it back to require exactly the
   approved audience with no segment. A draft edited, scheduled, sent, or
   segmented in the provider after approval cannot reach the audience. The
   guard only reads or makes idempotent updates, so a refusal leaves no
   attempt to reconcile.
3. **One delivery operation at a time.** While any `schedule`,
   `unschedule`, or `send` attempt is `pending` or `unknown`, every new one
   is refused with `reconciliation_required`, whatever key is sent. This is
   stricter than test sends, because these reach the audience.
4. **Claim before contact.** One transaction stores the `pending` attempt
   and consumes the campaign version (`Campaign::claim()`). A concurrent
   request holding the same expected version fails its compare-and-swap,
   rolls back its attempt, and never reaches the provider.
5. **Record what is known.** On acceptance, one transaction marks the
   attempt `succeeded`, updates the reference's observed state, applies the
   transition, and audits it. A definite refusal leaves the campaign where
   it was. An unconfirmed outcome marks the attempt `unknown` and moves the
   campaign to `unknown`, which keeps `scheduled_for` for reconciliation.
6. **Unscheduling cannot pretend.** Once `scheduled_for` has passed, an
   unschedule is refused without a provider call; the send may have
   started.

The `scheduled → provider_draft` transition was added for unscheduling. No
existing campaign is in an affected state, so it needs no data migration.
Audit events identify the actor, operation, snapshot and fingerprint, remote
reference, delivery time, states, and normalized result.

## Reconciliation (#80)

`Campaign_Reconciler` settles outcomes the provider never confirmed and makes
the campaign follow what the provider reports. It requires delivery
authority (`Campaign_Actor::can_deliver()`).

1. **Read only toward the provider.** It calls only
   `Provider_Draft_Gateway::inspect_draft()` and `find_drafts()`. Nothing is
   created, scheduled, sent, or edited remotely, so it is idempotent and safe
   to repeat; it takes no expected version or idempotency key.
2. **Evidence, never timeouts.** `create_draft`, `schedule`, `unschedule`,
   and `send` attempts that are `pending` or `unknown` are settled only from
   provider evidence. A `pending` attempt younger than
   `Campaign_Reconciler::SETTLE_SECONDS` (300) may still be in flight and
   blocks reconciliation until it is older. Test-send attempts are never
   touched: a test leaves no trace in campaign state.
3. **Lost creates are found by title.** The draft title carries the attempt
   ID (`Campaign_Draft_Content_Builder::title()`). One match is recorded as
   a `content_pending` reference and the attempt succeeds; the next
   `/provider-draft` request re-asserts the approved content and finishes.
   No match settles the attempt `failed` and `retryable`, but only after a
   complete search and the settle time. Several matches, or an incomplete
   search, stay unresolved. Mailchimp recovery reads up to five pages of
   1,000 campaigns per request. Invalid response rows, inconsistent
   totals, and overlapping pages cannot establish uniqueness or absence.
   An existing remote reference only settles another create attempt
   when the attempt's correlation identifies that same remote campaign.
4. **Following the provider.** With a reference, the provider status maps
   to a local state: draft → `provider_draft`, scheduled → `scheduled` with
   the provider's send time (`Campaign::schedule_for()` also accepts a new
   time for an already scheduled campaign), sending → `sending`, sent →
   `sent`, canceled → `cancelled`. Each unresolved delivery attempt is
   `succeeded` or `failed` only when the state and remote identity
   establish its outcome. If the provider reports a cancellation while
   a delivery request remains uncertain, the local campaign becomes
   `cancelled` and the earlier attempt stays unresolved.
5. **Contradictions are recorded, not resolved.** A missing remote campaign
   (`missing`), an untracked status such as `canceling` (`other`), a scheduled
   status without a send time, or a status the local state cannot follow
   (for example a `sent` campaign reported as a draft) stores the
   observation with `reconciled_at` cleared, claims the version, audits
   `unknown`, and returns `reconciliation_required`. Delivery stays blocked
   because it requires a `draft` or `scheduled` observation.
6. **Serialized with delivery.** Every write consumes the campaign version in
   the same transaction as the attempt, reference, and audit writes, so a
   concurrent delivery request or reconciliation makes it fail with
   `conflict` and write nothing.

Following evidence added state-machine transitions: `unknown` →
`scheduled`, `sending`, or `sent`; and `provider_draft` or `scheduled` →
`sent` when the provider sent without `sending` being observed. A state
change no CampaignBridge request explains is audited with
`unexplained: true`.

Background reconciliation runs the same reconciler automatically, acting for
no user (`reconcile_in_background()`; its audit events have no actor and carry
`automatic: true`). A sweep, itself a recurring job, queues one watch per
scheduled, sending, or unknown campaign. Each watch reads the provider on a
cadence: a scheduled campaign two minutes after its send time; a sending one
every five minutes while the send is fresh, backing off to hourly; an unknown
outcome soon, then on the reconciler's own wait (the settle window, or the
provider's `retry_after`). A busy or changed campaign is looked at again
shortly; a transient provider error retries with backoff. A reason only an
operator can resolve (`missing`, `untracked`, `inconclusive`,
`contradiction`, `duplicate_drafts`) or a refused credential stops the watch,
and the campaign needs operator action until it changes. Background
reconciliation never sends, schedules, or retries a delivery.

A signed provider webhook naming a watched campaign queues one extra
reconciliation of it right away (`reconcile_campaign_hint`), even before a
scheduled send time, because the provider may have sent it early. The
webhook body itself changes nothing: the campaign moves only on what the
provider reports when it is read. Repeated hints for one campaign collapse
into one queued run, and the regular watch continues either way.

## Delivery policies

`Delivery_Policy` holds the site's opt-in governance rules and
`Delivery_Policy_Source` supplies it (`Delivery_Policy_Repository` reads the
manager-only Policies settings). Policies only add refusals:

- **Separate delivery.** `Campaign::approve_by()` records the approver
  (`approved_by_user_id`), which survives provider draft and delivery and
  is cleared when approval is invalidated. With the policy on,
  `Campaign_Scheduler` refuses the approver with `forbidden` before any
  provider call, and fails closed for an unrecorded approver. Unscheduling
  is exempt.
- **Test-recipient domains.** `Campaign_Test_Delivery` refuses any
  recipient outside the configured domains before anything is recorded. A
  configured list with no valid domain allows no test.

Authorization reads the approver from the campaign record, never from the
audit log, which is observational and may expire according to the site's retention policy.

## Deferred adapters and provider work

The #75 REST adapter exposes these operations, plus bounded `get`/`list`
reads, with schemas, pagination, permission callbacks, rate limits, and one
error envelope. See [`api.md`](api.md#campaigns). There is still no complete
operator campaign UI (M4).
