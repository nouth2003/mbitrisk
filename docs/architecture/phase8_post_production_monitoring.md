# MBITRisk — Phase 8: Post-Production Security Monitoring & Reassessment

**Status:** Implemented (see `docs/phases/PHASE_8_IMPLEMENTATION_REPORT.md`).

---

## Architecture

```
Project → Go-Live (Security Gate passed: active → completed)
   ↓
Post-Production Monitoring (project-scoped, one per project)
   ↓
Periodic Review Due  OR  Material Change Detected (triggers)
   ↓
Reassessment Request (state machine)
   ↓
Canonical Risk / Control / CE / Compliance / Finding / Reconciliation
   ↓
Security Gate Re-evaluation when required (canonical reopen — never auto-approve)
   ↓
Monitoring resumes
```

Phase 8 is an operational orchestration and reassessment layer. It is NOT a Risk engine, CE engine, Compliance engine, Finding engine, or Security Gate engine. It never creates parallel domains.

## Monitoring model

- `security_monitoring` — one per project (UNIQUE project_id). Status: `active → review_due / reassessment_required / under_review / suspended`. Stores the last deterministic posture fingerprint and the next review due date.
- `security_posture_snapshots` — immutable posture snapshots (references/aggregates/fingerprints only; never duplicate mutable domain records). Latest = authoritative posture; history preserved.
- `security_reassessment_requests` — the work item (one active per monitoring enforced server-side).
- `security_reassessment_triggers` — detection log, idempotent per material fingerprint (UNIQUE).

## Periodic review

`security_monitoring_policies.config.review_interval_days` (per classification; default low=365, medium=180, high=90, critical=60). `security_monitoring_detect_due_reviews()` flags due monitorings (`review_due`) and creates a `periodic_review` reassessment (idempotent, SQL-side, no full load).

## Trigger model (material change)

`security_monitoring_triggers` — configurable per policy: `trigger_type, source_domain, source_event, severity, enabled, requires_reassessment, requires_gate, configuration`. Default policy enables 10 objectively material signals (aligned with Phase 7 gate criteria):

| Trigger | Source | requires_gate (default) |
|---|---|---|
| classification_change | project | yes |
| profile_change | project | no |
| exposure_change | project | no |
| new_critical_finding | finding | yes |
| risk_change | risk | yes |
| compliance_failure | compliance | yes |
| reconciliation_change | reconciliation | no |
| exception_expiry | exception | no |
| gate_stale | security_gate | yes |
| security_incident | incident (manual; no incident module exists) | yes |

## Reassessment lifecycle

```
required → assigned → in_progress → submitted → under_review → completed
(any active state → cancelled, reason required)
```

- **Evidence required:** the assignee must capture a posture evidence snapshot (`evidence_snapshot_id`) before submit/complete — no silent completion.
- **Duplicate prevention:** one active request per monitoring; duplicate trigger suppression by `(monitoring_id, trigger_type, trigger_source, trigger_source_id, trigger_fingerprint)`.
- **History preservation:** completed/cancelled requests and snapshots are never overwritten.

## Gate re-entry

When a completed reassessment's trigger `requires_gate`, Phase 8 **invokes the canonical Phase 7** `security_gate_reopen` (terminal → `not_ready`) so the standard gate workflow resumes (evaluate → submit → start → approve). Phase 8 never approves a gate and never writes gate decisions.

## RBAC

`project.monitoring.view/manage/reassess/review/configure` (Project Security group; RISK_MANAGER all 5, AUDITOR view). Unified RBAC + project scope + state + SoD on every operation. No `permission_to_user` / `$_SESSION['admin']` / `check_permission()` authority.

## Scope

Project-scoped via `project_scope_sql_filter` (SQL-side) + `project_in_user_scope` (object-level defense-in-depth). Cross-project denied (tested).

## SoD

- Assignee ≠ project owner / business owner.
- Reviewer ≠ assignee and ≠ project owner / business owner.

## Audit

Canonical `audit_log`, object id offset **+7000**, log_type `security_monitoring`. Events: monitoring_started/suspended/resumed, review_due, reassessment_triggered/created/assigned/started/evidence_captured/submitted/reviewed/completed/cancelled, gate_reassessment_requested.

## Stale / fingerprint handling

`security_monitoring_posture_fingerprint` delegates to the canonical Phase 7 material-change fingerprint (classification, assessment, profiles, risks, CE, findings, reconciliations, compliance, exceptions). The baseline snapshot advances whenever the fingerprint changes; a later reversion/reopen is detected against the last-known state.

## Boundaries

Phase 8 NEVER writes `risk_scoring`, `risk_control_effectiveness`, `framework_control_test_results`, `project_findings`, `finding_risk_reconciliations`, or `security_gate` decisions, and NEVER calls `compute_ce_pipeline()`. Verified by tests W–Z and static scans.

## Performance

- Due-review query: SQL-side (`next_review_due <= CURDATE()` on an indexed column) — no full load.
- Posture build/detection: indexed project-scoped queries with SQL aggregation.
- Full Phase 8 suite (~108 assertions) completes in seconds.

## Limitations

- No Incident module exists in this repository; `security_incident` is a configurable manual-detection trigger (documented gap; safe extension point).
- Review Cycle Management (`risk_review_cycles`) is center/year-scoped with no project_id/due-date/recurrence; it was left intact (not redesigned). Phase 8 is project-scoped.
- Review intervals, trigger enablement, and `requires_gate` are CONFIGURABLE business policy seeded with documented defaults — no silent policy choice.