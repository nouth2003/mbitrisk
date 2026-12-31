# Phase 0 — Project Management Architecture Redesign Audit — Master Audit Report

**Audit Date:** 2026-12-16
**Repository:** `/Users/code_prj/mbrisk/code-mbrisk`
**Mode:** READ-ONLY AUDIT + DOCUMENTATION ONLY. No source, schema, migration, database record, permission, configuration, or dependency was modified.
**Implementation Authorization:** NOT GRANTED — Phase 0 stops here pending business approval.

---

## 1. Executive Summary

This Phase 0 audit re-audits the existing Project Management module (baseline established by the 2026-12-15 audit) and produces a target architecture that incorporates the new **Control Catalog, Control Assignment, Control Measures, and Project Control Management** business requirements.

**Headline conclusions:**

1. **The prior audit's critical findings remain present and are re-verified against the live database on 2026-12-16.** The live data has not changed since the 2026-12-15 snapshot: 1 project, 598 risks, 2 `project_risks` rows (both dangling), 0 risks with `project_id > 0`, and all workflow tables empty.
2. **There is no existing "Control Catalog / Control Assignment / Control Measure" layer.** The existing control domain is a fragmented set of at least six distinct control representations (`ce_control_library`, `control_catalog`, `framework_controls`, `control_definitions`, `risk_controls`/`ce_risk_controls`, `risk_control_effectiveness`). None has team-level ownership (Primary/Supporting team), a Measure sub-entity, or assignment-inheritance semantics. The new requirements are therefore a **new capability**, not an extension of an existing one.
3. **The canonical CE pipeline is verified in source** (`includes/ce_pipeline.php`, immutable `phase4_unified` mode, multiplicative-independent aggregation, DE never used). Project-specific control implementation must feed this single pipeline via the existing `risk_control_effectiveness` OCE model — a second CE engine must NOT be created.
4. **The organizational model already supports the Excel's "Trung tâm / Phòng ban" mapping** (`center` → `team`, where `team.name` values are literally "Phòng …" department names). "Vai trò" (business role) maps to the `business_roles` table, which is currently **empty** and requires business definition.
5. **The Excel Control Assignment / Control Details workbook is NOT present** in the repository. Only "Risks_Import_Template" workbooks exist. This is recorded as `EXCEL_SOURCE_NOT_AVAILABLE`; the import analysis is therefore a specification of expected input + validation rules, not an inspection of actual data.
6. **Recommended architecture:** a **unified Control master** (extend `ce_control_library` as the shared catalog) with **separate Control Assignment, Control Measure, and Project Control / Project Measure layers** (new tables), reusing the canonical CE engine and the existing `risk_control_effectiveness` OCE table. Measure assignment uses **inherited-by-default / override** semantics with immutable assignment history and snapshot-on-adoption for projects.

**Verdict:** **READY WITH CONDITIONS** for Phase 1 design approval (see `PHASE_0_READINESS_REPORT.md`). The conditions are: (a) resolve the seven critical/high findings inherited from the prior audit before building on top of a broken Project↔Risk foundation; (b) approve the Control Catalog architecture decision (Decision D-01); (c) resolve the enumerated open business questions; (d) supply the actual Excel workbook before any import build.

---

## 2. Audit Scope

### 2.1 In scope
- Full Project Management domain: `projects/*`, `includes/project_*.php`, `includes/security_gate.php`, `includes/security_monitoring.php`, `includes/security_reporting.php`, `api/v2/*`, migrations 126–141.
- Existing Control domain: `includes/ce_control_library*.php`, `includes/control_library.php`, `includes/ce_risk_scoring*.php`, `includes/ce_pipeline.php`, `includes/ce_risk_calculator.php`, and all control-related tables.
- CE pipeline and Risk–Control integration.
- RBAC, audit trail, org structure (center/team/business roles).
- Database schema and live read-only state (`mbriskdata`, MariaDB 10.11.16 via Docker).
- Excel workbook availability assessment.

### 2.2 Out of scope / not performed
- No code/schema/data/permission/config/dependency changes.
- No SQL writes (only `SELECT`, `SHOW`, `DESCRIBE`).
- No automated test execution (all relevant tests mutate fixtures).
- No UI/API live requests that could mutate data.
- No load/penetration testing.

---

## 3. Environment

| Item | Value |
|---|---|
| Repository root | `/Users/code_prj/mbrisk/code-mbrisk` |
| Git branch | `main` |
| Git commit | **NONE — the repository has no commits (`git log` → "does not have any commits yet"; `HEAD` is an unborn branch).** |
| Initial `git status --short` | 54 untracked top-level entries (entire working tree untracked) |
| PHP | 8.3.30 (inside `mbrisk-web` container; no local PHP binary) |
| Database | MariaDB 10.11.16 (`mbrisk-db` container), database `mbriskdata`, user `mbriskuser` |
| Docker containers | `mbrisk-nginx`, `mbrisk-db`, `mbrisk-web` (all up) |
| Tables in `mbriskdata` | 331 |
| Prior audit | `docs/Project_management/PROJECT_MANAGEMENT_RISK_FULL_AUDIT_REPORT.md` (2026-12-15) |

> **Baseline note:** because the repository has never been committed, there is no commit hash to record and no way to diff "pre-existing uncommitted changes" from committed state. The working tree is the entire baseline. Final verification (Section 11) confirms only new Phase 0 documentation files were added.

---

## 4. Methodology

1. **Baseline capture** — Git branch/commit/status recorded (Section 3).
2. **Prior-audit re-validation** — each of the 13 prior findings (C-01/C-02, H-01…H-06, M-01…M-04, L-01…L-03) re-checked against current source and live DB.
3. **Read-only DB inspection** — `docker exec mbrisk-db mariadb -umbriskuser …` using only `SELECT`/`SHOW`/`DESCRIBE`. Counts, schemas, FK maps, and sample rows recorded with timestamps.
4. **Source review** — exact file:line citations for all findings and inventory entries.
5. **CE pipeline verification** — first-hand review of `includes/ce_pipeline.php` (immutable SSOT).
6. **Control domain gap analysis** — compared the six existing control representations against the Excel business structure.
7. **Excel availability assessment** — repository-wide search for workbook files.

**Evidence labels used:** VERIFIED / PARTIALLY VERIFIED / NOT VERIFIED / NOT IMPLEMENTED / UNKNOWN.

---

## 5. Current Architecture (Summary)

The current Project Management domain (detailed in `CURRENT_SOURCE_INVENTORY.md` and `CURRENT_DATABASE_AUDIT.md`):

- **UI:** `projects/management.php`, `projects/detail.php`, `reports/security_posture.php`, `reports/security_portfolio.php`, `compliance/assignments.php` (compliance domain).
- **Services:** `project_security.php`, `project_intake.php`, `project_assessment.php`, `project_risk.php`, `project_findings.php`, `compliance_assignment.php`, `finding_reconciliation.php`, `security_gate.php`, `security_monitoring.php`, `security_reporting.php`.
- **API v2:** `api/v2/index.php` + `api/v2/includes/{projects,project_risks,security_gates,security_monitoring,reconciliations,compliance_assignments,reports}.php`.
- **CE:** `includes/ce_pipeline.php` (`compute_ce_pipeline()`) is the single, immutable, mode-locked engine. Control OCE lives in `risk_control_effectiveness`.
- **Control master (fragmented):** `ce_control_library` (37 ISO 27001:2022 controls), `control_catalog` (50 CE catalog rows), `framework_controls` (3051), `control_definitions` (1802), `risk_controls`/`ce_risk_controls`, `risk_control_effectiveness` (1328).
- **Org:** `centers` (plural, 16 rows: 13 CENTER + 3 BLOCK, `unit_type`/`parent_center_id` hierarchy) → `team` (57, names are "Phòng …", FK `team.center_id` → `centers.id`), `user_business_roles` (9 "Vai trò" roles). Legacy `center` (singular, 9 rows) and `business_roles` (empty) are unused.

---

## 6. Findings Register

### 6.1 Re-validation of prior findings (2026-12-15 audit)

| Prior ID | Re-validation result | Evidence (2026-12-16) |
|---|---|---|
| **C-01** Project↔Risk integrity broken | **STILL PRESENT** | `project_risks` = 2, both dangling (`risk_id` 2739/2997 missing); 0 risks with `project_id>0`; no FK on `risk_id` (migration 134); `project_risk_link()` still swallows `Throwable` and returns `error=null`. |
| **C-02** Lifecycle bypass via generic API | **STILL PRESENT** | `project_update()` still accepts caller `lifecycle_stage` with no gate check; `PUT/POST /projects` still pass it through. Gate only implements `active`→`completed`. |
| **H-01** Destructive hard delete | **STILL PRESENT** | `project_delete()` hard `DELETE`; 6 FK cascades from `projects`; no archive/retention. |
| **H-02** Missing FKs | **STILL PRESENT** | `project_security_profile_links`, `project_assessment_to_risks`, templates/items lack FKs; findings/reconciliation reference columns unconstrained. |
| **H-03** Assessment generation non-atomic / mode mismatch | **STILL PRESENT** | `project_assessment_generate_risks()` still `CONTROL_BASED`, no transaction, no `project_risks` link, silent `continue`. |
| **H-04** Gate/monitoring API-only, unscheduled | **STILL PRESENT** | 0 gates/evals/monitoring/snapshots live; `includes/cron.php` has no monitoring job; no gate UI. |
| **H-05** Non-atomic/raw-SQL writes | **STILL PRESENT** | `project_risk_submit_new()` raw `UPDATE risk_scoring`; profile set delete+insert non-transactional; compliance finalize multi-step. |
| **H-06** No executed behavioral tests | **STILL PRESENT** | All 12 relevant tests mutate fixtures; none executed. |
| **M-01** API/session/CSRF unverified | **STILL PRESENT** | `api_rbac_user_id()` session-only; `authenticate_key()` not found; no live auth tests. |
| **M-02** Reconciliation apply state-only | **STILL PRESENT** | `reconciliation_apply()` sets `applied` without verifying Risk/CE change. |
| **M-03** Broad project permissions | **STILL PRESENT** | RISK_MANAGER (45) & RISK_TEAM (52) hold all 27 `project.*` permissions. |
| **M-04** UX/search limitations | **STILL PRESENT** | Encrypted names → numeric-ID search only; API-only workflows. |
| **L-01** Unlink lacks risk-scope check | **STILL PRESENT** | `project_risk_unlink()` project-scope only. |
| **L-02** `project_risk_repair_ce_context()` unwired | **STILL PRESENT** | No callers found. |
| **L-03** Audit synthetic IDs | **STILL PRESENT** | `audit_log` has no `object_id`; offsets in `risk_id`. |

**Result:** all 13 prior findings are **STILL PRESENT**. None has been resolved or regressed. (The DB snapshot is identical to the prior audit.)

### 6.2 New findings from this Phase 0 audit (Control domain)

#### N-01 — HIGH — Control master data is fragmented across six non-unified representations
- **Evidence:** `ce_control_library` (37, `control_id` varchar e.g. `ISO27001-A.5.1`, Vietnamese titles, ISO/IEC 27001:2022), `control_catalog` (50, `external_id` e.g. `ISO_A.9.2.1`/`NIST_MFA`, English, base CE), `framework_controls` (3051, `control_owner` int, `control_catalog_id`), `control_definitions` (1802, legacy per-risk `[SYN] Imported …` rows), `risk_controls`/`ce_risk_controls`/`risk_control_effectiveness` (risk-scoped links + OCE). No table links `ce_control_library.control_id` ↔ `control_catalog.external_id` ↔ `framework_controls.id` in a single authoritative way. `ce_control_library_translations.control_id` uses `A.5.1` (no `ISO27001-` prefix), inconsistent with `ce_control_library.control_id`.
- **Impact:** The new Control Catalog cannot be built cleanly on top of the existing control domain without a unification decision; risk of duplicate Control master data; CE catalog and governance library drift independently.
- **Recommendation:** Adopt Decision D-01 (unified Control master, extend `ce_control_library` as shared catalog; keep `control_catalog` as CE-scoring reference, linked by a control-identity key).

#### N-02 — HIGH — No Control ownership/assignment/measure model exists
- **Evidence:** No columns for `primary_team`, `supporting_team`, `assignment`, or `measure` exist in any control table. Only `framework_controls.control_owner` (int user id) and `control_definitions.owner` (int user id) exist — user-level, not team-level, and not a Primary/Supporting model. No `project_control`, `control_measure`, `control_assignment`, or `project_measure` table exists (verified against the 331-table inventory and `database/migrations/`). No `recommend_controls_for_project` function exists (only `recommend_controls_for_target(int $risk_id)` in `ce_control_recommendations.php`).
- **Impact:** All Control Assignment, Control Measure, inheritance/override, and Project Control requirements are **not implemented** and must be newly designed.
- **Recommendation:** New tables per `TARGET_DATA_MODEL.md` (control assignment, measure, project control, project measure, evidence, validation).

#### N-03 — MEDIUM — "Vai trò" (business role) dimension exists but must be mapped to the correct catalog
- **Evidence:** The canonical business-role catalog is `user_business_roles` (9 rows: ROLE_ADMIN, RISK_OWNER, RISK_TEAM, AUDITOR, MANAGEMENT, ASSET_OWNER, STANDARD_USER, Risk Reviewer Level 1, Risk Approver Level 2). The similarly-named legacy `business_roles` table is **empty** and unused. The canonical Center entity is `centers` (plural, 16 rows: 13 CENTER + 3 BLOCK, with `unit_type`/`parent_center_id` hierarchy); the legacy `center` (singular, 9 rows) is unused. `team.center_id` → `centers.id`.
- **Impact:** The Excel's "Trung tâm / Phòng ban / Vai trò" columns map to `centers` / `team` / `user_business_roles` respectively, but the "Vai trò" role catalog is user-role-oriented (RISK_OWNER, RISK_TEAM, …) and may not match the business's intended control-assignment roles. A mapping decision is required.
- **Recommendation:** Business decision (open question Q-05): confirm that "Vai trò" in the Excel maps to `user_business_roles`, or define a control-assignment-specific role dimension; document which role values are expected.

#### N-04 — MEDIUM — Existing `control_actions` is a risk-level (not project-level) implementation tracker and cannot be reused as-is
- **Evidence:** `control_actions` (id, control_id, risk_id, action_type, current/target_maturity, status planned→in_progress→implemented→verified, owner_user_id, due_date) tracks per-risk control upgrade actions but has no project dimension, no team assignment, no evidence/validation/finding link.
- **Impact:** A project-level measure implementation model must be newly created; `control_actions` may inform terminology but is not reusable.
- **Recommendation:** New Project Measure entity (see `PROJECT_CONTROL_MANAGEMENT_SPECIFICATION.md`).

#### N-05 — INFORMATIONAL — Excel Control workbook absent
- **Evidence:** Repository search found only `Risks_Import_Template*.xlsx` files under `tmp/import_staging/`. No Control Assignment / Control Details workbook.
- **Impact:** Cannot inspect actual Control Codes, Families, or Measures. Import analysis is a specification only.
- **Recommendation:** Recorded as `EXCEL_SOURCE_NOT_AVAILABLE`; supply workbook before any import implementation.

---

## 7. Readiness Assessment

| Dimension | Status |
|---|---|
| Project core & lifecycle | Implemented (UI+API) but critically defective (C-01/C-02/H-01) |
| Security classification & intake | Implemented (UI+API), unverified behaviorally |
| Assessment & risk generation | Partial (H-03), API-only |
| Project↔Risk relationship | Partial and **live-broken** (C-01) |
| Findings/remediation/retest/evidence | API-only (H-04) |
| Compliance assignment → finding | UI+API, non-transactional finalize (H-05) |
| Finding↔Risk reconciliation | API-only (M-02) |
| Security Gate | Partial/API-only, bypassable, unexercised (C-02/H-04) |
| Monitoring/reassessment | Partial/API-only, unscheduled (H-04) |
| Reporting | Implemented read-only |
| Control Catalog / Assignment / Measure | **NOT IMPLEMENTED** (N-01, N-02) |
| Risk–Control–CE integration | Reusable engine verified; project linkage absent |

**Overall: NOT READY FOR PRODUCTION** (unchanged), and the new Control Management capability is **greenfield**.

---

## 8. Main Risks

1. Building Control Management on a broken Project↔Risk foundation propagates C-01/C-02 into the new module.
2. Duplicating the CE engine (or computing project-specific CE separately) would diverge from the canonical immutable pipeline and produce inconsistent risk scores.
3. Duplicating Control master data (a new project-only catalog) would create drift against the existing ISO 27001:2022 library.
4. Under-specified "Vai trò" mapping and Excel absence could lead to a mis-modeled assignment schema.
5. Unscoped team permissions could grant supporting teams project-wide access (SoD risk).

---

## 9. Recommendations (Summary)

1. **Resolve the inherited Critical/High findings first** (Phase 1 of the roadmap) before building Control Management on top.
2. **Adopt a unified Control master** (extend `ce_control_library`), with separate assignment/measure/project layers (Decision D-01).
3. **Implement Measure inheritance-by-default / override** with immutable assignment history and snapshot-on-project-adoption (Decisions D-03/D-04/D-05).
4. **Feed project-specific implementation evidence into the canonical CE pipeline** via `risk_control_effectiveness` OCE; never create a second CE engine (Decision D-08).
5. **Design RBAC with project-scoped, Primary/Supporting team differentiation** and explicit segregation of duties (Decision D-13 + `RBAC_SECURITY_DESIGN.md`).
6. **Obtain the Excel workbook** and define the "Vai trò" taxonomy before import implementation (open questions Q-01…Q-08).

Full decisions: `ARCHITECTURE_DECISION_REGISTER.md`. Roadmap: `IMPLEMENTATION_ROADMAP.md`.

---

## 10. Deliverables

This report is document 01 of 16. See the sibling files in `docs/project-management-redesign/phase-0/`:

1. `PHASE_0_MASTER_AUDIT_REPORT.md` (this file)
2. `CURRENT_SOURCE_INVENTORY.md`
3. `CURRENT_DATABASE_AUDIT.md`
4. `CURRENT_FUNCTIONAL_CAPABILITY_MATRIX.md`
5. `CONTROL_CATALOG_SPECIFICATION.md`
6. `PROJECT_CONTROL_MANAGEMENT_SPECIFICATION.md`
7. `TARGET_FUNCTIONAL_SPECIFICATION.md`
8. `TARGET_DATA_MODEL.md`
9. `TARGET_ARCHITECTURE.md`
10. `RISK_CONTROL_CE_INTEGRATION.md`
11. `RBAC_SECURITY_DESIGN.md`
12. `API_SERVICE_DESIGN.md`
13. `EXCEL_IMPORT_ANALYSIS.md`
14. `ARCHITECTURE_DECISION_REGISTER.md`
15. `IMPLEMENTATION_ROADMAP.md`
16. `PHASE_0_READINESS_REPORT.md`

---

## 11. Non-Modification Confirmation

- No application source file modified.
- No existing migration modified.
- No database schema modified (no `CREATE`/`ALTER`/`DROP`).
- No database record modified (no `INSERT`/`UPDATE`/`DELETE`).
- No configuration, environment, or dependency changed.
- No test executed; no fixture mutated.
- No production deployment or data change performed.
- Only new Phase 0 Markdown files were created under `docs/project-management-redesign/phase-0/`.

**Phase 0 stops here pending explicit business approval.**
