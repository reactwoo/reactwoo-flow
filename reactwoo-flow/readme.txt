=== ReactWoo Flow ===
Contributors: reactwoo
Requires at least: 6.2
Tested up to: 6.8
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Stable tag: 0.8.3

Internal ReactWoo operations platform for intake, triage, and agent orchestration.

== Description ==

ReactWoo Flow manages product ideas, support tickets, bug reports, and release tasks for the ReactWoo ecosystem. It provides AI triage, specifications, release notes, and Cursor development handoff preparation.

== Installation ==

1. Upload the `reactwoo-flow` folder to `wp-content/plugins/`.
2. Activate **ReactWoo Flow** from the WordPress admin.
3. Configure agent providers under **ReactWoo Flow → Settings**.

== Changelog ==

= 0.8.3 =
* Added: Contact Support categories (Backups, Security, Performance, Bugs, Content, Site down / urgent, Other) alongside the original four.
* Added: intake items store reply-to, from name, site admin email, maintenance plan and site name, and show them on the item screen.
* Changed: the intake notification From name is the site name and the mailbox is ReactWoo's own address. Reply-To is the request's reply-to when that address is valid.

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
