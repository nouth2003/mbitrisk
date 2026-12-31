# MBITRisk — Phase 6 Readiness Audit

**Date:** 2026-10-01
**Scope:** Read-only post-implementation audit of Phase 5 (Compliance Integration) and readiness for Phase 6 (Risk/CE Reconciliation). No implementation.

---

## 1. Phase 5 verification summary

Independently verified from runtime schema, code, and tests (not merely the completion report).

## 2. Database verification

- `compliance_assignments`: `project_id NOT NULL`, `assessment_id NULL`, `test_id NOT NULL`, `assignee_id NOT NULL`, `reviewer_id NOT NULL`, `status ENUM('assigned','in_progress','submitted','under_review','finalized')`, timestamps. FK `project_id → projects.value` (CASCADE), `assessment_id → project_security_assessments.id` (SET NULL). Indexes on project/assessment/test/assignee/reviewer/status. **PASS**
- `framework_control_test_audits.assignment_id` nullable + indexed. **PASS**
- `framework_control_test_results` UNIQUE `uq_audit_result(test_audit_id)`; duplicate groups = 0. **PASS**
- Integrity: orphan project/assessment/test/assignee/reviewer/execution/result = 0; assessment↔project mismatch = 0. **PASS**

## 3–5. Assignment / Execution / Result verification

- Assignment binds Project+Assessment+Test+Assignee+Reviewer; `assessment.project_id == assignment.project_id` enforced (0 mismatches). **PASS**
- Execution (`framework_control_test_audits`) resolves `Execution → Assignment → Project/Assessment`; legacy `assignment_id IS NULL` audits remain valid (2 in baseline). **PASS**
- Single authoritative result per execution (UNIQUE). **PASS**

## 6. SoD verification

- `reviewer != assignee` enforced at create/update (server-side) and re-verified at finalize. Executor actions gated on `assignee_id == uid`; reviewer actions gated on `reviewer_id == uid`. Executor cannot self-finalize even with `compliance.finalize` (tested). **PASS**

## 7. Finalization verification

- Finalization is explicit, server-side, RBAC-protected (`compliance.finalize`), named-role-protected (reviewer), state-protected (`under_review`), audited. **PASS**

## 8. Finding verification

- FAIL+FINALIZED → exactly one `project_findings` row (`source_type='compliance'`, `source_id=result_id`); PASS → none. Idempotent via `source_type+source_id` pre-check and Phase 4 create dedup. **PASS**

## 9. Evidence verification

- `compliance_files` remains the repository; SEC-2 object authorization enforced (cross-team denial tested). **PASS**

## 10. RBAC verification

- `compliance.view/assign/execute/review/finalize` exist with role grants (RISK_MANAGER all, AUDITOR view, TEAM_LEAD view+execute). Project scope via `project_scope_sql_filter` + `rbac_authorize`. No `permission_to_user`/`$_SESSION['admin']`/`check_permission()` authority. **PASS**

## 11–12. Project/Assessment isolation & legacy

- Tested: team-41 user cannot see projA assignment; assessment filter excludes other assessments. Legacy audits/initiate unaffected. **PASS**

## 13–14. Risk / CE boundary

- `includes/compliance.php`: 0 references to `risk_scoring`/`risk_control_effectiveness`; only explicit `close_risk` (risk status, not score). `compliance_assignment.php`: `compute_ce_pipeline` appears only in a docblock (no call). Risk scores and RCE row counts verified unchanged after finalization (test). **PASS**

## 15. Audit trail

- Canonical `audit_log`; assignment events use `+4000` offset, log_type `compliance_assignment`. No parallel audit subsystem. **PASS**

## 16. Migration safety

- `130_compliance_integration.sql`: no DELETE/TRUNCATE/DROP; idempotent (re-run verified); non-destructive. **PASS**

## 17. Test cleanup safety

- Phase 5 test uses exact primary keys; no LIKE/REGEXP/TRUNCATE (grep-verified). Two consecutive runs restore baseline. **PASS**

## 18. Performance

- Assignment list uses SQL-side scope filter + indexed columns; no PHP-side full load; no N+1 in the Phase 5 service. **PASS**

## 19. Hidden bypass analysis — **RESOLVED (Phase 5 hardening)**

- The legacy `compliance/testing.php` submit path (`submit_test_result` → `save_test_result`) and legacy `reopen_test_audit`/`delete_test_audit` could previously mutate a FINALIZED Assignment's execution with no assignment-status check.
- **Fixed** by `compliance_execution_mutation_allowed()` (`includes/compliance.php`), applied at the top of `save_test_result`, `submit_test_result`, `reopen_test_audit`, `delete_test_audit`, with API handlers returning 400 on denial. Verified by `tests/phase5_legacy_mutation_hardening_test.php` (Tests A–L). See `docs/architecture/phase5_legacy_mutation_hardening.md`.
- The only supported reopen path is the Phase 5 Assignment reopen workflow. Legacy `assignment_id IS NULL` executions remain unaffected. **PASS**

## 20. Phase 1–5 regression

Phase 1/2/3/4, hardening, readiness, Phase 5, Phase 5 hardening, and CE suites all PASS; baseline preserved (users=33, risks=598, projects=0, findings=0, audits=2, results=0, assignments=0, files=4).

## 21. Phase 6 dependencies

See `docs/architecture/phase6_risk_ce_reconciliation_discovery.md`.

## 22. Known findings

| ID | Severity | Component | Evidence | Blocking |
|---|---|---|---|---|
| — | — | — | (previous A-1 resolved by Phase 5 hardening; no blocking findings remain) | NO |

## 23. Phase 6 blockers

None. The single Phase 6 blocker (legacy finalized-execution mutation bypass) is fixed and verified.

## 24. Recommendation

Phase 6 may proceed on the clean boundary: `Compliance Result/Finding → Reconciliation → Security/Risk Review → canonical Risk engine → compute_ce_pipeline()`.

---

## 25. Phase 6 implementation status (updated)

Phase 6 is **implemented** (see `docs/architecture/phase6_risk_ce_reconciliation.md` and `docs/phases/PHASE_6_IMPLEMENTATION_REPORT.md`):
- `finding_risk_reconciliations` domain + state machine (`reconciliation_required → in_review → accepted_no_change | risk_change_required → applied`), `UNIQUE(finding_id, risk_id)` idempotency, FKs.
- `project.reconciliation.view/review/apply` permissions (RISK_MANAGER/AUDITOR grants).
- APIs under `/api/v2/reconciliations` (list/create/get/start/decision/apply) with RBAC + project scope + named-role + SoD.
- Reconciliation code never writes `risk_scoring`/`risk_control_effectiveness` and never calls `compute_ce_pipeline()`; Risk changes + CE recomputation are the canonical Risk module's responsibility.
- Phase 6 test suite (Groups A-T) passes; full Phase 1-5 + hardening + CE regression passes; baseline restored.
- Phase 7 gate: **READY WITH FINDINGS** (non-blocking limitations documented).