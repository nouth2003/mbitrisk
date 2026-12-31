# 00 — Executive Summary: Database & CE Pipeline Audit + Control Management Technical Design

**System:** MBIT Risk Management System (`/Users/code_prj/mbrisk/code-mbrisk`)  
**Mode:** Strictly Read-Only Audit & Technical Design (zero code, schema, or database mutations)  
**Overall Assessment:** **`READY WITH CONDITIONS`**

---

## 1. Objective

Audit the live MariaDB 10.11.16 schema (`mbriskdata`), existing Control Library / Measures, and the Phase 4 Unified CE Pipeline (`compute_ce_pipeline()`), then produce a backward-compatible Technical Design for enterprise Control Management:

`Control Catalog → Control Measures → Control Implementation → OCE Assessment → Risk-Control Mapping → Existing CE Pipeline`

---

## 2. Key Audit Findings (Verified Against Live Code & DB)

1. **Database Topology:** `mbriskdata` contains **329 base tables**, **7 views** (`control_definitions` and `risk_control_instances` are views, not base tables), **8 triggers** (including `rce_treatment_guard_planned_insert/update`, `risk_scoring_treatment_guard_update`, `trg_risks_archive_review_snapshots`), **0 stored routines**, and **90 foreign keys**.
2. **Critical Data Quality Blockers in `mbriskdata`:**
   - `risk_control_effectiveness` has `1,328` rows (`923` current, `405` planned, all `lifecycle_status='draft'`), of which **`1,316` (99.1%) are orphaned from deleted risks** and **`1,304` reference non-existent `framework_controls.id`**. Only **12 rows** belong to 7 live risks (`1046, 1059, 1061, 1062, 1064, 1555, 2998`).
   - `risk_controls` has `200` rows — **100% orphaned** from deleted risks.
   - `framework_controls` has `3,051` rows (`1,802` non-deleted, `1,249` soft-deleted), of which **`1,801` of `1,802` live rows have `is_implicit = 1`** (auto-generated implicit controls).
   - `ce_control_library_translations` has `148` rows (`74` `en` title + `74` `en` description) vs. `37` rows in `ce_control_library` (37 orphaned translation pairs).
   - `project_risks` has `2` rows, both dangling (`risk_id IN (2739, 2997)` deleted on `2026-12-02`).
3. **Fragmented Control Identities:** Three unlinked control catalogs exist (`ce_control_library`: 37 ISO 27001:2022 controls; `control_catalog`: 50 AI/recommendation controls; `framework_controls`: 3,051 operational/implicit records), with no reusable enterprise Measure Catalog or Control Implementation entity (outside the isolated `mvp_project_control_measures` table).
4. **CE Pipeline (`phase4_unified`) Verified Exact Behavior:**
   - Immutable SSOT in `includes/ce_pipeline.php` (`CE_PIPELINE_MODE = 'phase4_unified'`).
   - DE is **never** used in scoring (`uses_de: false`).
   - Exact safeguard order: raw OCE × `ce_confidence` → clamp/ceiling bucket (`0.1, 0.3, 0.5, 0.7, 0.9`) → correlation adjust (`ρ = 0.7`) → sort desc → rank dampening (`α = 0.5`, `weight = 1/(1 + α(rank-1))`, `CE_eff = 1 - (1 - CE_adj)^weight`) → `1 - Π(1 - CE_eff_i)` → cap (`0.95`).
   - **Important code vs. assumption nuance:** When `planned_controls` is non-empty, `compute_ce_pipeline_stages()` computes Target CE on the **future posture (`current ∪ planned`)** via `ce_merge_controls_for_target_future_state()` (with non-degradation protection), NOT strictly planned-only in isolation; when `planned_controls` is empty, Target mirrors Current (unless migrated manual Target CE or `avoid`/`accept`/`transfer` treatment strategy applies).

---

## 3. Target Architecture & Integration Strategy

- **Reuse, do not replace:** Keep `ce_control_library` (+ translations) as the canonical **Control Catalog** (extended with version/objective metadata), keep `risk_control_effectiveness` and `compute_ce_pipeline()` as the **sole CE Engine**, and keep `roles → role_scopes → role_permissions → permissions` as the unified RBAC model.
- **Introduce 8 clean additive tables** (`cm_measure_catalog`, `cm_control_measure_map`, `cm_control_implementations`, `cm_implementation_measures`, `cm_measure_assessments`, `cm_control_assessments`, `cm_risk_control_mappings`, `cm_risk_control_assessments`) plus immutable audit integration.
- **Controlled Sync to `risk_control_effectiveness`:** Only **approved** `cm_risk_control_assessments` synchronize idempotently (within a transaction) into `risk_control_effectiveness` (`status='current'` or `'planned'`), triggering existing `ce_recalculate_risk` / `compute_ce_pipeline()`.

---

## 4. Blockers & Recommendations

- **Blockers before Implementation:** (1) Business sign-off on Critical Measure Gate caps (`0.1`/`0.3` are `PROPOSED – BUSINESS APPROVAL REQUIRED`), weighting/coverage policy, and Target CE future-posture semantics; (2) Data owner decision on archiving/quarantining the `1,316` orphan `risk_control_effectiveness` and `200` orphan `risk_controls` rows before Migration 3–5.
- **Recommendation:** Review and approve Technical Design (`00`–`13`), resolve open decisions in `12_OPEN_ISSUES_AND_DECISIONS.md`, then execute Migrations 0–6 with shadow CE comparison before any cutover.
