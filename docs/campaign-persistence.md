# Campaign persistence

Issue #73 introduced the provider-neutral storage foundation for the M2
campaign lifecycle. #74 now consumes it through the canonical application
workflow documented in [`campaign-workflows.md`](campaign-workflows.md).
REST endpoints, jobs, and provider mutations remain outside this layer.

## Site-local schema

`Schema_Manager` owns the schema version in the
`campaignbridge_database_schema` site option. Tables use the active site's
`$wpdb->prefix`; CampaignBridge is not network-global.

| Table | Purpose | Identity and read indexes |
|---|---|---|
| `{prefix}campaignbridge_campaigns` | Current provider-neutral campaign record and optimistic version | Primary `id`; `owner_updated (owner_user_id, updated_at)` supports bounded owner listings; `state_updated (state, updated_at)` (schema 9) supports the background reconciliation sweep |
| `{prefix}campaignbridge_campaign_snapshots` | Frozen M1 review input and its exact successful artifact, with optional archived content expiration | Primary `id`; unique `campaign_revision (campaign_id, revision)` prevents in-place refresh replacement and supports revision history; `expired_created (content_expired_at, created_at, id)` (schema 12) supports bounded content expiration |
| `{prefix}campaignbridge_remote_campaigns` | Normalized local/provider/remote identity and observed state | Primary `(campaign_id, provider)` permits one mapping per local campaign/provider; unique `provider_remote (provider, remote_id)` supports reverse lookup without duplicates |
| `{prefix}campaignbridge_delivery_attempts` | Keyed attempt identity and normalized result for provider mutations | Primary `id`; unique `campaign_idempotency (campaign_id, operation, idempotency_key)` prevents duplicate keyed attempts; `campaign_created (campaign_id, created_at)` supports bounded history |
| `{prefix}campaignbridge_audit_events` | Minimized operator/security history, with optional expiration | Primary `id`; `target_created (target_type, target_id, created_at)` supports bounded target history; unique auto-increment `sequence_number` (schema 6) orders events written in the same second; `audit_created (created_at, sequence_number)` (schema 11) supports age-ordered cleanup |
| `{prefix}campaignbridge_jobs` | Durable background jobs (schema 7): type, target, bounded payload, state, attempts, run time, lease, and last error code | Primary `id`; unique `dedupe_key` holds one active job per type and target; `state_run (state, run_after)` and `state_lease (state, lease_expires_at)` support claiming and stalled-work detection; `target (target_type, target_id)` supports per-target lookups; `state_updated (state, updated_at, id)` (schema 11) supports successful-job cleanup |
| `{prefix}campaignbridge_locks` | Expiring named locks (schema 8): holder, purpose, and expiry | Primary `lock_name` admits one holder; `expires_at` supports takeover of abandoned locks |
| `{prefix}campaignbridge_rate_limits` | Fixed-window request counters for `Rate_Limiter`; holds only a hashed scope, a count, and an expiry | Primary `limit_key` arbitrates concurrent window creation; `expires_at` supports purging ended windows |

Relationships are logical rather than database foreign keys because WordPress
`dbDelta()` does not provide a reliable cross-version foreign-key migration
contract. Repositories refuse snapshots, remote references, and delivery
attempts for missing campaigns. A campaign can select an active snapshot only
when that snapshot belongs to it.

Identifiers and indexed strings are bounded `varchar` values. Large frozen
HTML/text and review input use `longtext`; bounded asset and audit JSON use
`text`. Domain timestamps are strict UTC ISO-8601 values ending in `Z` and are
stored as UTC `datetime` values.

## Repository boundary

Domain ports describe typed application needs and never expose database rows:

- `Campaign_Source`
- `Campaign_Snapshot_Source`
- `Remote_Campaign_Reference_Source`
- `Delivery_Attempt_Source`
- `Audit_Event_Source`
- `Campaign_Template_Input_Source`
- `Campaign_Transaction`

Their WordPress implementations live in `Repository/`. Repository
implementations may depend on Domain contracts and WordPress data APIs, but
must not import Workflow classes. The CI repository-boundary guard fails any
such dependency. Live template persistence returns a typed
`Campaign_Template_Input`; the Workflow capture coordinator, outside
Repository, combines it with content/design sources and compiler services.

Workflow and delivery code must use ports rather than `$wpdb`, options, post
meta, or provider responses. Repositories are not authorization boundaries:
#74 resolves both campaign authority and WordPress-native template object
authority in the application layer, while the #75 REST adapter adds REST
authentication, nonces, and HTTP permission callbacks without touching
repositories. Owner listings are bounded, ordered `updated_at DESC, id ASC`,
and counted with the indexed `owner_updated` key.

Every stored record carries a `data_version`. Typed hydration rejects malformed
rows, unknown fields, and unsupported versions. List reads skip records that
cannot be interpreted safely; detail reads return `null`. Reads never rewrite
or delete malformed or future-version data.

## Frozen snapshots and artifacts

`Campaign_Snapshot` stores the complete serialized M1 `Review_Input` plus the
exact successful `Compiled_Artifact`: HTML, plain text, bounded asset records,
artifact fingerprint, compiler version, and profile version. Loading it does
not read the live template, source posts, Brand Kit, or theme.

Schema version 2 adds a nullable `envelope` JSON column. It freezes the
authored subject, preview text, sender name, and sender email reviewed with
the snapshot (`Campaign_Envelope`). Version-1 snapshot rows predate it and
read with no envelope. They remain usable for local review, but must be
re-snapshotted before any provider handoff. A version-2 row without its
envelope fails closed. Upgrading from schema 1 adds the column through
`dbDelta()` without touching existing rows.

The repository is insert-only. Both the snapshot ID and campaign/revision pair
are unique. Refreshing content therefore requires a new snapshot ID and the
next review revision. Source edits cannot mutate stored review input or output.
The #74 workflow captures live inputs before freezing, recompiles through the
M1 compiler, and atomically inserts/selects the snapshot with compare-and-swap.

## Concurrency, idempotency, and remote outcomes

Campaign records carry an integer version. `compare_and_swap()` updates only
when the stored version equals the caller's expected version, and the
replacement must carry `expected + 1`. The #74 workflow maps a stale write to
the stable `conflict` result and never retries or overwrites the newer state.

An idempotency identity is `(campaign_id, operation, idempotency_key)`. A
non-null delivery-attempt key can be inserted only once. Attempt results use the
explicit states `pending`, `succeeded`, `failed`, and `unknown`. Future
ambiguous provider outcomes therefore cannot be collapsed into failure.
Retryability remains a stored classification, not an automatic retry trigger.

Local campaign duplication does not create a delivery attempt. It derives a
deterministic campaign ID from the source campaign and caller idempotency key,
then relies on the campaign primary key plus a compatibility check to resolve a
replay. Other local mutations rely on expected versions instead of mechanical
idempotency keys.

Remote references preserve normalized state and optional bounded cursor data,
not raw provider payloads. A mapping cannot change its local campaign,
provider, or remote ID during an observation update.

## Audit minimization

Audit context is a named map with these limits:

- maximum encoded size: 4096 bytes;
- maximum fields across the map: 32;
- maximum nesting depth: 3;
- maximum string value: 512 bytes;
- scalar, null, or nested named-map values only; lists, objects, and non-finite
  numbers are rejected.

Keys are bounded names and stored in deterministic order. Keys containing
credential, authorization, password, secret, token, API-key, subscriber,
recipient, email, phone, personal-name, or address markers are replaced with
`[redacted]` before persistence. Event contents are immutable while retained.

Campaign storage explicitly excludes credentials, raw request bodies, raw
provider responses, stack traces, arbitrary post meta, subscriber lists, and
subscriber PII. Provider connection credentials remain in their existing
encrypted repository and are not copied into these tables.

## Operational retention

Managers can choose retention windows in Settings → Policies. The site option
`campaignbridge_retention_policy` stores the retention windows together. Successful jobs
default to seven days, with longer windows or indefinite retention available.
Audit events default to indefinite retention; optional windows are 30, 90,
or 365 days. An unrecognized stored value suspends that cleanup.

After processing due jobs, each existing background tick removes at most 50
successful jobs older than the configured last-update cutoff and up to 50
audit events older than the configured creation-time cutoff. Both deletes use
a single indexed statement with a strict UTC cutoff and deterministic ordering.
The schema-11 migration adds the cleanup indexes and preserves existing rows.
Retention is applied during background processing, never during migration,
policy save, or reads. Failed, dead, queued and claimed jobs remain available
for recovery. Archived campaign content also defaults to indefinite retention.
Managers may select 30, 90, or 365 days after archiving. Each tick expires up
to 50 eligible snapshots in creation order, clearing frozen review inputs,
HTML, text, assets and the envelope while preserving campaign and revision
identities, fingerprints and creation timestamps. Campaigns with remote
references, any delivery attempts, unresolved jobs or active campaign locks
are excluded. The schema-12 migration adds a nullable expiration marker and
index without modifying existing content. Expired snapshots cannot be loaded
or recreated under their existing revision identity.
Provider discovery caches already expire after 24 hours; aggregate campaign
reports are fetched on demand without retained report history.

## Migration and rollback policy

Activation runs the migration before granting campaign capabilities. Admin
initialization retries it so an interrupted/current-version install with a
missing table is repaired. `dbDelta()` receives the full idempotent schema and
the version is stamped only after every table can be described. Repeated
runs preserve rows.

An absent version is version zero. Malformed or newer schema versions fail
closed: no migration, downgrade, option rewrite, or data deletion occurs.
Repositories also refuse access unless the installed schema is current.
Rolling plugin code back across an unsupported future schema therefore leaves
the newer data intact for operator recovery or re-upgrade. Explicit WordPress
plugin uninstall removes the allowlisted tables and schema option;
deactivation does not.
