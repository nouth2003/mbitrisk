# Project Management Risk Module — Full Technical & Functional Audit Report

**Audit Date:** 2026-12-15
**Repository:** `/Users/code_prj/mbrisk/code-mbrisk`
**Audit Type:** Independent, read-only technical and functional audit
**Baseline:** Business baseline sections 3.1–3.11 (project management / project–risk security lifecycle)
**Final Verdict:** **NOT READY FOR PRODUCTION**

> **Read-only confirmation:** No source files, schema, migrations, database rows, test records, permissions, configuration, environment variables, or dependencies were modified during this audit. No automated test that mutates data was executed. No remediation was performed. Existing reports were not overwritten; all eight audit deliverables are new files at the repository root.

---

## 1. Executive Summary

The repository contains a substantial, multi-phase implementation of a Project Management / Project–Risk security lifecycle: a canonical `projects` entity, security classification and intake, assessments, findings/remediation, compliance assignments, finding-risk reconciliation, security gate, monitoring/reassessment, reports, RBAC permissions, and an API v2 surface. However, the implementation is **not production-ready** because critical data-integrity and governance defects exist in the current code and live database.

Key conclusions:

1. **The live Project↔Risk relationship data is broken.** The live database has one project (`projects.value = 937`) and two `project_risks` rows (ids 28 and 44, pointing to risks 2739 and 2997). **Neither referenced risk exists** (`risk_exists = 0` for both; `project_risks` is 2/2 dangling). `project_risks.risk_id` has **no foreign key** by design in migration 134, and the link write path swallows insert exceptions. The Project Detail risk list uses an `INNER JOIN` on `risks`, so these dangling rows are silently invisible.
2. **The Security Gate is not an authoritative lifecycle control.** The generic `project_update()` service and `PUT /api/v2/projects/{id}` accept a caller-supplied `lifecycle_stage` for any valid enum value. `POST /api/v2/projects` also accepts a caller-supplied initial `lifecycle_stage` (defaulting to `draft` only if absent/invalid). The UI strips `lifecycle_stage` on edit and claims the gate is authoritative, but the API bypasses the gate, its criteria, its SoD rules, and its rationale requirements. The gate is also API-only and has no UI.
3. **API deletion is destructive and not lifecycle-guarded.** `DELETE /api/v2/projects/{id}` and `project_delete()` perform a hard `DELETE` after only permission/scope checks, regardless of lifecycle stage. Database `ON DELETE CASCADE` constraints then erase assessments, findings, remediations, retests, reconciliations, compliance assignments, gates, monitoring, snapshots, and reassessment data. The UI only hides/checks the delete action for `draft` projects; the API has no equivalent guard. There is no archive/retention mechanism.
4. **Project↔Risk write paths are non-atomic and error-swallowing.** `project_risk_create()` creates a Risk and then links it without a transaction; if linking fails, the Risk remains orphaned. `project_risk_link()` catches all `Throwable` on `INSERT` and still returns `error => null` with `id => null`, which callers treat as success.
5. **Assessment-generated risks use a different risk mode and are not linked in `project_risks`.** `project_assessment_generate_risks()` submits risks as `CONTROL_BASED` (while project-created risks use `RISK_BASED` / `LI_BASED`), performs no transaction, has no assessment-status guard, silently continues when `submit_risk()` fails, and inserts only into `project_assessment_to_risks` — not `project_risks`. The resulting models are fragmented.
6. **Security Gate and Monitoring are API-only and unscheduled.** There is no UI for assessments, findings/remediation/retest/evidence, reconciliation, gate, or monitoring/reassessment. Monitoring due-review detection (`security_monitoring_detect_due_reviews`) and change detection (`security_monitoring_detect_changes`) are not wired into `includes/cron.php` or any scheduler; change detection is only reachable through a manual API endpoint. The live database has 0 gates, 0 gate evaluations, 0 monitoring records, 0 snapshots, and 0 reassessment requests.
7. **Several tables lack foreign keys**, notably `project_security_profile_links`, `project_assessment_to_risks`, and assessment templates/items; findings/reconciliation reference columns are also unconstrained. Project deletion cascades only the tables with FKs, so orphan rows are possible.
8. **No behavioral tests were executed.** All 12 relevant test files under `tests/` create/modify/delete fixture rows. Per audit policy they were skipped and documented as **NOT EXECUTED / SKIPPED (mutating fixtures)**. Static `php -l` validation passed, and read-only SQL/source inspection was performed. Prior phase reports claiming “PASS WITH FINDINGS” are documentation artifacts, not executed evidence in this audit.

**Big-picture counts (live read-only snapshot):** 1 project, 2 project-risk relationships (2 dangling), 0 assessments, 0 findings, 0 remediations, 0 retests, 0 compliance assignments, 0 reconciliations, 0 gates, 0 gate evaluations, 0 monitoring records, 0 posture snapshots, 0 reassessment requests, 598 risks, 0 risks with `project_id > 0`, 1 gate policy + 9 criteria, 1 monitoring policy + 10 triggers, 1 assessment template + 10 template items, 6 security profiles, 27 `project.*` permissions.

---

## 2. Scope, Method, and Evidence Rules

### 2.1 In scope
- Project entity and lifecycle: `projects`, `projects/management.php`, `includes/project_security.php`, API project endpoints.
- Project classification/intake: `includes/project_intake.php`, management UI/API.
- Project assessment and risk generation: `includes/project_assessment.php`, assessment API.
- Project↔Risk relationship: `includes/project_risk.php`, `projects/detail.php`, API project-risk routes, migration 134.
- Findings/remediation/retest/evidence: `includes/project_findings.php`, API finding routes, migration 129.
- Compliance assignments and finalized FAIL → finding integration: `includes/compliance_assignment.php`, `compliance/assignments.php`, API compliance assignment routes, migration 130.
- Finding↔Risk reconciliation: `includes/finding_reconciliation.php`, reconciliation API, migration 131.
- Security Gate: `includes/security_gate.php`, gate API, migration 132.
- Monitoring/reassessment: `includes/security_monitoring.php`, monitoring/reassessment API, migration 133.
- Reporting/portfolio/posture: `includes/security_reporting.php`, `reports/security_posture.php`, `reports/security_portfolio.php`, report API.
- RBAC, audit logging, CSRF/session/API authentication: migrations 126–141, `includes/rbac_unified.php`, `includes/api_rbac.php`, `includes/sidebar_visibility.php`, `head.php`, `includes/csrf.php`, `includes/api.php`, `api/v2/includes/api.php`, `api/v2/index.php`.
- Database schema and live read-only state via MySQL (`mbriskdata`).
- Existing tests and prior documentation (static inspection only).

### 2.2 Out of scope / not performed
- No code changes, patches, schema migrations, seed changes, permission updates, configuration/env changes, or dependency installs.
- No SQL `INSERT`, `UPDATE`, `DELETE`, `ALTER`, `CREATE`, `DROP`, or stored procedure execution.
- No UI/API behavioral requests that could mutate data; no creation of test users/sessions/fixtures.
- No automated test execution (all relevant tests mutate data).
- No load/performance/penetration testing beyond static review and read-only schema inspection.
- No remediation; recommendations are provided for separate approval only.

### 2.3 Evidence method
- Source review with exact file/symbol citations.
- PHP lint (`php -l`) inside the `mbrisk-web` container for reviewed project/security/API/report files; no syntax errors.
- Read-only SQL through `docker exec mbrisk-db mysql -umbriskuser ... mbriskdata` using only `SELECT`, `SHOW`, and `DESCRIBE`.
- Migration DDL review (migrations 126–141).
- Static test inspection to determine side effects; tests deliberately not executed.
- **Rule applied:** A capability is not classified as implemented merely because a file, menu item, permission key, or table exists. Status requires code/service/API/DB/UI evidence and is qualified by findings and test-execution limitations. No unexecuted test is reported as PASS.

---

## 3. Entry Points

### 3.1 User-facing UI entry points
| Entry point | Purpose | Evidence / notes |
|---|---|---|
| `projects/management.php` | Project list, filters, create/update/delete modals; scope-aware options | Requires `project.view`; `project.create/update/delete` per action. UI update removes `lifecycle_stage` from POST (`projects/management.php:177-192`). Delete button/POST guard only for `draft` (`projects/management.php:204`, `401`). Search field is “Search (project id)” (`:305`); service searches numeric `p.value` only due encrypted names (`includes/project_security.php:713-716`). Sidebar entry under Project Management (`sidebar.php:289-297`). |
| `projects/detail.php` | Project Detail hub: intake, classification, posture/read-only summaries, project-risk list, create/link/unlink risk actions | Requires `project.view` + project scope. POST actions: `pr_create`, `pr_link`, `pr_unlink`, all gated on `project.update` (`projects/detail.php:45-68`). Only forms are risk filter GET and those three POST actions (`:747`, `:802`, `:846`, `:870`). No UI forms for assessments/findings/reconciliation/gate/monitoring. |
| `reports/security_portfolio.php` | Read-only portfolio security posture report | Requires `project.view`; report service enforces project scope (`:24-30`); sidebar entry under My Reporting (`sidebar.php:320`). |
| `reports/security_posture.php` | Read-only single-project security posture report | Requires `project.view` + `project_in_user_scope` (`:25-36`); displays risk/CE/controls/compliance/findings/reconciliation/gate/monitoring/reassessment summaries. |
| `compliance/assignments.php` | Compliance assignment workflow UI (create/start/submit/review/finalize/reopen) | Requires `compliance.view`; linked from sidebar (`sidebar.php:279`); calls `compliance_assignment_*` services. This is the one project-security-adjacent workflow besides project CRUD/detail that has a UI, under the compliance module. |
| Legacy `reports/projects.php` | Legacy SimpleRisk project report table | Not the Project Security domain; separate legacy reporting page. Do not confuse with `reports/security_portfolio.php` / `projects/management.php`. |

### 3.2 API v2 entry points (`api/v2/index.php`)
All routes below are registered behind `api_v2_is_authenticated()` (`api/v2/index.php:55`). Handler permission checks and scope checks are cited in `api/v2/includes/*`.

| Domain | Routes (verb path) | Handler file / key evidence |
|---|---|---|
| Projects | `GET /projects`, `GET /projects/classification-config`, `GET /projects/{id}/classification`, `GET /projects/{id}`, `POST /projects`, `PUT /projects/{id}`, `DELETE /projects/{id}` | `api/v2/includes/projects.php`; permissions `project.view/create/update/delete`; resource scope via `rbac_authorize(..., api_v2_project_resource($project))`. |
| Assessments & profiles | `GET/POST /projects/{id}/assessments`, `GET/PUT /projects/{id}/assessments/{assessment_id}`, `POST .../submit`, `POST .../generate`, `GET /projects/{id}/assessments/{assessment_id}/risks`, `GET /profiles`, `GET/PUT /projects/{id}/profiles`, `GET /project-assessment-templates`, `GET /project-assessment-templates/{id}` | `projects.php`; generate requires `project.assessment.update` + `submit_risks` (`:561-585`). |
| Classification actions | `POST /projects/{id}/classify`, `POST /projects/{id}/classification-override` | `projects.php:411-520`; `project.update`. |
| Findings | `GET/POST /projects/{id}/findings`, `GET/PUT /projects/{id}/findings/{finding_id}`, `POST .../assign`, `POST/PUT .../remediation[/{remediation_id}]`, `POST .../retest`, `POST .../review`, `POST .../close`, `POST .../reopen`, `POST .../evidence` | `projects.php:590-900`; `project.finding.*` permissions; evidence uses `upload_compliance_files($findingId, 'finding', $_FILES['file'])` (`:860`). |
| Compliance assignments | `GET/POST /compliance/assignments`, `GET/PUT /compliance/assignments/{id}`, `POST /compliance/assignments/{id}/start|submit|review|finalize|reopen` | `api/v2/includes/compliance_assignments.php`; permissions `compliance.view/assign/...`; UI also exists. |
| Reconciliations | `GET/POST /reconciliations`, `GET /reconciliations/{id}`, `POST /reconciliations/{id}/start|decision|apply` | `api/v2/includes/reconciliations.php`; permissions `project.reconciliation.view/review/apply`. |
| Security Gate | `GET/POST /projects/{id}/security-gate`, `POST /projects/{id}/security-gate/evaluate|submit|start-review|approve|conditional|block|override|reopen` | `api/v2/includes/security_gates.php`; permissions `project.security_gate.view/evaluate/review/approve/override`. |
| Monitoring/Reassessment | `GET/POST /projects/{id}/security-monitoring`, `POST .../detect|suspend|resume|gate-reentry`, `GET/POST /projects/{id}/reassessments`, `POST .../{rid}/assign|start|submit|evidence|review|complete|cancel` | `api/v2/includes/security_monitoring.php`; permissions `project.monitoring.view/manage/review/reassess`. |
| Project↔Risk | `GET /projects/{id}/risks`, `GET /projects/{id}/risks/search`, `POST /projects/{id}/risks`, `POST /projects/{id}/risks/link`, `GET /projects/{id}/risks/{risk_id}`, `DELETE /projects/{id}/risks/{risk_id}` | `api/v2/includes/project_risks.php`; read uses `project.view`; create/link/unlink use `project.update`; scope via `api_v2_project_risk_context()`. |
| Reports | `GET /reports/portfolio-security`, `/reports/projects`, `/reports/project-security/{id}`, `/reports/risks`, `/reports/controls-ce`, `/reports/compliance`, `/reports/findings`, `/reports/reconciliations`, `/reports/security-gates`, `/reports/monitoring`, `/reports/exceptions` | `api/v2/includes/reports.php`; read-only projection, permission checks inside handlers. |

### 3.3 Service / CLI entry points
- Core services: `includes/project_security.php`, `project_intake.php`, `project_assessment.php`, `project_risk.php`, `project_findings.php`, `finding_reconciliation.php`, `compliance_assignment.php`, `security_gate.php`, `security_monitoring.php`, `security_reporting.php`, `risk_delete_integrity.php`.
- Migration apply scripts exist under `scripts/apply_migration_126.php` … `apply_migration_140.php` (not executed during audit).
- No scheduler/cron entry point found for security monitoring: `includes/cron.php:11-19` lists `cron_backup`, `cron_vulnmgmt`, `cron_notification`, `cron_assessments`, `cron_ai`, `cron_ping`, `cron_approval_sla` only; no security monitoring job.
- `project_risk_repair_ce_context()` exists in `includes/project_risk.php:519` but has no caller in UI/API/CLI source.

---

## 4. Actual Project↔Risk Relationship Implementation

### 4.1 Design and code path
- **Schema:** migration `database/migrations/134_project_risks.sql` creates `project_risks(id, project_id, risk_id, relationship_type ENUM('project_specific','linked','inherited'), is_primary, created_by, created_at, updated_at)` with unique `(project_id, risk_id)` and index `idx_pr_risk(risk_id)`. Only `project_id` has an FK (`fk_pr_project REFERENCES projects(value) ON DELETE CASCADE`). The migration explicitly states: `risk_id has NO FK (legacy risk-table convention; index only)`. It backfills links from `risks.project_id > 0`.
- **Canonical service:** `includes/project_risk.php`:
  - `project_risk_submit_new()` creates a canonical risk through `submit_risk()` with `RISK_BASED`, `LI_BASED` (`:53-127`), seeds classic scoring with `submit_risk_scoring()`, then updates `risk_scoring.current_*`/`target_*` via a raw SQL `UPDATE` (`:123-130`).
  - `project_risk_create()` calls `project_risk_submit_new()`, then `project_risk_link(..., 'project_specific')` (`:221-246`) — **no transaction**; if link fails the Risk remains created but unlinked.
  - `project_risk_link()` verifies project exists/in scope, validates `risk_id` and relationship type, enforces risk-scope access via `user_can_access_risk_in_scope()`, checks duplicates application-level, then `INSERT`s into `project_risks` inside `try/catch (Throwable)` (`:155-210`). On exception it sets `$id = 0` and returns `['id' => null, 'error' => null, 'duplicate' => false]` — i.e., **failure is suppressed and reported without an error**.
  - `project_risk_unlink()` deletes only the relationship row; it verifies project scope but does **not** verify risk scope (contrast with link) (`:258-288`).
  - `project_risk_list()` reads `project_risks pr INNER JOIN risks r ON r.id = pr.risk_id` (`:299-390`), so dangling relationship rows are hidden and return no risks. `project_risk_get()` and `project_risk_search()` exclude already-linked risks similarly.
  - `project_risk_repair_ce_context()` (`:519-576`) would repair scoring context for linked risks, but is not wired to any application entry point.
- **UI:** `projects/detail.php` offers create (`pr_create`), link (`pr_link`), unlink (`pr_unlink`) actions; these invoke the service layer and then render the project-risk list. There is no dedicated UI for linking risks from assessment generation or repairing dangling links.
- **API:** `api/v2/includes/project_risks.php` exposes list/search/get/create/link/unlink/get; list/create/link/unlink enforce project permissions and project scope; service-level risk scope is also checked on link.
- **Reporting:** `includes/security_reporting.php:149-160` defines `security_report_risk_project_condition()` as `(r.project_id = <project> OR r.id IN (SELECT pr.risk_id FROM project_risks pr WHERE pr.project_id = <project>))`. Thus reporting can count risk rows via legacy `risks.project_id` even when `project_risks` lacks a row (or vice versa). Project Detail's `project_risk_list()` does not use this OR fallback; it strictly joins `project_risks`.
- **Assessment generation:** `project_assessment_generate_risks()` (`includes/project_assessment.php:311-437`) creates canonical risks via `submit_risk()` with `project_id` set (so they have `risks.project_id`), uses risk mode `CONTROL_BASED` (`:390`), saves scoring and mapping rows in `project_assessment_to_risks` (`:416-425`), but **does not insert a `project_risks` relationship**. The migration 134 backfill would link only pre-existing risks at migration time; risks generated after it remain unlinked in `project_risks`.

### 4.2 Live data verification (read-only SQL)
- `SELECT COUNT(*) FROM projects;` → **1** (`projects.value = 937`, name “project new for bacpn5”, `center_id = 1`, `team_id = 2`, `lifecycle_stage = draft`, `status = 1`, planned go-live 2026-10-31; no project-manager/created-by column exists; owner fields are `project_owner=101`, `technical_owner=9`, `business_owner=0`, `consultant=0`).
- `SELECT COUNT(*) FROM risks;` → **598**.
- `SELECT COUNT(*) FROM risks WHERE project_id = 937;` → **0**.
- `SELECT COUNT(*) FROM risks WHERE project_id IS NOT NULL AND project_id <> 0;` → **0**.
- `project_risks` live rows:
  - id 28, `risk_id=2739`, `relationship_type=project_specific`, `is_primary=0`, `created_by=9`, created `2026-10-06 06:42:29`; referenced risk **does not exist**.
  - id 44, `risk_id=2997`, `relationship_type=project_specific`, `is_primary=0`, `created_by=9`, created `2026-11-01 03:18:32`; referenced risk **does not exist**.
- `LEFT JOIN risks` on `project_risks.risk_id` confirms **2 dangling rows of 2 total** (`pr_dangling = 2`).

### 4.3 Conclusion on the relationship
The implementation is a **two-model project↔risk linkage**: legacy `risks.project_id` pointer plus explicit `project_risks` junction. The canonical reporting service treats them with an `OR`; the Project Detail UI reads only `project_risks`; assessment generation writes `risks.project_id` (and its own mapping table) but not `project_risks`; risk deletion cleanup declares `project_risks` in its delete dependency list (`includes/risk_delete_integrity.php:50`) yet live rows are dangling, and no FK protects `risk_id`. This fragmentation plus suppressed insert errors and non-atomic writes produces silent inconsistency and already has corrupted live relationship rows. See findings **C-01**, **H-03**, **H-05**, and **L-01**.

---

## 5. Capability Counts and Functional Summary

Detailed matrix: `PROJECT_MANAGEMENT_RISK_FUNCTIONAL_MATRIX.md`.

**Capability status tally (11 baseline areas, 3.1–3.11):**

| Status | Count | Areas |
|---|---:|---|
| Implemented (UI + API + service), subject to noted defects | 3 | 3.1 Project management & lifecycle; 3.2 Security classification & intake; 3.6 Compliance assignment & finalized FAIL → finding integration |
| Implemented (API-only / service-level; no dedicated UI) | 2 | 3.5 Findings, remediation, retest & evidence; 3.7 Finding–risk reconciliation |
| Partially implemented | 6 | 3.3 Security assessment & risk generation; 3.4 Project–risk relationship; 3.8 Risk/CE/control integration; 3.9 Security gate; 3.10 Monitoring & reassessment; 3.11 Reporting, portfolio, UX & governance integration |
| Not implemented | 0 | — |
| **Total** | **11** | |

**Verification status:** All 11 areas are **unverified by executed behavioral tests** because all relevant test files are mutating; statuses are based on source/DDL/API/UI evidence and read-only database inspection only.

---

## 6. Canonical Findings Register

Severity reflects production risk, data integrity, governance impact, and exploitability/operational exposure based on read-only evidence.

### Critical

#### C-01 — Project↔Risk integrity is broken in live data and unprotected by FK/error handling
- **Evidence:**
  - Live `project_risks` has 2/2 dangling rows (risk ids 2739, 2997 missing); live risks with `project_id > 0` = 0; project 937 risks via `risks.project_id` = 0.
  - `database/migrations/134_project_risks.sql` defines no FK on `risk_id`.
  - `includes/project_risk.php:202-210` catches any `Throwable` during `INSERT` and returns `['id' => null, 'error' => null]`; callers (`projects/detail.php:53-68`, API handler `project_risks.php:120-168`) treat null error as success.
  - `includes/project_risk.php:221-246` creates Risk and link separately with no transaction; failure to link leaves an orphan Risk and no rollback.
  - `includes/project_assessment.php:390,416-425` creates generated Risks with `CONTROL_BASED` and records only `project_assessment_to_risks`, never `project_risks`.
  - `project_risk_list()` uses `INNER JOIN risks` (`includes/project_risk.php:333-354`), hiding dangling links; repair function `project_risk_repair_ce_context()` (`:519`) is unwired.
- **Impact:** Live relationship data is corrupt; core project risk visibility in Project Detail is empty despite two relationship rows; future link failures are silently reported as success; generated assessment risks are not part of the explicit project-risk junction; gate and reports may use inconsistent risk sets depending on query path.
- **Recommendation:** Treat live orphan rows as a data incident (reconcile with Risk archive/soft-delete history; repair or remove with approval); add/enforce FK on `project_risks.risk_id` or a documented retention-safe equivalent; make create/link transactional with explicit error propagation; insert `project_risks` links during assessment generation (or converge on one canonical relationship); wire repair/migration; add integrity checks.

#### C-02 — Lifecycle governance bypass: generic project APIs can set lifecycle directly, ignoring the Security Gate
- **Evidence:**
  - `includes/project_security.php:325-353`: `project_update()` accepts `lifecycle_stage` and updates it if it is one of `draft/active/completed/closed`, without checking Security Gate state, permission beyond `project.update`, evaluation results, conditions, or rationale.
  - `api/v2/includes/projects.php:170-200`: `PUT /api/v2/projects/{id}` passes request input directly to `project_update()`; `api_v2_projects_create()` (`:154-170`) passes `$_POST` to `project_create()`, which accepts a caller-supplied lifecycle stage (lines `270-274`), defaulting to `draft` only if absent/invalid.
  - `projects/management.php:177-192` strips `lifecycle_stage` on UI edit, and its docblock says the Security Gate is authoritative; but the API path does not enforce this. The UI create modal does not submit lifecycle (so UI creation defaults to draft).
  - `includes/security_gate.php:65` defines only one milestone transition (`active` → `completed`); `security_gate_apply_lifecycle_transition()` (`:1014-1035`) updates `projects.lifecycle_stage` from active to completed after gate decisions. The gate is not called by `project_update()`.
  - No UI exists to create/evaluate/review/decide gates or to transition lifecycle through the gate; gate is API-only (see H-04).
  - Live project 937 is `draft`; live `security_gates` = 0, so gate has never been exercised in this database.
- **Impact:** Any principal with `project.update` (granted to RISK_MANAGER, RISK_TEAM, and global admin bypass) can move a project through active/completed/closed without gate evaluation, blocking conditions, segregation-of-duties review, or rationale. The security gate becomes advisory rather than an enforceable control. Audit logging only records a generic project update and does not record the gate bypass.
- **Recommendation:** Remove `lifecycle_stage` from generic create/update paths or route all lifecycle transitions through an explicit, permissioned, transactional state machine that requires a passed/conditioned gate where applicable, checks SoD, records rationale/decision, and writes specific audit entries. Add UI for gate/lifecycle transitions and negative tests.

### High

#### H-01 — Unguarded destructive hard delete via API/service with cascading loss of security artifacts
- **Evidence:**
  - `includes/project_security.php:423-447`: `project_delete()` runs `DELETE FROM projects WHERE value = :id` with no lifecycle check, no archive/soft-delete, and no transactional snapshot.
  - `api/v2/includes/projects.php:206-228`: `DELETE /projects/{id}` checks `project.delete` permission and project scope only; no `draft` restriction.
  - `projects/management.php:204` and `:401` restrict delete UI to `draft`, but this guard is bypassable via API/service.
  - Live FK map shows `ON DELETE CASCADE` from `compliance_assignments`, `project_findings`, `project_risks`, `project_security_assessments`, `security_gates`, and `security_monitoring` to `projects`; findings cascade to `project_finding_remediations`, `project_finding_retests`, `finding_risk_reconciliations`; monitoring cascades to snapshots/reassessment requests/triggers; gate cascades to evaluations/conditions. No FKs exist for `project_security_profile_links` or `project_assessment_to_risks`, so those become orphans on project/assessment delete.
  - `risks.project_id` has no FK; any risks still pointing to a deleted project would become dangling pointers (currently 0 such risks exist in live DB, but future project-created risks can have `risks.project_id` set).
- **Impact:** A permitted API caller can irreversibly destroy a project's full security record (assessments, findings, remediation evidence, reconciliations, gate history, monitoring/reassessment history) regardless of lifecycle or gate outcome. Deletion is permanent with no built-in retention of project-security artifacts (only audit_log retains a deletion event).
- **Recommendation:** Restrict hard deletion to `draft` with no child security records, or implement archive/soft-delete with retention and restore; enforce lifecycle guard in the service layer; explicitly handle/delete/anonymize linked risks per policy; add FKs/cleanup for profile links and assessment-to-risk rows; require confirmation + audit of pre-delete counts.

#### H-02 — Missing foreign keys on project-security tables allow orphan/cross-project drift
- **Evidence (information_schema KEY_COLUMN_USAGE/REFERENTIAL_CONSTRAINTS + DESCRIBE):**
  - `project_security_profile_links` (`project_id`, `profile_code`, composite PK) has **no FK constraint**.
  - `project_assessment_to_risks` (`assessment_id`, `risk_id`, `template_item_id`, `control_resolution`, `control_id`, `generated_at`) has **no FK constraints** to assessments, risks, template items, or controls.
  - `project_assessment_templates` / `project_assessment_template_items` show no FK constraints in the live schema.
  - `project_findings` has only `fk_finding_project` (project cascade); `risk_id`, `assessment_id`, `source_id`, `owner_id`, `control_id` are unconstrained.
  - `finding_risk_reconciliations` has only `fk_rec_finding` (finding cascade) and unique `(finding_id, risk_id)`; `risk_id`, `project_id`, reviewer fields are unconstrained.
  - `compliance_assignments` has `assessment_id` SET NULL and `project_id` CASCADE; `test_id`, assignee/reviewer no FKs listed.
- **Impact:** Deletion of a project/assessment/template/risk can leave orphan mapping rows (specific live proof for `project_risks` in C-01); cross-project references depend entirely on service checks, and direct DB or future code paths can violate relationships.
- **Recommendation:** Add FKs where retention semantics permit (profile links project cascade; assessment-to-risks assessment cascade and risk deletion policy; template item FK; finding/risk references per retention decision). Where “no FK” is intentional for legacy/retention reasons, implement explicit cleanup/validation jobs and document the exception with periodic orphan checks.

#### H-03 — Assessment risk generation is non-atomic, status-unchecked, error-silent, and inconsistent with the canonical risk relationship/model
- **Evidence:** `includes/project_assessment.php:311-437`:
  - No transaction around loop of `submit_risk`, `submit_risk_scoring`, control assignment, mapping insert; partial generation persists on error.
  - No entrance check on assessment status/state; API only checks `project.assessment.update` + `submit_risks` (`api/v2/includes/projects.php:561-585`).
  - Uses risk mode `'CONTROL_BASED'` (`:390`) while canonical project risk creation uses `'RISK_BASED'` / `'LI_BASED'` (`includes/project_risk.php:91-92`) and seeds current/target scoring for LI-based replays.
  - `if (!is_numeric($riskId) || (int) $riskId <= 0) { continue; }` (`:405-407`) silently skips failures with no error list/audit detail.
  - Writes only `project_assessment_to_risks` (`:416-425`), not `project_risks`, so generated risks are absent from `project_risk_list()`/Project Detail risk section.
  - `project_set_profiles()` (`:95-115`) deletes then inserts profile links without a transaction.
  - `submit_risk_scoring($riskId, '5', ...)` scoring behavior for generated assessment risks is not verified by tests in this audit.
- **Impact:** Assessments can partially create risks while reporting success; RISK/CE behavior for generated risks may diverge from canonical project risks; Project Detail does not display generated risks; failed generation attempts are hard to audit/recover.
- **Recommendation:** Wrap generation in a transaction, enforce assessment workflow state, standardize on canonical `RISK_BASED`/`LI_BASED` mode, create `project_risks` links, return detailed per-item failure counts, make generation idempotent, add tests.

#### H-04 — Security Gate and Monitoring are API-only, not scheduled, and unexercised in live data
- **Evidence:**
  - UI coverage grep: only `projects/management.php`, `projects/detail.php`, `reports/security_posture.php`, `reports/security_portfolio.php` reference project/security domains. `projects/detail.php` has POST forms only for `pr_create`/`pr_link`/`pr_unlink` (`:802,846,870`); no UI for assessments, findings, remediation/retest/evidence, reconciliation, gate, or monitoring/reassessment.
  - `api/v2/index.php:336-405` exposes all those capabilities via API routes only (plus compliance assignments route/UI).
  - Gate state is read by `reports/security_posture.php:49-55`; no page/controller invokes gate create/evaluate/decision/override/reopen.
  - Monitoring: `includes/security_monitoring.php` defines `security_monitoring_detect_due_reviews()` (`:1055`) and `security_monitoring_detect_changes()` (`:837`). Only change detection is reachable via a manual API endpoint `POST /projects/{id}/security-monitoring/detect` (`api/v2/includes/security_monitoring.php:128-143`). `includes/cron.php:11-19` has no security monitoring job; no other scheduler caller was found.
  - Gate lifecycle milestone is only `active` → `completed` (`security_gate.php:65`); no path for other lifecycle transitions through gate.
  - Live DB: `security_gate_policies=1` (DEFAULT), `security_gate_criteria=9` (no orphan criteria; all criteria have valid policy), `security_gates=0`, `security_gate_evaluations=0`, `security_gate_conditions=0`; `security_monitoring_policies=1` (DEFAULT), `security_monitoring_triggers=10`, `security_monitoring=0`, `security_posture_snapshots=0`, `security_reassessment_requests=0`, `security_reassessment_triggers=0`. Policies/triggers are seeded, but no gate/monitoring record has ever been created for project 937.
- **Impact:** Human operators cannot perform most security lifecycle workflows in the UI; monitoring reviews/material-change detection do not run automatically; the gate cannot practically govern project lifecycle; production deployment has no demonstrated gate/monitoring operation.
- **Recommendation:** Build UI workflows for gate lifecycle and monitoring/reassessment (or an approved operational console); schedule due-review detection and material-change detection via a secure cron/worker with locking and idempotency; define/implement full lifecycle state machine and gate prerequisites; add monitoring job observability/alerts; test end-to-end in staging.

#### H-05 — Additional non-atomic writes and raw SQL patterns create partial/inconsistent state
- **Evidence:**
  - `project_risk_link()` error suppression + `project_risk_create()` non-transactional two-step (also C-01).
  - `project_risk_submit_new()` performs string-interpolated raw SQL `UPDATE risk_scoring SET current_likelihood = ..., ... WHERE id = ...` (`includes/project_risk.php:123-130`) after `submit_risk_scoring()`; no transaction covering risk creation/scoring update.
  - `project_set_profiles()` delete+insert with no transaction (`includes/project_assessment.php:95-115`); failure mid-insert leaves missing/partial profiles.
  - `project_assessment_generate_risks()` partial generation/continue on failure (H-03).
  - `compliance_assignment_finalize()` updates audit status and assignment status, then creates finding outside an explicit transaction (`includes/compliance_assignment.php:600-615` region); a failure after status change could leave finalized assignment without expected finding (finding creation is idempotent by source key, but no atomic wrapper).
  - `project_update()` updates project row then calls `project_reclassify()` and writes audit log as separate operations (`includes/project_security.php:400-420` region).
- **Impact:** Partial writes and inconsistent domain state after errors; no rollback guarantees; callers cannot reliably distinguish success from silent failure in several paths.
- **Recommendation:** Use database transactions for multi-row/multi-service operations, parameterize all SQL, return explicit error objects, make integration hooks idempotent (compliance finalize already has source-id idempotency), and add fault-injection tests.

#### H-06 — No executed behavioral test evidence; all relevant automated tests mutate data and were skipped
- **Evidence:** See `PROJECT_MANAGEMENT_RISK_TEST_RESULTS.md` for the full list and fixture inspection. Relevant files include `tests/project_management_page_test.php`, `project_management_ui_integration_test.php`, `project_risk_integration_test.php`, `project_security_phase1_test.php`, `security_intake_phase2_test.php`, `security_assessment_phase3_test.php`, `findings_remediation_phase4_test.php`, `compliance_assignment_phase5_test.php`, `finding_reconciliation_phase6_test.php`, `security_gate_phase7_test.php`, `security_monitoring_phase8_test.php`, `reporting_phase9_test.php`. Static inspection found `INSERT`/`UPDATE`/`DELETE` fixture mutations in all. No tests were executed.
- **Impact:** Functional behavior, RBAC object-scope enforcement, CSRF/API-auth behavior, gate transactions/SoD, and rollback paths have no current executed behavioral confirmation. Prior reports in `docs/phases/` claim “PASS WITH FINDINGS” but are unverified documentation claims. Production readiness cannot be certified.
- **Recommendation:** Build an isolated test harness (dedicated test database/container, explicit test-only credentials, transactional cleanup), run the complete test suites plus new negative/transaction/CSRF/RBAC tests, and add CI quality gates. Do not treat documentation claims as test results.

### Medium

#### M-01 — API/session/CSRF auth model needs explicit deployment verification
- **Evidence:**
  - UI pages load `head.php:30 include_csrf_magic()` → `includes/functions.php:23175-23231` (`include_csrf_magic()` calls `csrf_init()` at end) → `vendor/simplerisk/csrf-magic/csrf-magic.php:424-430`: default `defer=false`, `rewrite=true`, so `csrf_check()` runs on POST and `csrf_ob_handler` injects hidden `__csrf_magic` tokens into POST forms (and JS rewrite config for jQuery AJAX). `projects/management.php` and `projects/detail.php` call `render_header_and_sidebar()` before POST handling; CSRF check occurs during header render.
  - `includes/api.php:168-203` `is_session_authenticated()` calls `csrf_init()` for authenticated sessions, so session-authenticated API v2 POST requests also trigger `csrf_check()`.
  - `api/v2/includes/api.php:68-102` `api_v2_is_authenticated()` accepts X-API-KEY only when `api_extra()` is enabled and `authenticate_key() !== false`; otherwise authenticated session or `check_system_token()`. No `function authenticate_key` definition was found in reviewed source (API Extra appears not present in repo); `check_system_token()` is in `includes/services.php:569`.
  - `includes/api_rbac.php:50-53` `api_rbac_user_id()` returns only `(int)($_SESSION['uid'] ?? 0)`. Non-session API auth paths must establish a session uid for RBAC to identify the actor; current source does not demonstrate that for API-key/system-token paths.
  - No live HTTP requests or auth tests were performed in this audit.
- **Impact:** If API Extra/non-session auth is enabled in production, authorization may fail closed (401/403) or behave differently than expected; session-cookie POST CSRF behavior relies on csrf-magic integration and should be regression-tested. Current read-only code review suggests UI CSRF protection is present, but deployment behavior is unverified.
- **Recommendation:** Document/enable the supported API auth mode; ensure every authenticated API path populates the RBAC actor identity; add CSRF/API-auth tests for session and key modes; verify SameSite/session cookie settings and avoid relying solely on ambient cookies for state-changing API calls.

#### M-02 — Reconciliation “apply” is a decision-record state transition only; no risk/CE mutation or UI linkage
- **Evidence:** `includes/finding_reconciliation.php:406-450` docblock states the actual Risk change (likelihood/impact/OCE) and CE recomputation are performed manually by the reviewer through the canonical Risk module (which invokes `compute_ce_pipeline()`); `reconciliation_apply()` validates the risk exists and belongs to the finding's project (`reconciliation_validate_risk()` at `:179-208` checks `risks.project_id === finding project`), requires reviewer identity/state/decision, then calls `reconciliation_set_state(..., 'applied')`. No code verifies the risk's L/I/CE was actually changed after `risk_change_required`, nor triggers `compute_ce_pipeline()`. Reconciliation has API routes only; no UI. There is a legacy `reconciliation` word only in unrelated `ce_state_reconcile` naming.
- **Impact:** A reviewer can mark a reconciliation “applied” without any enforced check that the Risk was updated or CE recomputed; no UI exists to guide the manual risk change or link it to the reconciliation; risk validation depends on `risks.project_id` pointer rather than `project_risks` (so linked risks created without `risks.project_id` would be rejected).
- **Recommendation:** Define the authoritative handoff: either enforce mutation verification (e.g., expected changed fields/version/timestamp or CE recompute event recorded) before `applied`, or explicitly require and display a risk-change reference; add UI for reconciliation; add tests verifying cross-project rejection and applied-state integrity.

#### M-03 — Broad project permission grants and SoD dependence on service checks
- **Evidence:**
  - 27 `project.*` permissions exist. Query of role grants for `project.%`:
    - Role 45 `RISK_MANAGER`: all 27 `project.*` (59 total role permissions).
    - Role 52 `RISK_TEAM`: all 27 `project.*` (112 total role permissions).
    - Role 47 `AUDITOR`: 7 `project.*` (`project.view`, `project.assessment.view`, `project.finding.view`, `project.monitoring.view`, `project.reconciliation.view`, `project.security_gate.evaluate`, `project.security_gate.view`; 11 total).
    - Role 44 `GLOBAL_ADMIN`: `is_system_admin=1`; `rbac_unified_permission_set()` returns all permission keys for system-admin scopes (`includes/rbac_unified.php:292-298`), 118 legacy role_permissions rows.
  - Live users: `user.value=9` (`admin`, legacy `role_id=1`) has `role_scopes` row 40 role 44 `GLOBAL_ADMIN GLOBAL` plus other scoped roles; `user.value=101` (`bacpn5`, legacy `role_id=21`) has 46 `role_scopes` rows (RISK_MANAGER GLOBAL role 45; RISK_TEAM role 52 GLOBAL + TEAM/CENTER scopes including team 2). Project 937 is `team_id=2`, `center_id=1`, `project_owner=101`, `technical_owner=9`.
  - Gate override has explicit SoD check rejecting `project_owner`/`business_owner` and requiring rationale (`includes/security_gate.php:1283-1338`); gate reopen requires rationale and terminal state (`:1343-1380`); gate decisions use guarded updates/transactions in reviewed portions.
- **Impact:** Broad combined grants (delete, assess, approve, override, apply reconciliation) mean least-privilege separation depends on service-level checks and individual workflow rules; RISK_TEAM/RISK_MANAGER can perform end-to-end lifecycle actions if API/UI permissions permit, increasing insider-risk exposure.
- **Recommendation:** Review role templates against least-privilege/SoD requirements; restrict `project.delete`, `project.security_gate.override`, and `project.reconciliation.apply` to separate roles where feasible; retain and test service-level SoD; document break-glass admin behavior.

#### M-04 — Operational UX limitations in project/risk search and sparse live adoption
- **Evidence:** Project names are encrypted; management search is numeric project id only (`projects/management.php:305`, `includes/project_security.php:713-716`). Project-risk list filters are risk level/status/treatment status; risk search by id/subject limited to linkable selection. Live data has only 1 project and 2 dangling relationship rows; all assessment/finding/reconciliation/gate/monitoring tables are empty. UI for project security is limited to Project Management, Project Detail (risk link actions + posture summaries), Portfolio/Posture reports, and compliance assignments. No dedicated UI for assessments/findings/gate/monitoring/reconciliation/reassessment.
- **Impact:** Users cannot operate most security lifecycle capabilities without direct API calls; encrypted-name search limitation degrades list usability for larger portfolios; empty live data means no observed operational workflow validation.
- **Recommendation:** Add lookup/search by decrypted display attributes or safer tokenized search if needed; build and test UI workflows for all Phase 3–8 capabilities; seed/demonstrate end-to-end lifecycle in staging (not production).

### Low

#### L-01 — `project_risk_unlink()` lacks the risk-scope check enforced by link
- **Evidence:** `project_risk_link()` calls `user_can_access_risk_in_scope($user_id, $risk_id)` (`includes/project_risk.php:176`); `project_risk_unlink()` checks project existence and `project_in_user_scope()` only (`:269-271`), then deletes by `(project_id, risk_id)` from `project_risks`. Callers (detail UI/API) require `project.update` and project scope.
- **Impact:** Low: an actor with project scope + `project.update` can delete a relationship row for a risk outside their risk scope if it was previously linked, though they cannot create such a link; inconsistent authorization parity.
- **Recommendation:** Add the same risk-scope check (or explicitly justify project-scope-only unlink) and test.

#### L-02 — `project_risk_repair_ce_context()` is unwired dead remediation code
- **Evidence:** Defined at `includes/project_risk.php:519-576`; grep across non-test source finds no callers. It repairs scoring context for linked risks (falls back to classification baseline, sets `risk_mode=RISK_BASED`).
- **Impact:** Legacy/broken scoring context for project-linked risks is not automatically repairable through a supported entry point; repair logic could drift from schema/model conventions.
- **Recommendation:** Wire behind an authorized admin CLI/API with dry-run/audit, or remove and replace with migration/repair tooling; add tests.

#### L-03 — Audit log synthetic ID convention in `audit_log.risk_id` risks namespace collision
- **Evidence:** `audit_log` has no `object_id` column (`DESCRIBE audit_log`: timestamp, risk_id, user_id, message, ip_address, user_agent, log_type, operation_id, field_name, old_value, new_value, lifecycle_stage). Project audit uses `risk_id = project_id + 2000` (`project_audit_log_object_id`), findings +3000, compliance assignments +4000, reconciliations +5000, gates +6000, monitoring by id per code; e.g., `log_type='project'` and `risk_id=2937` has 26 rows live (= project 937). Total audit_log rows = 277,615; log_type counts: project 6,299; finding 947; compliance_assignment 1,160; finding_reconciliation 594; security_gate 1,645; security_monitoring 2,276.
- **Impact:** Synthetic IDs are stored in the risk ID column, so risk-centric queries/reports against `audit_log` must filter by `log_type`; otherwise project/finding/etc. audit rows can collide with real risk IDs (especially with 598 risks and offset conventions). Audit traceability for project actions exists but is ambiguous without log_type filtering.
- **Recommendation:** Document and enforce log_type filters in all audit queries; long-term migrate to dedicated `object_type`/`object_id` columns; add tests for audit object ID mapping.

---

## 7. Integration Gaps Summary

1. **Project Detail ↔ Assessment generation:** generated risks go to `risks` + `project_assessment_to_risks` only, not `project_risks`; Project Detail risk list joins only `project_risks`, so generated risks do not appear there. Reporting uses the `OR` condition on `risks.project_id`, creating inconsistent views. (C-01, H-03)
2. **Project lifecycle ↔ Security Gate:** `project_update()`/`POST /projects` bypass gate; gate only implements `active`→`completed`; no UI for gate. (C-02, H-04)
3. **Project deletion ↔ Security artifacts/risk references:** API hard delete cascades tables with FKs, leaves no archive, and lacks FKs for profile links/assessment-to-risk rows; `risks.project_id` pointers could dangle. (H-01, H-02)
4. **Security Monitoring ↔ Scheduler:** no cron/worker wiring for due reviews or change detection; only manual `POST .../security-monitoring/detect` for changes; no automatic reassessment triggering. (H-04)
5. **Risk model consistency:** assessment generation uses `CONTROL_BASED`; project risk create uses `RISK_BASED`/`LI_BASED`; reconciliation depends on `risks.project_id` and manual Risk update/CE recomputation; report fallback OR joins two relationship mechanisms. (H-03, M-02)
6. **UI ↔ API parity:** full service/API route surface exists for phases 3–8, but UI entry points cover only project CRUD/detail risk actions/posture/portfolio/compliance assignments; assessments, findings, remediation/retest/evidence, reconciliation, gate, monitoring/reassessment are API-only. (H-04, M-04)
7. **Compliance finalize → finding hook:** `compliance_assignment_finalize()` calls `compliance_finding_from_result()` for finalized `Fail` results, creating a canonical `project_findings` row with `source_type='compliance'` and source provenance, idempotent by source_id; evidence upload uses `upload_compliance_files($findingId, 'finding', ...)` for findings and `upload_compliance_files($auditId, 'test_audit', ...)` for compliance test audit evidence. Transactional coupling is not wrapped in one transaction. (H-05; functional)
8. **Audit traceability:** synthetic `risk_id` offsets (`project_id + 2000`, finding +3000, etc.) are documented in services but stored in `audit_log.risk_id`; queries must filter `log_type`. (L-03)
9. **Database constraints:** several core tables rely on application-level checks; live orphans prove enforcement gaps. (C-01, H-02)

---

## 8. Production Readiness Conclusion

**NOT READY FOR PRODUCTION.**

The module cannot be approved for production because:

- **Critical data integrity is already violated** in the live database: 100% of project-risk relationship rows (2/2) reference missing risks, with no FK on `risk_id` and suppressed link errors/write-path fragmentation.
- **Critical governance control is bypassable:** lifecycle can be changed via generic project APIs outside the Security Gate; the gate is not enforced, API-only, and never exercised in live data.
- **Destructive deletion** of non-draft projects with full cascading loss of security artifacts is available via API and only prevented in the UI, with no retention/archive mechanism.
- **High-severity structural gaps** exist in assessment risk generation, missing FKs, non-atomic/error-swallowing writes, unscheduled monitoring, API-only workflows, and absence of executed behavioral tests.
- **No automated test has been executed** in this audit; all relevant tests mutate data and were skipped per policy. Static lint and read-only SQL/source review are insufficient to certify runtime behavior.

Production approval should require closure (or formally accepted, documented risk treatment with compensating controls) of all Critical and High findings, execution of the test suite in an isolated environment with evidence, and validation of key workflows end-to-end (project create → assessment → generated risk → finding/remediation → compliance finalize → reconciliation → gate decision → monitoring/reassessment → reporting).

---

## 9. Unverifiable Areas / Audit Limitations

- No automated test execution; all 12 relevant PHP test files skipped because they mutate fixtures. See `PROJECT_MANAGEMENT_RISK_TEST_RESULTS.md`.
- No live UI or API request/response testing, including session/CSRF/API-key/system-token authentication, because authenticated requests could mutate data; CSRF/auth conclusions are static code-review only.
- No gate/monitoring/finding/reconciliation/assessment workflow has live data (0 rows in those tables); only schema, seeds, and code paths were inspected.
- No runtime race/concurrency or fault-injection verification of transactions/guarded updates; reviewed code shows some guarded updates/transactions (gate decisions) and several missing transactions (project-risk, assessment generation, profiles), but behavior under failure was not executed.
- No production infrastructure/cron/queue inspection outside the repository and Docker DB; repository cron list lacks monitoring, but external schedulers (if any) were not visible to this audit.
- Encrypted project names and limited live data mean UI search/display behavior was not exercised beyond code inspection.
- Live DB snapshot values are point-in-time read-only queries from the container at audit time; no data was changed by this audit.

---

## 10. Deliverables and Non-Modification Confirmation

All deliverables are new Markdown files at `/Users/code_prj/mbrisk/code-mbrisk`:

1. `PROJECT_MANAGEMENT_RISK_FULL_AUDIT_REPORT.md` (this report)
2. `PROJECT_MANAGEMENT_RISK_SOURCE_INVENTORY.md`
3. `PROJECT_MANAGEMENT_RISK_DATABASE_AUDIT.md`
4. `PROJECT_MANAGEMENT_RISK_FUNCTIONAL_MATRIX.md`
5. `PROJECT_MANAGEMENT_RISK_INTEGRATION_AUDIT.md`
6. `PROJECT_MANAGEMENT_RISK_RBAC_SECURITY_AUDIT.md`
7. `PROJECT_MANAGEMENT_RISK_TEST_RESULTS.md`
8. `PROJECT_MANAGEMENT_RISK_REMEDIATION_ROADMAP.md`

No existing report was overwritten. No source code, schema, migration, database row, test record, permission, configuration, environment variable, or dependency was changed. No destructive test or remediation was performed. Audit stops here pending separate approval for any remediation.
