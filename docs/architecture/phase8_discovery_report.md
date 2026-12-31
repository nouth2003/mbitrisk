# MBITRisk — Phase 8A: Post-Production Monitoring Discovery Report

**Date:** 2026-10-01
**Status:** Discovery complete. Implementation follows.

---

## A. Existing project lifecycle

- `projects.lifecycle_stage` ENUM('draft','active','completed','closed') DEFAULT 'draft' (Phase 1, migration 126). `projects.status` (1..4) is legacy and NOT a lifecycle.
- Go-Live is represented by the **Security Gate controlled milestone**: `security_gate_approve`/`override` transactionally move `active → completed` (`SECURITY_GATE_MILESTONE`, `includes/security_gate.php:65`). `planned_go_live` (DATE) is the planned date field.
- No `blocked`/`suspended` project lifecycle state exists. Phase 8 preserves `draft/active/completed/closed` and does NOT redesign or move lifecycle; a trigger results in `monitoring.status = reassessment_required`, never a lifecycle suspension.

## B. Existing Review Cycle architecture

- `risk_review_cycles` + `review_cycle_risks` + `review_cycle_risk_approvals` + `risk_review_snapshots` + `risk_review_cycle_logs` (`includes/review_cycles.php`, 2779 lines).
- **Scoped to Center + Year, NOT project.** No `project_id`, no `due_date`, no `next_review_date`, no recurrence/frequency, no reopen (Approved is terminal/locked; admin override deletes snapshots). It is a risk/center review workflow, not a project-scoped recurring review.
- **Conclusion:** reusing `risk_review_cycles` for project-scoped periodic security review would require redesigning that module (Phase 8 stop-condition #1). Phase 8 therefore leaves Review Cycle Management intact and implements a minimal **project-scoped** monitoring/reassessment domain following the same architectural pattern (explicit state machine, immutable snapshots, canonical audit). The RBAC access-review cycles (`rbac_access_review_cycles.due_date`) and `mgmt_reviews.next_review`/`document_exceptions.next_review_date` confirm the repository's due-date conventions.

## C. Existing change/event sources

- No event bus. `event_log.php` writes to error_log (observability only).
- Canonical change/audit sources: namespaced `audit_log` (object-id offsets +2000 projects, +3000 findings, +4000 compliance assignments, +5000 reconciliations, +6000 security gates); `risk_versions` (immutable per-risk versions); `risk_reassessments`; `risk_treatment_audit_log`; `vrm_risk_item_changes` (field-level history).
- The single existing **material-change detector** is `security_gate_evaluation_fingerprint($project_id, $policy_id)` (`includes/security_gate.php:317`) — a deterministic sha256 over classification, assessments, profiles, risks, CE (`risk_control_effectiveness`), findings, reconciliations, compliance assignments, and referenced exceptions. Phase 8 reuses this fingerprint as the canonical posture-change signal.

## D. Existing post-production data

- None. `security_monitor.php` is app-level runtime monitoring (brute force/API abuse), not domain state. Phase 7 explicitly deferred post-production monitoring. Phase 8 introduces the minimum project-scoped monitoring domain.

## E. Existing Security Gate behavior

- Gate decision history is immutable: `security_gate_evaluations` (append-only, fingerprint-keyed, full criteria JSON) + `security_gate_audit` (log_type `security_gate`, offset +6000). A terminal decision (`passed`/`passed_with_conditions`/`blocked`) whose fingerprint drifts is flagged `stale` (`security_gate_derived_status`).
- After `passed`/`override` the gate transitions the project `active → completed` transactionally. The gate itself remains terminal; an authorized `security_gate_reopen` resets it to `not_ready` for re-evaluation (the Phase 8 gate-re-entry path).

## F. Existing RBAC

- Unified RBAC: `rbac_can($uid,$perm)`, `rbac_authorize($uid,$perm,$resource,$json)` (terminating), `rbac_can_access_scope`, `api_rbac_user_id`, `api_rbac_require`. Project scope helpers: `project_scope_sql_filter`, `project_in_user_scope`.
- Permissions convention: dotted `project.<entity>.<action>`, category RISK, group "Project Security", role grants RISK_MANAGER all / AUDITOR view. Orders 3065+ are free. Phase 8 adds `project.monitoring.*`.

## G. Existing audit

- Canonical `audit_log` via `write_log(<offset_id>, $uid, $message, $log_type)`; read via `get_audit_trail(<offset_id>, $days, <log_type>)`. **No +7000 offset exists.** Phase 8 claims +7000 with log_type `security_monitoring`.

---

## Decision gate

- Project lifecycle redesign? **No** — preserved.
- Review Cycle redesign? **No** — left intact; Phase 8 is project-scoped (documented gap: review cycles are center/year-scoped).
- Risk/CE/Compliance/Finding/Reconciliation/Gate redesign? **No** — all canonical domains untouched; Phase 8 reads them and invokes canonical services (gate reopen for re-entry) only.
- RBAC redesign? **No** — new `project.monitoring.*` keys follow the existing pattern.
- Incident domain: **absent** (no extras, no tables). Phase 8 does NOT build an incident module; it documents the gap and provides a configurable `security_incident` trigger type with a manual detection entry point.
- Policy gaps (review interval, which triggers require reassessment/gate, material-change definition): **repository provides no explicit policy** → implement a **configurable policy model** (`security_monitoring_policies` + `security_monitoring_triggers`) with documented defaults derived from existing canonical semantics; every decision is configurable and audited, never silently hard-coded.

## Technical capability vs business policy

- **Technical capability (Phase 8 implements):** project-scoped monitoring status, periodic due detection, trigger detection engine, reassessment state machine, posture snapshots (references/aggregates/fingerprints), gate re-entry invocation, RBAC/scope/SoD/audit/concurrency/idempotency.
- **Business policy (configurable, seeded defaults documented):** review intervals per classification; enabled triggers; `requires_reassessment`; `requires_gate`. Seeded defaults align with Phase 7's documented default gate policy (block high/critical findings and out-of-threshold risks) and are changeable via `security_monitoring_policies`/`_triggers`.