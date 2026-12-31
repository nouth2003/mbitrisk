# CE aggregation (multi-control)

## Phase 1 — Independent combination

For controls without grouping:

```
CE_total = 1 - ∏(1 - CE_i)
```

Implemented in `ce_aggregation_product_combine()` and used by `ce_compute_aggregate_from_controls()`.

## Phase 2 — Control grouping (catalog)

Columns on `framework_controls`:

| Column | Description |
|--------|-------------|
| `control_group` | Group name (function/domain), max 64 chars |
| `control_group_weight` | Weight 0–1 (UI may enter 0–100%) |

Set on Governance → Controls (add/edit). Setting `ce_control_group_aggregation` (default `1`) enables grouped mode.

## Phase 3 — Per-group

```
CE_group = 1 - ∏(1 - CE_i)   for i in group
```

Controls with empty `control_group` are bucketed as **Ungrouped** when any other control has a group.

## Phase 4 — Final total (grouped)

```
CE_total = Σ (CE_group × group_weight)
```

Weights normalize to sum 1. If no weights are set, groups receive equal weight.

## Phase 5 — Default

If no control has `control_group` set, aggregation uses the simple product formula (Phase 1) for the full set.

## Phase 6 — UI

Mitigation tab → Current/Planned CE accordion shows:

- Individual CE (Likelihood + Impact per control)
- Group CE table (when grouping active)
- Total CE

## Scoring

`get_risk_scores()` calls `ce_compute_aggregate_from_controls()` — no formula change in `ce_build_leg()` / `get_risk_scores()` pipeline beyond this entry point.

## Phase 7 — O(1) incremental product state (Control Lifecycle)

When `control_lifecycle_enabled()` and upgrade `20260744-001` are applied, current-axis CE is maintained incrementally on `risk_scoring`:

```
product_l = Π(1 − OCE_L_i)     CE_L = 1 − product_l
product_i = Π(1 − OCE_I_i)     CE_I = 1 − product_i
```

Single-control update (O(1)):

```
product_new = product_old / (1 − old) × (1 − new)
```

| Item | Location |
|------|----------|
| Engine | `includes/ce_incremental.php` |
| Integration | `control_lifecycle_update_oce()`, `control_lifecycle_add_control_to_risk()` |
| Fallback | `ce_full_recompute()` — drift, `old=1`, planned status |
| Full doc | [CE_INCREMENTAL_PRODUCT_ENGINE.md](./CE_INCREMENTAL_PRODUCT_ENGINE.md) |

## Tests

`tests/ce_aggregation_test.php`  
`tests/ce_incremental_engine_test.php` (O(1) product engine)
