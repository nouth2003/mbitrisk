# Phase 4 — Unified CE Pipeline (Hardened)

**SSOT:** `includes/ce_pipeline.php` → `compute_ce_pipeline()`

**Audit declaration:** [CE_MODEL_DECLARATION.md](CE_MODEL_DECLARATION.md)

## Rule

> CE is calculated using a unified pipeline based on control operating effectiveness.
>
> Current and Target differ only by control dataset (current vs planned).
>
> Design Effectiveness is not used in risk calculation.

## Formula

```
CE_axis = 1 − Π(1 − OCE_i)     // multiplicative_independent
L = L₀ × (1 − CE_L)
I = I₀ × (1 − CE_I)
```

Cap: org `ce_max_fraction` / `CE_COMPUTE_CE_MAX` (via `ce_pipeline_finalize`).

## Target future-state merge (current ∪ planned)

`compute_ce_pipeline_stages()` builds the Target dataset with
`ce_merge_controls_for_target_future_state($current_controls, $planned_controls)`:

```
future_state = current rows, overlaid by planned rows with the same control_id
CE_target    = 1 − Π(1 − OCE_i) over future_state
```

**Non-degradation (default `ce_target_allow_degradation = 0`):** when a planned row has the same
`control_id` as a current row and the planned effectiveness is weaker on an axis, the **current**
per-axis value is kept instead of the planned value
(`ce_pipeline_target_row_apply_non_degradation()`, marker `ce_non_degradation_ignored`).
When the planned value is stronger, planned wins. With degradation enabled, planned always wins.

Consequences:

- Target can never become worse than Current when degradation is disabled.
- A planned row for an already-current control only improves Target when it is stronger.
- Planned rows for controls **not** in Current are added to the future-state set (union).

Cache coherence: `risk_ce_state_cache.ce_hash_controls` is salted with
`CE_EVENT_CACHE_HASH_VERSION` (`includes/ce_event_state_cache.php`). Bump the constant when the
aggregation/merge semantics change so stale cached `ce_target_*` values fall back to a full
recompute automatically.

## Governance (immutable)

| Item | Value |
|------|--------|
| `CE_PIPELINE_MODE` | `phase4_unified` (const — not overridable) |
| `ce_pipeline_version` | `phase4_unified` |
| Legacy flag | Permanently disabled — setting throws |
| `union` / `incremental` / layered | Always `LogicException` |

## Entry points (all adapters)

| Call site | Adapter |
|-----------|---------|
| Scoring V1 | `compute_ce_pipeline_stages()` + `ce_pipeline_guard_scores()` |
| Scoring V2 | same in `v2_build_scores_package` |
| `ce_compute_ce(..., product\|overlap)` | `compute_ce_pipeline_axis()` |
| `v2_aggregate_ce` | `compute_ce_pipeline_axis()` |
| P7 ghost simulation | `compute_ce_pipeline_simulation()` |

## Output shape (AI-ready)

```json
{
  "CE": 0.75,
  "CE_L": 0.75,
  "CE_I": 0.4,
  "meta": {
    "stage": "current",
    "controls_used": 2,
    "aggregation_method": "multiplicative_independent",
    "ce_pipeline_version": "phase4_unified",
    "ce_pipeline_mode": "phase4_unified",
    "ce_pipeline_hash": "…",
    "uses_de": false
  },
  "explanation": [
    {
      "control_id": 1,
      "effectiveness": 0.5,
      "contribution": 0.5,
      "delta_contribution": 0.12,
      "stage": "target",
      "reason_code": "improvement",
      "rank": 1
    }
  ]
}
```

Scores payload also exposes `CE_L_current` / `CE_I_current` / `CE_L_target` / `CE_I_target` and `ce_pipeline`.

## Snapshot / CI

- Golden fixture: `tests/fixtures/ce_pipeline_golden_snapshot.json`
- Contract + governance: `tests/ce_pipeline_hardening_test.php`
- Unit: `tests/ce_pipeline_phase4_test.php`

Update snapshot only with review:

```bash
CE_PIPELINE_UPDATE_SNAPSHOT=1 docker exec mbrisk-web php /var/www/simplerisk/tests/ce_pipeline_hardening_test.php
```
