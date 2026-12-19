# Architecture

CampaignBridge is moving toward four enforceable layers:

| Layer | Responsibility | May depend on |
|---|---|---|
| Domain | Email composition rules and provider-neutral value objects | Pure PHP only |
| Repository | WordPress options, metadata, posts, cache, and campaign custom-table persistence | Domain ports and WordPress data APIs |
| Workflow | Credential migration, campaign creation, reconciliation, and sending | Domain and application services |
| Delivery | Admin screens, REST controllers, WP-Cron dispatch, blocks, and provider adapters | Workflow and query interfaces |

The desired dependency direction is Delivery → Workflow → Domain ← Repository.
Repository implements Domain ports consumed through dependency injection; it
must never depend on Workflow. The repository-boundary CI guard enforces that
rule as well as the existing persistence boundary. When a use case needs both
stored WordPress input and Workflow behavior, Repository returns a typed Domain
value and a Workflow coordinator performs the application-level composition.
New direct WordPress data access outside Repository/Core Storage is prohibited.

The M2 campaign storage ports, site-local tables, migration policy, and
data-minimization rules are documented in
[`campaign-persistence.md`](campaign-persistence.md). The canonical
provider-neutral application operations, state/concurrency rules, authorization
inputs, and transaction assumptions are documented in
[`campaign-workflows.md`](campaign-workflows.md). The campaign REST adapter
(`includes/REST/Campaign_Routes.php`, see [`api.md`](api.md)) calls only that
workflow layer. `Campaign_Route_Registrar` owns its route declarations, binding
the controller's callbacks to their permission checks and argument/response
schemas. The repository boundary check rejects campaign REST files that
import repositories or providers. Future Abilities, CLI, and UI adapters must
call the same workflow layer rather than repositories or REST controller
internals.

`Campaign_Audit_Events` builds canonical audit records and delivery context for
the local workflow and scheduler. It also records safe failure events; callers
retain ownership of state transitions and transactions, including atomic writes
of success events.

## Background jobs

Durable background work lives in `{prefix}campaignbridge_jobs` behind the
`Job_Source` port (`Domain/Job`, implemented by `Repository/Job_Repository`).
Producers enqueue through `Workflow/Job/Job_Queue`; `Workflow/Job/Job_Runner`
claims a bounded batch under a lease and runs each job through the
`Job_Handler` for its type. `Cron/Job_Dispatcher` is the delivery adapter: a
one-minute WP-Cron tick that calls the runner through
`Services/Job/Job_Factory`, which also lists the registered handlers.

The database arbitrates every claim and transition with a conditional update,
so two workers cannot hold one job, and a worker whose lease expired can no
longer finish it. A handler declares whether it is retry-safe. A job taken
over from a stopped worker, or whose not-retry-safe handler threw, runs again
only if its handler is retry-safe; otherwise the handler's `abandoned()` hook
runs and the job ends `dead`, so an irreversible effect is never repeated.
Payloads are small scalar maps and refuse credential-like keys; stored errors
are stable codes, never messages or provider responses.

The runner claims one job immediately before executing it, so jobs waiting
behind a slow handler keep their full lease when they start. Each job runs at
most once per dispatch, including immediate retries and recurring jobs.

## Background reconciliation

`Workflow/Campaign/Reconciliation_Sweep` and `Campaign_Reconcile_Job` are the
first job handlers. The sweep is a recurring job that queues one
`reconcile_campaign` watch per scheduled, sending, or unknown campaign
(`Domain/Campaign/Watched_Campaign_Source`), skipping a campaign whose watch
stopped since it last changed. Each watch calls
`Campaign_Reconciler::reconcile_in_background()`, the reconciler's only entry
point without a user, so the system can reconcile but never deliver. It
returns `Job_Outcome::again()` to look later on `Reconcile_Cadence`, which
resets the job's attempts so a long-running watch never uses them up, and
`failed()` with the reason when only an operator can resolve the campaign.
`Reconcile_Watch` reads a campaign's watch state from its jobs for the
campaign page and Status.

Both scheduled watches and webhook-triggered reconciliation retry transient
provider read failures, including HTTP 5xx responses, through the durable job
runner after the transport's bounded retries. A provider's Retry-After takes
precedence over the runner's exponential backoff. A watch that exhausts its
attempts stops and requires operator action. The provider-error classification
for delivery mutations is preserved, so reconciliation retries cannot repeat a
send or other delivery action.

The sweep excludes active watches and unchanged campaigns with stopped watches
before limiting its candidate batch. Existing watches therefore cannot prevent
newer campaigns from receiving their own watches.

## Campaign reporting

`Campaign_Report_Workflow` uses the existing authorized campaign/reference
read to select a `Provider_Report_Gateway` for a sent campaign. The actor
needs report authority in addition to campaign object access. The Mailchimp
adapter checks the stored campaign and audience IDs against the aggregate
report response and passes only validated aggregate counts and event times to
`Provider_Report`. Each missing or malformed metric is null. The REST route
adds a UTC retrieval timestamp after a successful read and sends a no-store
response. The campaign detail exposes an explicit load or refresh action,
keeping provider traffic outside ordinary campaign and status reads.

This initial reporting contract is on-demand. Credentials are decrypted for
the single request and the response is projected to aggregate fields. Reports
and refresh attempts leave campaign versions, delivery state, and the remote
reference unchanged.

## Provider webhooks

Webhooks only make reconciliation prompter; polling stays the source of
correctness. `Workflow/Webhook/Webhook_Intake` checks a delivery against the
provider's `Provider_Webhook_Receiver` (for Mailchimp, the signature and its
five-minute freshness), records a one-way receipt through
`Webhook_Receipt_Source` so a replay inside that window is a no-op, and, for
a watched campaign, queues a `reconcile_campaign_hint` job: a
`Campaign_Reconcile_Job` that reconciles once, even before a scheduled send
time, and leaves the regular watch in place. `Webhook_Registrar` keeps one
signed webhook per provider audience through `Provider_Webhook_Gateway`. It
is an operator action of its own and never part of a campaign workflow.
Signing secrets are stored encrypted in `Webhook_Subscription_Source`.

## Locks

`Workflow/Lock/Lock_Manager` serializes work across requests and background
workers with expiring named locks (`Domain/Lock/Lock_Source`, implemented by
`Repository/Lock_Repository`). Draft handoff, test send, schedule, unschedule,
send, and reconciliation hold the campaign's lock for the whole operation,
provider calls included; a discovery refresh holds a lock for its account and
list. A caller that finds the lock held does nothing and gets `locked` with
the seconds until it expires. A lock left by a process that stopped expires
after five minutes; the next caller takes it over and the takeover is audited
(`campaign_lock_takeover`, `provider_lock_takeover`). Only the holder can
release a lock, so a process that ran past its expiry cannot free a lock
someone else now holds. The workflows accept the manager as an optional
constructor dependency; production factories always supply it.

## Stored operational health

`Services/Health/Health_Snapshot` lazily reads one aggregate snapshot for a
Site Health evaluation or Status screen. `Repository/Operational_Health_Repository`
counts stopped watches without a candidate limit and summarizes recent stored
delivery failures and unsuccessful reconciliation attempts. It shares the
sweep's active-first/latest-finished watch semantics; it never hydrates provider
payloads or decrypts credentials.

`Admin/Health_Checks` evaluates the six cron/job/connection/failure/campaign/schema
signals. `Admin/Site_Health` registers native direct tests and allowlisted debug
fields, while `Status_Controller` renders the same evaluator results. Filters
are registered without reading storage; privileged callbacks read a lazy,
evaluation-local snapshot. Connection checks are historical stored evidence;
no Site Health or Status evaluation contacts a provider. Schema drift marks
dependent checks unavailable. Reporting never performs recovery or migration.

## Operator command adapter

`CLI/Commands` registers the `campaignbridge` command tree during explicit
plugin initialization when WP-CLI is active. Registration constructs only
command adapters; storage and providers are resolved on invocation. Every
command requires a named WordPress user with the same capabilities as the
corresponding admin/REST operation.

`Workflow/Job/Job_Recovery` uses `Domain/Job/Job_Operations_Source` for bounded
inspection and conditional recovery. Failed/dead jobs are requeued only for
registered retry-safe handlers; queued cancellation records a permanent failure
reason. Claimed jobs cannot be changed. Recovery and its actor audit event
commit through the existing transaction boundary. The active dedupe index
prevents recovery from creating duplicate work.

`Services/Operations/Operations_Factory` composes those workflows, the canonical
campaign reconciler, the read-only provider connection check, and an explicit
allowlist of aggregate diagnostic values. CLI output never serializes whole
jobs or connection records. Application-authored refusals are distinguished from
unexpected exceptions so provider exception details cannot reach the terminal.
The official WP-CLI package is a development dependency for static analysis and
real dispatcher integration tests; the distributable uses the host's WP-CLI.

## Composition root

`campaignbridge.php` validates the runtime and hands off to `CampaignBridge\Plugin`. `Plugin` owns initialization order. Service registration must not cause behavior; hooks and migrations begin only during explicit initialization.

## Provider boundary

Provider adapters receive already-validated, decrypted settings for the duration of one operation. They must not persist credentials, render raw provider errors, or retry non-idempotent mutations. Provider-specific identifiers and response shapes stay inside the adapter.

`Domain/Provider/Provider_Retry_Policy` decides which provider requests may be
repeated, and adapters take their HTTP retry flag from it rather than choosing
per call. Reads, discovery, connection checks, reconciliation, and an exact
update of an unsent draft are repeatable: `Http_Client` retries a transient
failure, a 5xx, or a 429 up to twice, waiting out a `Retry-After` of up to five
seconds (seconds or an HTTP date) and otherwise backing off with jitter. A
longer requested wait is not held open; it travels on the normalized
`Provider_Error` as `retry_after`, for the caller or a background job to honour.
Draft creation is attempted once; a new attempt goes through the campaign's
idempotency key, which first looks for a draft an unconfirmed attempt may have
created. Webhook creation is attempted once the same way: before creating, the
registrar removes any webhook already pointing at this site, whose secret was
never stored. Test, schedule, unschedule, send, and cancel are attempted exactly
once: a refusal is reported, and an ambiguous outcome makes the campaign
`unknown` until reconciliation reads what the provider did. Operations the
policy does not list are never repeated.

## Build boundary

Authored frontend code lives under `src/`; generated assets live under `dist/`. Every build deletes `dist/` first so removed source cannot survive as a stale production asset. The release ZIP is constructed from an allowlist and verified independently.
