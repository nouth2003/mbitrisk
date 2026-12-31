# MBITRisk — Phase 5: Compliance Integration — Implementation

**Date:** 2026-10-01
**Scope:** Project/Assessment → Compliance Assignment → Execution → Result → Review/SoD → Finalize → Canonical Finding.

---

## 1. Architecture (implemented)

```
framework_control_tests (reusable definition — unchanged, no project_id)
        │
        ▼
compliance_assignments (NEW)  project_id + assessment_id? + test_id + assignee_id + reviewer_id
        │
        ▼
framework_control_test_audits (execution; nullable assignment_id; legacy audits keep NULL)
        │
        ▼
framework_control_test_results (result; UNIQUE test_audit_id)
        │
        ▼
REVIEW (reviewer, SoD) → FINALIZE
        │
   ┌────┴────┐
 PASS      FAIL ──▶ project_findings (source_type='compliance', source_id=result_id)
```

- `framework_control_tests` remain reusable definitions (no project/assessment columns).
- Project/Assessment context resolves `Execution → Assignment → Project/Assessment`.
- Legacy executions (`assignment_id IS NULL`) remain valid.
- **No Risk / OCE / CE mutation.** `compute_ce_pipeline()` is never called from Compliance code.

## 2. Domain/service — `includes/compliance_assignment.php`

- `compliance_assignments` lifecycle: `assigned → in_progress → submitted → under_review → finalized` (with `in_progress` return on review rejection and `reopen` from finalized).
- Server-side SoD: `reviewer != assignee` enforced at create/update; executor actions restricted to `assignee_id == uid`; reviewer actions restricted to `reviewer_id == uid`. An executor can never self-finalize even with `compliance.finalize`.
- `compliance_assignment_start` creates the execution via the canonical `initiate_test_audit` (extended with optional `assignment_id`), sets the audit tester to the assignee, and is idempotent (reuses the active execution).
- `compliance_assignment_submit` reuses `save_test_result` (result + audit status) and `upload_compliance_files` (evidence); IN_PROGRESS→SUBMITTED.
- `compliance_assignment_review` (start/reject), `compliance_assignment_finalize`, `compliance_assignment_reopen`.
- `compliance_finding_from_result` creates exactly one canonical Finding for FAIL+FINALIZED (idempotent by `source_type='compliance' + source_id=result_id`).

## 3. Result hardening

- `framework_control_test_results` now has `UNIQUE(test_audit_id)` → one authoritative result per execution (pre-checked: 0 duplicate rows existed).
- Fixed a latent defect: `initiate_test_audit` blank-result insert now supplies all NOT-NULL result columns (previously would fail against the current schema).

## 4. Evidence

- Reuses `compliance_files` (`ref_type='test_audit'`) and the Phase 4 SEC-2 object-level authorization (`compliance_file_object_authorized`). No new evidence store.

## 5. Finding integration

- On `FAIL + finalized`, `project_findings` row created with `source_type='compliance'`, `source_id=result_id`, project_id, assessment_id, control_id (from the audit's `framework_control_id`), optional risk_id (existing manual link), title = test name, owner = finalizer. Idempotent.

## 6. Legacy compatibility

- Historical audits retain `assignment_id = NULL`; no backfill. Legacy initiate (no assignment) still works.

## 7. Migration (130)

- `compliance_assignments` table + FK(project)/FK(assessment, SET NULL) + indexes.
- `framework_control_test_audits.assignment_id` (nullable) + index.
- `UNIQUE(test_audit_id)` on results (precheck: 0 duplicates).
- `compliance.view/assign/execute/review/finalize` permissions (Compliance group) + RISK_MANAGER (all), AUDITOR (view), TEAM_LEAD (view+execute).
- Idempotent, non-destructive; apply script `scripts/apply_migration_130.php`.

## 8. API/UI

- v2 endpoints under `/api/v2/compliance/assignments` (+ list/get/create/update/start/submit/review/finalize/reopen).
- Minimal UI page `compliance/assignments.php` (sidebar "Assignments") with server-side forms; all operations enforced server-side.

## 9. Phase 6 boundary

Compliance does not auto-lower Risk, does not change OCE/CE, does not compute CE. Phase 6 will own reconciliation (`Finding / Reconciliation Required → Risk/Security Review → optional Risk/OCE change → CE recomputation`).