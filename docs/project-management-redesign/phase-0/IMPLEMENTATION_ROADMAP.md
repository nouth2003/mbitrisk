# Phase 0 — Remediation & Implementation Roadmap

**Status:** PROPOSED. No implementation performed. Every phase requires explicit approval and an isolated test environment.

**Sequencing rationale:** fix the broken Project↔Risk/lifecycle foundation **first** (Phase 1), then build the Control Catalog (Phase 2), Project Control (Phase 3), Measures/Evidence/Validation (Phase 4), CE integration (Phase 5), Gate/Monitoring (Phase 6), Reporting (Phase 7), and full validation (Phase 8).

---

## Phase 0 — Containment & Decisions (before code)

| Item | Scope |
|---|---|
| P0.1 | Approve the 13 decisions (D-01…D-13) and resolve Q-01…Q-08 |
| P0.2 | Supply the Excel Control workbook (required for Phase 2 import) |
| P0.3 | Investigate dangling `project_risks` (risks 2739/2997) disposition — data incident |
| P0.4 | Provision isolated test DB/container; interim access restrictions |

**Exit criteria:** decisions approved; workbook supplied; dangling-row disposition documented; test env ready.

---

## Phase 1 — Project Core & Data Integrity (fix C-01, C-02, H-01, H-02, H-03, H-05)

| Aspect | Detail |
|---|---|
| Scope | Repair project_risks integrity; add FK/transaction/error propagation; make lifecycle gate-authoritative; guard delete (archive/soft-delete); add missing FKs; make assessment generation transactional + canonical mode + `project_risks` link |
| Files | `includes/project_risk.php`, `project_assessment.php`, `project_security.php`, `api/v2/includes/projects.php`, `api/v2/includes/project_risks.php`, `security_gate.php` |
| DB changes | FK `project_risks.risk_id`; FK profile_links/assessment_to_risks; archive/soft-delete columns; new migration 142+ (additive, idempotent, rollback) |
| Risks | data repair (must be approval-gated, backup/restore rehearsed) |
| Acceptance | 0 dangling rows; API lifecycle bypass returns 4xx; delete guarded; assessment generation atomic + linked |
| Tests | link-failure transaction, lifecycle-bypass negative, delete cascade/orphan, assessment generation rollback |
| Rollback | migration rollback scripts; restore from backup |

---

## Phase 2 — Enterprise Control Catalog (Control master + assignment + measures)

| Aspect | Detail |
|---|---|
| Scope | Extend `ce_control_library` (control_family); create `control_catalog_version`, `control_assignment`, `control_supporting_team`, `control_measure`, `measure_assignment`, `measure_supporting_team`; inheritance/override engine; Excel import (validated, idempotent) |
| Files | new `control_catalog_service`; extend `ce_control_library_db.php`; import module |
| DB changes | new tables per `TARGET_DATA_MODEL.md`; `ce_control_library.control_family`/`control_code_alt` |
| Risks | control-code reconciliation; role mapping; duplicate master |
| Acceptance | import dry-run + upsert; inheritance scenarios 1–4 pass; no duplicate master |
| Tests | catalog CRUD, assignment upsert, inheritance propagation, override immutability, import idempotency |
| Rollback | import staging + versioned upsert |

---

## Phase 3 — Project Control Selection & Assignment

| Aspect | Detail |
|---|---|
| Scope | `project_control` table; `recommend_controls_for_project()`; selection/add/N-A + approval; project assignment (inherit/override) |
| Files | new `project_control_service`; UI |
| DB changes | `project_control` (+ indexes) |
| Risks | cross-project leakage; N-A approval SoD |
| Acceptance | Scenario 5 (project override isolated); N-A requires justification + approval |
| Tests | recommendation, selection, N-A SoD, cross-project isolation |

---

## Phase 4 — Project Measure Implementation & Evidence

| Aspect | Detail |
|---|---|
| Scope | `project_measure`, supporting teams, evidence, validation, finding integration |
| Files | new `project_measure_service`; UI; reuse `project_findings.php` |
| DB changes | `project_measure*`, `project_measure_evidence`, `project_measure_validation` |
| Risks | validator SoD; evidence access control; finding idempotency |
| Acceptance | Scenario 2/6/7; failed validation → finding; evidence project-scoped |
| Tests | validation SoD, evidence auth, finding idempotency, snapshot-on-adoption |

---

## Phase 5 — Risk–Control–CE Integration

| Aspect | Detail |
|---|---|
| Scope | Control identity mapping (`ce_control_library.control_id ↔ framework_controls.id`); project measure → OCE → `risk_control_effectiveness`; confirm canonical CE |
| Files | mapping service; reuse `ce_upsert_control_effectiveness`, `ce_change_control.php` |
| DB changes | mapping table/join |
| Risks | OCE divergence; no second CE engine |
| Acceptance | validated measure → OCE → `compute_ce_pipeline()` reflects change; no project CE stored |
| Tests | CE integration, no-duplicate-CE, OCE change-control |

---

## Phase 6 — Security Gate & Monitoring

| Aspect | Detail |
|---|---|
| Scope | Full gate state machine (six milestones) + UI; monitoring scheduler (cron/worker) for due-review + change detection; reassessment |
| Files | `security_gate.php`, `security_monitoring.php`, `includes/cron.php`, UI |
| DB changes | none/minimal (existing tables) |
| Risks | gate bypass regression; scheduler idempotency |
| Acceptance | all transitions gated; scheduled monitoring runs idempotently |
| Tests | gate-bypass negative, scheduler concurrency/idempotency, override SoD |

---

## Phase 7 — Dashboard & Reporting

| Aspect | Detail |
|---|---|
| Scope | Control coverage, measure progress/validation, CE effectiveness, workload, overdue, gate status, portfolio comparison |
| Files | `security_reporting.php` (extend), `reports/*` |
| DB changes | none (read-only projections) |
| Acceptance | reports reflect new data |
| Tests | reporting accuracy, scope-filter correctness |

---

## Phase 8 — End-to-End Validation & Production Readiness

| Aspect | Detail |
|---|---|
| Scope | Execute full test suite in isolated env; staging migration test; data-quality validation; independent closeout |
| Files | CI config, test additions |
| DB changes | none |
| Acceptance | all Critical/High closed or risk-accepted; executed evidence retained |
| Tests | all 16 test categories from Workstream J |

---

## Entry / Exit Criteria Summary

| Phase | Entry | Exit |
|---|---|---|
| 0 | (start) | decisions + workbook + test env |
| 1 | Phase 0 done | C-01/C-02/H-01/H-02/H-03/H-05 closed with tests |
| 2 | Phase 1 done + workbook | catalog + inheritance scenarios 1–4 pass |
| 3 | Phase 2 done | Scenario 5 + N-A approval pass |
| 4 | Phase 3 done | Scenarios 2/6/7 + validation→finding pass |
| 5 | Phase 4 done | CE integration verified |
| 6 | Phase 5 done | gate/monitoring operational + tested |
| 7 | Phase 6 done | reports accurate |
| 8 | Phase 7 done | full test evidence + readiness sign-off |

---

## Required Approvals

- Every phase requires explicit business approval before implementation.
- Data repair (Phase 1) requires a documented data-incident decision + backup/restore rehearsal.
- No phase begins without its entry criteria met and exit criteria defined.
