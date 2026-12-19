<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="assets/brand/CB_Horizontal_Color_Dark.svg">
    <img src="assets/brand/CB_Horizontal_Color_Light.svg" alt="CampaignBridge" width="420">
  </picture>
</h1>

CampaignBridge is a WordPress email-template editor and deterministic email
compiler under active development. It turns a constrained Gutenberg block
grammar into portable HTML and plain text and reports unsupported or invalid
content before it reaches a provider.

> **Product status:** The secure WordPress foundation, template/compiler,
> durable campaign persistence, provider-neutral local campaign workflows, and
> their stable REST contracts are present, along with Mailchimp discovery,
> idempotent creation of a Mailchimp draft from an approved campaign, test
> sends of that draft, guarded scheduling, unscheduling, and immediate sending,
> and on-demand reconciliation of uncertain outcomes. Operators run that whole
> lifecycle from WordPress admin: a first-run checklist, the Campaigns list,
> review and approval, guarded delivery confirmations, and a campaign timeline
> with reconciliation recovery. Scheduled, sending, and unconfirmed campaigns
> are also reconciled automatically in the background. Authorized operators can
> request an aggregate Mailchimp report for sent campaigns. See
> [ROADMAP.md](ROADMAP.md) for the product contract and delivery plan.

## What is available now

- A dedicated email-template post type in WordPress's native block editor.
- A WordPress-native template lifecycle: draft creation, Save, Publish,
  autosave, and revision history.
- A constrained mix of native WordPress Core blocks and CampaignBridge email
  blocks with deterministic HTML and plain-text output.
- Read-only WordPress content bindings compiled from immutable snapshot inputs.
- Compiled previews with visible validation diagnostics.
- Portable personalization tokens with synthetic, PII-free preview values.
- A Brand Kit plus per-template Design Fonts for portable colors and typography.
- Durable provider-neutral campaigns, immutable artifact snapshots, attempts,
  and bounded/redacted audit history.
- Canonical local create/edit/audience/snapshot/validate/preview/review/approve/
  revoke/archive/duplicate workflows with optimistic concurrency and
  WordPress-native template object authorization. HTML-export-only campaigns can
  reach local approval without selecting a provider or audience.
- A Campaigns admin screen to list campaigns with state, delivery, and owner
  filters, create a campaign from a published template with a provider and
  audience, and archive or duplicate campaigns where permitted. Each campaign
  has a review page showing the frozen subject, sender, and email exactly as
  reviewed (desktop and phone, with sample personalization), template checks
  with their block paths, and prepare, submit, approve, and revoke actions.
  Approved Mailchimp campaigns are handed off, tested, scheduled, unscheduled,
  sent, and reconciled from the same page, with confirmations that restate
  the audience and cannot deliver twice. The page also shows the campaign's
  full history and delivery attempts, the Mailchimp state with when it was
  last confirmed, and the next step when reconciliation cannot settle it.
- Stable, capability-protected campaign REST contracts over those workflows,
  with schemas, pagination, optimistic versions, idempotent duplication, rate
  limits, and one documented error envelope (see [docs/api.md](docs/api.md)).
- Mailchimp connection settings and discovery foundations.
- An HTML export provider boundary.
- Capability-protected REST routes used by the editor and admin screens.
- Encrypted storage for provider credentials.
- WordPress Site Health checks and matching Status warnings for cron, jobs,
  stored connection verification, repeated failures, campaigns needing
  attention, and schema drift, with redacted debug information.
- WP-CLI job inspection and safe recovery, read-only connection checks,
  campaign reconciliation, and redacted diagnostics as a named authorized user
  (see [docs/runbook.md](docs/runbook.md#wp-cli-recovery-and-diagnostics)).
- On-demand campaign reporting for sent Mailchimp campaigns, with provider
  counts for sends, bounces, opens, clicks, unsubscribes and abuse reports,
  retrieval time and provider activity timestamps.
- Opt-in delivery policies: separation of duties between approval and
  delivery, and an allowlist of test-recipient domains.

CampaignBridge can create one Mailchimp draft from an approved campaign, send
tests of that draft to up to five named addresses, schedule, unschedule, or
send it now, and reconcile an outcome Mailchimp did not confirm, from the
campaign's page in WordPress admin or through its REST API. The same campaign
page exposes aggregate reporting after the campaign reaches `sent`. In-flight
cancellation requires Mailchimp. A campaign
whose outcome reconciliation cannot settle must be
resolved in Mailchimp (see [docs/runbook.md](docs/runbook.md)).

## Current workflow

1. Open **CampaignBridge > Email Templates** in WordPress admin.
2. Create a template with the supported Core and CampaignBridge email blocks.
3. Configure the Brand Kit and template metadata.
4. Compile the template and resolve preview diagnostics before publishing it.

The compiled preview is the source of truth for output. General-purpose core
and third-party frontend blocks are not valid compiler input.

## Requirements

- WordPress 7.1 or newer.
- PHP 8.4 or newer.
- Node.js 24 and pnpm 11 for source builds and JavaScript development.
- Composer and local MySQL server/client binaries for the PHP test suites.

Production API connections must use HTTPS. Browser support targets current
evergreen Chrome, Firefox, Safari, and Edge releases.

## Installation

CampaignBridge is under active development and is not documented here as a
WordPress.org install. To install a release package:

1. Obtain a verified CampaignBridge release ZIP.
2. In WordPress admin, open **Plugins > Add New Plugin > Upload Plugin**.
3. Upload and activate the ZIP.
4. Open **CampaignBridge > Settings**.

For source development, clone the repository into `wp-content/plugins/`, install
the locked dependencies, build the assets, and activate the plugin:

```bash
composer install
pnpm install --frozen-lockfile
pnpm build
```

## Architecture

`campaignbridge.php` checks runtime requirements and hands initialization to
`CampaignBridge\Plugin`, the composition root. The intended dependency direction
is:

```text
Delivery -> Workflow -> Domain <- Repository implementations
```

- `Domain` contains provider-neutral email rules and value objects.
- `Repository` contains WordPress persistence implementations.
- `Workflow` coordinates deterministic compilation and the canonical local
  campaign lifecycle used by future REST, Abilities, CLI, and UI adapters.
- Repository implements Domain ports and never imports Workflow; the CI
  boundary guard enforces that direction.
- `Delivery` contains admin screens, REST controllers, blocks, and provider
  adapters.

Provider adapters receive validated credentials only for an operation. Provider
response shapes remain inside adapters, and potentially accepted remote
mutations must not be retried without idempotency and reconciliation rules.

The shared admin form code is an internal API for CampaignBridge screens, not a
general-purpose form framework. Each form directly constructs its security,
validation, data, handling, and rendering collaborators. There is no form
service container, form factory, configuration cache, query optimizer, or asset
optimizer.

See [docs/architecture.md](docs/architecture.md) for the layer and provider
boundaries.

## Repository layout

```text
campaignbridge.php        Plugin bootstrap and runtime guards
includes/
  Admin/                  Admin screens, controllers, assets, and form internals
  Blocks/                 Server-side block registration
  Core/                   Shared storage, encryption, HTTP, and error services
  Domain/Email/           Provider-neutral email and Brand Kit rules
  Post_Types/             Email-template post type
  Providers/              Provider contracts and adapters
  Repository/             WordPress persistence implementations
  REST/                   Editor, preview, Brand Kit, and campaign REST controllers
  Services/Email/         Deterministic compiler and renderers
  Workflow/               Application workflows
src/
  blocks/                 Authored email block definitions
  scripts/                Editor and admin TypeScript
  styles/                 Authored CSS
dist/                     Generated runtime assets; do not edit directly
tests/                    PHP, JavaScript, integration, and browser tests
bin/                      Test, CI, build, and release tooling
docs/                     Architecture and contributor documentation
```

## Development

CampaignBridge uses WordPress Studio for its local site but does not create or
manage that site. From this plugin directory, WP-CLI commands can target the
parent Studio site with:

```bash
studio wp --path=../../.. <command>
```

Common project commands:

```bash
pnpm build          # rebuild blocks and shared runtime assets
pnpm start          # watch blocks and shared assets
pnpm qa:fast        # lint, static analysis, tooling checks, and JS tests
pnpm qa             # complete quality, security, JS, and PHP test gate
pnpm qa:accessibility # PHP and Studio browser accessibility gate
pnpm test           # all native PHPUnit suites
pnpm test:unit
pnpm test:integration
pnpm test:security
pnpm test:e2e       # authenticated browser tests against WordPress Studio
pnpm release:package
pnpm release:verify
```

PHP tests use disposable local fixtures under `.cache/tests/`; they must never
run against the Studio database. Authored assets belong in `src/`. `pnpm build`
cleans and recreates `dist/`, so generated files should not be edited directly.

Read [docs/development.md](docs/development.md) before contributing. New behavior
should include tests at the narrowest useful level, followed by the relevant
quality gate.

## Security

REST and form operations use explicit CampaignBridge capabilities (defined in
`includes/Core/Capabilities.php`): administrative operations require
`campaignbridge_manage`, and email templates require
`campaignbridge_edit_templates` through the template post type's mapped
capabilities. Campaign workflows separately enforce campaign authority and the
mapped `edit_post` capability for the exact template object before capturing
or compiling it. They also use nonces where appropriate, type-aware validation and
sanitization, and output escaping. Provider credentials are encrypted at rest
and must not appear in logs, responses, or provider-facing error messages. See [SECURITY.md](SECURITY.md) and
[docs/threat-model.md](docs/threat-model.md) for the maintained security
contract.

Please report vulnerabilities through the process in [SECURITY.md](SECURITY.md),
not through a public issue.

## Documentation

- [Product roadmap](ROADMAP.md)
- [Developer guide](docs/development.md)
- [Architecture](docs/architecture.md)
- [API documentation](docs/api.md)
- [Email block architecture](docs/email-block-architecture.md)
- [Email block catalog](docs/email-block-catalog.md)
- [Admin interface guide](docs/admin/admin-interface.md)
- [Internal form system](docs/admin/form-system.md)
- [Testing strategy](docs/testing-strategy.md)
- [Build and release contract](docs/build-and-release.md)
- [Changelog](CHANGELOG.md)

## License

CampaignBridge is licensed under GPL-2.0-or-later, as declared in the plugin
header.
