=== ReactWoo Flow ===
Contributors: reactwoo
Requires at least: 6.2
Tested up to: 6.8
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Stable tag: 0.9.2

Internal ReactWoo operations platform for intake, triage, and agent orchestration.

== Description ==

ReactWoo Flow manages product ideas, support tickets, bug reports, and release tasks for the ReactWoo ecosystem. It provides AI triage, specifications, release notes, and Cursor development handoff preparation.

== Installation ==

1. Upload the `reactwoo-flow` folder to `wp-content/plugins/`.
2. Activate **ReactWoo Flow** from the WordPress admin.
3. Configure agent providers under **ReactWoo Flow → Settings**.

== Changelog ==

= 0.9.2 =
* Added (RG-114): optional Cloudflare Turnstile verification and per-IP rate limiting (5 submissions per 10 minutes) for logged-out visitors on the public [reactwoo_flow_intake] form. Staff users and REACTWOO_FLOW_BYPASS_BOT_CHECK remain exempt.

= 0.9.1 =
* Changed (RG-113): the public [reactwoo_flow_intake] form shows only customer-facing Products and Request Types, enforced on submission for non-staff users. Internal options remain available to staff.
* Added (RG-113): optional technical details and attachments are grouped in a collapsible panel in [reactwoo_flow_intake].
* Added (RG-113): [reactwoo_flow_intake] prefills Your Name and Email for logged-in users.

= 0.9.0 =
* Added: incident queue for maintenance-hub incidents (Connect P3-04). Agents list open incidents (GET /reactwoo-flow/v1/incidents) and claim them (POST /incidents/<id>/claim). If an incident is neither claimed nor moved on from Needs Triage within 30 minutes of cover time (07:00-22:00 Africa/Johannesburg), support@reactwoo.com is emailed once. The email is marked Auto-Submitted, so email intake skips it.

= 0.8.2 =
* Added: a global GitHub webhook secret in Settings. Signature checks use it first, then the matching per-product secret. A blank save keeps the saved secret, and clearing it is a separate tick box. The saved value is never shown in the page.

= 0.8.1 =
* Fixed: GitHub API authentication failures (401 and 403) now return that status instead of HTTP 500. Network failures return 502 and timeouts return 504. Settings explains when GitHub rejects the saved token.

= 0.8.0 =
* Email fallback for support (ReactWoo Connect P2-06): support emails become Flow items that are held until the sender is verified, by the account holder confirming a link or by an operator. Off until a transport is set up (WP-CLI pipe or IMAP).

= 0.7.0 =
* Managed-site support intake: RWF_Intake::create_item() PHP API for the Support Portal, support categories, In Progress and Resolved statuses.

= 0.3.0 =
* QA and UX review agents, Jira status sync, workflow automation settings.

= 0.2.0 =
* Jira, GitHub, Confluence, and Cursor MCP integrations with REST endpoints and admin actions.
* PHPUnit test suite and GitHub Actions test workflow.

= 0.1.3 =
* WordPress self-updater via api.reactwoo.com.
* Per-item agent provider/model overrides for planning, release, and development runs.

= 0.1.2 =
* Release agent, Anthropic provider, intake file uploads, agent documentation.

= 0.1.1 =
* Custom capabilities, provider adapters, release_task type, triage auto-transition.

= 0.1.0 =
* Initial plugin structure and MVP admin workflow.
