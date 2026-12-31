# 01 — Environment & Full Database Audit (`mbriskdata`)

**Audit Date:** 2026-12-17  
**Mode:** Strictly Read-Only (`SET SESSION TRANSACTION READ ONLY;`)

---

## 1. Verified Environment Inventory

| Attribute | Verified Value |
|---|---|
| Repository Path | `/Users/code_prj/mbrisk/code-mbrisk` |
| PHP Runtime | `PHP 8.3.30 (cli)` in container `mbrisk-web` (`simplerisk/simplerisk-minimal:latest`) |
| Database Engine | `MariaDB 10.11.16` in container `mbrisk-db` (`mariadb:10.11`) |
| Reverse Proxy | `mbrisk-nginx` (`nginx:alpine`) |
| Target Database | `mbriskdata` (isolated test DB: `mbrisk_test123`) |
| Connection Config | `includes/config.php` + `db_open()` singleton PDO in `includes/functions.php:3303` (credentials redacted) |
| Migration Framework | Numbered SQL scripts in `database/migrations/` (latest: `142_mvp_project_controls.sql`) |

---

## 2. Full Schema Inventory (`mbriskdata`)

| Object Type | Verified Count | Key Objects |
|---|---|---|
| Base Tables | `329` | InnoDB, utf8mb4/utf8mb3 |
| Views | `7` | `ce_audit_view`, `control_definitions`, `rbac_assignments`, `risk_control_instances`, `role_responsibilities`, `v_role_permission_audit`, `v_user_effective_permissions` |
| Triggers | `8` | 4 immutable audit guards (`permission_log`, `rbac_menu_access_log`), `trg_risks_archive_review_snapshots` (`risks BEFORE DELETE`), `rce_treatment_guard_planned_insert/update` (`risk_control_effectiveness`), `risk_scoring_treatment_guard_update` (`risk_scoring`) |
| Stored Routines | `0` | None |
| Foreign Keys | `90` | Concentrated in RBAC, VRM, Project Security, AI Classification, MVP (`mvp_*`) |

### Key Table Groups & Functional Roles

| Group | Core Tables (Verified Row Counts) | Actual Functional Role |
|---|---|---|
| **Risk Core** | `risks` (`598`), `risk_scoring` (`598`), `risk_versions` (`668`), `mitigations` (`501`) | Canonical risk register, 1:1 scoring (`calculated_risk`, `current_risk`, `target_risk`), version snapshots, treatment strategy |
| **Control Library** | `ce_control_library` (`37` active), `ce_control_library_translations` (`148`), `control_catalog` (`50`) | Verified ISO 27001:2022 control catalog (`ce_control_library`), English translations, and separate AI recommendation catalog (`control_catalog`) |
| **Operational Controls** | `framework_controls` (`3,051`: `1,802` live, `1,249` deleted), view `control_definitions` (`fc WHERE deleted=0`) | Legacy SimpleRisk controls + auto-generated implicit controls (`1,801` live rows have `is_implicit=1`); stores `ce_design_percent`, `de_l`, `de_i`, `control_group`, `control_group_weight` |
| **Risk–Control & CE** | `risk_control_effectiveness` (`1,328`), view `risk_control_instances`, `risk_controls` (`200`), `ce_risk_controls` (`2`), `mitigation_to_controls` (`7`), `risk_implicit_control_map` (`1,726`), `risk_synthetic_target_map` (`198`) | Primary CE scoring input (`risk_control_effectiveness`: `status IN ('current','planned')`, `effectiveness_likelihood/impact`, `ce_likelihood/impact`, `ce_confidence`); `risk_controls` & `ce_risk_controls` are legacy/secondary |
| **Scoring History** | `risk_scoring_history` (`1,687`), `current_risk_scoring_history` (`5,552`), `target_risk_scoring_history` (`7,015`), `residual_risk_scoring_history` (`1,781`), `risk_ce_state_cache` (`13,754`) | Time-series scoring trends and cached CE state |
| **CE Audit & Evidence** | `ce_change_log` (`2,706`), `ce_effectiveness_audit_log` (`624`), `ce_control_evidence` (`0`), `target_risk_audit_log` (`92,780`), `risk_li_audit_log` (`21,698`), `audit_log` (`315,800`), `audit_logs` (`1,133`) | Domain-specific CE/target/LI audit trails + global `audit_log` + VRM `audit_logs` |
| **Org & RBAC** | `user` (`33`), `team` (`58` est / `57` exact), `centers` (`16`), `roles` (`12`), `permissions` (`137`), `role_permissions` (`411`), `role_scopes` (`396`), legacy `permission_to_user` (`2,058`) | Unified RBAC (`roles → role_scopes → role_permissions → permissions`) with `GLOBAL`/`CENTER`/`TEAM` scopes |
| **Assets & Frameworks** | `assets` (`5`), `risks_to_assets` (`1`), `control_to_assets` (`2`), `frameworks` (`5`), `framework_control_mappings` (`2`) | Asset inventory and framework taxonomy |
| **Project Scope** | `projects` (`1`), `project_risks` (`2`), `mvp_project_risk_controls` (`0`), `mvp_project_control_measures` (`0`) | Canonical project entity and isolated MVP tables |

---

## 3. Data Quality Audit Findings (SQL-Verified)

| Severity | Finding | Verified Count | Classification |
|---|---|---|---|
| **CRITICAL** | `risk_control_effectiveness` rows pointing to deleted `risks` | `1,316` / `1,328` (`99.1%`) | Real data defect (missing FK + pre-integrity legacy risk deletion) |
| **CRITICAL** | `risk_control_effectiveness` rows pointing to non-existent `framework_controls` | `1,304` / `1,328` (`98.2%`) | Real data defect (missing FK) |
| **HIGH** | `risk_controls` rows pointing to deleted `risks` | `200` / `200` (`100%`) | Real data defect (orphaned legacy table) |
| **HIGH** | `framework_controls` dominated by implicit auto-generated controls | `1,801` / `1,802` live rows have `is_implicit = 1` | Design/migration artifact; cannot be treated as clean enterprise Control Catalog |
| **MEDIUM** | `ce_control_library_translations` has `74` distinct `en` control_ids vs. `37` in `ce_control_library` | `37` orphaned translation pairs | Real data defect (missing FK to `ce_control_library`) |
| **MEDIUM** | All `1,328` rows in `risk_control_effectiveness` (including all 12 live rows) have `lifecycle_status = 'draft'` | `1,328` / `1,328` | Operational/governance gap (approval workflow not enforced on `rce`) |
| **MEDIUM** | `project_risks` dangling links (`2739`, `2997`) | `2` / `2` | Real data defect (risks deleted `2026-12-02` before migration 136) |
| **LOW** | `ce_control_evidence` has `0` rows | `0` | Unused evidence table |
| **INFO** | `risks` ↔ `risk_scoring` integrity | `0` orphans, `0` missing (`598` = `598`) | Healthy 1:1 invariant |
| **INFO** | Duplicate `(risk_id, control_id, status)` in `risk_control_effectiveness` | `0` (enforced by `uq_rce_risk_control_status`) | Healthy unique constraint |
