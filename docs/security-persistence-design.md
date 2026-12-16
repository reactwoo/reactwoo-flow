# Security finding persistence — implementation gate

PR #8; upstream API #48 and MainWP #65/#68. Draft, no migration activated.

## Storage
Use dedicated prefixed InnoDB tables, not post meta as a uniqueness mechanism. Checkpoint: canonical dedupe key primary key, trusted portal namespace and site ID, last observation milliseconds, validity, evidence state, review flag, linked item ID (nullable), revision. History: unique (dedupe key, observation milliseconds), redacted decision and source revision; reject conflicting payloads at the same timestamp rather than overwriting. Outbox: unique (dedupe key, revision, action), pending/claimed/completed state, bounded attempts and lease token. Never store raw logs or credentials.

## Transaction
Authenticate and resolve ownership before entry. Begin transaction; insert placeholder checkpoint if absent using unique key; lock row FOR UPDATE; reload watermark and project action using existing pure mapper. Reject stale or conflicting observations. Insert history, advance checkpoint and enqueue action in the same transaction; rollback on any failure. No WordPress hooks, network, notifications or post creation inside this transaction. Fail closed if transactional storage is unavailable.

## Delivery
Claim pending action using conditional update and unique lease token; reload checkpoint before execution. Superseded actions must be reconciled against current risk, not blindly applied. Reuse RWF_Intake::create_item with canonical key and notify=false; verify returned item belongs to the expected portal/site before linking. Existing intake stale-lock takeover uses update_option without compare-and-swap: do not rely on it alone for concurrent recovery. Require a serialized worker or fenced ownership and crash-recovery tests before enabling. A crash between post creation and metadata persistence requires reconciliation; never claim exactly-once WordPress side effects. Notifications are a separate idempotent delivery concern. Verification does not close operational work automatically.

## Acceptance tests
Concurrent first observations, replay, same timestamp conflicting evidence, older pass after newer unknown, transaction rollback at each write, worker crash before/after item creation, expired lease, cross-portal/site access, stale action supersession, recurrence, missing linked item, migration and uninstall retention. Real database concurrency QA is required in isolated staging; mocked PHPUnit tests alone cannot establish atomicity.

## QA feedback from MainWP #65
Preserve score source age independently of scan time; unscored and stale scores remain visible. Critical severity must not be silently downgraded to high. Incident titles should identify affected component without exposing sensitive details. Legacy incident key migration requires explicit mapping to prevent duplicate work. PR #65 live feed checks remain blocked; no runtime wiring until sign-off.

## Transaction implementation (draft)
The unregistered `RWF_Security_Persistence` class accepts a dedicated non-persistent MySQL PDO connection with exception mode and native prepares. It checks the schema on that connection, refuses an existing transaction, and never connects to a database itself. The caller must authorize the portal/site, supply the expected upstream observation watermark, trusted clock and ownership-verified linked item snapshot. A changed watermark means reload and re-project; a changed item link means reload and reconcile. Equal timestamps with identical evidence are replays; different evidence is a conflict. Expired projections are rejected before storage. History and checkpoint are updated atomically with the pending action (pure checkpoint actions do not need a delivery row). A database failure invalidates the store; an ambiguous commit acknowledgement must be resolved by reconnecting and replaying the identical evidence. No post, task, notification or commercial side effects occur.

Dedicated CI integration tests use disposable MySQL/MariaDB databases, test replay/conflict, site isolation, cross-session watermark changes, linked item snapshots, and rollback injections at every write. They do not yet prove simultaneous observation contention, server disconnect/ambiguous commit, or worker crash recovery. Those remain release gates. No live database migration or worker is enabled.
