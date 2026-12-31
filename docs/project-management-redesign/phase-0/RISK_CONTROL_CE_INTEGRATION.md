# Phase 0 — Risk–Control–CE Integration Design

**Status:** PROPOSED. No implementation performed.

---

## 1. Verified Current CE Implementation

**VERIFIED in source** (`includes/ce_pipeline.php`):

- `compute_ce_pipeline(array $input): array` (`:50`) is the single, **immutable** CE engine.
  - Mode locked to `phase4_unified`; `ce_pipeline_assert_mode_locked()` throws on legacy modes (`:782`).
  - Aggregation: **multiplicative independent** `CE = 1 − Π(1 − CE_i)` (`CE_PIPELINE_AGGREGATION='multiplicative_independent'`, `:20`).
  - **DE is never used** (`uses_de => false`, `:101`; "Design Effectiveness (DE) is never used" `:13`).
  - `CE = 1 − (1 − CE_L)(1 − CE_I)` (`:74`).
- Per-control OCE fraction: `ce_pipeline_row_oce()` (`:489`) reads `ce_row_control_effectiveness_likelihood/impact()` (`includes/ce_likelihood_impact.php:166/180`), applies `ce_confidence` multiplier, clamps [0,1]. DE ignored.
- `compute_ce_pipeline_stages()` (`:291`) = current (current OCE) + target (current ∪ planned, non-degradation merge).
- **OCE SSOT:** `risk_control_effectiveness` (`effectiveness_likelihood`, `effectiveness_impact`, `status current|planned`, `ce_confidence`, `lifecycle_status`). Loaded by `ce_load_control_effectiveness()` (`ce_risk_scoring.php:960`).
- **Semantic mapping** (`includes/ce_control_normalization.php:12-24`): Control **Definition** = `framework_controls` (holds DE + `control_owner`); Control **Instance** = `risk_control_effectiveness` (holds OCE, per risk); **CE is computed only, never stored**.
- Score persist: `persist_risk_scores_from_ce_impl()` writes `risk_scoring.current/target` etc. Leg formula: `leg = L×(1−CE_L) × I×(1−CE_I)` (`ce_risk_calculator.php:13`).

**Conclusion:** the canonical integration point is confirmed. There is **no second engine to introduce**; new project-control code must write OCE into `risk_control_effectiveness` and let the existing engine compute.

---

## 2. Target Integration Chain

```
Project → Project Risk → Project Risk Control → Project Control → Project Measure → Evidence → Validation → (OCE) → CE
```

| Step | Entity | Action |
|---|---|---|
| Project | `projects` | (existing) |
| Project Risk | `project_risks` | fix C-01 (FK + transaction + error propagation) |
| Project Risk Control | `risk_control_effectiveness` (risk_id, control_id) | link project control to a risk (planned → current as implemented) |
| Project Control | `project_control` | applicability + assignment snapshot |
| Project Measure | `project_measure` | implementation instance |
| Evidence | `project_measure_evidence` | proof of implementation |
| Validation | `project_measure_validation` | pass/fail → `oce_evidence` (proposed OCE) |
| CE | `compute_ce_pipeline()` | aggregate per-risk OCE |

**Distinctions (required by §4.5):**
- Control selection ≠ implementation.
- Implementation ≠ validation.
- Validation ≠ effective control.
- Effective control ≠ automatic risk elimination.
- Each is a separate step; only validated OCE (with confidence) feeds CE.

---

## 3. Where CE Should Be Calculated (evaluation)

| Option | Verdict | Rationale |
|---|---|---|
| 1. At shared Control Catalog level | ❌ REJECT | A catalog control has no per-risk context; would imply a shared CE reused for all risks (violates per-risk OCE model). |
| 2. At Project Control level | ❌ REJECT | CE is a per-risk quantity; a "project CE" would be a new, non-canonical quantity and would diverge from the SSOT. |
| 3. At Project Risk–Control relationship level | ⚠️ PARTIAL | The relationship's OCE (in `risk_control_effectiveness`) is the *input*; CE is *computed per risk* from its full control set, not per relationship. |
| 4. **At the central Risk level** | ✅ **RECOMMENDED** | CE is and must remain a per-risk aggregation of per-risk OCE. `compute_ce_pipeline()` takes the risk's control set and returns risk CE. |

**Recommendation:** CE is always calculated at the **central Risk level** using `compute_ce_pipeline()`. Project-specific state contributes **OCE inputs** (via `risk_control_effectiveness`), never a separate CE.

---

## 4. How project-specific implementation evidence is reflected in canonical CE

1. Project Measure validation produces an **OCE proposal** (`oce_evidence` on `project_measure_validation`, or a proposed `effectiveness_likelihood/impact` for the related control).
2. A governed step (change-control — reuse `ce_change_control.php` / `ce_upsert_control_effectiveness()`) writes that OCE to the **risk's** `risk_control_effectiveness` row (status transitions `planned` → `current`, `lifecycle_status` through `under_review`/`approved`).
3. `compute_ce_pipeline()` then reflects the new OCE automatically on next score computation.

This keeps a single, auditable path from evidence → OCE → CE, with the existing change-control and approval gates intact.

---

## 5. Project-specific CE without affecting other Projects

- The central risk model represents control effectiveness **per risk** (`risk_control_effectiveness.risk_id`), not per control globally.
- A Risk is linked to exactly one Project (`project_risks`) → a risk's OCE rows are inherently project-scoped.
- **A shared Control's CE must NOT be auto-reused for every project.** Each project's risk carries its own `risk_control_effectiveness` rows (its own OCE), so project-specific implementation never leaks to other projects.
- **Open decision D-08/Q-07:** whether a single Risk may be shared across multiple Projects (currently the data model allows it via `risks.project_id` + `project_risks`). If shared, the risk's OCE would be shared by definition — this must be explicitly accepted or prohibited.

---

## 6. Control identity mapping (prerequisite)

`ce_control_library.control_id` (varchar, e.g. `ISO27001-A.5.1`) is the new catalog key; `risk_control_effectiveness.control_id` (int) references `framework_controls.id`. A **mapping** is required so a project control can produce OCE rows:

- Add a stable mapping `ce_control_library.control_id ↔ framework_controls.id` (via `framework_control_mappings.reference_name` or a new join).
- Resolution order mirrors `project_assessment_resolve_control()` (`project_assessment.php:213`): framework_control_mappings first, then `framework_controls.control_number`.
- This is Decision D-08 and must be specified before Phase 5 implementation.

---

## 7. Non-goals

- No second CE engine / no stored project CE.
- No bypass of the CE change-control gate.
- No direct write of `risk_scoring` from project services (must go through OCE → engine).
