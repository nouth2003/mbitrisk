# MBITRisk — Phase 8 Readiness Audit

**Date:** 2026-10-01
**Scope:** Read-only post-implementation audit of Phase 8 (Post-Production Security Monitoring & Reassessment). No implementation.

---

## 1. Domain verification

- `security_monitoring_policies` (DEFAULT, configurable intervals), `security_monitoring_triggers` (10 material-change signals), `security_monitoring` (one per project, UNIQUE), `security_posture_snapshots` (immutable aggregates/fingerprints), `security_reassessment_requests` (lifecycle + `evidence_snapshot_id`), `security_reassessment_triggers` (idempotent UNIQUE). **PASS**
- FKs: monitoring→projects CASCADE + →policies; snapshots→monitoring CASCADE; requests→monitoring CASCADE; triggers→monitoring CASCADE + →requests SET NULL. Indexes on status/due_at/project/monitoring/fingerprint. **PASS**

## 2. Permissions

- `project.monitoring.view/manage/reassess/review/configure` in Project Security group; RISK_MANAGER all 5, AUDITOR view. No legacy permission authority. **PASS**

## 3. Boundary verification (read-only)

- Phase 8 code contains **0** writes to `risk_scoring`, `risk_control_effectiveness`, `framework_control_test_results`, `project_findings`, or `finding_risk_reconciliations`; `compute_ce_pipeline()` appears only in a docblock. Only canonical invocation: `security_gate_reopen` for gate re-entry (never approve). Tests W–Z confirm counts/hashes unchanged. **PASS**

## 4. Reassessment lifecycle

- `required → assigned → in_progress → submitted → under_review → completed` (+ cancelled), evidence-before-completion, one active per monitoring, history preserved, guarded transitions. **PASS**

## 5. SoD / Scope

- Assignee ≠ project owner; reviewer ≠ assignee/owner. Project-scoped (SQL filter + object check); cross-project denied. **PASS**

## 6. Periodic + triggered

- Due-review detection idempotent (no duplicate periodic requests). Material-change triggers idempotent per fingerprint; reopen distinguished from new (previous-status fingerprint). **PASS**

## 7. Gate re-entry

- Completed reassessment with `requires_gate` reopens the canonical gate (terminal → not_ready); never auto-approved; lifecycle unchanged. **PASS**

## 8. Audit

- Canonical `audit_log`, offset +7000, log_type `security_monitoring`. **PASS**

## 9. Migration safety

- `133_security_monitoring.sql` additive; re-run idempotent; schema/FKs/UNIQUEs verified. **PASS**

## 10. Test cleanup safety

- Exact-ID cleanup (FK CASCADE for Phase 8 tables); no LIKE/REGEXP/TRUNCATE. Two consecutive runs restore baseline (users=33, risks=598, projects=0, findings=0, audits=2, results=0, assignments=0, reconciliations=0, gates=0, monitoring=0, snapshots=0, requests=0, triggers=0, files=4). **PASS**

## 11. Regression

- Phase 1–7, hardening, CE, and Phase 8 suites all PASS. **PASS**

## 12. Phase 9 readiness

- Phase 9 (portfolio/security reporting) not implemented (out of scope); Phase 8 leaves clean auditable state. **PASS**

## 13. Blockers

None.