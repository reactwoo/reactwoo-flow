# Security finding workflow
Tracking: #7. Flow remains internal operations, not the customer portal.
## P0
Audit RWF_CPT, RWF_Intake::create_item, RWF_REST permissions, statuses, agent providers and dedupe implementation. Maintenance already files incidents via the trusted intake. Extend that path instead of exposing a public endpoint or adding a second CPT.
## P1
Accept validated, redacted findings through server-side integration. Canonical finding ID is scoped to managed site; timestamps and source evidence required. Implement atomic upsert with unique key and retry/outbox semantics, ownership from trusted portal mapping. Repeat observations update history; recurrence reopens. Store no exploit payload, credentials or raw logs.
## P2
Use provider-neutral AI for draft remediation plans, estimates and acceptance criteria (action, dependencies, risks, rollback and regression). Customer portal determines entitlements and quotes using existing offer/approval/purchase mechanisms. Store references, never card data. Covered patch work bypasses quote; extra work requires explicit approval; AI cannot set prices, approve or execute changes.
## P3
Map security states to existing item workflow, including awaiting verification, risk accepted (expiry, reason, actor), false positive (evidence), and verified resolved. Fresh verification tied to the same finding is necessary; missing/stale/unknown evidence cannot close. Authorised manual verification is a distinct audited path. Critical findings escalate; avoid duplicate notifications. Customer sees plain-language risk, action, cost and status through portal only.
## Foundation
Pure finding deduplication identity helper and tests; no REST, persistence, or execution enabled. Site ID and finding ID inputs must be validated from authenticated sources at the integration boundary; hash alone is not authorization or atomic dedupe. Test replay/concurrency, cross-site isolation, recurrence, quote approval and verification before enabling integration. No release/tag.
