# Risk calculation flow: Inherent → Current → Target (Phase 3)

Single source of truth for formulas: `includes/ce_risk_calculation_flow.php`  
Orchestration (DB, discrete buckets, persist): `includes/ce_risk_scoring.php` / `includes/ce_risk_scoring_v2.php`

## Phase 4 lock — unified CE pipeline (authoritative)

CE is calculated using a **unified pipeline** based on operating control effectiveness (OCE).

`Current` and `Target` differ **only** by the control dataset (`current` vs `planned`).

Design Effectiveness is **not** used in risk calculation.

| Item | Value |
|------|--------|
| Entry | `compute_ce_pipeline($input)` in `includes/ce_pipeline.php` |
| Aggregation | `multiplicative_independent` → `CE = 1 − Π(1 − CE_i)` |
| Version / mode | `ce_pipeline_version = phase4_unified` (`CE_PIPELINE_MODE` immutable) |
| Stages | `current` \| `target` \| `simulation` (label only) |
| Explain | `explanation[]` with contribution, `delta_contribution`, `reason_code`, `rank` |
| Governance | Legacy union/incremental/layered **always throw** — no runtime toggle |

See **[CE Model Declaration](CE_MODEL_DECLARATION.md)** and snapshot test `tests/ce_pipeline_hardening_test.php`.

---



| Leg | CE source | Formula | DE |
|-----|-----------|---------|----|
| **Current** | current OCE rows | `L=L₀×(1−CE_L)`, `I=I₀×(1−CE_I)` | Not used in score |
| **Target** | future state: current OCE ∪ planned OCE | same from L₀/I₀ | Not used in score |

- Target mode is **always** `independent` (`ce_p5_target_calculation_mode()` hard-locks / heals settings).
- Anti-patterns removed: Target ≠ Current+Planned **additive stacking** (no incremental double count); no `union` / `incremental` Target modes; no `CE = DE × OCE` in scoring.
- API aliases: `CE_L_target`, `CE_I_target`, `target_risk` (plus legacy `audit.CE_target_L/I`).
- Empty planned controls → Target mirrors Current.

## 1. Definitions

| Term | Meaning |
|------|---------|
| **L₀, I₀** | Inherent likelihood and impact (assessment / `CLASSIC_*`) |
| **DE** | Design effectiveness — **design-quality metadata only**; does not affect residual risk |
| **OCE / CE** | Operating control effectiveness per control (risk row) — used in scoring |
| **CE_L_current / CE_I_current** | Aggregated current OCE per axis |
| **CE_L_target / CE_I_target** | Aggregated future-state OCE per axis (current ∪ planned, non-degradation) |
| **Current** | Risk after **current** controls |
| **Target** | Future-state risk from current ∪ planned controls |

## 2. Per-control effectiveness

**Scoring rule (Phase 2C + Phase 3):** `Eff = OCE` (stored `effectiveness_*` / `ce_*`).

Design Effectiveness may still be stored and shown in control detail, but `ce_risk_calculate_effectiveness_fraction()` ignores DE.

| Deprecated modes | Status |
|------------------|--------|
| `DE_CE` / `Eff = DE × CE` | Removed from scoring SSOT |

Implemented: `ce_risk_calculate_effectiveness_fraction()` in `includes/ce_risk_mode.php`.

Percent inputs: divide by 100 when value > 1.

## 3. Multiple controls (complementary model)

Controls are treated as **independent**. Do not sum Eff (would exceed 100%).

```
Total_Eff_L = 1 − Π(1 − Eff_L_i)
Total_Eff_I = 1 − Π(1 − Eff_I_i)
```

Always capped: `Total_Eff ≤ 1`.

Implemented: `ce_risk_calc_complementary_aggregate()`; used in `ce_aggregation_product_combine()` via `ce_compute_aggregate_from_controls()`.

## 4. Current risk

### Layered 3D matrix (default)

Module: `includes/ce_layered_3d_matrix.php`.

Inherent L₀, I₀ use the **1–5** scale (same as matrix ordinals). CE is aggregated fraction 0–1.

```
L₁ = L₀ × (1 − CE_L)
I₁ = I₀ × (1 − CE_I)
L_final = ce_snap_to_level(L₁)   // >= 4.5→5, >= 3.5→4, …
I_final = ce_snap_to_level(I₁)
Risk = L_final × I_final          // 1–25 matrix score
```

Risk level labels: `ce_layered_risk_level()` (≥20 Rất cao, ≥12 Cao, ≥5 Trung bình, else Thấp).  
UI shows continuous → snapped, e.g. `2.8 → 3`, and matrix score `12 (Cao)`.  
Debug: `ce_layered_debug_log` → `[CE_LAYERED_3D]` JSON.

Implemented: `ce_build_leg()` / `ce_finalize_leg_from_continuous()` in `get_risk_scores()`.

### Legacy note

Normalized 0–1 float scoring (`ce_normalized_linear.php`) is **disabled**; do not use for matrix alignment.

On continuous inherent scale (1–5):

```
L_current = L₀ × (1 − Total_Eff_L)
I_current = I₀ × (1 − Total_Eff_I)
```

Implemented: `ce_build_leg(L₀, I₀, Total_Eff_L, Total_Eff_I, apply_ce=true)` in `get_risk_scores()`.

## 5. Residual / target risk (future state: current ∪ planned)

**Phase 4 SSOT:** Target is the **future state** from the current baseline merged with planned OCE
on the inherent base (L₀, I₀). It does **not** use Design Effectiveness (DE) and does **not**
incrementally stack planned CE on top of current CE (no double count).

```
future_state = current rows overlaid by planned rows with the same control_id
CE_L_target = aggregate(future_state OCE on Likelihood)   // complementary product
CE_I_target = aggregate(future_state OCE on Impact)

L_target = L₀ × (1 − CE_L_target)
I_target = I₀ × (1 − CE_I_target)
```

**Non-degradation (default):** for the same `control_id`, if planned CE is weaker than current CE
on an axis, keep the current value (`ce_non_degradation_ignored`). Planned CE stronger than current
is applied normally. Setting `ce_target_allow_degradation = 1` lets weaker planned CE reduce target CE.

| Case | Result |
|------|--------|
| No planned rows | Target **mirrors Current** (same L/I/score/CE) |
| Planned control not in current | Added to future state → Target risk decreases |
| Planned row same control, stronger | Target CE improves on that axis |
| Planned row same control, weaker (degradation OFF) | Current CE kept → Target cannot regress |
| DE changed only | Target risk **unchanged** (DE is metadata) |
| Setting `union` / `incremental` | Forced to `independent` (or thrown in strict mode) |

**Mode:** Only `independent` — `ce_p5_target_calculation_mode()` always returns that value.

**API:** `get_risk_scores()` returns `CE_L_target`, `CE_I_target`, `target_risk` (plus audit aliases). `ce_target_percent` if present is derived, not SSOT.

**Implemented:** `compute_ce_pipeline_stages()` → `ce_merge_controls_for_target_future_state()` /
`ce_pipeline_target_row_apply_non_degradation()` (`includes/ce_pipeline.php`) +
`ce_build_target_leg_independent()` / V2 `compute_target_ce()`.

**Cache:** bump `CE_EVENT_CACHE_HASH_VERSION` in `includes/ce_event_state_cache.php` when merge
semantics change, so `risk_ce_state_cache` rows are recomputed instead of serving stale Target CE.

## 6. Score

```
Inherent score = L₀ × I₀
Current score  = L_current × I_current   (discrete L/I after bucket map)
Residual score = L_residual × I_residual
```

Implemented: `calculateRisk()` / `ce_score_from_discrete()`.

Display scale: raw 1–25 (`RISK_SCORE_MAX`).

## 7. Discrete levels and config-based labels

After continuous adjustment, likelihood and impact are mapped once to ordinals 1–5:

```
ce_map_continuous_to_discrete(continuous)  → 1..5
```

Risk **level names** (Low / Medium / High) come from admin configuration (`risk_level_method.php`, matrix thresholds)—not hard-coded score bands in the CE engine.

## 8. Worked example

**Input:** L₀ = 4, I₀ = 4  

| Control | DE_L | CE_L | Eff_L | DE_I | CE_I | Eff_I |
|---------|------|------|-------|------|------|-------|
| A | 50% | 60% | 30% | 70% | 40% | 28% |
| B | 40% | 50% | 20% | 60% | 50% | 30% |

**Aggregation:**

```
Total_Eff_L = 1 − (1−0.30)(1−0.20) = 0.44
Total_Eff_I = 1 − (1−0.28)(1−0.30) = 0.496
```

**Current (continuous):**

```
L_current = 4 × (1 − 0.44) = 2.24
I_current = 4 × (1 − 0.496) = 2.016
```

Then discrete bucket map → e.g. L≈2, I≈2 → score ≈ 4 (Medium band depends on config).

## 9. Rules

| Rule | Behaviour |
|------|-----------|
| DE | Design metadata only — does not change Current/Target residual scores |
| Cap | Total_CE ≤ 1 |
| Independence | Required for Π(1−CE) model |
| No current CE rows | Current = Inherent |
| No planned CE rows | Target **mirrors Current** |
| Mode lock | Only `independent` (`union` / `incremental` healed/rejected) |

## 10. System mapping

| UI / DB stage | Based on |
|---------------|----------|
| Inherent | Raw assessment (`CLASSIC_likelihood`, `CLASSIC_impact`, `calculated_risk`) |
| Current | Current OCE → CE_L/I → L/I |
| **Target** | Future state: current OCE ∪ planned OCE (non-degradation by default) → CE_L_target / CE_I_target → L₀/I₀ × (1 − CE) |

## 11. Related modules

| Module | Role |
|--------|------|
| `ce_de_ce_relationship.php` | DE vs OCE gap UI / validation (not scoring) |
| `ce_aggregation.php` | Product combine (+ optional control groups) |
| `ce_risk_scoring.php` | `get_risk_scores()`, persist, discrete finalize |
| `ce_risk_scoring_v2.php` | V2 `compute_target_ce()` / planned-only Target |
| `ce_risk_intelligence.php` | P3: traceability, overlap, delta, simulation, recommendations |
| `ce_mitigation_controls_ui.php` | Current may show DE; Target hides DE at risk level |

See also: [Advanced Risk Intelligence (P3)](ADVANCED_RISK_INTELLIGENCE.md)

## 12. Tests

- `tests/ce_target_mode_phase3_lock_test.php` — mode lock + DE ignored + mirror Current
- `tests/ce_target_ce_phase3_test.php` — planned-only Target CE contracts
- `tests/ce_risk_calculation_flow_test.php` — continuous stages
- `tests/ce_risk_scoring_logic_test.php` — leg building, discrete snap

## 13. Post-deploy recalculation

After deploying target CE accumulation or degradation policy changes, recalculate stored scores:

```bash
php scripts/recalc_risk_scores_from_ce.php
```

Or per risk: `persist_risk_scores_from_ce($display_risk_id)` in `includes/ce_risk_scoring.php`.

## 10. Incremental product engine (O(1), lifecycle)

When Control Lifecycle is enabled and DB upgrade `20260744-001` is applied, current-axis aggregation can skip full control scans:

- Stored state: `risk_scoring.product_l`, `product_i`, `control_count`
- Update: `ce_incremental_update()` in `includes/ce_incremental.php`
- Formula unchanged: `CE = 1 − Π(1 − Eff_i)` with lifecycle **OCE-only** per-control fractions

Full recompute remains as fallback (drift, `old=1`, planned CE). See [CE_INCREMENTAL_PRODUCT_ENGINE.md](./CE_INCREMENTAL_PRODUCT_ENGINE.md).

## 11. L/I → CE bulk migration

Legacy risks with stored L/I only can be converted to CE rows via pseudo control (Option A). See [CE_LI_TO_CE_MIGRATION.md](./CE_LI_TO_CE_MIGRATION.md).
