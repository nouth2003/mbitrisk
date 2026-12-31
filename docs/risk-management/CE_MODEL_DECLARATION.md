# CE Model Declaration (Phase 4 Hardening)

## Declaration

CE is calculated using a **unified pipeline** based on control **operating effectiveness (OCE)**.

- **Single pipeline:** `compute_ce_pipeline()` (`includes/ce_pipeline.php`)
- **Aggregation:** `multiplicative_independent` → `CE = 1 − Π(1 − CE_i)`
- **No Design Effectiveness (DE)** in risk calculation
- **Stage separation:** Current vs Target differ **only** by control dataset (`current` vs `planned`)
- **Simulation / P7 ghosts** use the **same** pipeline (`stage=simulation`)
- **Legacy engines disabled permanently** (`union`, `incremental`, layered Target builders)
- **Version:** `ce_pipeline_version = phase4_unified` (`CE_PIPELINE_MODE` is immutable)
- **Manual Target L/I deprecated** — migrate to stored `ce_l_target` / `ce_i_target` ([CE_MANUAL_TARGET_TO_CE_MIGRATION.md](CE_MANUAL_TARGET_TO_CE_MIGRATION.md))

## Governance lock

| Control | Behavior |
|---------|----------|
| `$GLOBALS['ce_allow_legacy_ce_modes']` | Removed — setting it throws |
| `CE_PIPELINE_MODE` | Const `phase4_unified` only |
| `ce_compute_ce(..., union\|incremental)` | `LogicException` |
| `ce_compute_ce_layered_total()` | `LogicException` |
| `ce_p5_build_target_leg_union()` | `LogicException` |
| `ce_pipeline_guard_scores()` | Asserts version on score payloads |

## Explainability (AI-ready)

Each `explanation[]` item includes:

| Field | Meaning |
|-------|---------|
| `control_id` | Control identifier |
| `effectiveness` | OCE fraction |
| `contribution` | Marginal share of axis CE |
| `delta_contribution` | Target vs Current contribution delta |
| `stage` | `current` \| `target` \| `simulation` |
| `reason_code` | `low_effectiveness` \| `high_impact` \| `missing_control` \| `improvement` |
| `rank` | Stable ranking (contribution / \|delta\|, tie-break `control_id`) |

`meta.ce_pipeline_hash` / stage hashes support drift detection.

## Snapshot / CI

- Golden fixture: `tests/fixtures/ce_pipeline_golden_snapshot.json`
- Test: `tests/ce_pipeline_hardening_test.php`
- Update snapshot only with review:

```bash
CE_PIPELINE_UPDATE_SNAPSHOT=1 docker exec mbrisk-web php /var/www/simplerisk/tests/ce_pipeline_hardening_test.php
```

## Related

- `docs/risk-management/CE_PIPELINE_PHASE4.md`
- `docs/risk-management/CE_RISK_CALCULATION_FLOW.md`
