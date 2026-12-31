# Project Management Risk Module — Functional Matrix

**Audit Date:** 2026-12-15
**Baseline:** Business baseline areas 3.1–3.11
**Mode:** Read-only audit; no tests executed; no remediation performed.

> **Status legend**
> - **IMPLEMENTED (UI+API)** — Service, API routes, and user-facing UI exist with evidence; status is still subject to the findings referenced in the row.
> - **IMPLEMENTED (API-only)** — Service and API routes exist and are wired; no dedicated UI workflow exists.
> - **PARTIAL** — Some implementation exists, but material functional, integrity, governance, UI, scheduling, or integration gaps remain.
> - **NOT IMPLEMENTED** — No meaningful implementation evidence.
>
> **Test execution status for all rows: NOT EXECUTED.** All 12 relevant PHP test files mutate fixtures and were skipped per audit policy. No row is marked PASS as a test result. Functional status is derived from source, migration, UI/route, and read-only DB evidence only.

---

## 1. Capability Status Tally

| Status | Count | Baseline Areas |
|---|---:|---|
| IMPLEMENTED (UI+API) | 3 | 3.1, 3.2, 3.6 |
| IMPLEMENTED (API-only) | 2 | 3.5, 3.7 |
| PARTIAL | 6 | 3.3, 3.4, 3.8, 3.9, 3.10, 3.11 |
| NOT IMPLEMENTED | 0 | — |
| **Total** | **11** | 3.1–3.11 |

**Summary verdict:** **NOT READY FOR PRODUCTION** (see `PROJECT_MANAGEMENT_RISK_FULL_AUDIT_REPORT.md`). Critical findings C-01 (project–risk integrity) and C-02 (lifecycle bypass) affect the core project management and relationship capabilities; High findings affect deletion, assessment generation, gate/monitoring operations, database integrity, and verification.

---

## 2. Matrix Summary Table

| Area | Capability | Status | UI Evidence | API/Service Evidence | Live DB Evidence | Key Findings |
|---|---|---|---|---|---|---|
| 3.1 | Project management & lifecycle | IMPLEMENTED (UI+API), critically defective | `projects/management.php` CRUD/filters/create/edit/delete; `projects/detail.php` hub; sidebar `project_management` (`sidebar.php:289-297`; `sidebar_visibility.php:147-149`) | `project_create/update/delete/list/get`, `project_in_user_scope` (`includes/project_security.php`); `/projects` routes (`api/v2/index.php:337-343`, `api/v2/includes/projects.php`) | 1 project (937, draft, center 1/team 2); 0 project-manager column | **C-02** lifecycle bypass via API; **H-01** unguarded hard delete cascade; **M-04** search by numeric id only |
| 3.2 | Security classification & intake | IMPLEMENTED (UI+API) | Intake fields in management create/edit modals (`projects/management.php:500-540,631-671`); classification shown in management/detail/posture/portfolio | `includes/project_intake.php`; `project_create/update` call `project_intake_extract`; `project_reclassify`; `/projects/{id}/classify`, `/classification`, `/classification-override`, `/classification-config` (`api/v2/includes/projects.php:365-530`) | Project 937 classification medium, points 7, calculated medium; no override observed | Covered by **C-02/H-01** for lifecycle/destructive paths; no direct intake defect evidenced; not behavior-tested |
| 3.3 | Security assessment & risk generation | PARTIAL | No UI for assessment CRUD/template/profile/generation; only coverage/portfolio summary fields in detail/posture reports | `includes/project_security.php` assessment create/update/submit; `includes/project_assessment.php` profiles/templates/generate; routes `/projects/{id}/assessments...`, `/profiles`, `/project-assessment-templates`, `/generate` (`api/v2/index.php:344-356`, handlers `projects.php:230-590`) | Assessment tables all 0 rows; 6 profiles; 1 template (`WEB_BASELINE`) + 10 items (6 risk, 4 requirement); 0 profile links; 0 assessment-to-risk rows | **H-03** non-atomic generation, no status guard, `CONTROL_BASED` mismatch, no `project_risks` link, silent skips; **H-04** no UI; **H-02** no FKs on profile links/assessment mapping |
| 3.4 | Project ↔ Risk relationship | PARTIAL | `projects/detail.php` list + `pr_create`/`pr_link`/`pr_unlink` forms; risk filter; search/linkable selection; no repair UI | `includes/project_risk.php` create/link/unlink/list/get/search; routes `/projects/{id}/risks` etc. (`api/v2/index.php:400-405`, `api/v2/includes/project_risks.php`) | `project_risks` = 2 rows, **both dangling** (risks 2739, 2997 missing); risks total 598, 0 with `project_id>0`, 0 for project 937; `risk_id` no FK | **C-01** live integrity failure, swallowed errors, non-atomic create, hidden orphans; **L-01** unlink misses risk-scope check; **L-02** repair helper unwired |
| 3.5 | Findings, remediation, retest & evidence | IMPLEMENTED (API-only) | No UI for findings/remediation/retest/review/close/reopen/evidence; posture/portfolio show read-only counts | `includes/project_findings.php` workflow + validation + audit (+3000 offset); routes `/projects/{id}/findings...` (`api/v2/index.php:358-369`, handlers `projects.php:590-900`); evidence upload `upload_compliance_files($findingId,'finding',...)` | `project_findings`=0, remediations=0, retests=0; audit_log `finding`=947 historical rows | **H-04** API-only; **H-05** some multi-step paths lack explicit transactions; **H-02** unconstrained reference columns; tests not executed |
| 3.6 | Compliance assignment & finalized FAIL → finding integration | IMPLEMENTED (UI+API) | `compliance/assignments.php` UI (create/start/submit/review/finalize/reopen), sidebar link (`sidebar.php:279`); compliance.view gate | `includes/compliance_assignment.php` lifecycle + idempotent `compliance_finding_from_result()` for finalized `Fail` -> canonical `project_findings` with `source_type='compliance'`, provenance; evidence `upload_compliance_files($auditId,'test_audit',...)`; API `/compliance/assignments...` (`api/v2/index.php:318-326`) | `compliance_assignments`=0; audit_log `compliance_assignment`=1,160 historical; finding source integration code present | **H-05** finalize multi-step outside explicit transaction; **H-02** limited FKs on assignment reference fields; tests not executed |
| 3.7 | Finding ↔ Risk reconciliation | IMPLEMENTED (API-only) | No UI for reconciliation creation/decision/apply; posture/detail show read-only summary | `includes/finding_reconciliation.php` state machine, validation (`risks.project_id` must equal finding project), audit (+5000 offset); routes `/reconciliations...` (`api/v2/index.php:329-334`, handlers `reconciliations.php`) | `finding_risk_reconciliations`=0; audit_log `finding_reconciliation`=594 historical; unique `(finding_id,risk_id)`; no FK risk_id/project_id | **M-02** apply is state-only, manual Risk/CE change not verified, risk must use `risks.project_id` not `project_risks`; **H-04** API-only; **H-02** limited FKs |
| 3.8 | Risk/CE/control integration | PARTIAL | Detail/posture read-only risk/CE/control displays; no repair/control-assignment UI | Canonical reuse of `submit_risk`, `submit_risk_scoring`, `risk_control_effectiveness` planned controls, `security_reporting` read-only (never computes CE); `project_risk_repair_ce_context` exists but unwired | Risks=598 but 0 project-linked; risk sheets for project-created risks not populated live; no control links observed for project (tables empty) | **H-03** `CONTROL_BASED` vs `RISK_BASED`/`LI_BASED`; assessment generation seeds scoring differently; **M-02** reconciliation manual; **L-02** repair unused; **H-02** missing FKs |
| 3.9 | Security gate & lifecycle control | PARTIAL | No gate UI; only read-only gate status/failed criteria in `reports/security_posture.php:49-55`; portfolio shows Gate column | `includes/security_gate.php` policy evaluate/state machine/decisions/override/reopen, transaction/guarded updates, override rationale + owner SoD, only milestone active→completed; routes `/projects/{id}/security-gate...` (`api/v2/index.php:371-381`, `security_gates.php`); 1 default policy + 9 criteria seeded | gates=0, evaluations=0, conditions=0; policies=1, criteria=9 (0 orphan); project 937 draft | **C-02** lifecycle bypass via `project_update`/create APIs; **H-04** API-only, no UI, only active→completed, unexercised; tests not executed |
| 3.10 | Post-production monitoring & reassessment | PARTIAL | No UI; read-only monitoring/reassessment summaries in detail/posture/portfolio | `includes/security_monitoring.php` monitoring create/suspend/resume/detect changes/due reviews/triggers/reassessment workflow/snapshots; routes `/projects/{id}/security-monitoring...` and `/reassessments...` (`api/v2/index.php:384-399`, `security_monitoring.php`); change detection manual API only; **no cron/scheduler wiring** (`includes/cron.php:11-19` lacks it) | monitoring=0, snapshots=0, reassessment requests=0, triggers rows=0; policies=1, triggers=10 seeded; audit_log `security_monitoring`=2,276 historical | **H-04** no scheduling/UI, unexercised; **H-02** missing constraints in adjacent relations; tests not executed |
| 3.11 | Portfolio/security reporting, RBAC, audit & UX integration | PARTIAL | `reports/security_portfolio.php`, `reports/security_posture.php` read-only; project detail/management; sidebar links; `risk`/`project.view` gates + scope | `includes/security_reporting.php` read-only projections with scope filters and project condition OR (`risks.project_id` OR `project_risks`); API report routes (`api/v2/index.php:117-127`, `reports.php`); 27 `project.*` perms and role grants; audit log offsets | 1 project; all workflow tables empty except project_risks dangling; audit_log 277,615 total (`project` 6,299, etc.) | **H-04** operational workflows API-only; **M-04** search/UX/sparse data; **M-01** auth/CSRF unverified; **M-03** broad grants; **L-03** audit synthetic id collision; **H-06** no executed tests |

---

## 3. Detailed Functional Assessment by Baseline Area

### 3.1 Project Management & Lifecycle
**Status:** IMPLEMENTED (UI+API), with Critical lifecycle governance defects.

- **What exists:**
  - Canonical `projects` entity (PK `value`) with scope (`center_id`, `team_id`), lifecycle enum (`draft`, `active`, `completed`, `closed`), intake/classification fields, owners (`project_owner`, `technical_owner`, `business_owner`, `consultant`), planned go-live, due date.
  - UI `projects/management.php`: RBAC page gate `project.view`; filterable/searchable list (stage, classification, center, team, owner, project_type; search is numeric project id due encrypted name); create/edit/delete modals; scope-aware center/team/owner option lists; delete restricted in UI to `draft`; lifecycle displayed read-only and stripped from edit POST.
  - API `/projects` CRUD (`GET /projects`, `POST /projects`, `GET /projects/{id}`, `PUT /projects/{id}`, `DELETE /projects/{id}`) with per-endpoint permission + resource-scope checks.
  - Audit log written on create/update/delete under `log_type='project'` with `project_id + 2000` synthetic object id.
- **Gaps/defects:**
  - **C-02:** API `PUT /projects/{id}` and `POST /projects` allow caller-supplied `lifecycle_stage`, bypassing Security Gate (UI-only stripping is insufficient). No lifecycle-transition state machine in generic project service; gate only active→completed.
  - **H-01:** API/service `project_delete()` hard-deletes any lifecycle stage (no draft-only guard, no archive/retention); UI guard bypassable.
  - **M-04:** Encrypted names mean search is numeric project id only; no project-manager/created-by column; live data has 1 project and sparse lifecycle usage.
- **Verification:** Static source/route/UI review; read-only DB confirmed 1 project `draft`; tests not executed.

### 3.2 Security Classification & Intake
**Status:** IMPLEMENTED (UI+API).

- **What exists:**
  - `includes/project_intake.php` extracts/validates intake fields; `project_create()` and `project_update()` validate intake errors up front and persist fields; `project_reclassify()` deterministically recalculates classification; classification config/classification/classify/override API routes exist (`project.update` permission for override/update).
  - UI create/edit modals include security intake fields (internet exposure, criticality, third-party, cloud, AI usage, privileged access, etc.); classification displayed in list/detail/reports.
  - Live project 937 has `security_classification=medium`, `classification_points=7`, `classification_calculated=medium`, no override.
- **Gaps/defects:** No direct intake defect evidenced in static review; classification override/audit behavior and intake edge cases are unverified by executed tests. Lifecycle coupling risks from C-02/H-01 remain.
- **Verification:** Source review; read-only project columns; tests not executed.

### 3.3 Security Assessment & Risk Generation
**Status:** PARTIAL.

- **What exists:**
  - Assessment entity/service: create/list/get/update/submit with state enum (`not_started`, `in_assessment`, `in_review`, `approved`, `rejected`, `closed`) and transition helper (`includes/project_security.php:449-661`).
  - Profiles lookup (6 seeded) and profile set/get; templates list/get (1 template `WEB_BASELINE` enabled + 10 items: 6 risk, 4 requirement); API routes for profiles/templates/assessments/generate; UI absent.
  - `project_assessment_generate_risks()` creates canonical risks via `submit_risk()` and `submit_risk_scoring()`, resolves/assigns mapped framework controls as planned via `risk_control_effectiveness`, records mapping in `project_assessment_to_risks`.
- **Gaps/defects:**
  - **H-03:** generation uses `CONTROL_BASED`, no transaction, no status guard, silent `continue` on failed risk creation, inserts only `project_assessment_to_risks` not `project_risks`, partial writes possible; profile set delete+insert non-transactional.
  - **H-04:** no assessment/profile/template/generation UI.
  - **H-02:** `project_security_profile_links` and `project_assessment_to_risks` have no FKs; potential orphan/drift.
  - Live DB has 0 assessments/profile links/assessment-to-risk rows; only seeded lookup data exists; no behavioral test executed.

### 3.4 Project ↔ Risk Relationship
**Status:** PARTIAL.

- **What exists:**
  - `project_risks` junction schema (migration 134) with project FK cascade, unique `(project_id,risk_id)`, `relationship_type` enum; service `project_risk_create/submit_new/link/unlink/list/get/search/repair`; UI Project Detail forms for create/link/unlink + filters; API routes list/search/get/create/link/unlink; reporting fallback condition includes `risks.project_id` OR `project_risks`.
- **Gaps/defects:**
  - **C-01:** live 2/2 rows dangling (risk ids 2739, 2997 missing); no FK on `risk_id`; link catches exceptions and returns `error=null`; create/link non-atomic; list inner join hides orphans; assessment-generated risks not linked; repair function unwired.
  - **L-01:** unlink lacks risk-scope check present in link.
  - **H-03:** generated assessment risks only use legacy `risks.project_id` pointer/mapping, not `project_risks`; reporting uses OR while Project Detail UI uses only `project_risks`, producing inconsistent views.
  - Live risks with project_id = 0, project 937 risks = 0; audit_history contains historical operations but no active risk rows.
- **Verification:** Static + read-only DB; tests not executed.

### 3.5 Findings, Remediation, Retest & Evidence
**Status:** IMPLEMENTED (API-only).

- **What exists:**
  - `includes/project_findings.php`: finding create/update/assign/status transitions, reference validation (`finding_validate_reference` checks referenced risk/assessment/control against project), remediations create/update/list, retest workflow, review/close/reopen, findings audit (+3000 offset).
  - API routes `/projects/{id}/findings...` with granular `project.finding.*` permissions and project scope (`api/v2/includes/projects.php:590-900`); evidence endpoint uploads via `upload_compliance_files($findingId,'finding',...)` and audits evidence upload.
- **Gaps/defects:**
  - **H-04:** no findings/remediation/retest/evidence UI; operators must use API (or direct service) for the full workflow.
  - **H-05/H-02:** multi-step workflow pieces lack explicit transactions in reviewed services (callers/services not wrapped uniformly); unconstrained `risk_id`/`assessment_id`/`control_id` reference columns rely on app validation; tests not executed; live tables 0 rows.
- **Verification:** Static source/routes/UI coverage; read-only DB counts; tests not executed.

### 3.6 Compliance Assignment & Finalized FAIL → Finding Integration
**Status:** IMPLEMENTED (UI+API).

- **What exists:**
  - `compliance/assignments.php` UI with compliance.view gate and server-side actions create/start/submit/review/finalize/reopen; sidebar link under compliance (`sidebar.php:279`).
  - `includes/compliance_assignment.php`: create/update/list/validate, lifecycle transitions (`under_review`/`finalized` etc.), submit uploads evidence (`test_audit`), finalize marks analytics/audit result, and when `test_result === 'Fail'` calls `compliance_finding_from_result()` to idempotently create a canonical `project_findings` row (`source_type='compliance'`, `source_id=result_id`) with provenance JSON (assignment/audit/result/test/control/finalized_by), control/risk mapping; reopen supported and audited (+4000 audit offset).
  - API routes `/compliance/assignments...` with `compliance.*` permission checks and context/scope.
- **Gaps/defects:**
  - **H-05:** finalize sequence (test audit status update, assignment status set, finding creation) is not wrapped in one explicit transaction; failure recovery tested only in unexecuted tests.
  - **H-02:** several compliance assignment reference columns (`test_id`, assignee/reviewer) have no DB FKs.
  - UI requires `compliance.view`; assignment create form shown with `compliance.assign`; tests not executed; live table 0 rows.
- **Verification:** Static source/UI/API review; read-only DB counts; tests not executed.

### 3.7 Finding ↔ Risk Reconciliation
**Status:** IMPLEMENTED (API-only).

- **What exists:**
  - `includes/finding_reconciliation.php`: state machine (`open`/`in_review`/`accepted_no_change`/`risk_change_required`/`applied`), create (validates finding/risk relationship), start, decision (accept no change vs risk change required), apply; validates risk exists and `risks.project_id === finding_project_id`; enforces reviewer assignment and project scope; audit (+5000 offset).
  - API routes `/reconciliations...` with `project.reconciliation.view/review/apply`; read-only reporting endpoints for reconciliation.
- **Gaps/defects:**
  - **M-02:** `reconciliation_apply()` does not mutate risk or recompute CE; docblock explicitly delegates risk change/CE recomputation to reviewer via canonical Risk module; no verification that risk change/CE occurred, and validation uses `risks.project_id` rather than `project_risks` (project-linked risks without `risks.project_id` would be rejected). No reconciliation UI.
  - **H-04:** API-only; **H-02:** no FK on `risk_id`/`project_id`; tests not executed; live table 0 rows.
- **Verification:** Static source/routes/DB counts; tests not executed.

### 3.8 Risk/CE/Control Integration
**Status:** PARTIAL.

- **What exists:**
  - Reuse of canonical Risk engine (`submit_risk`, `submit_risk_scoring`), planned control assignment through `risk_control_effectiveness`, mitigation/treatment display in `project_risk_list`, read-only CE/risk projections in `security_reporting.php` (never calls `compute_ce_pipeline()`/`get_risk_scores()`), report API routes for risks/controls-ce/compliance/findings/reconciliations/security-gates/monitoring/exceptions.
- **Gaps/defects:**
  - **H-03:** assessment generation uses `CONTROL_BASED`, project-created risks use `RISK_BASED`/`LI_BASED`; generated scoring/control semantics diverge; no LI/CE context repair wired.
  - **H-02 (C-01 linkage):** fragmented relationship model (`risks.project_id` vs `project_risks` vs `project_assessment_to_risks`) means risk lists/reports/gates can see different risk sets; gate risk rank query uses `risks.project_id` only (`security_gate_project_risk_rank`).
  - **M-02:** reconciliation relies on manual Risk/CE update.
  - **L-02:** `project_risk_repair_ce_context()` unwired.
  - Live DB has 0 project-linked risks, 0 controls/CE test data for project; tests not executed.
- **Verification:** Static source/migrations; read-only DB counts; tests not executed.

### 3.9 Security Gate & Lifecycle Control
**Status:** PARTIAL.

- **What exists:**
  - `includes/security_gate.php`: policy/criteria evaluation, create gate (unique per project), evaluate, start review, approve/conditional/block decisions, override (rationale required, non-terminal only, owner/business owner SoD rejection, transaction + guarded update), reopen (rationale, terminal states), derived stale/fingerprint status, lifecycle milestone transition `active`→`completed` via `security_gate_apply_lifecycle_transition()`.
  - Default policy + 9 criteria seeded; API routes `/projects/{id}/security-gate...` with granular permissions and scope; reporting shows gate status/failed criteria.
- **Gaps/defects:**
  - **C-02:** lifecycle bypass entirely via generic `project_update`/create API; gate not enforced as authoritative lifecycle control.
  - **H-04:** no gate UI; gate unexercised (0 gates/evals/conditions live); only one lifecycle milestone implemented (`active`→`completed`); no direct UI path to create/evaluate/review/decide; tests not executed.
  - Note positive static evidence: override checks project/business owner and rationale; guarded updates/transactions present in decision/override code paths reviewed (unexecuted).
- **Verification:** Static source/migration/seed/DB; tests not executed.

### 3.10 Monitoring & Reassessment
**Status:** PARTIAL.

- **What exists:**
  - `includes/security_monitoring.php`: monitoring record create/suspend/resume, deterministic change fingerprint detection (`security_monitoring_detect_changes`), due-review detection (`security_monitoring_detect_due_reviews`), 10 configurable triggers, posture snapshots, reassessment requests and state machine (`security_reassessment_create`/assign/start/submit/evidence/review/complete/cancel), read-only Risk/CE integration, audit log (`security_monitoring` rows in audit_log).
  - Default monitoring policy + 10 triggers seeded; API routes for monitoring/reassessment; reporting portfolio/posture shows monitoring/reassessment summaries.
- **Gaps/defects:**
  - **H-04:** no UI; no cron/scheduler wiring for due reviews or change detection (`includes/cron.php:11-19` lacks monitoring); only manual API `POST /projects/{id}/security-monitoring/detect` for change detection; due-review detection has no HTTP route/controller found; live monitoring/snapshot/reassessment tables all 0 rows and never exercised; tests not executed.
  - Note: prior Phase 8 report claims monitoring/reassessment pass with findings, but this audit found no scheduled operational integration.
- **Verification:** Static source/routes/cron list/seed/DB counts; tests not executed.

### 3.11 Portfolio & Security Reporting, RBAC, Audit & UX Integration
**Status:** PARTIAL.

- **What exists:**
  - Read-only reporting UI: `reports/security_portfolio.php`, `reports/security_posture.php` (RBAC `project.view` + scope; links from detail/sidebar); canonical read-only projection service `includes/security_reporting.php` with portfolio, projects, posture, risks, controls-ce, compliance, findings, reconciliations, security gates, monitoring, exceptions; report API routes.
  - Unified RBAC model with 27 `project.*` permissions, role grants, resource scope checks in API handlers and UI pages; sidebar visibility gated on `project.view`; CSRF magic initialized globally in pages/header; audit logging with log_type and offset object IDs; `project_in_user_scope`/`rbac_authorize` used across handlers.
- **Gaps/defects:**
  - **H-04:** major workflows API-only (assessments, findings, reconciliation, gate, monitoring/reassessment); UX cannot operate lifecycle without API.
  - **M-04:** search by numeric project ID only (encrypted names); sparse live data; legacy `reports/projects.php` is unrelated legacy report.
  - **M-01:** API/auth/CSRF deployment behavior unverified, especially non-session API auth vs session-uid RBAC actor; **M-03:** broad project permissions (RISK_MANAGER/RISK_TEAM all 27) increase SoD reliance on service checks.
  - **L-03:** audit_log synthetic `risk_id` offsets lack dedicated object columns; queries must filter log_type.
  - **H-06:** no executed tests.
- **Verification:** Static source/UI/route/RBAC/DB/audit counts; tests not executed.

---

## 4. Unverifiable Functional Areas (No Executed Tests)

Because no behavioral tests were executed and live workflow tables are empty, the following remain **unverified**:

- End-to-end project lifecycle and UI/API form submissions (including CSRF token integration, session transport, API body parsing for PUT/POST).
- Assessment generation correctness, transaction rollback, control mapping, scoring mode behavior, and duplicate/idempotency behavior.
- Project-risk create/link/unlink error paths and actual transaction/rollback behavior.
- Finding/remediation/retest/review/close/reopen/evidence workflows and permission/scope enforcement against live HTTP requests.
- Compliance assignment finalize→finding idempotency, evidence upload storage, and failure recovery.
- Reconciliation state machine/apply behavior and reviewer authorization under real requests.
- Security gate evaluation criteria outcomes, decision/override SoD and concurrency behavior, stale fingerprint handling, and lifecycle transition effects.
- Monitoring due-review/change detection trigger flows, snapshot generation, reassessment state transitions, and CE/risk read-only behavior.
- Reporting accuracy on populated multi-project/multi-team scope datasets, pagination/sort/filter behavior, and permission denials.

These must be verified in a controlled, isolated test environment (separate test database/container, approved test credentials, transactional cleanup) before any production-readiness claim. No remediation should be attempted as part of this audit; see `PROJECT_MANAGEMENT_RISK_REMEDIATION_ROADMAP.md` for separately approvable steps.
