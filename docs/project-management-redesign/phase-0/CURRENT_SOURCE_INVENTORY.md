# Phase 0 — Current Source Inventory

**Audit Date:** 2026-12-16
**Mode:** Read-only inventory. No files modified, no tests executed.

This inventory extends the 2026-12-15 inventory (`docs/Project_management/PROJECT_MANAGEMENT_RISK_SOURCE_INVENTORY.md`) with the **Control Library and CE pipeline** domain, which is the primary new focus of this redesign. It records file path, purpose, key symbols, dependencies, tables accessed, and implementation status.

---

## 1. Project Management Domain (UI)

| File | Purpose | Key symbols / evidence |
|---|---|---|
| `projects/management.php` | Project CRUD list/filter/create/edit/delete UI | `render_header_and_sidebar` first; `project.view` gate (`:32-37`); action flags `project.create/update/delete` (`:39-41`); `pm_create/pm_update/pm_delete` POST handlers; edit POST unsets `lifecycle_stage` (`:184`); delete restricted to `draft` in UI (`:204`,`:401`); search "Search (project id)" (`:305`) |
| `projects/detail.php` | Project Detail hub: posture summaries + Project↔Risk create/link/unlink | `project.view` gate (`:37-41`); `project_in_user_scope` (`:45-49`); POST `pr_create/pr_link/pr_unlink` gated on `project.update` (`:53-68`); `project_risk_list()` (`:84`); risk filter (`:747`), unlink form (`:802`), create/link forms (`:846`,`:870`). No other workflow UI. |
| `reports/security_posture.php` | Single-project posture report | `project.view` + scope (`:25-36`); `security_report_project_posture()` (`:38`); read-only |
| `reports/security_portfolio.php` | Portfolio posture report | `project.view` gate (`:24-28`); `security_report_portfolio()`; read-only |
| `compliance/assignments.php` | Compliance assignment workflow UI | `compliance.view` gate; POST `ca_create/start/submit/review/finalize/reopen` |
| `sidebar.php` | Navigation | Project Management (`:289-297`), compliance assignments (`:279`), security portfolio (`:320`) |
| `includes/sidebar_visibility.php` | Menu authorization | `project_management` requires `project.view` (`:147-149`) |

## 2. Project Management Domain (Services)

| File | Purpose | Tables accessed | Status |
|---|---|---|---|
| `includes/project_security.php` | Project CRUD, scope, lifecycle, assessment CRUD, audit ID convention | `projects`, `project_security_assessments`, `audit_log` | Implemented; C-02/H-01 defects |
| `includes/project_intake.php` | Intake validation/classification | `projects` | Implemented |
| `includes/project_assessment.php` | Profiles, templates, control resolution, risk generation | `project_security_profiles`, `project_security_profile_links`, `project_assessment_templates`, `project_assessment_template_items`, `project_assessment_to_risks`, `risks`, `risk_scoring`, `risk_control_effectiveness`, `framework_controls`, `framework_control_mappings` | Partial (H-03) |
| `includes/project_risk.php` | Project↔Risk relationship | `project_risks`, `risks`, `risk_scoring`, `risk_control_effectiveness` | Partial (C-01/L-01/L-02) |
| `includes/project_findings.php` | Findings/remediation/retest | `project_findings`, `project_finding_remediations`, `project_finding_retests`, `audit_log` | API-only |
| `includes/compliance_assignment.php` | Compliance assignment → finding | `compliance_assignments`, `project_findings`, `files` | UI+API (H-05) |
| `includes/finding_reconciliation.php` | Finding↔Risk reconciliation | `finding_risk_reconciliations`, `risks` | API-only (M-02) |
| `includes/security_gate.php` | Gate policy/evaluate/decide/override/reopen | `security_gates`, `security_gate_policies`, `security_gate_criteria`, `security_gate_evaluations`, `security_gate_conditions`, `projects` | Partial (C-02/H-04) |
| `includes/security_monitoring.php` | Monitoring/reassessment | `security_monitoring`, `security_monitoring_policies`, `security_monitoring_triggers`, `security_posture_snapshots`, `security_reassessment_requests`, `security_reassessment_triggers` | Partial (H-04) |
| `includes/security_reporting.php` | Read-only reporting projections | (reads) `projects`, `risks`, `project_risks`, `risk_control_effectiveness`, etc. | Implemented read-only |
| `includes/risk_delete_integrity.php` | Risk deletion dependency policy | (policy lists) `project_risks`, `project_assessment_to_risks`, `project_findings`, `finding_risk_reconciliations` | Implemented |

## 3. CE Pipeline (Canonical Engine)

| File | Purpose | Key symbols |
|---|---|---|
| `includes/ce_pipeline.php` | **Immutable SSOT CE pipeline** | `compute_ce_pipeline()` (`:50`); `compute_ce_pipeline_current/target/simulation` (`:127/:142/:157`); `compute_ce_pipeline_stages()` (`:291`); `compute_ce_pipeline_axis()` (`:368`); `ce_pipeline_row_oce()` (`:489`); aggregation `ce_aggregate_product_safeguarded`; constants `CE_PIPELINE_MODE='phase4_unified'`, `CE_PIPELINE_AGGREGATION='multiplicative_independent'`; "DE is never used" |
| `includes/ce_risk_calculator.php` | Current+target CE wrapper | `ce_risk_compute_current_and_target` → `compute_ce_pipeline_stages` + `ce_build_leg` (`:82`) |
| `includes/ce_risk_scoring.php` / `ce_risk_scoring_v2.php` | Risk scoring orchestration | call `compute_ce_pipeline_stages/axis` |
| `includes/ce_compute_ce.php` | Residual CE adapter (axis) | `compute_ce_pipeline_axis()` (`:299`) |
| `includes/ce_import_helper.php` | CE import/recompute | `compute_ce_pipeline_for_risk()` (`:919`) alias; `ce_import_compute_ce_pipeline()` (`:859`) |
| `includes/ce_risk_controls_engine.php` | Control set → CE recompute | `compute_ce_pipeline(['controls'=>…, 'stage'=>'simulation'])` (`:428-429`) |
| `includes/ce_likelihood_impact.php` | Per-row OCE field readers | `ce_row_control_effectiveness_likelihood/impact` (used by `ce_pipeline_row_oce`) |
| `includes/ce_aggregation_safeguards.php` | Multiplicative aggregation with safeguards | `ce_aggregate_product_safeguarded` |
| `includes/ce_scale.php` | CE sanitization/normalization | `ce_sanitize_ce_i` |
| `includes/ce_target_policy.php` | Target non-degradation policy | `ce_target_degradation_allowed()` |

## 4. Control Library Domain

| File | Purpose | Tables | Status |
|---|---|---|---|
| `includes/ce_control_library_db.php` | CE control library CRUD/schema ensure | `ce_control_library`, `ce_control_library_translations`, `ce_control_library_class`, `ce_control_library_csf_function`, etc. | Implemented (curated 37 ISO 27001:2022 controls) |
| `includes/ce_control_library_seed.php` | Seed ISO controls | `ce_control_library` | Implemented |
| `includes/ce_control_library_import.php` | Control import | `ce_control_library` | Implemented |
| `includes/ce_control_library_translations.php` | Control translations | `ce_control_library_translations` | Implemented |
| `includes/control_library.php` | Control library UI/helpers | `control_catalog`, `framework_controls`, `control_definitions` | Implemented |
| `includes/ce_iso_control_library.php` | ISO control library adapter | `ce_control_library` | Implemented |
| `includes/ce_control_recommendations.php` | **Risk-level** control recommendation | `recommend_controls_for_target(int $risk_id)` (`:405`) | Risk-level only; **no project-level recommendation** |
| `includes/ce_control_recommendations_ui.php` | Recommendation UI | `ce_get_recommended_controls(int $risk_id)` | Risk-level UI |
| `includes/ce_control_lifecycle.php` / `includes/control_lifecycle.php` | Control lifecycle (draft/active/deprecated) | `framework_controls.lifecycle_status`, `ce_control_library.status` | Implemented |

## 5. API v2 Route/Handler Map

| File | Domain | Notes |
|---|---|---|
| `api/v2/index.php` | Router/auth bootstrap | `api_v2_is_authenticated()` (`:55`); route registration `:117-127` (reports), `:318-334` (compliance/reconciliations), `:336-405` (projects/assessments/findings/gate/monitoring/project-risks) |
| `api/v2/includes/api.php` | Auth/permission helpers | `api_v2_is_authenticated()` (`:68-102`), `api_v2_check_permission()` (`:52-64`) |
| `api/v2/includes/projects.php` | Project/assessment/findings/classification | `api_v2_projects_*`, `api_v2_project_resource()` (`:64-77`) |
| `api/v2/includes/project_risks.php` | Project↔Risk routes | `api_v2_project_risk_context()` |
| `api/v2/includes/security_gates.php` | Gate routes | permission map per action |
| `api/v2/includes/security_monitoring.php` | Monitoring/reassessment routes | `detect` calls `security_monitoring_detect_changes` (`:128-143`) |
| `api/v2/includes/reconciliations.php` | Reconciliation routes | `project.reconciliation.*` |
| `api/v2/includes/compliance_assignments.php` | Compliance routes | `compliance.*` |
| `api/v2/includes/reports.php` | Report routes | read-only |

## 6. RBAC / Auth / Audit

| File | Purpose |
|---|---|
| `includes/rbac_unified.php` | Unified RBAC resolution (`rbac_can`, `rbac_authorize`, system-admin bypass `:292-298`) |
| `includes/api_rbac.php` | API RBAC adapter; `api_rbac_user_id()` session-only (`:50-53`) |
| `includes/csrf.php`, `vendor/simplerisk/csrf-magic/csrf-magic.php` | CSRF token helpers + global POST injection/check |
| `includes/api.php` | `is_session_authenticated()` (`:168-205`) |
| `includes/services.php` | `check_system_token()` (`:569`) |
| `includes/cron.php` | Cron jobs (no monitoring job — `:11-19`) |

## 7. Migrations (Control/Project relevant)

| Migration | Contents |
|---|---|
| `118_ce_control_library_metadata_refactor.sql` | CE control library metadata columns |
| `126_project_security_foundation.sql` | Projects scope/lifecycle + `project_security_assessments` + `project.*` permissions |
| `127_security_intake.sql` | Intake fields |
| `128_security_assessment.sql` | Profiles/templates/`project_assessment_to_risks` (no FK) |
| `129_findings_remediation.sql` | Findings/remediation/retest |
| `130_compliance_integration.sql` | Compliance assignments |
| `131_risk_ce_reconciliation.sql` | `finding_risk_reconciliations` |
| `132_security_gate.sql` | Gate policies/criteria/gates/evaluations/conditions |
| `133_security_monitoring.sql` | Monitoring policies/triggers/snapshots/reassessment |
| `134_project_risks.sql` | `project_risks` (no FK on `risk_id`) |
| `135_organization_hierarchy.sql` | Org hierarchy / scope |
| `136-141` | Deletion integrity, team audit, review snapshot, RBAC scope, retention |

**No migration exists for `project_control`, `control_measure`, `control_assignment`, or `project_measure`.** These are new.

## 8. Tests (static inspection only — NOT executed)

All 12 project-related test files (`tests/project_management_page_test.php`, `project_management_ui_integration_test.php`, `project_risk_integration_test.php`, `project_security_phase1_test.php`, `security_intake_phase2_test.php`, `security_assessment_phase3_test.php`, `findings_remediation_phase4_test.php`, `compliance_assignment_phase5_test.php`, `finding_reconciliation_phase6_test.php`, `security_gate_phase7_test.php`, `security_monitoring_phase8_test.php`, `reporting_phase9_test.php`) mutate fixtures. CE pipeline tests exist (`tests/ce_pipeline_phase4_test.php`, `tests/ce_synthetic_target_controls_test.php`) and are unit-style but were **not executed** under this read-only audit.

---

## 9. Inventory Conclusion

- The Project Management domain is **broad but defective** (13 prior findings re-verified present).
- The CE pipeline is **a single, immutable, verified-in-source engine** (`compute_ce_pipeline`).
- The Control domain is **fragmented** (6 representations) and has **no ownership/assignment/measure model** and **no project-level control capability**.
- The new Control Catalog/Assignment/Measure/Project-Control requirements are **entirely greenfield**.
