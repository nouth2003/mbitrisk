# 12 — Open Issues, Blockers & Decisions Register

## 1. Confirmed Decisions (Fixed Requirements)

| ID | Decision | Source |
|---|---|---|
| `DEC-01` | `ce_control_library` is reused & extended as the enterprise Control Catalog; Measures are M:N reusable entities | Business Decision 1 & 2 |
| `DEC-02` | Option C Team Inheritance (default `INHERITED`, independent `OVERRIDDEN`, cascade updates `INHERITED` only + audit) | Business Decision 2 (validated in MVP) |
| `DEC-03` | Weighted OCE computed independently for `OCE_L` and `OCE_I`; DE never enters CE math | Business Decision 3 & Audit `03` |
| `DEC-04` | Two-level assessment (Control Implementation Assessment + Risk–Control Assessment) | Business Decision 4 |
| `DEC-05` | Current and Target are isolated; Planned Measures never alter Current Risk | Business Decision 6 |
| `DEC-06` | Single CE Engine: `risk_control_effectiveness` + `compute_ce_pipeline()` (`phase4_unified`) remain authoritative | Business Decision 7 & Audit `03` |

---

## 2. Proposed Decisions Requiring Business Approval (`PROPOSED – BUSINESS APPROVAL REQUIRED`)

| ID | Topic | Proposed Default | Approval Owner |
|---|---|---|---|
| `PROP-01` | Critical Measure Gate caps | `0.10` for `NOT_IMPLEMENTED`/`FAILED`; `0.30` for `NOT_ASSESSED` | Risk Committee / CISO |
| `PROP-02` | `APPROVED_EXCEPTION` treatment | Exclude from Gate block or cap at `0.30`/`0.50` based on exception tier | Risk Manager / CISO |
| `PROP-03` | Measure weight schema | Per-axis `weight_l`, `weight_i` (`>= 0`, normalized by sum) | Risk Manager |
| `PROP-04` | Risk-level Coverage formula | `OCE_Risk = Final_OCE_Impl × Coverage` (`Coverage ∈ (0, 1]`, evidence-backed) | Risk Manager |
| `PROP-05` | Implementation `scope_type` taxonomy | `ORGANIZATION`, `CENTER`, `TEAM`, `SYSTEM` (`assets`), `APPLICATION` (`projects`) | Enterprise Architecture |

---

## 3. Technical & Data Blockers (Must Resolve Before Implementation)

| ID | Severity | Blocker | Impact & Required Action |
|---|---|---|---|
| `BLK-01` | **CRITICAL** | `1,316` / `1,328` rows in `risk_control_effectiveness` and `200` / `200` rows in `risk_controls` are orphaned from deleted risks | Must approve archive/quarantine plan (Migration 0) before adding FKs or running Migration 4–5 reconciliation |
| `BLK-02` | **HIGH** | Target CE code (`ce_merge_controls_for_target_future_state()` in `ce_pipeline.php:178`) merges `current ∪ planned` when `planned` is non-empty | Business must confirm whether Target sync should keep existing `current ∪ planned` future-posture semantics (recommended for zero regression) or require a separate approved CE Pipeline change |
| `BLK-03` | **MEDIUM** | `framework_controls` has `1,801` / `1,802` live rows with `is_implicit = 1` and no FK to `ce_control_library` | Confirm bridge strategy (`cm_control_implementations.framework_control_id`) so `rce.control_id` stays valid without polluting `ce_control_library` |
| `BLK-04` | **MEDIUM** | `ce_control_library_translations` has `37` orphaned `en` pairs | Confirm whether to archive/clean before adding FK to `ce_control_library.control_id` |
| `BLK-05` | **LOW** | All `12` live `rce` rows currently have `lifecycle_status = 'draft'` | Confirm grandfathering policy during Migration 5 shadow comparison so live risk scores do not jump unexpectedly |
