# Privacy and personal data

CampaignBridge integrates with WordPress's **Tools → Export Personal Data**
and **Tools → Erase Personal Data**. WordPress controls the request email,
confirmation and administrator permissions. CampaignBridge registers callbacks
through the [native exporter and eraser hooks](https://developer.wordpress.org/plugins/privacy/privacy-related-options-hooks-and-capabilities/)
and supplies suggested text in the Privacy Policy Guide.

## Local records and export scope

The export uses the email on the privacy request. For an existing WordPress
account it resolves the corresponding user ID, independently of the person
processing the request. Explicit sender contacts match the requested email
even if there is no WordPress user account.

| Data | Location | Privacy handling |
|---|---|---|
| Onboarding preference and persistent admin notices | CampaignBridge user metadata | Export the stored preference and notice text with its type and expiry. Erase the two allowlisted metadata keys. |
| Template authors, revision authors and explicit sender contacts | Email template posts and their revisions | Export the matching author relationship or stored sender contact, identifiers and dates. Shared content and revisions remain subject to site-owner review. |
| Saved sender defaults and historical reply-to data | Site options | Export the exact matching contact and associated sender name. Shared sender settings require manual review and replacement. |
| Campaign ownership and approval attribution | Campaign records | Export only the subject's relationship, campaign identifier, state and dates. Preserve these relationships for authorization, approval and delivery integrity. |
| Frozen sender contact | Snapshot envelope | Export the matching sender contact, snapshot identifier and date. Preserve the reviewed envelope and content as one immutable review record. |
| Operator activity | Audit events | Export action, record type, result and timestamp for events attributed to the subject. Retain audit evidence according to the site's retention policy. |
| Jobs, remote references and delivery attempts | Operational tables | Preserve recovery and delivery records. These store bounded identifiers and outcomes without recipient addresses. |
| Provider connection and webhook signing data | Encrypted site options | Connection administrators manage and rotate credentials. Privacy callbacks never decrypt or export secrets. |
| Discovered audience references and sender defaults | Short-lived provider discovery cache | Data originates with the provider, expires after 24 hours, and may be cached again by an explicit refresh. Review these caches and provider settings separately. |
| Rate limits and webhook replay receipts | Site-local counters and receipts | Hashes, counts and expiry times support request admission and replay protection. Expired entries are cleaned through their existing lifecycle. |

Each callback page reads up to 50 candidate records per operational source.
Template and frozen envelope matches are confirmed against the actual sender
field. A coincidence in a subject line or other authored text cannot expose an
unrelated person's data. The export uses narrow field projections and omits
arbitrary rendered content, raw audit context, account keys, provider audience
identifiers and recipient lists.

## Erasure and retained records

Processing an erasure removes private preferences and persistent notices for
the matching user. A failed removal is reported as retained data and can be
retried. If the request matches a campaign, approval, audit activity, template
or shared sender record, the eraser reports retained data and explains the
operational reason. The request does not change campaign state, approval
authority, immutable artifacts or delivery attempts. Each privacy callback is
safe to run again. Unavailable database storage produces a visible request
failure.

Site owners should review those retained records and arrange changes to shared
sender settings, template authorship and content through their usual authorized
workflows. Review historical copies in template revisions, content snapshots,
database backups and relevant logs. Arbitrary personal information within
authored text or bound WordPress content cannot be reliably identified by an
email match and requires manual review. Requests for account data on multisite
apply to the current site's operational tables and the matched account's
CampaignBridge user preferences. Historical account IDs that can no longer
be resolved through the requested email require administrator review.

## Provider-owned audience information

CampaignBridge relies on the connected provider for audience and subscriber
records, consent, unsubscribe handling and final delivery. Provider-held
personal data requests must be handled through the provider's own tools.
CampaignBridge sends reviewed campaign content, sender information and the
chosen audience reference to that provider for delivery. Named test addresses
are used only for the test request, with recipient counts recorded locally.
Privacy callbacks make no provider API calls and do not mutate remote data.


## Operational support export

A CampaignBridge manager can download a redacted support bundle from Status
or WP-CLI. The export contains aggregate operational health, retention
settings, and bounded audit and recovery-job samples. It excludes contact
information, actor and raw target IDs, provider credentials and responses,
template and artifact content, audit context, and job payloads. Correlation
references use a fresh secret HMAC key per export, so they link related
records within the file and cannot be used to correlate separate exports.
The secret key is discarded after generation. The bundle is generated on
demand and is not saved to CampaignBridge storage.
