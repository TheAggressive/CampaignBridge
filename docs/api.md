# CampaignBridge REST API

The API namespace is `campaignbridge/v1`. Routes are registered in `includes/REST/Routes.php`, `includes/REST/Brand_Kit_Routes.php`, `includes/REST/Preview_Routes.php`, `includes/REST/Campaign_Routes.php`, `includes/REST/Onboarding_Routes.php`, `includes/REST/Provider_Discovery_Routes.php`, and `includes/REST/Provider_Webhook_Routes.php`.

Email templates use the core `/wp/v2/cb_templates` routes and their `/revisions` and `/autosaves` sub-routes for create, save, publish, autosave, revision listing, revision fetching, and duplication; CampaignBridge adds no parallel template persistence endpoints. Revision restore fetches one core revision and applies its editable fields as unsaved core-data edits; the operator must explicitly save to change the canonical template. The `cb_templates` post type maps its post capabilities, including create and publish, to `campaignbridge_edit_templates`, and every registered template meta key's REST `auth_callback` requires the same capability; generic `edit_posts` does not grant template access. The editor pages revision history through the core revisions collection using `X-WP-Total` and `X-WP-TotalPages`, excluding the template's autosave IDs in the request. Duplication creates a new draft through the core create route with the saved title, content, and only the meta keys returned by `Post_Type_Email_Template::get_duplicable_meta_keys()`. If a core create fails after inserting the template, the inserted template is deleted, so a failed create leaves nothing behind.

Published template content is private. Anonymous visitors and users without
plugin capabilities are denied access to the native template REST routes.
Template editors retain full access, and authorized campaign operators can
retrieve published template IDs and titles through the collection endpoint.
The post type is excluded from public frontend queries.

General settings save sender defaults for newly created templates. The defaults
are copied once on creation, including native editor auto-drafts. Existing
templates and reviewed snapshots retain their stored sender values. Email
Compliance Footer and content blocks contain the actual email composition
settings. Historical template metadata for audience tags, browser-view URLs,
UTM tracking and automatic footer patterns is preserved for compatibility.
Those legacy fields have no compiler or provider behavior and the editor no
longer offers them as settings.


`GET` and `PUT /campaignbridge/v1/brand-kit` read and update the stored email Brand Kit. `PUT` accepts one colour slot (`id` and a portable six-digit hex `color`). `GET` and `PUT /campaignbridge/v1/brand-kit/fonts` search the validated Google Fonts catalog and update the Brand Kit's `heading`, `body`, and `button` font roles; the Brand Kit may retain up to 12 validated custom families. These routes require the management capability.

`GET` and `POST /campaignbridge/v1/design-fonts` search the same validated catalog and resolve one family for use in a template's revisioned Design Fonts registry without mutating the Brand Kit. Templates may retain up to 24 design-only families plus optional `heading`, `body`, and `button` overrides. These routes require the template-editing capability. Arbitrary font providers, raw stylesheet URLs, and uploads are not accepted.

`GET /campaignbridge/v1/onboarding` returns the current user's first-run checklist: `steps` (each with `id`, `label`, `done`, `optional`, and a setup `url` or `null` when the user cannot perform that step), `complete`, `dismissed`, and `visible`. Every step is derived from stored state on each read: a Mailchimp connection whose last definite check succeeded (`provider`; recorded whenever a user who manages connections opens a CampaignBridge Settings tab), a default audience (`audience`), a Brand Kit that is no longer the built-in defaults (`brand`), at least one published template (`template`), and at least one campaign owned by the user (`campaign`). The Mailchimp steps are optional because HTML export needs no provider. `POST /campaignbridge/v1/onboarding/dismiss` hides a complete checklist for the current user and returns the new state; it fails with `409 campaignbridge_onboarding_incomplete` while a required step is open. A dismissed checklist is visible again whenever a required step is undone. Both routes require campaign access (`campaignbridge_create_campaigns` or `campaignbridge_manage`).

`POST /campaignbridge/v1/preview` compiles unsaved editor content into the canonical email artifact. It accepts `template_id` (integer, required), `content` (string, required, max 512 KB), optional `metadata` (object with `title`, `language`, `background_color`, `unsubscribe_url`), and optional bounded `design_fonts` JSON so unsaved per-template typography is compiled exactly as shown in the editor. The response includes `html`, `text`, `diagnostics`, `assets`, `compiler_version`, `profile_version`, `fingerprint`, and `sample`. `sample` is `null` unless a successful artifact contains provider-resolved tokens; it is then an object with `html` and `text` in which those tokens show fixed synthetic values (or are omitted, per each token's preview behavior). `sample` is display-only: `html`, `text`, and `fingerprint` always describe the canonical artifact with its `{{cb:...}}` tokens. A document that fails validation returns diagnostics with HTTP 200 and no HTML. Requires `campaignbridge_edit_templates` plus `edit_post` on the target template. Rate-limited.

General administrative endpoints require the `campaignbridge_manage` capability (defined in `includes/Core/Capabilities.php`). Provider credential operations use the narrower `campaignbridge_manage_connections` capability instead. Mutations additionally validate their WordPress nonce. Request arguments use WordPress REST schemas with sanitization and validation callbacks; errors return `WP_Error` with an HTTP status.

Credential encryption and reveal endpoints are `campaignbridge_manage_connections` operations, atomically rate-limited per user (20 and 10 requests per minute). Reveal accepts a registered field identifier only; the server resolves the stored ciphertext and its security context rather than accepting ciphertext from the browser. The current registered credential field is `mailchimp_api_key`. Consumers must not cache responses containing revealed credentials.

## Support bundle

`GET /campaignbridge/v1/support-bundle` requires `campaignbridge_manage`
and normal WordPress REST authentication. It returns versioned JSON with
`Content-Disposition: attachment` and `Cache-Control: private, no-store`.
The Status screen supplies the REST nonce for cookie-authenticated downloads.
The response contains runtime versions and schema readiness, allowlisted
aggregate health and retention settings, up to 100 audit events from the
preceding 24 hours, and up to 25 jobs per unresolved state. An unavailable
schema is represented by null operational counts and unavailable samples.
Correlation references are scoped to the individual export. Only closed
application-defined action, state and error values are copied, with unknown
values represented as `other`. Neither the endpoint nor its WP-CLI equivalent
makes provider requests or changes operational records. See
[Redacted support bundle](runbook.md#redacted-support-bundle).

## Campaigns

`includes/REST/Campaign_Routes.php` exposes the local, provider-neutral campaign
lifecycle. It delegates route registration to `Campaign_Route_Registrar`, which
binds its request callbacks, capability guards, and argument/response schemas.
`Campaign_Rest_Schema` keeps the public schema API and response definitions;
`Campaign_Request_Schema` owns its request argument definitions.
The controller is a thin adapter over `Campaign_Workflow`
([`campaign-workflows.md`](campaign-workflows.md)). The workflow owns
ownership and template authorization, state transitions, snapshots,
concurrency, idempotency, and audit. The routes authenticate the request,
validate the transport shape, resolve the current user into a
`Campaign_Actor`, call the workflow, and map its typed result. They never write
repositories, call providers, or recompile content themselves. The repository
boundary check (`bin/ci/check-repository-boundary.sh`) rejects any
`includes/REST/Campaign*` file that imports `CampaignBridge\Repository` or
`CampaignBridge\Providers`, or touches `$wpdb` or options directly.

### Endpoints

All routes are under `/campaignbridge/v1`. Every action route is `POST`.

| Method | Route | Body fields | Workflow | Success |
| --- | --- | --- | --- | --- |
| `GET` | `/campaigns` | query: `owner_user_id?`, `state[]?`, `provider?`, `page` (≥ 1, default 1), `per_page` (1–100, default 20) | `list` | 200 collection |
| `POST` | `/campaigns` | `template_id`, `owner_user_id?`, `provider?`, `audience_reference?` | `create` | 201 campaign |
| `GET` | `/campaigns/{id}` | — | `get` | 200 campaign |
| `GET` | `/campaigns/{id}/history` | query: `page` (≥ 1, default 1), `per_page` (1–100, default 50) | history | 200 history collection |
| `GET` | `/campaigns/{id}/attempts` | query: `page` (≥ 1, default 1), `per_page` (1–100, default 50) | history | 200 attempt collection |
| `POST` | `/campaigns/{id}/template` | `expected_version`, `template_id` | `edit_template` | 200 campaign |
| `POST` | `/campaigns/{id}/targeting` | `expected_version`, `provider`, `audience_reference` (both keys required; each may be `null`) | `select_audience` | 200 campaign |
| `POST` | `/campaigns/{id}/snapshot` | `expected_version` | `snapshot` | 200 snapshot result |
| `GET` | `/campaigns/{id}/reviewed-snapshot` | — | `reviewed_snapshot` | 200 reviewed snapshot |
| `GET` | `/campaigns/{id}/remote` | — | history | 200 campaign and provider reference |
| `GET` | `/campaigns/{id}/report` | — | reporting | 200 aggregate report |
| `POST` | `/campaigns/{id}/validation` | — | `validate` | 200 validation result |
| `POST` | `/campaigns/{id}/preview` | — | `preview` | 200 preview result |
| `POST` | `/campaigns/{id}/submit` | `expected_version` | `submit_for_review` | 200 campaign |
| `POST` | `/campaigns/{id}/approve` | `expected_version` | `approve` | 200 campaign |
| `POST` | `/campaigns/{id}/revoke-approval` | `expected_version` | `revoke_approval` | 200 campaign |
| `POST` | `/campaigns/{id}/archive` | `expected_version` | `archive` | 200 campaign |
| `POST` | `/campaigns/{id}/duplicate` | `idempotency_key` | `duplicate` | 201 new, or 200 replay |
| `POST` | `/campaigns/{id}/provider-draft` | `expected_version`, `idempotency_key` | draft handoff | 201 created, or 200 replay |
| `POST` | `/campaigns/{id}/test-send` | `recipients`, `format?`, `idempotency_key` | test delivery | 202 sent, or 200 replay |
| `POST` | `/campaigns/{id}/schedule` | `expected_version`, `scheduled_for`, `confirm_audience_reference`, `idempotency_key` | scheduler | 200 scheduled or replay |
| `POST` | `/campaigns/{id}/unschedule` | `expected_version`, `idempotency_key` | scheduler | 200 unscheduled or replay |
| `POST` | `/campaigns/{id}/send` | `expected_version`, `confirm_audience_reference`, `idempotency_key` | scheduler | 200 sending or replay |
| `POST` | `/campaigns/{id}/reconcile` | — | reconciler | 200 reconciled |

There is no cancel route: Mailchimp's in-flight cancel is not used (see
below). Creating a provider draft, sending a test, or reconciling never
reaches the audience; only `/schedule` and `/send` do.

Validation and preview are `POST` because they compile live template content,
are rate-limited, and validation writes an audit event. Neither persists
preview state.

### Argument schemas

Each route declares WordPress REST argument schemas
(`includes/REST/Campaign_Rest_Schema.php`). Malformed input is refused with
WordPress's `rest_invalid_param` or `rest_missing_callback_param` (400) before
the workflow runs. The bounds match the domain:

- `id`, `provider`: lowercase opaque identifier `^[a-z0-9][a-z0-9_-]{0,63}$`.
- `template_id`, `owner_user_id`, `expected_version`: integer ≥ 1.
- `audience_reference`: string of 1–191 characters, or `null`. The domain also
  enforces a 191-byte limit; a longer multibyte value returns
  `campaignbridge_campaign_invalid_input`.
- `idempotency_key`: `^[A-Za-z0-9][A-Za-z0-9._:-]{0,190}$`.
- `recipients`: 1–5 email addresses, each at most 254 characters.
- `format`: `html` (default) or `text`.
- `scheduled_for`: RFC 3339 date-time with an explicit offset (`Z` or
  `±hh:mm`).
- `confirm_audience_reference`: string of 1–191 characters.
- `page`: 1–1000000; `per_page`: 1–100.

Unknown body fields are ignored and never reach the workflow. Values are never
truncated.

### Authentication and authorization

- Requests must be authenticated. Cookie-authenticated requests must send a
  valid `wp_rest` nonce (`X-WP-Nonce` or `_wpnonce`), as with core. A request
  with no nonce is treated as logged out (401). An invalid nonce returns
  `rest_cookie_invalid_nonce` (403). Application passwords work as in core.
- Every route's permission callback requires `campaignbridge_create_campaigns`
  or `campaignbridge_manage`. `/approve`, `/provider-draft`, `/schedule`,
  and `/unschedule` also require `campaignbridge_send_campaigns`. `/test-send` also requires
  `campaignbridge_test_campaigns`, which is separate from approval and send
  authority. `/report` requires `campaignbridge_view_reports` in addition to
  normal campaign access.
  Callers without these capabilities receive
  `rest_forbidden` (401 logged out, 403 logged in) before any campaign is
  loaded.
- Object authority remains in the workflow. Holders of
  `campaignbridge_create_campaigns` manage only campaigns they own, and
  `campaignbridge_manage` manages all campaigns. Approval requires
  `campaignbridge_send_campaigns` plus management of that campaign. Every
  operation that captures, compiles, or targets a template also requires
  `edit_post` on that email template. A denial returns
  `campaignbridge_campaign_forbidden` with only `status` in `data`. It never
  includes the campaign, its version, compiler output, or template content.
  An unknown ID returns 404, so a caller holding a specific ID can tell that it
  exists. Campaign IDs are 128-bit random opaque values, so this does not allow
  enumeration. Collection queries are scoped to an authorized owner and never
  reveal other owners' campaigns or counts.
- `owner_user_id` on create defaults to the current user. Creating a campaign
  for another owner requires `campaignbridge_manage`.

### Optimistic concurrency

Every mutation that changes an existing campaign requires `expected_version`,
the `version` the client last read. A missing or invalid value is a 400. A
stale value returns `409 campaignbridge_campaign_conflict` with
`data.current_version`. The stored campaign is unchanged. The server never
reloads and retries, and never applies last-write-wins. Clients should re-read
the campaign, reconcile, and resubmit. Each successful mutation returns the new
`version`.

Duplication does not take `expected_version`; it reads the source campaign and
is protected by its idempotency key.

### Pagination

`GET /campaigns` lists one owner's campaigns. The default owner is the current
user. `owner_user_id` may name another owner only for callers with
`campaignbridge_manage`; anyone else receives 403 and no items. The query is
indexed (`owner_user_id, updated_at`), bounded by `per_page`, and ordered
`updated_at DESC, id ASC`. The response body carries `pagination`
(`page`, `per_page`, `total`, `total_pages`), and the response sets
`X-WP-Total` and `X-WP-TotalPages`. A page beyond the last non-empty page
returns `400 campaignbridge_campaign_invalid_page`.

`state` (one or more lifecycle states) and `provider` (a provider slug, or
`none` for campaigns without one, such as HTML export) narrow both the items
and the totals. Unknown states and malformed providers are rejected with 400.
There is no text search.

### Available actions

Every campaign representation carries `actions`: the actions the current user
may take on it now, derived from their authority and the campaign state
machine, so operator screens never restate those rules:

| Action | Offered when |
| --- | --- |
| `edit`, `snapshot` | the campaign is `draft`, `ready_for_review`, or `approved` |
| `submit` | `draft` with an active snapshot |
| `approve` | `ready_for_review` and the user may approve campaigns |
| `revoke_approval` | `approved` |
| `create_provider_draft` | `approved`, with a provider and audience, and the user may approve |
| `test_send` | `provider_draft` and the user may send tests |
| `schedule`, `send` | `provider_draft`, the user may deliver, and, under separation of duties, is not the recorded approver |
| `unschedule` | `scheduled` and the user may deliver |
| `reconcile` | `provider_draft`, `scheduled`, `sending`, or `unknown`, and the user may deliver |
| `view_report` | `sent`, the provider supports reports, and the user has report authority |
| `archive` | the state can still move to `archived` |
| `duplicate` | the user can create campaigns |

All of them also require that the user may manage the campaign. `edit`,
`snapshot`, `submit`, `approve`, and `duplicate` read the campaign's template,
so they are offered only when the user also has `edit_post` on it; delivery
actions read only the frozen snapshot and do not need it. An offered
action can still be refused when it runs, for example after a concurrent
change; the workflow remains the authority.

### Reviewed snapshot

`GET /campaigns/{id}/reviewed-snapshot` returns the campaign, its active
snapshot, and that snapshot's stored artifact. `POST /preview` compiles the
template's live content, which can change after review; this route returns
exactly what was reviewed, and only after the workflow recompiles the frozen
inputs and confirms they still reproduce the stored fingerprint. A campaign
without a snapshot returns `409 campaignbridge_campaign_missing_snapshot`. Archived
content expired under the site retention policy returns
`410 campaignbridge_campaign_snapshot_expired`. A snapshot that no longer reproduces its artifact returns
`400 campaignbridge_campaign_validation_failed`. Authorization matches
`GET /campaigns/{id}`, and nothing is written.

```json
{
  "campaign": { "…": "campaign" },
  "snapshot": { "id": "snapshot-…", "revision": 1, "fingerprint": "sha256:…", "created_at": "…", "envelope": { "…": "…" }, "provider_compliance": [] },
  "artifact": { "html": "…", "text": "…", "fingerprint": "sha256:…", "compiler_version": "…", "profile_version": "…", "sample": { "html": "…", "text": "…" } }
}
```

`artifact.html` and `text` keep canonical `{{cb:…}}` tokens. `sample` shows
the same synthetic values as previews, or is `null` when the artifact has no
provider-resolved tokens.

### Remote reference

`GET /campaigns/{id}/remote` returns `{ "campaign": …, "remote": …, "watch": … }`,
where `remote` is the provider reference in the same shape as delivery
results, or `null` before the provider draft exists. `watch` says whether
CampaignBridge checks the provider automatically: `state` is `watching` (with
`next_check_at`), `stopped` (with `reason`, one of the reconciliation reasons
or a provider error code, and `since`), or `idle`. A stopped watch means the
campaign needs operator action; it resumes once the campaign changes. It
authorizes like `GET /campaigns/{id}`, reads only stored state, and never
contacts the provider; use `/reconcile` to read the provider.

### Idempotent duplication

`POST /campaigns/{id}/duplicate` requires the `idempotency_key` body field. The
workflow derives the duplicate's ID deterministically from the source ID and
key. The first request returns 201 with `idempotent_replay: false`. A retry
with the same key returns 200 with the same campaign and
`idempotent_replay: true`. If the prior result no longer matches the source
(different owner, template, provider, or audience, or it has been edited),
the request returns `409 campaignbridge_campaign_idempotency_conflict`. The
duplicate is a fresh version-1 draft with no snapshot, audit history, remote
reference, or delivery attempt copied. No REST-level idempotency store exists.

### HTML-export-only approval

`provider` and `audience_reference` are optional opaque references and are
never required by any M2 route. A campaign created without them can go through
`create → snapshot → validation → submit → approve` and reach `approved`. Its
`active_snapshot_id` then references the exact immutable snapshot and
fingerprint that was reviewed.

### Response shapes

Each route publishes its response schema through `OPTIONS`. Representations
are built by `Campaign_Rest_Resource`, not from persistence arrays. They
exclude review inputs, block content, stored artifacts, credentials, remote
references, provider payloads, and subscriber data. Every successful response
sends `Cache-Control: no-store` because versioned state must not be served
stale.

Campaign (`campaignbridge-campaign-result` wraps it as `{ "campaign": … }`):

```json
{
  "campaign": {
    "id": "campaign-3f9a…",
    "state": "approved",
    "version": 4,
    "owner_user_id": 1,
    "template_id": 42,
    "provider": null,
    "audience_reference": null,
    "audience_permission_confirmed": null,
    "active_snapshot_id": "snapshot-8c1d…",
    "created_at": "2026-09-29T12:00:00Z",
    "updated_at": "2026-09-29T12:05:00Z",
    "scheduled_for": null,
    "approved_by_user_id": null,
    "actions": ["archive", "duplicate"]
  }
}
```

`approved_by_user_id` is the user whose approval the campaign carries. It is
set by `/approve`, kept through provider draft and delivery, and cleared when
the campaign returns to `draft` or `ready_for_review`. It is `null` for
approvals recorded before it existed.

`scheduled_for` is the UTC delivery time once the campaign is scheduled. It is
kept through `sending`, `sent`, and `unknown`, and is `null` before
scheduling and after unscheduling.

Snapshot result (`campaignbridge-campaign-snapshot-result`):

```json
{
  "campaign": { "…": "campaign as above, version incremented" },
  "snapshot": {
    "id": "snapshot-8c1d…", "revision": 1, "fingerprint": "sha256:…", "created_at": "2026-09-29T12:01:00Z",
    "envelope": { "subject": "Spring sale", "preview_text": "", "from_name": "Example Shop",
      "from_email": "news@example.com", "complete": true, "problems": [] },
    "provider_compliance": []
  },
  "validation": { "valid": true, "diagnostics": [], "compiler_version": "…", "profile_version": "…", "fingerprint": "sha256:…" }
}
```

`snapshot.envelope` is the subject, preview text, and sender frozen with the
snapshot. `complete` is `false` and `problems` lists codes such as
`subject_missing` or `sender_email_invalid` when a provider handoff would
refuse it. It is `null` for a snapshot taken before envelopes were frozen.
`snapshot.provider_compliance` contains structured diagnostics for the frozen
envelope, required compliance footer, and provider-resolved unsubscribe link.
They apply when a campaign targets a provider. HTML-export-only approval
continues to support incomplete envelopes.

Validation result (`campaignbridge-campaign-validation-result`):
`{ "campaign": …, "validation": { "valid", "diagnostics", "compiler_version", "profile_version", "fingerprint" } }`.
`fingerprint` is `null` when `valid` is `false`.

Preview result (`campaignbridge-campaign-preview-result`):
`{ "campaign": …, "preview": { … } }`. `preview` is the same canonical artifact
representation as `POST /preview`: `html`, `text`, `diagnostics`, `assets`,
`compiler_version`, `profile_version`, `fingerprint`, and synthetic-token
`sample`.

Duplicate result (`campaignbridge-campaign-duplicate-result`):
`{ "campaign": …, "idempotent_replay": false }`.

Collection (`campaignbridge-campaign-collection`):
`{ "items": [campaign, …], "pagination": { "page", "per_page", "total", "total_pages" } }`.

Diagnostics are `{ "severity": "error"|"warning", "code", "path", "message" }`.

### Provider draft handoff

`POST /campaigns/{id}/provider-draft` creates one remote draft from an
approved campaign, using the provider in the campaign's own targeting
(currently `mailchimp`). It requires `campaignbridge_send_campaigns` plus
management of the campaign, the same authority as approval. It is limited to
10 requests per user per minute.

Preconditions, all checked before any provider call:

- The campaign is `approved` at `expected_version` and targets a provider
  that supports drafts and an audience.
- The selected snapshot still reproduces its fingerprint. Content comes only
  from that snapshot, never live WordPress content.
- The snapshot passes the provider compliance checks (complete envelope, compliance
  footer with postal address, and provider-resolved unsubscribe link).
- Every canonical token in the HTML, text, subject, and preview text maps to
  the provider for that audience. First- and last-name tokens need that
  audience's merge fields to have been discovered; refresh them through the
  discovery route first.
- The content contains no author-typed provider merge syntax such as
  `*|FNAME|*`, because the provider would evaluate it.

A failed precondition returns `400 validation_failed` or `invalid_input`,
`409 invalid_state` or `conflict`, or `403 forbidden`, and nothing is sent.

A success response is `campaignbridge-campaign-provider-draft-result`:

```json
{
  "campaign": { "…": "campaign, now provider_draft, version incremented" },
  "remote": { "provider": "mailchimp", "remote_id": "mc0042", "observed_state": "draft", "observed_at": "2026-10-01T12:00:00Z", "reconciled_at": null },
  "attempt": { "id": "attempt-9f2c…", "status": "succeeded", "retryability": "not_retryable" },
  "idempotent_replay": false
}
```

There is exactly one remote draft per campaign and provider. Once it
exists, any further request returns it with 200, `idempotent_replay: true`,
and `attempt: null`, whatever key is sent, and nothing is sent to the
provider.

Outcomes after the provider is contacted:

- **Created:** 201. The campaign moves to `provider_draft`.
- **Refused by the provider** (a definite 4xx): `502 provider_failed`. No
  draft exists. The same `idempotency_key` returns the same failure without
  contacting the provider; use a new key to try again.
- **Unconfirmed** (timeout, lost connection, 5xx, or an unreadable
  response): `409 reconciliation_required`. The draft may or may not exist.
  It is never retried automatically, and every further request is refused
  with the same code, whatever key is sent, until the attempt is reconciled.
- **Draft created but content upload failed:** `502 provider_failed` with
  `data.remote.observed_state` of `content_pending`. Repeat the request to
  resume. The existing draft's audience, envelope, and content are
  re-asserted from the currently approved snapshot with idempotent updates,
  so a campaign whose approval was revoked and given again with a new
  audience or snapshot never relies on stale remote settings. No second
  draft is created.
- **Draft created but the campaign changed concurrently:** `409 conflict`
  with `data.remote`. The draft's identity is kept.

Error `data` may include `remote`, `attempt` (`id`, `status`,
`retryability`), and `provider_error` (`code`, `category`, `retryable`, and
`retry_after` when the provider asked callers to wait, such as a 429's
`Retry-After`), so a
client knows what already exists. Raw provider error bodies and credentials
are never returned.

### Test delivery

`POST /campaigns/{id}/test-send` sends one test of the campaign's existing
remote draft to named addresses, using the provider in the campaign's own
targeting (currently `mailchimp`). Before the test, the remote draft must
still be unsent, and its audience, envelope, and content are re-asserted from
the approved snapshot, so the test shows exactly what would be delivered even
if the draft was edited in the provider. Editor HTML is never sent. A remote
campaign that was scheduled or sent outside CampaignBridge is refused with
`409 reconciliation_required`. It requires
`campaignbridge_test_campaigns` plus management of the campaign. Holding
`campaignbridge_send_campaigns` does not grant it. A test never changes the
campaign's state or version.

```json
{ "recipients": ["qa@example.com"], "format": "html", "idempotency_key": "test-7f3a" }
```

Preconditions, all checked before any provider call:

- When the site restricts test-recipient domains (see
  [Delivery policies](#delivery-policies)), every recipient uses an allowed
  domain. The refusal (`400 invalid_input`) names the allowed domains, never
  the rejected address.
- `recipients` holds 1–5 valid addresses. Duplicates are merged after
  lowercasing. `format` is `html` or `text`.
- The campaign is `provider_draft` and its remote draft is confirmed
  (`observed_state` `draft`).
- The campaign has sent fewer than 10 tests in the last 24 hours. This
  quota is durable and per campaign, so another user or a new transport
  window does not reset it. It is in addition to the limit of 10 requests
  per user per minute. It is checked again once the request's attempt is
  stored; a request that loses a concurrent race for the last slot returns
  `429 rate_limited`, sends nothing, and its attempt is recorded as `failed`
  and counts toward the quota.

A failed precondition returns `400 invalid_input`, `409 invalid_state`,
`429 rate_limited`, or `403 forbidden`, and nothing is sent or recorded as
an attempt.

Recipients are used for the one provider call and never stored, logged, or
returned. The attempt and audit event record only the recipient count, the
format, the remote draft ID, and the snapshot ID and fingerprint tested.

A success response is `campaignbridge-campaign-test-send-result`:

```json
{
  "campaign": { "…": "campaign, unchanged" },
  "remote": { "provider": "mailchimp", "remote_id": "mc0042", "observed_state": "draft", "observed_at": "2026-10-01T12:00:00Z", "reconciled_at": null },
  "attempt": { "id": "attempt-4b7e…", "status": "succeeded", "retryability": "not_retryable" },
  "test": { "format": "html", "recipient_count": 1, "snapshot_id": "snapshot-8c1d…", "fingerprint": "sha256:…" },
  "idempotent_replay": false
}
```

The `idempotency_key` identifies one test request. Repeating a key never
sends again: a key whose test succeeded returns 200 with
`idempotent_replay: true`, the recorded `attempt`, and `test: null`, because
the request was not stored. A key is not compared with the recipients sent
with it.

Outcomes after the provider is contacted:

- **Sent:** 202. The provider accepted the test for delivery.
- **Refused by the provider** (a definite 4xx, such as a rejected address or
  an exhausted provider test quota): `502 provider_failed`. Nothing was
  sent. The same key returns the same failure; use a new key to try again.
- **Unconfirmed** (timeout, lost connection, 5xx, or an unexpected
  response): `409 reconciliation_required`. The test may or may not have
  been delivered. It is never retried automatically, and the same key keeps
  returning this error. Check the test inboxes before sending another test
  with a new key. Unlike an unconfirmed draft, this does not block further
  tests, because a duplicate test reaches only the named test addresses.

Mailchimp has no private preview link for a draft. Its archive URL is a
public link, so it is not returned. The compiled preview
(`POST /campaigns/{id}/preview`) and the test email are the review surfaces.

### Scheduling

`POST /campaigns/{id}/schedule` schedules the campaign's remote draft to send
to its audience. This is the first route that can reach the audience. It
requires `campaignbridge_send_campaigns` plus management of the campaign;
the test-send capability does not grant it.

```json
{ "expected_version": 5, "scheduled_for": "2026-10-05T08:00:00-07:00", "confirm_audience_reference": "abc123", "idempotency_key": "schedule-7f3a" }
```

Preconditions, all checked before any provider call:

- `confirm_audience_reference` equals the campaign's `audience_reference`.
  A client should show the audience to the operator and send back what was
  confirmed, so a stale screen or a mistargeted call cannot schedule the
  wrong audience.
- The campaign is `provider_draft` at `expected_version`, and its remote
  draft is confirmed (`observed_state` `draft`).
- `scheduled_for` has an explicit offset, falls on the provider's
  scheduling interval (Mailchimp: :00, :15, :30, :45), is at least 10
  minutes ahead, and is within one year. It is stored in UTC.
- The selected snapshot still reproduces its fingerprint, passes provider
  compliance checks, and its content and envelope are translatable for the audience.
- No earlier schedule, unschedule, or send attempt for the campaign is
  `pending` or `unknown`.
- **Separation of duties**, when the site enables it (see
  [Delivery policies](#delivery-policies)): the caller is not the campaign's
  approver. A denial is `403 forbidden` with only `status` in `data`.
- **The remote draft matches what was approved.** CampaignBridge never
  trusts it as-is. It reads the draft and requires it to be unsent,
  re-asserts the approved audience, envelope, and content with idempotent
  updates, then reads it back and requires exactly the approved audience
  with no segment. A draft that was scheduled, sent, or segmented in the
  provider is refused with `409 reconciliation_required`; a draft that could
  not be read or updated is refused with `502 provider_failed`. These calls
  never reach the audience.

A failed precondition returns `400 invalid_input` or `validation_failed`,
`409 invalid_state`, `conflict`, or `reconciliation_required`,
`502 provider_failed`, or `403 forbidden`. Nothing is scheduled, no attempt
is recorded, and no version is consumed.

Before contacting the provider, one transaction records a `pending` attempt
and consumes a campaign version. Concurrent requests holding the same
`expected_version` are refused with `409 conflict`, so a double-click
cannot reach the provider twice.

A success response is `campaignbridge-campaign-delivery-result`, the same
shape as the provider draft result. The campaign is `scheduled`, its
`scheduled_for` is set, and its version has advanced by two (the claim and
the transition). The same key returns 200 with `idempotent_replay: true` and
contacts nothing.

Outcomes after the provider is contacted:

- **Scheduled:** 200.
- **Refused by the provider** (a definite 4xx, such as a campaign Mailchimp
  considers not ready): `502 provider_failed`. The campaign stays
  `provider_draft` at the version the claim consumed, which the error
  reports as `data.current_version`. The same key returns the same failure;
  use a new key and the new version to try again.
- **Unconfirmed** (timeout, lost connection, 5xx, or an unexpected status):
  `409 reconciliation_required`. The campaign moves to `unknown`, because it
  may or may not send. It is never retried automatically, and every further
  schedule, unschedule, or send is refused until it is reconciled (see
  Reconciliation).

`POST /campaigns/{id}/unschedule` returns a `scheduled` campaign to
`provider_draft` and clears `scheduled_for`. It needs no audience
confirmation, because it stops delivery rather than starting it. It is
refused with `409 invalid_state` once `scheduled_for` has passed, because the
send may already have started; unscheduling cannot pretend to stop a send
the provider has accepted. Its outcomes mirror scheduling: an unconfirmed
unschedule moves the campaign to `unknown`.

Mailchimp's in-flight cancel (`/actions/cancel-send`) is not used. It requires
Mailchimp Pro and cannot recall delivered messages, so CampaignBridge does not
advertise it.

### Immediate send

`POST /campaigns/{id}/send` sends the campaign's remote draft to its audience
now. It is irreversible once Mailchimp accepts it. It requires the same
authority as scheduling and the same preconditions, checked in the same
order before any provider call: the confirmed audience, a `provider_draft`
campaign at `expected_version` with a confirmed remote draft, a snapshot that
still reproduces its fingerprint, no unresolved schedule, unschedule, or
send attempt, separation of duties when enabled, and the re-asserted and
verified remote draft. A `scheduled` campaign must be unscheduled first.

```json
{ "expected_version": 5, "confirm_audience_reference": "abc123", "idempotency_key": "send-7f3a" }
```

Outcomes:

- **Accepted:** 200, and the campaign is `sending` (`remote.observed_state`
  `sending`). Acceptance is not delivery; reconcile to record `sent`.
- **Refused by the provider** (a definite 4xx): `502 provider_failed`. The
  campaign stays `provider_draft` at the version the claim consumed.
- **Unconfirmed** (timeout, lost connection, 5xx, or an unexpected status):
  `409 reconciliation_required`. The campaign moves to `unknown`: it may have
  reached the audience. It is never retried, and every further delivery
  request is refused until it is reconciled.

A repeated key returns the recorded outcome without contacting Mailchimp,
and a concurrent request holding the same version is refused before any
provider call, so a double-click cannot send twice.

### Reconciliation

`POST /campaigns/{id}/reconcile` settles unconfirmed outcomes and brings the
campaign in line with what the provider reports. It requires
`campaignbridge_send_campaigns`, the same authority as scheduling. It only
reads from the provider: nothing is created, scheduled, sent, or edited
there, so it takes no `expected_version` or `idempotency_key` and is safe to
repeat. Test-send attempts are never touched, because a test leaves no
trace in the campaign's provider state.

What it does depends on what exists:

- **No remote draft, and a draft request was unconfirmed:** the provider is
  searched for a campaign titled `CampaignBridge <attempt id>`, created since
  shortly before the attempt. One match is recorded as the campaign's draft
  (`observed_state` `content_pending`) and the attempt succeeds; repeat
  `/provider-draft` to re-assert the approved content and finish the
  handoff. No match settles the attempt as `failed` and `retryable`, but only
  when the search returned every campaign in that period and at least 300
  seconds have passed since the request. Several matches, or a search that
  cannot prove absence, stay unresolved.
- **A remote draft exists:** the campaign follows the provider's status.
  `paused` counts as unsent only for a regular campaign that has sent
  nothing; any other `paused` campaign is untracked (`other`).
  `save`, or `paused` (how Mailchimp reports an unscheduled campaign) →
  `provider_draft`, `schedule` → `scheduled` with the provider's send
  time, `sending` → `sending`, `sent` → `sent`, `canceled` → `cancelled`. Each
  unconfirmed schedule, unschedule, or send is settled by whether that status
  shows it took effect; one that did not is `failed` and, when the campaign
  can accept a new request, `retryable`. Evidence that it took effect
  settles at once, but "not applied" is accepted only once the attempt is
  300 seconds old: a provider may still be applying a request whose response
  was lost, and reopening it early could deliver twice.
- **Nothing reached the provider:** 200 with nothing changed.

A `pending` attempt younger than 300 seconds may still be in flight, so the
request is refused with `409 reconciliation_required` and a message saying
when to retry. Evidence that cannot be followed is also
`409 reconciliation_required`, with the observation recorded and
`reconciled_at` cleared so delivery stays blocked: the provider no longer has
the campaign (`observed_state` `missing`), reports a status CampaignBridge
does not track such as `canceling` (`other`), reports `scheduled` without a send
time, or contradicts a settled local state (for example a `sent` campaign
reported as a draft). A failed provider read is `502 provider_failed` and
changes nothing. A concurrent change to the campaign is `409 conflict`;
reconcile again.

Every `reconciliation_required` refusal from `/reconcile` carries a stable
`data.reason`, so a client can show the right next step without reading the
message:

| `reason` | Meaning | Next step |
| --- | --- | --- |
| `in_progress` | An earlier request may still be applying; `data.retry_after` gives the seconds until its outcome can be judged, when known | Reconcile again after the wait |
| `missing` | The provider no longer has the campaign | Confirm in the provider what was sent |
| `untracked` | The provider reports a status CampaignBridge does not track | Resolve it in the provider, then reconcile |
| `inconclusive` | The provider status cannot show whether the earlier request took effect | Check the provider |
| `contradiction` | The provider disagrees with the campaign's settled local state | Investigate; CampaignBridge will not follow it |
| `duplicate_drafts` | The provider holds more than one draft for one request | Delete the extras, keep one, reconcile |

Every write claims the campaign version, so `campaign.version` increases.
Successful reconciliation sets `remote.reconciled_at`. A state change that no
CampaignBridge request explains, such as a campaign scheduled in Mailchimp
directly, is followed and audited with `unexplained: true`. A scheduled
campaign starting or finishing its send, and a send finishing, follow from a
request that already succeeded and are not unexplained.

```json
{
  "campaign": { "state": "scheduled", "scheduled_for": "2026-10-05T15:00:00Z", "...": "..." },
  "remote": { "provider": "mailchimp", "remote_id": "mc0042", "observed_state": "scheduled", "observed_at": "2026-10-05T12:10:00Z", "reconciled_at": "2026-10-05T12:10:00Z" },
  "resolved_attempts": [ { "id": "attempt-…", "status": "succeeded", "retryability": "not_retryable" } ]
}
```

Operators can reconcile on demand. Background watches reconcile scheduled,
sending, and unknown campaigns on a cadence, and a signed provider webhook
(see [Provider webhooks](#provider-webhooks)) queues one extra reconciliation
right away.

### History and delivery attempts

`GET /campaigns/{id}/history` pages the campaign's audit events and
`GET /campaigns/{id}/attempts` its delivery attempts, newest first. History
is ordered `created_at DESC, sequence_number DESC`, so events recorded in the
same second keep the order they were written; attempts are ordered
`created_at DESC, id ASC`. Both authorize exactly like `GET /campaigns/{id}`,
through `Campaign_Workflow::get()`: the same 403 or 404, the same denial audit,
and no items. They paginate like the campaign collection (`pagination`,
`X-WP-Total`, `X-WP-TotalPages`, and `400 campaignbridge_campaign_invalid_page`
beyond the last page) and send `Cache-Control: no-store`. Nothing is written.

```json
{
  "items": [
    { "id": "audit-…", "action": "campaign_send", "result": "success",
      "actor": { "id": 1, "name": "Avery Admin" },
      "context": { "attempt_id": "attempt-…", "attempt_status": "succeeded", "from_state": "provider_draft", "to_state": "sending", "provider": "mailchimp", "remote_id": "f49a413ed9" },
      "created_at": "2026-10-04T06:06:21Z" }
  ],
  "pagination": { "page": 1, "per_page": 50, "total": 29, "total_pages": 1 }
}
```

An attempt item carries `id`, `operation`, `status`, `retryability`,
`has_idempotency_key`, `remote_correlation`, `created_at`, and `updated_at`.
The idempotency key itself is never returned. History exposes only what the
audit log already holds in redacted form: no credentials, provider payloads,
recipient addresses, or test-send recipients. `actor.name` is the user's
display name, or `null` when the user no longer exists.

### Aggregate campaign reports

`GET /campaigns/{id}/report` retrieves the aggregate report for a `sent`
campaign whose provider supports reporting. The caller must have
`campaignbridge_view_reports` and the existing campaign object authority.
The `view_report` action advertises this authority and supported state.
The endpoint resolves the remote campaign and audience from stored references,
checks both against the provider response, and returns `Cache-Control: no-store`.

The response contains `provider`, `sent_at`, `last_open_at`, `last_click_at`,
`fetched_at` (the time CampaignBridge retrieved the report), and `metrics`.
All times use UTC ISO 8601; unknown activity times are null. `metrics` contains
`emails_sent`, `hard_bounces`, `soft_bounces`, `opens`, `unique_opens`, `clicks`,
`unique_clickers` (unique recipients who clicked), `unsubscribed`, and
`abuse_reports`. Each count is a non-negative integer or null when unavailable.
The provider-reported send count describes send activity. The recorded live
Mailchimp report in `tests/Fixtures/Mailchimp/reports.json` shows a finished
send that soft-bounced; inbox delivery and engagement rates are not inferred.

Each call performs a bounded read of the provider's aggregate endpoint.
Mailchimp's [campaign report endpoint](https://mailchimp.com/developer/marketing/api/reports/get-campaign-report/)
supports a field projection, which the adapter uses to restrict the requested data.
Unsent campaigns are refused with 409. Provider errors return the normalized
campaign error envelope (502, or 429 for provider throttling, with
`retry_after` when supplied). Missing reports and identity mismatches return
errors without report data. Report retrieval changes no campaign state or
delivery attempts, and the report is not persisted.

### Delivery policies

Managers (`campaignbridge_manage`) set governance policies on the
**Settings → Policies** tab. Separation of duties and test-domain
restrictions are off by default. Audience permission requires explicit
configuration before provider approval and new delivery. People who only
approve, test, or send cannot change the policies. The General screen
provides a sender-default reset. Provider disconnection has its own lifecycle.

| Policy | Effect |
| --- | --- |
| Require a second person to deliver | The campaign's approver (`approved_by_user_id`) cannot schedule it, or send it once sending exists. An approval recorded before the approver was tracked fails closed; a manager recreates the campaign or delivers it with the policy off. Unscheduling is never blocked, because it stops delivery. |
| Allowed test-recipient domains | Tests may go only to these exact domains (no implied subdomains). When the setting is non-empty but no entry is a valid domain, no test can be sent. |
| Audience permission | An exact audience ID must have a manager declaration for the current connection. Approval, new provider draft, test, schedule and send return `400 campaignbridge_campaign_validation_failed` without it. |

`audience_permission_confirmed` is the current policy result for the
campaign target, or `null` for HTML-only campaigns. It changes independently
of the campaign version. The server reevaluates the policy for each new
operation. Replays, reconciliation and unscheduling remain available.

Separation-of-duties and test-domain denials are audited with `result`
`denied` and the policy name. Audience permission refusals are recorded as
validation failures.

### Content validation outcomes

Content problems are not server errors. `/validation` and `/preview` treat
diagnostics as the requested resource and return them with 200, like
`POST /preview`. `/snapshot` is a mutation. When content fails it returns
`400 campaignbridge_campaign_validation_failed` with `data.diagnostics`, and no
snapshot, version change, or state change is persisted. `/submit` and
`/approve` recompile the selected snapshot. If it no longer reproduces its
stored fingerprint, `/submit` returns `validation_failed` and `/approve` returns
`approval_not_allowed`. Provider-targeted `/validation` also reports
provider compliance errors without changing state. `/approve` returns
`validation_failed` if the frozen snapshot fails these requirements.
Provider draft creation and delivery enforce the same rules on historical
approvals.

### Error envelope and workflow error mapping

Errors use the WordPress REST envelope:

```json
{ "code": "campaignbridge_campaign_conflict", "message": "Campaign version is stale.", "data": { "status": 409, "current_version": 4 } }
```

`data` always contains `status`. It adds `current_version` for `conflict`,
and for `provider_failed` and `reconciliation_required` from remote
operations, and `diagnostics` only for compiler failures. `locked` adds `retry_after`, the
seconds until the lock expires: another request or background job is
handing off, testing, scheduling, sending, or reconciling the same campaign,
and nothing was done or sent to the provider. Retrying after that wait is
safe. Messages are fixed workflow strings. They never contain SQL, exception traces, class names, raw
persistence errors, credentials, or provider payloads. `Campaign_Rest_Errors`
is the single mapping:

| Workflow code | HTTP | REST code |
| --- | --- | --- |
| `invalid_input` | 400 | `campaignbridge_campaign_invalid_input` |
| `validation_failed` | 400 (200 on `/validation`, `/preview`) | `campaignbridge_campaign_validation_failed` |
| `forbidden` | 403 | `campaignbridge_campaign_forbidden` |
| `not_found` | 404 | `campaignbridge_campaign_not_found` |
| `conflict` | 409 | `campaignbridge_campaign_conflict` |
| `invalid_state` | 409 | `campaignbridge_campaign_invalid_state` |
| `missing_snapshot` | 409 | `campaignbridge_campaign_missing_snapshot` |
| `snapshot_expired` | 410 | `campaignbridge_campaign_snapshot_expired` |
| `approval_not_allowed` | 409 | `campaignbridge_campaign_approval_not_allowed` |
| `idempotency_conflict` | 409 | `campaignbridge_campaign_idempotency_conflict` |
| `reconciliation_required` | 409 | `campaignbridge_campaign_reconciliation_required` |
| `locked` | 409 | `campaignbridge_campaign_locked` |
| `provider_failed` | 502 | `campaignbridge_campaign_provider_failed` |
| `rate_limited` | 429 | `campaignbridge_campaign_rate_limited` |
| `persistence_failed` (and any unmapped code) | 500 | `campaignbridge_campaign_persistence_failed` |

The repository does not use 422. Transport-level refusals keep WordPress codes:
`rest_invalid_param`, `rest_missing_callback_param`, `rest_forbidden`,
`rest_cookie_invalid_nonce`, and `rate_limit_exceeded` (429).

### Rate limits

Limits are per authenticated user per fixed 60-second window and use the
shared `Rate_Limiter`. Each request is claimed atomically, so concurrent
requests cannot exceed a limit. A refused request returns
`429 rate_limit_exceeded`; when the counter cannot be established the
request is refused with `503 rate_limit_unavailable`.

- 10 per window: create, snapshot, validation, preview, duplicate,
  provider-draft, test-send, schedule, unschedule, send, and reconcile. These compile, capture, create records, or
  call the provider. Test sends also have the durable per-campaign quota
  described above.
- 30 per window: each versioned lifecycle mutation (template, targeting,
  submit, approve, revoke-approval, archive).
- 10 per window: the on-demand provider report (`GET /campaigns/{id}/report`).
- Unlimited: other reads (`GET`), which are bounded by pagination where applicable.

## Provider capabilities and discovery

`includes/REST/Provider_Discovery_Routes.php` exposes provider capabilities
and discovered targeting references. It wraps
`Workflow\Provider\Provider_Discovery_Service` (see ADR 0002). Only
providers with a discovery adapter are served (currently `mailchimp`).
Others return `404 campaignbridge_provider_not_found`.

| Method | Route | Remote call |
| --- | --- | --- |
| `GET` | `/providers/{provider}/capabilities` | No |
| `GET` | `/providers/{provider}/discovery/{kind}` | No: reads the cache only |
| `POST` | `/providers/{provider}/discovery/{kind}/refresh` | Yes: the only remote path |

- `kind` is one of `audiences`, `merge_fields`, or `segments`.
- `merge_fields` and `segments` require `audience` (an opaque ID matching
  `^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$`). `audiences` must omit it. A scope
  mismatch returns `400 campaignbridge_discovery_invalid_scope`.
- Every route requires authentication plus `campaignbridge_create_campaigns`,
  `campaignbridge_manage`, or `campaignbridge_manage_connections`.
- Refresh is limited to 10 requests per user per 60 seconds. Cache reads are
  not rate-limited.
- Credentials are decrypted server-side for one call and never returned.
- Every successful response sends `Cache-Control: no-store`.

`capabilities` returns `{ provider, operations }`, where `operations` maps
every known operation to `true` or `false`.

A discovery response is:

```json
{
  "provider": "mailchimp",
  "kind": "audiences",
  "audience": null,
  "supported": true,
  "source": "cache",
  "stale": false,
  "fetched_at": "2026-10-01T12:00:00Z",
  "complete": true,
  "items": [
    { "id": "abc123", "name": "Customers", "member_count": 12,
      "default_sender": { "from_name": "Example Shop", "from_email": "news@example.com" } }
  ],
  "error": null
}
```

- `source` is `remote` after a successful refresh, `cache` for a cached
  list, or `none` when nothing is cached.
- `stale` is `true` once a list is older than 15 minutes, or when it is
  returned after a failed refresh.
- `complete` is `false` when the provider holds more than 1000 entries or
  an entry failed validation.
- Merge-field items are `{ tag, name, type, required }`.
- Segment items are `{ id, name, kind: "segment"|"tag", member_count }`.
- An unsupported kind returns `supported: false` with no items.

When a refresh fails but a previous list is cached, the response is 200
with the stale list and the normalized `error`
(`{ code, category, message, retryable }`). When nothing is cached, the
failure is returned as a WordPress error with `data.category` and
`data.retryable`:

- `409` when the provider is not configured;
- `429` when the provider rate-limits;
- `502` for any other upstream failure, including rejected credentials.

Raw provider error bodies, member records, and credentials never appear in
responses.

## Provider webhooks

`includes/REST/Provider_Webhook_Routes.php` registers
`/campaignbridge/v1/webhooks/{provider}`; `mailchimp` is the only provider.
The route is public because providers cannot log in. Its
`permission_callback` admits every request to the callback, which
authenticates each delivery by its signature before reading anything from
it.

- `GET` answers `200` with no body. Mailchimp checks the URL this way before
  it creates a webhook.
- `POST` takes Mailchimp's form-encoded delivery and its
  `X-Mailchimp-Signature: t={unix seconds},v1={hex}` header. The signature
  must be HMAC-SHA256 of `{t}.{raw body}` with the signing secret of one of
  this site's webhooks, and `t` must be at most 300 seconds old (or 60
  seconds ahead).

| Status | Code | When |
|---|---|---|
| `200` | — (`{"received": true}`) | Accepted, a duplicate, or ignored; the three are indistinguishable |
| `400` | `campaignbridge_webhook_malformed` | Signed, but not a delivery CampaignBridge can read |
| `401` | `campaignbridge_webhook_refused` | Missing, wrong, or stale signature, or no webhook is enabled |
| `413` | `campaignbridge_webhook_too_large` | Body over 64 KB |
| `429` | `campaignbridge_webhook_limited` | Over 120 requests per client address per minute |
| `503` | `campaignbridge_webhook_unavailable` | Receipts or jobs could not be stored; the provider retries |

Every refusal has the same message and never says which check failed. A
delivery never changes a campaign. A `campaign` event naming a scheduled,
sending, or unknown campaign queues one `reconcile_campaign_hint` job, which
reads the campaign from Mailchimp and records what it reports. Other events
and other campaigns are ignored. Nothing from a delivery is stored or logged
except a one-way key that recognizes a replay until the signature goes stale.

Webhooks are turned on, rotated, and turned off from **Settings → Providers**
by a user with `campaignbridge_manage_connections`; see the runbook.

## Contract source

The route implementation remains the authoritative reference while a generated OpenAPI contract is developed.
