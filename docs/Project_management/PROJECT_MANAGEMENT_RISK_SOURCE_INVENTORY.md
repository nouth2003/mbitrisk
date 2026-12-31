# Project Management Risk Module — Source Inventory

**Audit Date:** 2026-12-15
**Repository:** `/Users/code_prj/mbrisk/code-mbrisk`
**Mode:** Read-only inventory; no files modified, no tests executed.

---

## 1. Purpose and Inventory Method

This inventory lists the application source files, migrations, migrations-apply scripts, test files, and prior documentation relevant to the Project Management / Project–Risk security module. Findings are recorded in `PROJECT_MANAGEMENT_RISK_FULL_AUDIT_REPORT.md`; this document is evidence of what was inspected and its role.

Inspection methods:
- Source reading/grep/static review of file contents.
- PHP syntax lint via `docker exec mbrisk-web ... php -l` for reviewed project/security/API/report files (all passed; no syntax errors).
- Migration DDL review.
- Test static inspection only (tests are mutating and were **not executed**).
- No source edits, config edits, dependency changes, or DB writes.

Repository note: `git status --short` showed repository files as untracked and `git log` had no commit history visible; this audit created only the requested Markdown reports after verifying none existed. No existing report was overwritten.

---

## 2. Application Entry Points (UI)

| File | Role | Key Symbols / Evidence |
|---|---|---|
| `projects/management.php` | Project management list/filter/create/edit/delete UI | `render_header_and_sidebar(...)` first (`:16`); RBAC gate `project.view` (`:32-37`); action flags `project.create/update/delete` (`:39-41`); scope-aware center/team/owner options (`:43-150`); POST actions `pm_create` (`:159-175`), `pm_update` (`:177-198`, explicitly unsets `lifecycle_stage` at `:184`), `pm_delete` (`:200-213`, guarded to `draft` lifecycle); GET filter fields `search`, `lifecycle_stage`, `classification`, `center_id`, `team_id`, `project_owner`, `project_type` (`:303-355`); search placeholder `Search (project id)` (`:305`); create modal fields (`:434-556`), edit modal (`:560-680`), delete modal (`:691-713`). Docblock claims Security Gate is authoritative lifecycle path and lifecycle displayed read-only. |
| `projects/detail.php` | Project Detail hub: read-only posture sections + Project↔Risk create/link/unlink actions | `render_header_and_sidebar` first (`:16`); `project.view` gate (`:37-41`); `project_in_user_scope` (`:45-49`); `$canUpdateProject = rbac_can($uid, 'project.update')` (`:51`); POST actions `pr_create` (`:53-57`), `pr_link` (`:59-63`), `pr_unlink` (`:65-69`); posture via `security_report_project_posture()` (`:72`); project-risk list via `project_risk_list()` (`:84`); GET risk filters `risk_level`, `status`, `treatment_status` (`:75-80`); risk filter form (`:747`), unlink form (`:802`), create/link forms (`:846`, `:870`). No other POST workflow forms. |
| `reports/security_posture.php` | Read-only single-project security posture report UI | Requires `project.view` (`:25-29`) and `project_in_user_scope` (`:33-36`); calls `security_report_project_posture()` (`:38`); reads latest gate evaluation for failed criteria (`:49-55`); renders lifecycle/classification/gate/monitoring/risk/CE/controls/compliance/findings/reconciliation/gate/monitoring/reassessment summaries; links to detail/management/portfolio. |
| `reports/security_portfolio.php` | Read-only portfolio security posture report UI | `project.view` gate (`:24-28`); `security_report_portfolio()` with filters (`:30-37`); optional posture if `security_report_project_authorized()` (`:39-43`); renders aggregate cards and project table; links from sidebar. |
| `compliance/assignments.php` | Compliance assignment workflow UI (create/start/submit/review/finalize/reopen) | Calls `render_header_and_sidebar(..., ['check_compliance' => true])` (`:7`); `compliance.view` gate (`:20-24`); POST handlers `ca_create`, `ca_start`, `ca_submit`, `ca_review`, `ca_finalize`, `ca_reopen` (`:25-55`) delegating to `compliance_assignment_*`; lists assignments/projects/tests; linked from sidebar (`sidebar.php:279`). |
| `reports/projects.php` | Legacy SimpleRisk report page (`get_risk_table(5)`) | Legacy project report, not the Project Security domain; included in inventory for disambiguation. |
| `reports/projects_and_risks.php` | Legacy report (`get_projects_and_risks_table()`) | Legacy; not the Project Security UI. |
| `sidebar.php` | Navigation | Project Management menu `can_show_sidebar_menu('project_management', ...)` (`:289`) → `../projects/management.php` (`:297`); compliance assignments link (`:279`); `../reports/security_portfolio.php` (`:320`). |
| `includes/sidebar_visibility.php` | Sidebar menu authorization | `case 'project_management'` requires `rbac_can($user_id, 'project.view')` (`:147-149`). |
| `head.php`, `header.php`, `includes/renderutils.php` | Page chrome/security bootstrap | `head.php:30 include_csrf_magic()`; `header.php:6 require .../includes/csrf.php`; `header.php:1043` exposes CSRF token to JS; `includes/renderutils.php` provides `render_header_and_sidebar()` used by project/report pages. |

---

## 3. Core Service / Domain Libraries

| File | Role | Key Symbols / Evidence |
|---|---|---|
| `includes/project_security.php` | Canonical project CRUD, scope resolution, lifecycle, assessments CRUD/state transitions, audit ID convention | Lifecycle constants; `project_get`, `project_create` (`:256-318`, accepts/validates caller `lifecycle_stage` default draft), `project_update` (`:325-420`, accepts `lifecycle_stage` with enum validation, no gate check), `project_delete` (`:423-447`, hard `DELETE FROM projects`, no lifecycle guard/transaction/archive), `project_list` (`:673+`, filters including search by project id only at `:713-716`), `project_in_user_scope` (`:196-207`, `rbac_can_access_scope`), assessment functions `project_assessment_create/get/list/update/submit` (`:449-661`), audit offset via `project_audit_log_object_id`. |
| `includes/project_intake.php` | Security intake validation/extraction and classification helpers | Included by `project_security.php`/`project_assessment.php`; validates intake enum fields; used by `project_create`/`project_update` (`project_intake_extract`). Fields: internet exposure, criticality, third party, cloud, AI used, privileged access, etc. (see management create/edit forms `projects/management.php:500-540`, `:631-671`). |
| `includes/project_assessment.php` | Profiles, assessment templates, control resolution, assessment risk generation | `project_profiles_list/validate/get/set_profiles` (`:41-118`); `project_assessment_templates_list/get/set_template` (`:126-211`); `project_assessment_resolve_control` (`:213`); `project_assessment_assign_control` (`:259-285`, inserts `risk_control_effectiveness` planned control); `project_assessment_risk_li` (`:288`); `project_assessment_generate_risks` (`:311-437`: no transaction/status guard, `submit_risk(... 'CONTROL_BASED' ...)` at `:390`, `submit_risk_scoring` at `:398`, inserts only `project_assessment_to_risks` at `:416-425`, silently `continue`s on failed risk creation, logs project audit); `project_assessment_risks` (`:450`). `project_set_profiles()` delete+insert without transaction (`:95-115`). |
| `includes/project_risk.php` | Project↔Risk relationship service | `project_risk_submit_new` (`:53-127`, canonical `submit_risk(... 'RISK_BASED', 'LI_BASED', 0)`, seeds `submit_risk_scoring`, raw SQL `UPDATE risk_scoring` current/target at `:123-130`); `project_risk_audit` (`:139`); `project_risk_link` (`:155-210`, project/scope/type/risk-scope checks, duplicate check, try/catch swallowing insert exception returns `error => null`); `project_risk_create` (`:221-246`, create + link without transaction); `project_risk_unlink` (`:258-288`, project scope only, no risk-scope check); `project_risk_list` (`:299-390`, `INNER JOIN risks` on `project_risks`, batched controls/treatments); `project_risk_get` (`:450`); `project_risk_owner_options` (`:467`); `project_risk_repair_ce_context` (`:519-576`, unwired repair helper); `project_risk_search` (`:578+`, excludes linked risks). |
| `includes/project_findings.php` | Findings, remediation, retest, review/close/reopen workflow and audit | `finding_audit_log_object_id` (+3000 offset), `finding_transition_allowed`, `finding_get/list`, `finding_validate_reference` (validates risk/assessment/control references against project), `finding_create` (`:199-315`, inserts `project_findings`, validates references, duplicate handling/source), `finding_update` (`:316`), `finding_set_status` (`:409`), `finding_assign` (`:447`), `finding_remediation_create/update/list` (`:483-660`), `finding_retest` (`:684`), `finding_review` (`:725`), `finding_close` (`:757`), `finding_reopen` (`:770`). Relies on API/controller layer for RBAC/scope. |
| `includes/compliance_assignment.php` | Compliance assignment lifecycle integrated with canonical findings | `compliance_assignment_audit_object_id` (+4000 offset), `compliance_assignment_create/update/get/list/validate` (`:266-360`), `set_status/start/submit/review/finalize/reopen` (`:363-730`), `compliance_assignment_submit` uploads evidence with `upload_compliance_files($auditId,'test_audit',...)` (`:509`); `compliance_assignment_finalize` (`:573-625`) sets status finalized, if `test_result === 'Fail'` invokes `compliance_finding_from_result()` (`:627-680`) which idempotently creates a canonical `project_findings` row from compliance result (`source_type='compliance'`, `source_id=result_id`) and maps control_id/risk_id provenance; reopen supported. |
| `includes/finding_reconciliation.php` | Finding↔Risk reconciliation workflow | `reconciliation_audit_object_id` (+5000 offset), transition map (`:29-30`), `reconciliation_get/list`, `reconciliation_validate_risk` (`:179-208`: risk must exist and `risks.project_id === finding project project_id`), `reconciliation_user_in_project_scope` (`:209`), `reconciliation_create` (`:227`), `set_state/start/decision` (`:287-405`), `reconciliation_apply` (`:418-450`: validates risk in project, requires assigned reviewer, `risk_change_required` state/decision, then sets state `applied`; does **not** mutate risk/CE — docblock states reviewer performs risk update via canonical module which invokes `compute_ce_pipeline()`). |
| `includes/security_gate.php` | Security gate policy evaluation, state machine, decisions, SoD, lifecycle milestone | `security_gate_transition_allowed` (`:108`), default policy load, `security_gate_project_risk_rank` (`:478+`, uses `risks.project_id`), `security_gate_evaluate` (`:841`), `security_gate_create` (`:920`), `security_gate_apply_lifecycle_transition` (`:1014-1035`, milestone only `active`→`completed` at `:65`), `security_gate_start_review` (`:1097`), `approve/conditional/block` (`:1138-1167`), `security_gate_decide` (`:1182+`, guarded update + transaction/SoD per reviewed sections), `security_gate_override` (`:1283-1338`, rationale required, non-terminal only, project/business owner rejected, transaction + guarded update + lifecycle transition, audit), `security_gate_reopen` (`:1343-1380`, rationale required, terminal states only, guarded update), `security_gate_derived_status` (`:1389+`). |
| `includes/security_monitoring.php` | Monitoring, trigger engine, snapshots, reassessment workflow | `security_monitoring_create` (`:553`), `security_monitoring_detect_changes` (`:837`), `security_monitoring_detect_due_reviews` (`:1055`), `security_reassessment_create` (`:1319`), `security_reassessment_complete` (`:1623`), plus API handlers. Read-only integration with risks/CE/controls/findings/reconciliation. |
| `includes/security_reporting.php` | Reporting projections (portfolio, projects, posture, risks, CE, compliance, findings, reconciliation, gates, monitoring, exceptions) | Scope/project authorization helpers (`:37-71`); `security_report_risk_project_condition()` (`:149-160`) uses `(r.project_id = expr OR r.id IN (SELECT pr.risk_id FROM project_risks pr WHERE pr.project_id = expr))`; `security_report_portfolio` (`:195`), `security_report_projects` (`:397`), `security_report_project_posture` (`:494-705`), `security_report_risks` (`:705+` with `r.project_id > 0 OR linked` filter at `:716`), additional report functions through `:800+`. Read-only; never computes CE/risk. |
| `includes/risk_delete_integrity.php` | Risk deletion dependency policy/cleanup/retention | Policy lists `project_risks` and `project_assessment_to_risks` under `delete` (`:50-51`); retains `finding_risk_reconciliations` and `project_findings` (`:89-90`); used by risk deletion paths. Live dangling `project_risks` rows demonstrate existing orphans despite delete list. |
| `includes/rbac_unified.php` | Unified RBAC permission/scope resolution | Loads `role_scopes` + `role_permissions`; system admin scopes return all permission keys (`:292-298`); `rbac_can()` (`:402-437`); `rbac_unified_is_system_admin()` (`:466-480`); `rbac_authorize()` (`:563+`); scope checks via `rbac_scope.php`. |
| `includes/api_rbac.php` | API RBAC adapter | `api_rbac_user_id()` returns `$_SESSION['uid'] ?? 0` (`:50-53`); `api_rbac_can/require/require_any`; aliases for legacy keys; denial logging. |
| `includes/csrf.php` | Application CSRF token helpers | `generate_csrf_token()`, `validate_csrf_token()`, `get_csrf_token()`, `csrf_token_field()`; fallback to `csrf_check(false)` for `__csrf_magic`. |
| `includes/functions.php` | Core SimpleRisk functions incl. CSRF magic bootstrap and legacy helpers | `include_csrf_magic()` (`:23175-23231`) configures rewrite-js and calls `csrf_init()`; `csrf_startup()` sets frame-breaker off for local/iframe; legacy `get_project_risks()` (`:13787`), etc. |
| `includes/api.php`, `api/v2/includes/api.php`, `api/v2/index.php` | API bootstrap/auth/routes | `is_session_authenticated()` (`includes/api.php:168-205`, calls `csrf_init()` after session auth); `api_v2_is_authenticated()` (`api/v2/includes/api.php:68-102`, API Extra key if enabled, session, system token, questionnaire get token); `api_v2_check_permission()` (`:52-64`); route registration `api/v2/index.php:336-405` for projects/assessments/findings/gate/monitoring/reassessments/project-risks, `:318-334` compliance assignments/reconciliations, `:117-127` reports. |

---

## 4. API v2 Handler Files

| File | Domain / routes | Notes |
|---|---|---|
| `api/v2/includes/projects.php` | Projects, classification, profiles, assessments, risk generation, findings/remediation/retest/evidence | Enforces per-endpoint permission (`api_v2_check_permission`) and project resource scope (`rbac_authorize(..., api_v2_project_resource($project), true)`). Handlers: `api_v2_projects_list/create/get/update/delete`, classification config/classification/classify/override, profiles get/set, templates list/get, assessments list/get/create/update/submit, generate (`:561-585`, also requires `submit_risks`), assessment risks list, findings list/create/get/update/assign/remediation create/update/retest/review/close/reopen/evidence. `PUT`/body input handling uses `$_POST` with `input()` fallback (`:186-193`). Finding context validates finding belongs to path project (`:596-617`). Evidence upload uses `upload_compliance_files($findingId, 'finding', $_FILES['file'])` (`:845-868`). |
| `api/v2/includes/project_risks.php` | Project↔Risk list/search/get/create/link/unlink | `api_v2_project_risk_context()` loads project + `rbac_authorize`; list/search/get require `project.view`; create/link/unlink require `project.update`; delegates to `project_risk_*` service. |
| `api/v2/includes/security_gates.php` | Security Gate routes | Permissions map: get `project.security_gate.view`; create `review`; evaluate `evaluate`; submit/start-review `review`; approve/conditional/block `approve`; override `override`; reopen `review`. Scope authorization via project resource. |
| `api/v2/includes/security_monitoring.php` | Monitoring & reassessment routes | Permissions: get `project.monitoring.view`; create/suspend/resume/detect/evidence/... `manage` etc.; suspend/resume/manage; detect calls `security_monitoring_detect_changes` (`:128-143`); reassessments create/assign/start/submit/evidence `reassess`; review/gate-reentry `review`; cancel `manage`. No route for `security_monitoring_detect_due_reviews()` found. |
| `api/v2/includes/reconciliations.php` | Reconciliation routes | `project.reconciliation.view` for list/get; `review` for create/start/decision; `apply` for apply; context enforces project scope; delegates to `finding_reconciliation.php`. |
| `api/v2/includes/compliance_assignments.php` | Compliance assignment routes | Uses `compliance.view/assign/finalize`-level checks and assignment context; delegates `compliance_assignment_*`; UI also exists at `compliance/assignments.php`. |
| `api/v2/includes/reports.php` | Report API routes | Read-only reporting endpoints; permission checks per handler (project/report permissions); delegates `security_reporting.php`. |
| `api/v2/includes/api.php` | API v2 auth/permission helpers | `api_v2_check_permission`, `api_v2_is_authenticated`, JSON helpers. |

---

## 5. Database Migrations (Relevant)

| Migration | Relevant contents |
|---|---|
| `database/migrations/126_project_security_foundation.sql` | Adds project scope/lifecycle (`projects.center_id`, `team_id`, `lifecycle_stage` applied by script per comment), creates `project_security_assessments` with `fk_psa_project` CASCADE, creates `project_scope_backfill_report_126`, inserts `project.*` + `project.assessment.*` permissions, creates “Project Security” permission group, grants role permissions (later queries confirmed live 27 `project.*` permissions and role grants). |
| `database/migrations/127_security_intake.sql` | Security intake fields/classification support (referenced by `includes/project_intake.php`). |
| `database/migrations/128_security_assessment.sql` | Creates `project_security_profiles` (6 seeded), `project_security_profile_links` (project_id/profile_code, no FK), `project_assessment_templates` (1 seeded), `project_assessment_template_items`, `project_assessment_to_risks` (no FK). |
| `database/migrations/129_findings_remediation.sql` | Creates `project_findings`, `project_finding_remediations`, `project_finding_retests`; adds `project_assessment_to_risks.control_resolution/control_id`. Live FKs only to projects/findings. |
| `database/migrations/130_compliance_integration.sql` | Compliance assignments integration; live `compliance_assignments` FKs: assessment_id SET NULL, project_id CASCADE. |
| `database/migrations/131_risk_ce_reconciliation.sql` | Creates `finding_risk_reconciliations` (FK finding_id CASCADE, no FK risk_id/project_id; unique finding_id,risk_id). |
| `database/migrations/132_security_gate.sql` | Creates `security_gate_policies`, `security_gate_criteria` (policy FK CASCADE), `security_gates` (project FK CASCADE, policy FK RESTRICT, unique project_id), `security_gate_evaluations` (gate FK CASCADE), `security_gate_conditions` (gate FK CASCADE); seeds default policy `DEFAULT`, 9 criteria, gate permissions/grants. Live counts: policies=1, criteria=9, gates=0. |
| `database/migrations/133_security_monitoring.sql` | Creates `security_monitoring_policies`, `security_monitoring_triggers` (policy FK CASCADE), `security_monitoring` (project FK CASCADE, policy FK RESTRICT, unique project_id), `security_posture_snapshots` (monitoring FK CASCADE), `security_reassessment_requests` (monitoring FK CASCADE), `security_reassessment_triggers` (monitoring FK CASCADE, request FK SET NULL, unique dedup); seeds policy `DEFAULT` + 10 triggers and monitoring permissions/grants. Live counts: policies=1, triggers=10, monitoring=0, snapshots=0, requests=0, triggers rows=0. |
| `database/migrations/134_project_risks.sql` | Creates `project_risks` (only `fk_pr_project` CASCADE; comment explicitly “risk_id has NO FK (legacy risk-table convention; index only)”), unique `(project_id,risk_id)`, index `idx_pr_risk(risk_id)`, backfills from existing `risks.project_id > 0`. |
| `database/migrations/135_organization_hierarchy.sql` (+ mapping/rollback) | Organization hierarchy (scope support); not modified/audited beyond inventory. |
| `database/migrations/136_risk_deletion_integrity.sql` (+ rollback), `137_risk_deletion_idempotency.sql` (+ rollback) | Risk deletion integrity/idempotency; linked to `includes/risk_delete_integrity.php` policy listing `project_risks`/`project_assessment_to_risks` delete and retaining findings/reconciliations. |
| `database/migrations/138_team_audit_log.sql`, `139_risk_review_snapshot_archive.sql`, `140_rbac_scope_audit.sql`, `141_review_cycle_retention.sql` (+ rollbacks) | Adjacent retention/audit/RBAC migrations; reviewed for schema/context only. |

Migration apply scripts present for 126–140 under `scripts/apply_migration_*.php` (126,127,128,129,130,131,132,133,134,135,136,137,138,139,140). They were **not executed** during audit.

---

## 6. Test Files (Inspected Statically Only — NOT EXECUTED)

All following test files were inspected statically and found to contain INSERT/UPDATE/DELETE fixture mutations; none were executed:

| Test File | Related Phase/Capability | Execution Status |
|---|---|---|
| `tests/project_management_page_test.php` | Project management UI/page | NOT EXECUTED — mutating fixtures |
| `tests/project_management_ui_integration_test.php` | Management UI integration | NOT EXECUTED — mutating fixtures |
| `tests/project_risk_integration_test.php` | Project↔Risk integration (P6) | NOT EXECUTED — mutating fixtures |
| `tests/project_security_phase1_test.php` | Phase 1 foundation | NOT EXECUTED — mutating fixtures |
| `tests/security_intake_phase2_test.php` | Phase 2 intake/classification | NOT EXECUTED — mutating fixtures |
| `tests/security_assessment_phase3_test.php` | Phase 3 assessment/risk generation | NOT EXECUTED — mutating fixtures |
| `tests/findings_remediation_phase4_test.php` | Phase 4 findings/remediation | NOT EXECUTED — mutating fixtures |
| `tests/compliance_assignment_phase5_test.php` | Phase 5 compliance assignments/finalized FAIL | NOT EXECUTED — mutating fixtures |
| `tests/finding_reconciliation_phase6_test.php` | Phase 6 finding-risk reconciliation | NOT EXECUTED — mutating fixtures |
| `tests/security_gate_phase7_test.php` | Phase 7 security gate | NOT EXECUTED — mutating fixtures |
| `tests/security_monitoring_phase8_test.php` | Phase 8 monitoring/reassessment | NOT EXECUTED — mutating fixtures |
| `tests/reporting_phase9_test.php` | Phase 9 reporting | NOT EXECUTED — mutating fixtures |

See `PROJECT_MANAGEMENT_RISK_TEST_RESULTS.md` for detailed side-effect inspection and static/read-only verification results.

---

## 7. Prior Documentation / Phase Reports Reviewed

The following earlier documents exist and make phase-level implementation claims; they were treated as claims, not executed test evidence:

- `docs/project_security_compliance_audit.md`
- `docs/phases/PHASE_8_IMPLEMENTATION_REPORT.md` (claims Phase 8 “PASS WITH FINDINGS”; monitoring/reassessment/trigger engine/CE read-only)
- `docs/phases/PHASE_9_IMPLEMENTATION_REPORT.md` (claims Phase 9 “PASS WITH FINDINGS”; portfolio/posture/report projections)
- `docs/architecture/project_risk_integration.md`
- `docs/architecture/project_management_ui_integration.md`
- `docs/phases/P6_PROJECT_RISK_INTEGRATION_REPORT.md`
- Repository root prior audit/readiness reports (`PHASE_0…PHASE_7`, `POST_IMPLEMENTATION_*`, `REMEDIATION_*`, etc.) — existing files left untouched.

Discrepancies between claims and current code/live state are recorded in the full audit (notably live dangling `project_risks`, gate lifecycle bypass, monitoring not scheduled, API-only workflows, missing FKs, no executed tests).

---

## 8. Read-Only Verification Commands Used

Representative commands (read-only/inspection only; no state changes):
- UI/route coverage: `grep -rn "project_set_profiles|project_assessment_|finding_|reconciliation_|security_gate_|security_monitoring_|project_risk_|..." --include='*.php' ...` over `projects`, `reports`, `compliance`, `sidebar.php`, etc.
- PHP lint: `docker exec mbrisk-web sh -lc 'cd /var/www/simplerisk && php -l "<file>"'` for reviewed PHP files (all passed).
- Read-only DB: `docker exec mbrisk-db mysql -umbriskuser -p... mbriskdata -e "SELECT/SHOW/DESCRIBE ..."` (row counts, FK map, role grants, project/risk rows, audit counts, seed/policy data).
- Test side-effect inspection: grep/read of `tests/*` files (no execution).
- Target report existence check: `ls PROJECT_MANAGEMENT_RISK_*.md` returned none before creating the eight new deliverables.

---

## 9. Source Inventory Conclusion

The source tree implements broad coverage across Phases 1–9 with API routes, service functions, migrations, UI for project CRUD/detail/posture/portfolio/compliance assignments, and a large set of mutating tests. The inventory supports the audit conclusions in `PROJECT_MANAGEMENT_RISK_FULL_AUDIT_REPORT.md`: implementation breadth is real, but critical integrity/governance gaps, API/UI paradigm divergence, missing constraints/scheduling, and absence of executed tests prevent production readiness. No source was modified during this inventory.
