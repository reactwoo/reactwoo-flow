# Changelog

## Unreleased

### Added

### Changed

### Fixed

### Removed

---

## v0.9.2

RG-114: logged-out Cloudflare Turnstile verification and per-IP rate limiting on `[reactwoo_flow_intake]`.

### Added

- Optional Cloudflare Turnstile verification for logged-out visitors when `RWF_TURNSTILE_SITE_KEY` and `RWF_TURNSTILE_SECRET_KEY` (or plugin settings) are configured.
- Per-IP rate limiting (5 submissions per 10 minutes) for logged-out visitors on the public intake form, with automatic bypass for staff users and `REACTWOO_FLOW_BYPASS_BOT_CHECK`.

---

## v0.9.1

RG-113: support intake form improvements (`[reactwoo_flow_intake]`).

### Added

- Optional technical details and attachments are grouped in a collapsible `<details>` panel ("Add technical details & attachments (optional)"). The six core fields remain visible.
- Your Name and Email are prefilled for logged-in users.

### Changed

- The public form shows only customer-facing Products and Request Types. The allowlists are enforced both in the form and on submission for non-staff users. Staff, Flow admin, the API and email creation retain access to all existing options.

---

## v0.9.0

### Added

- Incident queue for maintenance-hub incidents (Connect P3-04). Items with source `system_event` wait for an agent (Claude or Grok).
  - `GET /reactwoo-flow/v1/incidents` lists open incidents, oldest first, with who has claimed each and when its fallback email is due.
  - `POST /reactwoo-flow/v1/incidents/<id>/claim` with `{"agent":"claude"}` claims one. A claim by another agent returns 409. Claiming changes nothing on a website.
  - If an incident is neither claimed nor moved on from Needs Triage within 30 minutes, support@reactwoo.com is emailed once. Only cover time counts (07:00 to 22:00 Africa/Johannesburg, every day); outside it, the email goes at the start of the next cover period.
  - The email carries `Auto-Submitted: auto-generated`, so email intake, which reads that mailbox, skips it.
  - Settings: option and filter `rwf_incident_escalation` (enabled, email, minutes, start, end, timezone).

---

## v0.8.2

### Added

- Settings: a global GitHub webhook secret. Signature checks use it first, then the matching per-product secret. Leaving the field blank keeps the saved secret, and clearing it is a separate tick box. The saved value is not shown again.

---

## v0.8.1

### Fixed

- GitHub API auth failures (401 and 403) now return that status, with the code `rwf_github_unauthorized`, instead of HTTP 500. Network failures return 502 and timeouts return 504. Settings explains when GitHub rejects the saved token.
---

## v0.8.0

Email fallback for support (ReactWoo Connect P2-06).

### Added

- `RWF_Email_Intake`: files a raw support email as a Flow item (source Support Email, category Ask a question). Deduplicated by Message-ID (or a hash of the message when it has none). Out-of-office replies, bounces, list mail and Flow's own address are skipped, so no mail loops.
- Sender and site mapping: the sender is matched to a WordPress user by address; the filter `rwf_email_resolve_sender` lets the Support Portal add the customer's sites. The site is chosen when the customer has one, or when the email names exactly one of their sites.
- Verification: an email request is held until its sender is verified. A known customer gets a confirmation email sent to the address on their account (the link opens a page with a confirm button, so mail scanners that open links do not confirm; 7 days; at most 5 per hour per address). Unknown senders get no email; an operator verifies them with "I have verified the sender" on the item.
- Held items can only move to Needs Triage, Awaiting Information, Closed, Duplicate or Won't Fix (new filter `rwf_status_transition_allowed` in `RWF_CPT::transition_status()`).
- Skipped messages (automatic replies, bounces, mailing lists, Flow's own address) are listed under Settings → Email intake with the last mailbox check, so nothing disappears silently. `List-Unsubscribe` and `X-Auto-Response-Suppress` alone do not mark a message as automated, because many mail services add them to mail a person wrote (found in staging tests).
- Clear notices on the item screen when a transition is refused for an unverified sender, and after an operator verifies one.
- Transports, both off by default: `wp rwf email-ingest` (STDIN or `--file`) for a cPanel pipe, and an IMAP poll every five minutes when the imap extension is present and `RWF_EMAIL_IMAP_MAILBOX`, `RWF_EMAIL_IMAP_USER` and `RWF_EMAIL_IMAP_PASSWORD` are defined in wp-config.php.

---

## v0.7.0

Managed-site support intake (ReactWoo Connect P2-05).

### Added

- `RWF_Intake::create_item( $args )`: a PHP API for trusted server-side callers (the Support Portal on the same site). It validates the request, records the source, customer, subscription, managed site, page URL and allowed environment fields, moves the item to Needs Triage and fires `rwf_item_created`. It does no authentication of its own; callers must already have verified the customer or the signed site request.
- Idempotency: a `dedupe_key` returns the item created first instead of a duplicate. An `add_option` lock stops two simultaneous requests with the same key from both inserting; a lock older than 60 seconds is ignored.
- Support categories (Website change, Report a problem, Improve my website, Ask a question). They are required for the `customer_portal`, `managed_site` and `support_email` sources.
- Sources `customer_portal`, `managed_site`, `system_event`; product `managed_maintenance`.
- **Managed Site Support** field group on the item editor.
- Statuses **In Progress** and **Resolved** for support work. A resolved item can be closed or reopened to Needs Triage.

### Changed

- Created items have no post author, so a customer's session never owns a Flow item.
- The intake notification email is skipped when the admin classes aren't loaded.

---

## v0.6.1

GitHub settings UX — product repo selects and per-repo webhook secrets.

### Added

- Product repository map UI: one GitHub repo select per product, populated from the API after a token is saved.
- `GET /integrations/github/repositories` for Settings (admin).

### Changed

- Removed default GitHub repository setting; repo resolution uses item product mapping only.
- Webhook HMAC verification uses the secret configured for the repository that sent the event (not one global secret).
- Legacy textarea map and global webhook secret migrate into the new product map on load.

### Removed

- Settings fields: default GitHub repository, global webhook secret, manual product map textarea.

---

## v0.6.0

Phase 8 — GitHub webhooks for PR and CI updates.

### Added

- GitHub webhook endpoint `POST /integrations/github/webhook` with `X-Hub-Signature-256` validation.
- Settings: enable webhook + shared secret; webhook callback URL always shown in Settings.
- Product repository map (`rwf_github_product_repos`) so each satellite product syncs against its own GitHub repo with one shared token.
- Auto-update linked items on `pull_request` and `status` events (match by repository + `pr_url` or `github_branch`).
- `github_pr_synced_at` and optional per-item `github_repository` integration meta fields.

### Changed

- GitHub PR sync logic extracted to `apply_pull_payload()` for reuse by webhooks and manual sync.
- Inbox GitHub sync resolves repository from item override, product map, then default fallback.

---

## v0.5.0

Phase 7 — triage delivery hints and Jira epic linking.

### Added

- `jira_epic_key` item field; Jira settings for default epic key and epic link custom field.
- Epic link on Jira issue create (custom field or parent fallback).
- **Apply Triage Suggestions** action (admin + REST) for branch and default epic.
- Automation: auto-apply suggested branch and default epic after triage.

### Changed

- REST item summaries include branch, epic, and triage suggestion fields.

---

## v0.4.0

Phase 6 — delivery visibility and extended automation.

### Added

- Inbox Jira and GitHub CI columns; integration filter (linked Jira, linked PR, no Jira).
- Workflow automation: auto-publish Confluence, auto-send Cursor MCP, auto-sync GitHub after handoff.
- Inbox bulk action: **Sync GitHub PR**.
- REST `GET /items` with status/product/integration filters.
- Dashboard **Ready for Release** stat card.

### Changed

- Shared `RWF_Admin::build_items_query()` and `format_item_summary()` for inbox and REST.

---

## v0.3.1

Phase 5 — integration health, exports, and admin polish.

### Added

- `RWF_Integrations` with configuration summary and remote connectivity tests.
- Integration health panel on Dashboard and Settings; **Test Connections** action.
- REST `GET/POST /integrations/health`.
- QA and UX review Markdown exports from the item editor.
- Inbox bulk action: **Sync Jira Status** for linked items.
- `github_ci_status` meta field populated during GitHub PR sync.

### Changed

- Dashboard overview copy reflects current integrations and agents.

---

## v0.3.0

Phase 4 — QA/UX agents, Jira status sync, and workflow automation.

### Added

- QA and UX review agents with prompts, field groups, REST endpoints, and admin actions.
- Jira issue status sync (`jira_status`, `POST /integrations/jira/sync-status`).
- Workflow automation settings: auto-create Jira after triage, auto-advance after specification.
- `RWF_Automation` hook class; per-item QA/UX agent overrides.

### Changed

- Default QA and UX agent providers set to OpenAI (requires API key like planning agent).

---

## v0.2.0

Phase 3 — external integrations and PHPUnit coverage.

### Added

- Jira integration: create issues from items (`RWF_Integration_Jira`), ADF helper, REST `POST /integrations/jira/create-issue`.
- GitHub integration: sync PR metadata by URL or branch (`RWF_Integration_GitHub`), REST `POST /integrations/github/sync-pull-request`.
- Confluence integration: publish specifications (`RWF_Integration_Confluence`), REST `POST /integrations/confluence/publish-specification`.
- Cursor MCP bridge: send handoff JSON to configured endpoint (`RWF_Integration_Cursor_MCP`), REST `POST /integrations/cursor/send-handoff`.
- Integration meta fields: `jira_url`, `github_pr_state`, `confluence_page_*`, `cursor_handoff_sent_at`.
- Settings: `rwf_github_token`, `rwf_confluence_parent_page_id`.
- PHPUnit suite (`tests/`, `composer.json`, `phpunit.xml.dist`) and `.github/workflows/tests.yml`.
- Admin item actions for each integration when credentials are configured.

### Changed

- Integrations panel and settings sections are active (no longer “future” placeholders).
- `RWF_AI::normalise_analysis()` is public for tests and reuse.

---

## v0.1.3

Post-MVP polish: self-updates and per-item agent overrides.

### Added

- `RWF_Updater` — WordPress plugin updates via `api.reactwoo.com` (free catalog slug `reactwoo-flow`).
- Per-item **Agent Overrides** field group (planning, release, development provider/model).
- Runtime `provider` / `model` JSON body on agent REST endpoints; admin buttons read override fields live.
- Phase documentation: `docs/phases/phase-1.md`, `phase-2.md`, `phase-3.md`.

### Changed

- `PLAN.md` assessment sections refreshed to match v0.1.2+ reality.

---

## v0.1.2

Release agent, Anthropic provider, and intake file uploads.

### Added

- Release agent workflow: `Generate Release Notes` action, `release_notes` field group, Markdown export.
- Prompt template `prompts/generate-release-notes.md`.
- REST endpoint `POST /items/{id}/generate-release-notes`.
- Anthropic Claude provider adapter (`RWF_Provider_Anthropic`) with API key setting.
- Public intake file uploads for screenshots (up to 5) and log files (up to 3) via `RWF_Uploads`.
- `AGENTS.md` and `.cursor/rules/reactwoo-flow.mdc` for Cursor agent workflow.

### Changed

- Item context export includes `release_notes` section.
- Intake form uses `multipart/form-data` and accepts uploads alongside URL fields.

---

## v0.1.1

MVP hardening: capabilities, provider adapters, and workflow polish.

### Added

- `release_task` item type (ten operational types now complete).
- Custom capabilities (`manage_rwf`, `edit_rwf_items`, etc.) granted to administrators on activation.
- Provider adapter layer: `RWF_Provider_Interface`, `RWF_Provider_OpenAI`, `RWF_Provider_Cursor_MCP`.
- Capability auto-upgrade on plugin version change (no re-activation required).
- Multi-select media library picker for screenshot attachments.

### Changed

- `rwf_item` CPT uses `capability_type` `rwf_item` instead of generic `post` caps.
- Admin menu, REST permissions, and meta auth use Flow-specific capabilities.
- `RWF_Agent::execute()` delegates to registered provider adapters.
- Successful triage auto-advances items from `new` or `needs_triage` to `confirmed`.
- Admin agent buttons surface REST error messages from the provider.

### Fixed

- Broken admin menu registration from prior edit (restored icon and submenu structure).

---

## v0.1.0

Initial plugin structure.

### Added

- WordPress plugin bootstrap (`reactwoo-flow/reactwoo-flow.php`, v0.1.0).
- Singleton orchestrator (`RWF_Plugin`) wiring CPT, settings, admin, REST, and intake.
- Custom post type `rwf_item` with extensive post meta schema (request, environment, attachments, agent execution, AI analysis, specification, future integrations).
- Ten product taxonomy options and nine item types (idea through research spike).
- Fourteen workflow statuses with controlled transition map and status history (JSON, capped at 100 entries).
- Admin dashboard with operational stats (new, needs triage, in development, ready for QA, released this month, open total, AI analysed, awaiting information).
- Inbox list with search and product/type/status filters, bulk actions (run triage, change status, archive).
- Item detail screen with grouped fields, workflow transitions, agent actions, and export buttons.
- Settings page for per-agent provider/model defaults, OpenAI API key, Cursor MCP endpoint placeholder, intake notification email, and Jira/Confluence/GitHub metadata placeholders.
- Model-agnostic agent orchestrator (`RWF_Agent`) with planning, development, QA, UX, and release agent types.
- OpenAI chat-completions execution for planning agents (triage and specification).
- Cursor development handoff preparation (context package only; no MCP execution).
- AI triage with structured JSON output normalisation and persistence to item meta.
- Markdown specification generation, editable storage, and export.
- Agent run history (JSON, capped at 50 runs per item) with export.
- Structured item context builder for future Cursor MCP consumption.
- REST API namespace `reactwoo-flow/v1`:
  - `GET /items/{id}/context`
  - `POST /items/{id}/analyse`
  - `POST /items/{id}/generate-specification`
  - `POST /items/{id}/prepare-development-handoff`
- Frontend intake shortcode `[reactwoo_flow_intake]` with honeypot spam protection and optional email notification.
- Prompt templates: `analyse-item.md`, `generate-spec.md`, `cursor-development-handoff.md`.
- Admin and frontend CSS/JS assets.
