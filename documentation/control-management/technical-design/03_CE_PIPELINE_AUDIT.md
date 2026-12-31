# 03 — Full CE Pipeline Audit (Source-Code Verified)

**Priority:** Critical — Direct source-code trace of `phase4_unified` CE Pipeline.

---

## 1. Entry Points Inventory

| Component | File | Function / Constant | Input | Output | Side Effects |
|---|---|---|---|---|---|
| Pipeline Lock | `includes/ce_pipeline.php:17-20, 780-794` | `CE_PIPELINE_MODE = 'phase4_unified'`, `ce_pipeline_assert_mode_locked()` | None | Throws `LogicException` if tampered | None (governance lock) |
| Unified CE Engine | `includes/ce_pipeline.php:50-108` | `compute_ce_pipeline(array $input)` | `controls`, `stage`, `dimension`, `allow_zero_control_id` | `CE`, `CE_L`, `CE_I`, `meta`, `explanation*` | None (pure calculation) |
| Current + Target Stages | `includes/ce_pipeline.php:291-361` | `compute_ce_pipeline_stages($current, $planned)` | Current & planned `rce` rows | `CE_L_current`, `CE_I_current`, `CE_L_target`, `CE_I_target`, `meta` | None |
| Future-State Merge | `includes/ce_pipeline.php:178-271` | `ce_merge_controls_for_target_future_state()`, `ce_pipeline_target_row_apply_non_degradation()` | Current + planned arrays | Merged future-state control list | None |
| Bucket Sanitization | `includes/ce_scale.php:40-54` | `CE_I_AGGREGATION_LEVELS`, `ce_sanitize_ce_i()` | Raw OCE fraction | Clamped `[0.01, 0.9]` snapped to `{0.1, 0.3, 0.5, 0.7, 0.9}` | Logs `CE_BUCKET_JUMP` if delta ≥ 0.15 |
| Safeguarded Product | `includes/ce_aggregation_safeguards.php:23-29, 233-365` | `ce_aggregate_product_safeguarded()` | Normalized entries | `CE_total`, `CE_total_raw`, `CE_total_capped`, `details` | Optional jump log |
| DE Compatibility Stub | `includes/ce_compute_ce.php:39-47` | `ce_compute_control_effectiveness($DE, $OCE_L, $OCE_I)` | DE (ignored), OCE_L, OCE_I | `['likelihood' => OCE_L, 'impact' => OCE_I]` | None (`DE` explicitly `unset`) |
| Risk Scoring Orchestrator | `includes/ce_risk_scoring.php:1476-1565, 1756` | Scoring builder + `ce_scores_mirror_target_when_planned_empty()` | Risk + `risk_control_effectiveness` rows | Inherent, Current, Target legs (`L`, `I`, score) | Persists `risk_scoring`, audit logs |
| Risk Calculation Flow | `includes/ce_risk_calculation_flow.php:69-117` | `ce_risk_calc_adjusted_continuous_level()` | Inherent `L₀/I₀`, `Total_CE` | `L = L₀ × (1 - Total_CE)` | None |
| Import CE Bridge | `includes/ce_import_helper.php:859-922, 1116` | `ce_import_compute_ce_pipeline($risk_id)` | `risk_id` | Pipeline result | Updates scoring on import |
| DB Treatment Guards | MariaDB Triggers | `rce_treatment_guard_planned_insert/update`, `risk_scoring_treatment_guard_update` | `INSERT`/`UPDATE` on `rce` & `risk_scoring` | Blocks invalid planned/target edits under `accept`/`transfer` | Raises SQLSTATE error |

---

## 2. Exact Verified Formula Chain

### Step 1: Per-Control OCE Extraction (`includes/ce_pipeline.php:489-520`)
- Reads `effectiveness_likelihood` / `ce_likelihood` (and `impact` equivalent) from `risk_control_effectiveness`.
- Multiplies by `ce_confidence` (default `1.00`, clamped `[0, 1]`).
- **DE is NEVER applied** (`uses_de = false`).

### Step 2: Sanitization & Ceiling Bucket Normalization (`includes/ce_scale.php:40-54`)
- Clamps raw fraction with `CE_I_SANITIZE_EPSILON = 0.01`, max `0.90`.
- Maps to discrete ceiling buckets: **`0.1, 0.3, 0.5, 0.7, 0.9`** (`ce_scale_json` in `settings` confirms `1=0.1, 2=0.3, 3=0.5, 4=0.7, 5=0.9`).

### Step 3: Correlation Adjustment (`includes/ce_aggregation_safeguards.php:26, 299`)
- `CE_adj_i = ρ × CE_norm_i`, with verified default **`ρ = 0.7`** (`CE_CORRELATION_FACTOR_DEFAULT`).

### Step 4: Rank Dampening (`includes/ce_aggregation_safeguards.php:29, 182-207, 310-340`)
- Sort controls descending by `CE_adj_i` (tie-break: `control_id ASC`).
- For 1-based rank `i`: `weight_i = 1 / (1 + α × (i - 1))`, verified default **`α = 0.5`** (`CE_DAMPENING_ALPHA_DEFAULT`).
- Dampened effectiveness: `CE_eff_i = 1 - (1 - CE_adj_i)^weight_i`.

### Step 5: Multiplicative Aggregation & Cap (`includes/ce_aggregation_safeguards.php:23, 342-365`)
- `CE_total_raw = 1 - Π(1 - CE_eff_i)`
- `CE_total = min(CE_total_raw, CE_TOTAL_CAP)`, verified default **`CE_TOTAL_CAP = 0.95`**.
- Combined scalar (`ce_pipeline.php:74`): `CE = round(1 - (1 - CE_L) × (1 - CE_I), 4)`.

### Worked Numeric Example (2 Controls: `OCE_L = 0.70`, `OCE_L = 0.50`)
1. Bucketed: `0.7`, `0.5`.
2. Correlation (`ρ = 0.7`): `CE_adj_1 = 0.49`, `CE_adj_2 = 0.35`.
3. Dampening (`α = 0.5`):
   - Rank 1: `weight_1 = 1.0` → `CE_eff_1 = 0.49`.
   - Rank 2: `weight_2 = 1 / 1.5 = 0.666667` → `CE_eff_2 = 1 - (1 - 0.35)^(2/3) = 1 - 0.65^0.666667 ≈ 0.2498`.
4. Product: `CE_total_raw = 1 - (1 - 0.49)(1 - 0.2498) = 1 - 0.51 × 0.7502 = 0.6174` (< `0.95` cap → `CE_L = 0.6174`).
5. Applied to Inherent `L₀ = 5`: `L_current = 5 × (1 - 0.6174) = 1.913` (snapped to discrete leg in `ce_build_leg()`).

---

## 3. Current / Target Isolation & Critical Discrepancy Found

| Check | Actual Verified Behavior |
|---|---|
| Does `planned` enter Current CE? | **No.** `compute_ce_pipeline_current($current_controls)` receives only `status = 'current'` rows. Planned measures NEVER alter Current Risk. |
| Does `current` enter Target CE? | **YES — when `planned` is non-empty!** `ce_merge_controls_for_target_future_state()` (`ce_pipeline.php:178-215`) builds Target over **`current ∪ planned`** (same `control_id`: planned overrides current, guarded by non-degradation policy so Target cannot regress below Current unless allowed). **This differs from a naive "planned-only" assumption and must be preserved in our integration design.** |
| Empty `planned` fallback? | **Yes.** `planned_rows === 0` mirrors Current (`mirrored_from: current_no_planned`), unless migrated manual Target CE exists or treatment strategy is `avoid` (`FORCED_MIN`) / `accept` / `transfer` (`FROZEN`). |
| Treatment strategy DB guards? | Enforced by triggers `rce_treatment_guard_planned_insert/update` and `risk_scoring_treatment_guard_update`. |

---

## 4. Regression Surface

Modules that read `risk_control_effectiveness`, `risk_scoring`, or `compute_ce_pipeline()`:
1. Risk Detail & Edit (`management/view.php`, `includes/ce_risk_scoring.php`, `includes/ce_risk_scoring_v2.php`).
2. Risk Import (`includes/import/ImportService.php`, `includes/ce_import_helper.php`).
3. AI Control Recommendations & Optimizer (`includes/ce_phase6_optimization.php`, `api/ce_optimize_*.php`).
4. Reporting & Dashboards (`reports/`, `includes/security_reporting.php`).
5. Project Risk & Security Gate (`includes/project_risk.php`, `includes/finding_reconciliation.php`).
6. Review Cycle Snapshots (`risk_review_snapshots`, `trg_risks_archive_review_snapshots`).
