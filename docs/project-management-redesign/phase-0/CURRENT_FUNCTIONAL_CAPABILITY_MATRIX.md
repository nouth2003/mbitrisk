# Phase 0 — Current Functional Capability Matrix

**Audit Date:** 2026-12-16
**Mode:** Read-only. No tests executed (all relevant tests mutate fixtures). Status is derived from source, migration, route, and read-only DB evidence only.

**Status legend:**
- **IMPLEMENTED & VERIFIED** — source + schema + (optionally) read-only live data confirm; behavior exercised safely.
- **IMPLEMENTED (UNVERIFIED)** — code/schema/route exist, but no executed behavioral test confirms runtime.
- **PARTIAL** — material functional/integrity/governance/UI/scheduling gaps remain.
- **DEFECTIVE** — implemented but with a confirmed defect (dangling data, bypass, swallowed errors).
- **NOT IMPLEMENTED** — no implementation evidence.
- **UNKNOWN** — insufficient evidence.

---

## 1. Project Management Domain

| # | Functional area | Status | Evidence / notes |
|---|---|---|---|
| 3.1 | Project management & lifecycle | DEFECTIVE | CRUD UI+API exists (`projects/management.php`, `project_security.php`, `/projects` routes); **C-02** lifecycle bypass via API; **H-01** unguarded hard delete; search numeric-id only |
| 3.2 | Security classification & intake | IMPLEMENTED (UNVERIFIED) | `project_intake.php` + `project_create/update` + UI modals + classify API; live project 937 `medium`; no behavioral test |
| 3.3 | Security assessment & risk generation | PARTIAL (DEFECTIVE per H-03) | `project_assessment.php` + `/assessments` routes; **no UI**; generation non-atomic, `CONTROL_BASED`, no `project_risks` link, silent skips |
| 3.4 | Project ↔ Risk relationship | DEFECTIVE | `project_risk.php` + Detail UI + `/risks` routes; **live 2/2 dangling** (C-01); link errors swallowed; unlink lacks risk-scope (L-01); repair unwired (L-02) |
| 3.5 | Findings / remediation / retest / evidence | IMPLEMENTED (API-only, UNVERIFIED) | `project_findings.php` + `/findings` routes; no UI; no executed test |
| 3.6 | Compliance assignment → finding | IMPLEMENTED (UI+API, UNVERIFIED) | `compliance/assignments.php` + `compliance_assignment.php`; finalize non-transactional (H-05) |
| 3.7 | Finding ↔ Risk reconciliation | IMPLEMENTED (API-only, UNVERIFIED) | `finding_reconciliation.php` + `/reconciliations`; apply is state-only (M-02); no UI |
| 3.8 | Risk / CE / control integration | PARTIAL | reuses `submit_risk`/`submit_risk_scoring`/`risk_control_effectiveness`; fragmented relationship; **CE pipeline verified in source** |
| 3.9 | Security Gate & lifecycle control | PARTIAL (DEFECTIVE per C-02) | `security_gate.php` + routes; **bypassable**, API-only, only active→completed, 0 gates live |
| 3.10 | Monitoring & reassessment | PARTIAL (DEFECTIVE per H-04) | `security_monitoring.php` + routes; **no scheduler/cron**, no UI, 0 records live |
| 3.11 | Reporting / portfolio / UX | PARTIAL | `security_reporting.php` + `reports/security_*` read-only; UX/search gaps (M-04) |

## 2. Control & CE Domain (new focus)

| # | Functional area | Status | Evidence / notes |
|---|---|---|---|
| C.1 | CE calculation pipeline | IMPLEMENTED & VERIFIED (source) | `includes/ce_pipeline.php` `compute_ce_pipeline()` — immutable `phase4_unified`, multiplicative-independent, DE never used; pure math, no DB writes |
| C.2 | Control library master data | PARTIAL | `ce_control_library` (37 ISO 27001:2022, Vietnamese) curated; but fragmented vs `control_catalog` (50) / `framework_controls` (3051) / `control_definitions` (1802) / static `control_library.php`; no unified identity |
| C.3 | Control ownership | PARTIAL | `framework_controls.control_owner` (single user) only; **no team/center/role ownership**; team inferred from owner |
| C.4 | Control assignment (Primary/Supporting team) | **NOT IMPLEMENTED** | no control→team/center/role tables or code; no Primary/Supporting model |
| C.5 | Control Measures (sub-entity) | **NOT IMPLEMENTED** | no measure table; only VRM text columns `vendor_risk_templates.*_control_measure` (unrelated) |
| C.6 | Measure inheritance / override | **NOT IMPLEMENTED** | no assignment-source/inheritance semantics; only `risk_control_effectiveness.ce_source='inherited'` (CE value provenance, not team assignment) |
| C.7 | Project Control selection / applicability | **NOT IMPLEMENTED** | no `project_control` table; no `recommend_controls_for_project`; only risk-level `recommend_controls_for_target($risk_id)` |
| C.8 | Project Measure implementation / evidence / validation / findings | **NOT IMPLEMENTED** | no project-measure entity; `control_actions` is risk-level only |
| C.9 | Risk↔Control linking (canonical) | IMPLEMENTED (UNVERIFIED) | `risk_control_effectiveness` (1328 rows) is the OCE SSOT; `mitigation_to_controls`, `risk_controls`, `ce_risk_controls` legacy layers |
| C.10 | Control import (Excel/CSV) | PARTIAL | `ce_control_library_import.php`, `governance/import_controls.php` exist; **no Control-Assignment/Details workbook present** |

## 3. Cross-cutting

| # | Area | Status | Evidence |
|---|---|---|---|
| X.1 | RBAC (project permissions) | IMPLEMENTED (UNVERIFIED) | 27 `project.*` permissions; broad grants to RISK_MANAGER/RISK_TEAM (M-03); scope checks in handlers; no runtime test |
| X.2 | CSRF / session / API auth | IMPLEMENTED (UNVERIFIED) | csrf-magic global; `api_rbac_user_id()` session-only (M-01); no live auth test |
| X.3 | Audit trail | IMPLEMENTED (with L-03) | `audit_log`; synthetic `risk_id` offsets; no `object_id` column |
| X.4 | Automated tests | NOT EXECUTED | 12 project tests + CE unit tests present but mutating; none executed |

---

## 4. Tally

| Status | Count |
|---|---:|
| IMPLEMENTED & VERIFIED (source-level) | 1 (C.1 CE pipeline) |
| IMPLEMENTED (UNVERIFIED) | 6 |
| PARTIAL | 7 |
| DEFECTIVE | 5 |
| NOT IMPLEMENTED | 6 (C.4, C.5, C.6, C.7, C.8, plus greenfield measure/evidence) |
| UNKNOWN | 0 |

**Summary:** The Project Management module is **broad but defective** (5 defective areas); the Control/CE domain's **calculation engine is solid (verified in source)**, but the **Control Assignment, Measure, and Project Control layers are entirely not implemented** — they are the greenfield target of this redesign.
