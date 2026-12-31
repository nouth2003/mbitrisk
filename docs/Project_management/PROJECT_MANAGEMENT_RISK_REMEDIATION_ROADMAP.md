# Project Management Risk Module — Remediation Roadmap

**Audit Date:** 2026-12-15
**Status:** Proposal only. **No remediation was executed during this audit.** Any code/schema/data/test/permission changes require separate explicit approval, backup/rollback planning, and an isolated test environment. Do not apply directly to production without control gates.

**Overall production readiness verdict:** **NOT READY** until Critical and High findings are resolved/verified or formally risk-accepted with compensating controls, and the test suite has been executed with retained evidence.

---

## 1. Findings Reference Index

Findings are defined in `PROJECT_MANAGEMENT_RISK_FULL_AUDIT_REPORT.md` §6. This roadmap references them by ID.

| ID | Severity | Summary |
|---|---|---|
| C-01 | Critical | Project↔Risk integrity broken: live 2/2 dangling rows; no FK on `project_risks.risk_id`; swallowed link errors; non-atomic create; assessment generation skips `project_risks`; repair unwired |
| C-02 | Critical | Lifecycle governance bypass: generic project create/update APIs accept `lifecycle_stage` outside Security Gate; gate API-only/unexercised |
| H-01 | High | Destructive hard delete via API/service any lifecycle; FK CASCADE wipes security artifacts; no archive/retention; FK-less tables orphan |
| H-02 | High | Missing foreign keys on profile links/assessment-to-risks/templates/findings/reconciliation reference columns |
| H-03 | High | Assessment generation non-atomic, no status guard, silent skips, `CONTROL_BASED` vs canonical modes, no `project_risks` link; profile set non-transactional |
| H-04 | High | Gate/monitoring API-only; no UI; monitoring due-review/change detection not scheduled; gate only active→completed; live workflows 0 rows |
| H-05 | High | Other non-atomic/raw-SQL write paths (project risk scores, profiles, compliance finalize multi-step, project update+reclassify) |
| H-06 | High | No executed behavioral tests; all 12 relevant tests mutate fixtures and were skipped |
| M-01 | Medium | Auth/CSRF/non-session API auth integration needs deployment verification; `api_rbac_user_id()` session-only |
| M-02 | Medium | Reconciliation apply is state-only; manual risk/CE change not verified; no UI; uses `risks.project_id` validation |
| M-03 | Medium | Broad all-27 `project.*` grants to RISK_MANAGER/RISK_TEAM including delete/override/apply; SoD relies on service checks |
| M-04 | Medium | UI/API parity gap, encrypted-name search limited to project ID, sparse live data |
| L-01 | Low | `project_risk_unlink()` lacks risk-scope check enforced by link |
| L-02 | Low | `project_risk_repair_ce_context()` unwired dead code |
| L-03 | Low | Audit synthetic IDs stored in `audit_log.risk_id`; no dedicated object_id columns |

---

## 2. Remediation Principles / Constraints

1. **Read-only audit ended:** Do not start coding/migrations/DB repairs without separate approval.
2. **Data protection first:** Before any repair/migration, back up the target database/environment and verify restore; investigate live risk ids 2739/2997 (audit history/backup/archives) to determine intended disposition before touching `project_risks` rows 28/44.
3. **No unapproved test mutations:** Provision a disposable isolated test database/container; never run mutating tests against production.
4. **Migration discipline:** Additive, idempotent migrations with rollback scripts and staging validation; do not modify existing applied migrations historically; new numbered migrations after 141.
5. **Backward compatibility:** Consider existing API clients/scripts; deprecate behaviors with clear versioning rather than silently breaking.
6. **Evidence-based closure:** Each finding closure requires code diff review, migration review, automated tests executed with output, and staging verification; do not close based on documentation claims.

---

## 3. Phase 0 — Immediate Containment and Investigation (Before Code Changes)

**Findings addressed/triaged:** C-01, C-02, H-01, H-04 (containment); overall risk.

| Step | Action | Acceptance criteria | Depends on |
|---|---|---|---|
| P0.1 | Data incident investigation for `project_risks` rows 28/44 (risk ids 2739/2997): inspect audit_log history, backup/archive tables, risk deletion records, and business intent; document whether to relink/recreate/remove. | Written reconciliation decision approved by data owner; no silent deletion. | None |
| P0.2 | Interim operational restriction (process/control, not code): restrict `project.update`, `project.delete`, `project.security_gate.override`, `project.reconciliation.apply` via role/permission governance to approved admins only; block project delete API use except approved change window. | Access reviewed/approved; any change made via approved admin process (not during audit). | Approval |
| P0.3 | Freeze gate/monitoring expectations: publish that gate/monitoring are not operational (no UI/scheduler) and disable or flag endpoints if required to avoid false assurance. | Stakeholder communication/decision documented. | None |
| P0.4 | Establish isolated test environment plan (schema clone, credentials, data sanitization, cleanup). | Test environment ready and approved for Phase 5 execution. | Approval |

**Exit criteria:** Live data disposition decision documented; interim access/containment controls approved; test environment plan approved.

---

## 4. Phase 1 — Critical Data Integrity & Lifecycle Governance (P0 blockers)

**Findings:** C-01, C-02; enables H-01/H-03/H-05.

| Step | Change proposal | Acceptance criteria | Verification |
|---|---|---|---|
| P1.1 | Fix live `project_risks` integrity under approval: run reviewed reconciliation/repair (relink valid risks or remove invalid rows) after P0.1 decision; add integrity check query/report. | 0 dangling `project_risks` rows in target environments; audit trail of data repair; documented decision for 2739/2997. | Read-only post-check SQL; backup/restore rehearsal. |
| P1.2 | Add FK/constraint strategy for `project_risks.risk_id` (or documented retention-safe equivalent with scheduled cleanup/soft-delete enforcement); ensure risk deletion cleanup reliably removes/marks project_risks links inside transaction; consider FK on `risks.project_id` or explicit cleanup in project delete. | DB constraints/idempotent cleanup prevent new dangling rows; tests prove delete of linked risk cleans relationship; migration reversible/idempotent. | New migration test on clean clone; orphan query returns 0; regressions. |
| P1.3 | Make `project_risk_link()` transactional and stop swallowing exceptions: return explicit error; ensure `project_risk_create()` creates risk+scoring+link atomically or compensates on failure; validate/return errors consistently in UI/API; ensure API returns failure status when link fails. | Failure-injection tests: simulated link insert failure leaves no orphan risk, returns error to UI/API, writes failure audit; duplicate etc. unchanged. | Unit/integration tests in isolated DB; code review. |
| P1.4 | Enforce single lifecycle transition authority: remove or restrict `lifecycle_stage` from generic `project_create`/`project_update`/API PUT/POST; route approved transitions through Security Gate/service state machine with permission + criteria + SoD + rationale + audit; define full approved lifecycle (`draft`→`active`→`completed`→`closed`) rules; ensure UI create defaults draft. | API attempts to set lifecycle outside allowed service fail (4xx) with audit; allowed gate-driven transitions succeed per rules; UI reflects/read-only; negative tests pass. | API/service/RBAC/SoD tests; DB state assertions. |
| P1.5 | Update UI project lifecycle design to match enforcement (read-only or gated transition controls) and ensure no hidden direct lifecycle path remains. | UI cannot bypass; documented transition UX/flows. | UI integration tests against isolated env. |

**Phase 1 exit gate:** C-01 and C-02 resolved with executed test evidence; no dangling live relationships; lifecycle writes only through enforced state machine; regression tests pass.

---

## 5. Phase 2 — High Severity Integrity, Deletion, and Workflow Fixes

**Findings:** H-01, H-02, H-03, H-05; related M-02.

| Step | Change proposal | Acceptance criteria | Verification |
|---|---|---|---|
| P2.1 | Redesign project deletion: enforce lifecycle/child-record guard in service (not only UI); implement archive/soft-delete/retention with restore/retention policy approval; if hard delete retained for empty drafts only, block when assessments/findings/gates/monitoring/reconciliations exist; preserve audit evidence; pre-delete snapshot/report. | API/service cannot hard-delete non-draft/project with security artifacts; archive/restore tested; FK-less rows cleaned per policy; audit includes pre/post counts. | Deletion matrix tests for each lifecycle/child combination; cascade/orphan SQL checks. |
| P2.2 | Add missing FKs and constraints per retention design: `project_security_profile_links` project cascade; `project_assessment_to_risks` to assessments/templates/risks (or documented retention exception with cleanup job); review `project_findings`, `finding_risk_reconciliations`, `compliance_assignments` reference columns; migration idempotent + rollback. | Schema shows intended FKs; orphan/drift checks pass; delete behavior documented/tested; migrations applied cleanly on staging clone. | information_schema checks; migration test; delete/orphan tests. |
| P2.3 | Harden assessment generation: wrap in transaction; enforce assessment status/transition guard; standardize risk mode semantics (`RISK_BASED`/`LI_BASED` per approved design; document why `CONTROL_BASED` existed if needed); insert `project_risks` relationship (or converge relationship model consistently); report per-item failures; make idempotent retry safe; wrap `project_set_profiles` in transaction. | Generation all-or-nothing per policy or explicit partial-result contract with errors; linked risks appear in Project Detail and reports consistently; scoring/control mapping tests pass; no silent skips. | Fault-injection tests (failure mid-loop rolls back); assessment generation tests; orphan/report consistency checks. |
| P2.4 | Transaction/parameterization sweep: wrap `project_risk_submit_new` scoring + link/creation; parameterize raw SQL; wrap `project_update`+`project_reclassify`+audit where feasible; review `compliance_assignment_finalize` transaction with idempotent finding creation; review findings/reconciliation multi-step paths. | No partial writes in tested failure scenarios; prepared statements used; tests verify rollback and idempotency. | Failure-injection and concurrency tests; static analysis. |
| P2.5 | Reconciliation integrity: define enforceable verification of risk change/CE recomputation before `applied` (or explicit linked evidence/version/change reference contract); resolve validation dependency on `risks.project_id` vs `project_risks`; add UI or documented operational path. | Apply rejects when required risk change/CE evidence missing or invalid per approved contract; cross-project validation tests pass; workflow documented/tested. | Service/API tests; cross-project negative tests; UI tests if built. |

**Phase 2 exit gate:** H-01, H-02, H-03, H-05 closed with tests; M-02 addressed or formally accepted; orphan/cascade behavior validated in isolated DB.

---

## 6. Phase 3 — Operational Gate/Monitoring Integration and UI Coverage

**Findings:** H-04, M-04, M-01 (deployment verification), M-03 (permissions review).

| Step | Action | Acceptance criteria | Verification |
|---|---|---|---|
| P3.1 | Security Gate UI/workflows: pages/forms for create gate, evaluate, submit/start review, approve/conditional/block with conditions, override (rationale/SoD), reopen; show evaluation results/failed criteria/stale fingerprint; link from Project Detail/Posture; enforce RBAC/CSRF consistently. | Authorized users can complete gate lifecycle in UI; unauthorized/SoD-blocked paths show errors; audit records written; matches API behavior. | UI/API integration + RBAC/SoD tests. |
| P3.2 | Monitoring/Reassessment scheduling: add approved cron/worker job(s) for `security_monitoring_detect_due_reviews()` and `security_monitoring_detect_changes()` with locking, idempotency, error reporting, observability, and safe scope; add API route/controller for due-review detection if needed; document scheduler configuration/deployment. | Scheduled execution runs in staging without duplicates; due reviews/material changes create expected snapshots/reassessment triggers; manual/API and scheduled paths tested; job failure alerts/monitoring exist. | Scheduler dry-run/integration test in isolated env; idempotency/concurrency checks; log evidence. |
| P3.3 | Add UI workflows (or formally approved API-only operating model) for assessments, findings/remediation/retest/evidence, reconciliation, monitoring/reassessment; if API-only approved, provide client/runbook and restrict permissions accordingly. | Approved feature scope documented; if UI: end-to-end tests pass with RBAC/CSRF; if API-only: runbook/controls approved and staff trained. | UI/API tests as applicable; architecture/decision approval. |
| P3.4 | Auth/CSRF deployment verification: confirm supported API auth modes; ensure non-session API auth establishes RBAC actor identity; verify CSRF token flow for UI/session-API POSTs, session cookie settings, API Extra presence/config; document API auth contract. | Auth tests pass for each supported mode; unauthenticated/unauthorized requests receive 401/403; CSRF bypass attempts fail; no identity gaps. | Security/auth tests in isolated env; config review. |
| P3.5 | RBAC least-privilege review: validate role templates for project.delete, gate.override, reconciliation.apply, monitoring.configure etc.; separate duties where required; document admin break-glass; review role_scopes assignments (user 9/101 and others). | Approved role-permission matrix; tests confirm denied/allow outcomes and SoD; no excess grants without documented exception. | RBAC test matrix; permission export comparison. |

**Phase 3 exit gate:** H-04 closed or risk-accepted with operational compensating controls; UI/API parity per approved scope; scheduler verified; auth/CSRF deployment verified; RBAC approved/tested.

---

## 7. Phase 4 — Medium/Low Improvements and Hardening

**Findings:** M-04, L-01, L-02, L-03; general usability/operability.

| Finding | Action proposal | Acceptance criteria |
|---|---|---|
| L-01 | Add `user_can_access_risk_in_scope()` check to `project_risk_unlink()` for parity with link (or document/justify difference); test out-of-scope unlink. | Unlink enforces documented authorization; tests pass. |
| L-02 | Wire `project_risk_repair_ce_context()` into approved admin CLI/API with dry-run/audit, or remove and provide migration/repair tooling. | Dead code eliminated or supported with tests/audit. |
| L-03 | Add dedicated `object_type`/`object_id` (or equivalent stable columns) in future migration and update audit queries; interim enforce `log_type` filters and document synthetic offset convention; add audit mapping tests. | Audit queries unambiguous; migration/query updates tested; no collision. |
| M-04 | Improve project search for encrypted names (approved secure decrypted display/index approach or lookup UX) as feasible; document UI limitations; populate staging/demo data to validate multi-project UX. | Approved search design implemented/tested or limitation accepted; UX validated with realistic data. |
| General | Run static analysis/security review (e.g., PHPStan/Psalm if approved, dependency audit) and review file-upload handling; add integration fixtures/UI automation in isolated test environment. | Analysis run with findings triaged; upload validation tests pass. |

---

## 8. Phase 5 — Verification, Test Execution, and Production Readiness Gate

**Findings:** H-06 (verification gap), all findings closure.

| Step | Action | Acceptance criteria |
|---|---|---|
| P5.1 | Execute all 12 existing test files in isolated disposable DB/container (with approved test credentials/fixtures and cleanup); capture complete logs/results. | Every test executed with documented PASS/FAIL; failures triaged; no mutation to production. |
| P5.2 | Add and execute new regression tests for every Critical/High/Medium finding: dangling/orphan integrity, FK/constraint presence, link failure/transaction/rollback, assessment generation mode/status/link/rollback/idempotency, lifecycle bypass negative tests, delete guard/archive/cascade/orphans, monitoring scheduler/idempotency/concurrency, reconciliation evidence enforcement, RBAC/scope/SoD, CSRF/session/API auth, UI flows, reporting consistency. | Tests exist in CI; all pass on fixed code/staging; results archived. |
| P5.3 | Run clean staging migration test (schema clone → apply migrations 126–141 baseline + new migrations idempotently/rollback test); verify seed/config data (policies/criteria/triggers/profiles/template). | Migrations apply cleanly/idempotently and rollback works; seed/config verified. |
| P5.4 | Data quality validation on staging clone including reconciliation report for project_risks/legacy pointers; verify reporting/gate risk-set consistency across `project_risks`, `risks.project_id`, `project_assessment_to_risks`. | Integrity queries return expected results; no undocumented discrepancies. |
| P5.5 | Final independent readiness review against re-evaluated findings register; update audit docs with executed test evidence. | All Critical/High closed or formally risk-accepted with approval; production readiness signed off. |

**Production readiness must not be approved before Phase 5 evidence is complete and Critical/High items are closed or risk-accepted.**

---

## 9. Suggested Sequencing Summary

1. **P0 Immediate:** data incident triage (project_risks 2739/2997), interim access/containment decision, isolated test environment setup approval.
2. **P1 Critical:** repair/adjust Project↔Risk integrity + FK/transaction/error handling; enforce lifecycle through Security Gate/state machine (remove API bypass); approval-gated data repair.
3. **P2 High:** deletion guard/archive/retention; missing FKs; assessment generation mode/transaction/link; transactional sweep; reconciliation verification contract.
4. **P3 High/Medium:** gate/monitoring UI + scheduler; UI parity/approval; auth/CSRF deployment verification; RBAC least-privilege review.
5. **P4 Low/Medium:** unlink parity, repair code wiring, audit object columns, search/UX, static analysis.
6. **P5 Verification:** execute existing + new tests in isolated environment, staging migrations, independent closeout. Only then reassess production readiness.

---

## 10. Explicit Non-Action Confirmation

This roadmap is **advisory only**. During this audit:
- No code was edited.
- No migration or schema change was applied.
- No database row was inserted/updated/deleted; no data repair occurred.
- No test was executed (all 12 relevant tests are mutating and were skipped/documented).
- No permission, user, configuration, environment, or dependency was changed.
- No destructive actions were taken; no existing report was overwritten.
- Any remediation above requires separate explicit approval and controlled execution.
