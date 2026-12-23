# Operations runbook

## Personal data requests

Use WordPress **Tools → Export Personal Data** or **Tools → Erase Personal
Data** with the subject's email. CampaignBridge contributes local personal
data to the export and deletes private account preferences and saved notices
during erasure. The erasure result identifies operational records requiring
retention or manual review. See [Privacy and personal data](privacy.md) for the
data inventory, retained records and provider boundary.

## Checking site health

**CampaignBridge → Status → CampaignBridge Health** reads stored state only:
whether the database tables are current, whether Mailchimp is connected and
when the connection was last verified, whether a default audience is chosen,
the number of published templates, and campaign counts by state. When any
campaign needs reconciliation, a warning links to the Campaigns screen; open
each such campaign and reconcile it before acting on it (see **Duplicate or
uncertain remote campaign** below).

Opening any **Settings** tab as a user who can manage connections checks the
stored Mailchimp key with Mailchimp's read-only ping (at most once every five
minutes per key) and records the answer: verified, or refused by Mailchimp. A
timeout or network failure proves nothing, so the previous result stands.
Other admin screens never contact Mailchimp. "Not checked yet" in Status means
nobody has opened Settings since the key was saved.

**Tools → Site Health** exposes the same six operational signals as
**CampaignBridge → Status** for users with `campaignbridge_manage`: cron,
background jobs, the stored Mailchimp verification, repeated failures,
campaigns needing attention, and schema health. Each warning links to Status,
Campaigns, or provider settings; users without connection-management authority
are directed to Status instead of restricted settings. These checks read stored
data only, never decrypt credentials or call a provider, and do not perform
recovery or migrations.

- A missing job tick or one more than five minutes overdue needs attention.
  `DISABLE_WP_CRON` alone is not a failure: a timely system cron can run the
  same scheduled event.
- Jobs queued more than five minutes past their run time, expired worker
  leases, and failed/dead jobs need inspection. Use the WP-CLI recovery commands
  below; never forcibly requeue a claimed job.
- An unconfigured Mailchimp connection is informational, since HTML export is
  available. A stored connection without successful verification needs a
  connection manager's attention. A successful stored verification is shown
  with its UTC timestamp and is explicitly historical, not a live health check.
- Repeated failures warn at three failed/uncertain delivery records updated
  within 24 hours, three failed/contradictory manual reconciliation checks in
  that period, or three recorded unsuccessful attempts on unresolved
  reconciliation jobs updated in that window. Job attempt counters can include
  earlier attempts: the window applies to the job's last update, not each
  attempt. An executing claim does not count as a failed attempt; expected
  lock/settlement waits and operator cancellations do not contribute to this
  repeated-failure signal. Manual check counts come from named-actor audit
  events for provider/persistence errors or contradictory outcomes; expected
  settle waits and permission refusals are excluded.
- Unknown campaigns and campaigns with stopped automatic watches require
  operator action. The counts can overlap. Stopped watches are counted across
  every eligible campaign; an active watch takes precedence over older
  failures, and a later campaign change releases the stopped-watch condition.
- Missing/outdated storage is critical. Job, failure, and campaign counts are
  then unavailable, rather than presented as healthy zeros. Open the normal
  administration area for the existing upgrade path and inspect Status again.

**Site Health → Info → CampaignBridge** includes only check statuses, counts,
and normalized UTC timestamps. Copied debug information excludes credentials,
account/audience identifiers, campaign/job IDs, subscriber data, payloads, and
raw provider responses. The six checks share one snapshot per evaluation so
they agree without repeating database reads for every check.

## Background jobs not running

**Status → CampaignBridge Health** warns when background jobs are overdue,
when a worker stopped while holding a job, or when the job tick is not
scheduled. CampaignBridge runs jobs on a one-minute WP-Cron tick, and WP-Cron
runs only when the site receives visits or a system cron requests
`wp-cron.php`. On a site with `DISABLE_WP_CRON`, add a system cron that calls
`wp cron event run --due-now` (or requests `wp-cron.php`) every minute. A job
whose worker stopped is taken over automatically after its two-minute lease;
work that is not safe to repeat is never run again and is handed to
reconciliation instead.

During a provider outage, automatic status reads retry through the job queue
with backoff or the provider's Retry-After delay. When a reconciliation watch
uses up its five attempts, the campaign needs operator attention and its
automatic checks stop. Open the campaign and reconcile after the provider is
available, or use the authorized job recovery command below. Both paths read
provider state without repeating delivery.

## Data retention

**Settings → Policies → Data retention** is available to
users with `campaignbridge_manage`. Successful background jobs expire after
seven days by default; choose 30, 90, or 365 days or indefinite retention to
keep more history. Audit history is kept indefinitely by default. Choose 30,
90, or 365 days to expire older audit activity. Saving these settings takes
effect on subsequent background ticks. Each tick removes up to 50 expired
successful jobs and up to 50 expired audit records, oldest first. A large
backlog drains over successive ticks. Invalid stored choices suspend cleanup.

Expiration permanently removes the affected records. Retain the audit history
needed for investigations and any applicable organizational retention policy.
Failed and dead jobs are still available for inspection and retry, and queued
and claimed jobs remain under worker control.

Archived campaign content is kept indefinitely by default. A manager can
choose 30, 90, or 365 days after archiving to permanently clear reviewed
inputs, compiled HTML and text, assets and envelopes. Each tick expires up
to 50 snapshots. Campaigns with delivery attempts, remote references,
unresolved jobs or live campaign locks are excluded. Campaign identities,
revision identities and fingerprints remain available. An expired reviewed
snapshot returns HTTP 410 and the campaign detail displays an informational
notice.

## Redacted support bundle

On **CampaignBridge → Status**, select **Download support bundle** to save a
JSON diagnostic snapshot. A user with `campaignbridge_manage` can also run
`wp campaignbridge support-bundle --user=operator`. Both entry points use
the same versioned projection of stored health and effective retention.

The export includes plugin, WordPress and PHP versions, schema readiness,
stored provider verification, campaign and job counts, and recent failure
metrics. It samples up to 100 newest audit events from the preceding 24
hours and up to 25 newest jobs in each of the queued, claimed, failed and
dead states. These samples may omit records inside the window due to the
size limits or configured retention. If schema storage is unavailable, count
fields are null and the affected samples report that they are unavailable.

The export uses fresh per-bundle correlation references. A campaign or job
reference links records of that same kind inside a single bundle. References
change on each export. The file contains only application-defined action,
state, and error codes, timestamps, counts, and these references. It omits
raw IDs, actor identities, provider credentials and responses, subscriber
details, template content, audit context and job payloads. The download makes
no provider requests and does not change operational records. Store and share
the file according to your organization's support data handling practices.

## WP-CLI recovery and diagnostics

Every command requires a named WordPress user through `--user=<login-or-id>`;
running the shell as root does not grant CampaignBridge authority. On the local
Studio site, prefix these commands with `studio` and use `--path=../../..`
from the plugin directory.

```bash
wp campaignbridge diagnostics --user=operator
wp campaignbridge support-bundle --user=operator
wp campaignbridge jobs list --state=failed --limit=50 --offset=0 --user=operator
wp campaignbridge jobs show job-id --user=operator
wp campaignbridge jobs retry job-id --user=operator
wp campaignbridge jobs cancel job-id --yes --user=operator
wp campaignbridge connection check --provider=mailchimp --user=operator
wp campaignbridge campaign reconcile campaign-id --user=operator
```

Commands print JSON on success and exit nonzero on refusal or failure.
Job inspection/recovery, diagnostics and support bundles require `campaignbridge_manage`;
connection checks require `campaignbridge_manage_connections`; reconciliation
requires `campaignbridge_send_campaigns` and the workflow's normal campaign
ownership or management authority. Schema upgrades remain an explicit admin
operation; diagnostics can report schema drift, while recovery refuses it.

Job lists are ordered by creation time and ID, newest first, with a maximum of
100 rows per page. Inspection includes validated local campaign IDs, while
omitting payloads, arbitrary target values, dedupe keys, and lease-owner identities.
Diagnostics reads aggregate stored status only and
makes no provider request. It includes versions, schema status, the next cron
tick, job counts/overdue work, campaign state counts, and stored connection
verification flags. It excludes credentials, account details, subscriber data,
and raw provider responses. A connection check makes a read-only Mailchimp ping
and audits the result without changing the stored credential or verification
cache.

Retry accepts only failed or dead jobs whose currently registered handler
declares retry safety. It resets attempts and queues the same job for the next
cron tick; it never executes a handler immediately. Unknown handlers, unsafe
handlers, and an existing active job for the same work are refused. Retry never
repeats an ambiguous send. Use campaign reconciliation to resolve delivery
uncertainty through provider evidence.

Cancellation requires `--yes` and accepts only queued jobs. It stores `failed`
with reason `cancelled_by_operator` and releases the dedupe key. It does not
cancel a campaign or a provider delivery. A claimed job, even with an expired
lease, remains under the worker's crash-recovery rules. Cancelling a campaign's
watch stops automatic checks until the campaign changes or the job is explicitly
retried; cron recreates the site-wide sweep if it has been cancelled.

Retry and cancellation use conditional updates so a worker claim wins over a
stale operator request, and commit with `job_retry`/`job_cancel` audit events
attributed to the named user. Failed audit persistence rolls back the recovery.
Campaign reconciliation uses the same workflow, locks, and audit trail as REST.

## Provider authentication failures

1. Confirm the configured API key has the expected Mailchimp data-center suffix.
2. Use the settings connection check without logging the credential or Authorization header.
3. Confirm outbound HTTPS and DNS access to `<dc>.api.mailchimp.com`.
4. Rotate the provider credential if disclosure is suspected. Do not rotate the local encryption key as a substitute for rotating the provider key.

## Disconnecting Mailchimp

**Settings → Providers → Disconnect** removes the stored API key and
connection details from this site and switches delivery back to HTML Email.
It requires `campaignbridge_manage_connections`.

- It does not revoke the key. If the key may be compromised, also delete it
  in Mailchimp (**Profile → Extras → API keys**).
- Campaigns Mailchimp already holds are untouched. A scheduled campaign
  still sends, and CampaignBridge cannot unschedule or reconcile it until a
  key for the same account is saved again. Unschedule anything that should
  not send first.
- Campaign webhooks are removed from Mailchimp first, while the key still
  works. Any that could not be removed are refused from then on; delete them
  in Mailchimp (**Audience → Settings → Webhooks**).

## Campaign webhooks

**Settings → Providers → Campaign webhooks** lets Mailchimp tell the site
when a campaign is sent, so its status updates at the next background run
(usually within a minute or two) instead of at the next scheduled check. It
requires `campaignbridge_manage_connections`.

- **Turn on webhooks** adds one webhook for campaign events to each Mailchimp
  audience. Mailchimp checks the address first, so the site must be
  reachable from the internet over HTTPS; a local or firewalled site fails
  with "Mailchimp could not reach this site's webhook address". A site behind
  a proxy whose public address differs from its REST URL can supply it with
  the `campaignbridge_webhook_url` filter.
- **Add missing audiences** covers audiences created since, and finishes an
  action that stopped part way.
- **Rotate secrets** replaces every webhook and signing secret. Use it after
  the site address changes or if a secret may have leaked.
- **Turn off webhooks** removes them. Campaign status is still checked in the
  background either way.

Deliveries refused with `401` usually mean the webhook in Mailchimp is not
one this site created, or the site's clock is more than a few minutes off.
Rotate to replace the webhooks.

## Encryption key configuration

By default the credential encryption key is generated and stored in WordPress
options, so a database-only compromise exposes it with the ciphertext. Keep
the key outside the database on production sites.

### Configure an external key

1. Generate 32 random bytes, base64-encoded: `openssl rand -base64 32`.
2. Store the value in the host's secret store or environment, and back it up
   with the same care as the database. Losing it makes every credential
   encrypted with it unreadable.
3. In `wp-config.php`, define the canonical constant before WordPress loads:

   ```php
   define( 'CAMPAIGNBRIDGE_ENCRYPTION_KEY', getenv( 'CAMPAIGNBRIDGE_ENCRYPTION_KEY' ) );
   ```

   The constant must be the base64 encoding of exactly 32 bytes. If it is
   defined but empty or malformed (for example, a missing environment
   variable), CampaignBridge refuses to encrypt or decrypt any credential
   rather than fall back to the database key.
4. Open **CampaignBridge → Status**. **Credential Encryption** shows the key
   source and whether the Mailchimp credential uses the current key.
5. Existing credentials stay readable through the database key. To move the
   credential to the external key, open **Settings → Providers** as a user
   who can manage connections and save. The credential is re-encrypted,
   verified, and only then stored; the database key is not deleted.
6. Once Status reports the credential as protected by the current key, the
   database fallback key protects nothing current. It may be removed with
   `wp option delete campaignbridge_master_key campaignbridge_retired_encryption_keys campaignbridge_key_metadata`.
   Keep it while database backups that predate re-encryption must remain
   restorable.

### Rotate an external key

1. Generate a new key. Set it as `CAMPAIGNBRIDGE_ENCRYPTION_KEY` and move the
   old key to `CAMPAIGNBRIDGE_ENCRYPTION_RETIRED_KEYS` (a comma-separated list
   in the same format), which is used only for decryption.
2. Save **Settings → Providers** to re-encrypt the credential, and confirm in
   Status.
3. Remove the old key from the retired list.

### Roll back to the database key

1. Move the external key from `CAMPAIGNBRIDGE_ENCRYPTION_KEY` to
   `CAMPAIGNBRIDGE_ENCRYPTION_RETIRED_KEYS`. The database key becomes current
   again (it is created if it was removed).
2. Save **Settings → Providers**, then confirm in Status before removing the
   retired constant.

Removing an external key without retiring it makes credentials encrypted
with it unreadable; restore the constant or re-enter the provider API key.

## Encryption failures

1. Preserve the database and configuration before changing keys.
2. Check **CampaignBridge → Status → Credential Encryption**. "Invalid" means
   `CAMPAIGNBRIDGE_ENCRYPTION_KEY` is defined but is not the base64 encoding
   of 32 bytes. "Cannot be decrypted with the configured keys" means the key
   that encrypted the credential is no longer configured: restore it as a
   retired key, or re-enter the provider API key.
3. Do not delete `campaignbridge_key_metadata` or the retired-key option during
   recovery.
4. Confirm OpenSSL and AES-256-GCM support through the plugin security check.
5. Never replace an unreadable value with plaintext.

## Requests refused with `503 rate_limit_unavailable`

Rate limits are counted in the `{prefix}campaignbridge_rate_limits` table and
fail closed. A 503 means the CampaignBridge schema migration has not
completed. Load any wp-admin page to retry it, and confirm the database user
can create tables.

## Duplicate or uncertain remote campaign

1. Stop manual retries.
2. Search the provider by the local campaign title/time and record the remote campaign ID.
3. Reconcile content and send state before resuming.
4. Preserve correlation IDs and sanitized error logs for incident review.

### Draft handoff returned `reconciliation_required`

The provider did not confirm whether a draft was created. CampaignBridge will
not create another draft for that campaign until this is resolved, whatever
idempotency key is sent.

1. Do not retry. Note the `attempt.id` from the error response.
2. Call `POST /campaigns/{id}/reconcile`. It searches Mailchimp for a draft
   titled `CampaignBridge <attempt id>`.
   - Found: the draft is recorded. Repeat `/provider-draft` to finish the
     handoff; no second draft is created.
   - Not found: the attempt is settled as `failed` once the search is
     complete and 5 minutes have passed. Create the draft again with a new
     key.
   - "Still in progress" or "absence cannot be confirmed yet": wait and
     reconcile again.
   - "Holds N drafts for this request": delete the extra drafts in
     Mailchimp, keeping one, then reconcile again.

### Test send returned `reconciliation_required`

The provider did not confirm whether a test was delivered. CampaignBridge
will not resend it with the same idempotency key.

1. Do not retry with the same key. Note the `attempt.id` from the error
   response.
2. Check the test inboxes. If the test arrived, nothing more is needed.
3. If it did not arrive, send another test with a new key. Unconfirmed tests
   do not block further tests.

### Test send returned `rate_limited`

The campaign has sent 10 tests in the last 24 hours. The quota is per
campaign and rolling, so it frees up as the earliest tests age out. A `502
provider_failed` with `mailchimp_request_rejected` is different: Mailchimp
refused the addresses or its own account test-email limit was reached.

### Schedule, unschedule, or send returned `reconciliation_required`

The provider did not confirm the request, so the campaign may or may not
send, or may already have sent. The campaign is now `unknown`, and CampaignBridge refuses every
further schedule, unschedule, or send for it, whatever key is sent.

1. Do not retry. Open the campaign in **CampaignBridge → Campaigns** and use
   **Reconcile** in its Delivery panel (or call
   `POST /campaigns/{id}/reconcile`). It reads the
   campaign in Mailchimp and follows it: scheduled (with Mailchimp's send
   time), back to `provider_draft`, sending, or sent. The unconfirmed
   attempt is settled from that evidence and delivery is unblocked.
2. If the campaign is now `scheduled` and should not send, unschedule it
   before its send time.
3. If reconciliation still returns `reconciliation_required`, the Delivery
   panel shows the next step for its `reason` (and counts down an
   `in_progress` wait before Reconcile is offered again). By message:
   - "still in progress": wait the stated time and reconcile again.
   - "no longer has this campaign": it was deleted in Mailchimp. Confirm in
     Mailchimp's campaign list and reports that nothing was sent.
   - "status CampaignBridge does not track" (for example a cancellation in progress) or
     "scheduled but not when": resolve it in Mailchimp, then reconcile
     again.
   - "contradicts its local state": the provider disagrees with a settled
     campaign, such as a sent campaign reported as a draft. Investigate in
     Mailchimp; CampaignBridge will not follow it.
4. Audit events for `campaign_reconcile` record what Mailchimp reported and
   what changed; the campaign's History section shows them with the
   delivery attempts. `unexplained: true` ("Changed in the provider without
   a CampaignBridge request") means Mailchimp changed state without a
   CampaignBridge request, for example a campaign scheduled there directly.

### Test or schedule refused because the provider draft changed

CampaignBridge re-asserts the approved draft before every test or schedule.
It refuses when the provider reports the campaign as scheduled, sent, or
otherwise not an unsent draft (`409 reconciliation_required`), or when a
segment narrows the approved audience. It also refuses when the draft could
not be read or updated (`502 provider_failed`). Nothing was delivered and no
attempt was recorded.

1. Open the campaign in Mailchimp by its `remote_id`.
2. If it was scheduled or sent there, it was changed outside CampaignBridge.
   Unschedule it there if it should not send, then reconcile the campaign
   (`POST /campaigns/{id}/reconcile`).
3. If a segment was added, remove it, or create a new campaign with the
   intended audience in CampaignBridge.
4. Retry the request. Any content or settings edited in Mailchimp are
   overwritten with the approved values.

### Delivery refused by a policy

- **"Ask a manager to confirm permission for the selected audience"** (`400`):
  a manager opens **Settings → Policies → Audience permission**, enters the
  exact Mailchimp audience IDs, confirms permission, and saves. Remove IDs
  or clear the list to revoke permission for new operations. Renew
  declarations after replacing or re-encrypting the connection. If a
  campaign was already scheduled in Mailchimp, unschedule it explicitly
  when permission is withdrawn.

- **"Separation of duties is required"** (`403`): the person scheduling
  approved the campaign. Ask another person with delivery authority. If the
  message says the campaign was approved before approvers were recorded,
  independence cannot be verified. A manager decides: duplicate the
  campaign and have it approved again, or deliver it with the policy
  temporarily off.
- **"Test recipients must use an allowed domain"** (`400`): use an address
  on an allowed domain, or ask a manager to update
  **Settings → Policies**. "No valid domain is configured" means the policy
  was saved with entries that are not domains, so all tests are blocked
  until it is corrected.

## Viewing a campaign report

Open a sent campaign and choose **Load report**. The report requires campaign
access and `campaignbridge_view_reports`. It displays aggregate provider
counts and the time CampaignBridge retrieved them. Missing values are labeled
Unavailable. Opens and clicks reflect the provider's tracking, and email send
counts do not establish inbox delivery. If a refresh fails, the screen keeps
the last retrieved report and its original time while displaying the failure.
Refresh again once the provider is available or its requested wait has elapsed.

## Release procedure

1. Run the complete quality pipeline.
2. Build assets from a clean `dist/`.
3. Run `pnpm release:package` and `pnpm release:verify`.
4. Trigger the CI workflow manually with `publish=true` from `main` or `master`.
5. Install the resulting ZIP in a clean WordPress environment and perform an activation smoke test.

## Rollback

Reinstall the last known-good ZIP. Restore data only when a versioned migration changed persisted state. Credential schema migrations are idempotent and key rotation retains previous decrypt keys, so normal code rollback does not require ciphertext rollback. A credential re-encrypted under `CAMPAIGNBRIDGE_ENCRYPTION_KEY` cannot be read by a release that predates external key support; roll back the key first (see above) before installing such a release.

### Rolling back across database schema 6

Schema 6 adds `sequence_number`, an auto-increment insertion order, to
`{prefix}campaignbridge_audit_events` so campaign history keeps write order
within one second. No existing value changes. A release built for schema 5
sees version 6 as newer than it knows and refuses campaign storage rather
than guess. Because version 5 code never reads the new column and its inserts
still number themselves, it is safe to lower the stamped version after
reinstalling that release:

```bash
wp option update campaignbridge_database_schema 5
```

Upgrading again later re-runs the migration, which finds the column already
present and only re-stamps version 6.

### Rolling back across database schema 7

Schema 7 adds the `{prefix}campaignbridge_jobs` table and changes no existing
data. A release built for schema 6 never reads it, so after reinstalling that
release lower the stamped version with
`wp option update campaignbridge_database_schema 6`. Queued jobs stay in the
table and run again once the newer release is reinstalled.

### Rolling back across database schema 12

Schema 12 adds the snapshot expiration marker and cleanup index, leaving
existing rows intact. After reinstalling a schema-11 release, lower the
stamp with `wp option update campaignbridge_database_schema 11`. The new
column and index can remain. Older code reports already-expired content as
unavailable. Expired content can only be recovered from an appropriate
database backup. The archived content retention setting takes effect again
when schema 12 is restored.

### Rolling back across database schema 11

Schema 11 adds the audit creation-time and successful-job state/update-time
indexes. It rewrites no record data. After reinstalling a schema-10 release,
lower the stamp with `wp option update campaignbridge_database_schema 10`.
The extra indexes and saved retention settings can remain. Older code uses
its fixed seven-day successful-job expiration, so pause the job tick during
rollback if a longer job retention policy must be honored. Upgrading again
restores the configured windows. Expired records can only be recovered from
an appropriate database backup.

### Rolling back across database schema 10

Schema 10 adds the `{prefix}campaignbridge_webhook_receipts` table and changes
no existing data. Turn webhooks off first, then after reinstalling a schema-9
release run `wp option update campaignbridge_database_schema 9`. The table
holds only short-lived receipts and needs no cleanup.

### Rolling back across database schema 9

Schema 9 adds the `state_updated` index to `{prefix}campaignbridge_campaigns`
and changes no data. After reinstalling a schema-8 release, run
`wp option update campaignbridge_database_schema 8`.

### Rolling back across database schema 8

Schema 8 adds the `{prefix}campaignbridge_locks` table and changes no existing
data. After reinstalling a schema-7 release, run
`wp option update campaignbridge_database_schema 7`. Locks are short-lived, so
the table needs no cleanup.

## "Automatic checks stopped"

CampaignBridge reconciles scheduled, sending, and unconfirmed campaigns with
Mailchimp on its own. When it finds something only an operator can resolve,
it stops checking that campaign and says why on the campaign page, and Status
counts the campaign as needing operator action:

- **missing**: Mailchimp no longer has the campaign; check Mailchimp's campaign
  list and reports for what was sent.
- **untracked** or **inconclusive**: Mailchimp reports a state that does not
  show whether the last request took effect; resolve it in Mailchimp.
- **contradiction**: Mailchimp disagrees with what CampaignBridge recorded;
  investigate before doing anything else.
- **duplicate_drafts**: delete the extra drafts in Mailchimp, keeping one.
- A provider error code such as `mailchimp_authentication_failed`: fix the
  connection in Settings → Providers.

Then reconcile from the campaign page. Automatic checks resume once the
campaign changes.

## Mailchimp rate limits and outages

CampaignBridge never repeats a request that reaches recipients or changes
delivery. A test, schedule, unschedule, or send that Mailchimp refuses with
429 is reported with `provider_error.retry_after`, the seconds Mailchimp asked
callers to wait; nothing was sent, and trying again after that wait is safe. A
5xx or timeout on one of those requests may have been applied, so the
campaign becomes `unknown`: reconcile it before doing anything else. Reads and
discovery retry on their own, waiting out short rate limits; when Mailchimp
asks for a longer wait, the list refresh answers 429 with `retry_after`.

## "Another request is already working on this"

A delivery or reconcile request answered `409 locked` found the campaign held
by another request or background job. Nothing was done or sent. Wait the
`retry_after` seconds (at most five minutes) and try again. A lock left by a
process that stopped expires on its own; the campaign history then shows
"Recovered an interrupted operation".

## JavaScript dependency maintenance

The CI audit includes build dependencies because they produce the released
browser assets. Temporary exceptions in bin/ci/npm-audit-exceptions.json record
the installed versions, advisory identifier, exact dependency-path fingerprint,
reason and expiry. A new advisory, changed dependency paths, increased severity
or expired exception fails the audit. Critical advisories always fail. Both
production webpack builds also reject any temporarily excepted version in a
shipped browser bundle. Review outstanding exceptions before their expiry,
update to compatible patched dependencies, and remove resolved entries.
