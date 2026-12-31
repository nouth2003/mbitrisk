# CE Design vs Operating vs Target

Separates **reusable control design** from **per-risk operating reality** used in risk math.

## Data model (SimpleRisk mapping)

| Spec | Table | Column |
|------|-------|--------|
| `ce_design_percent` | `framework_controls` | Default design CE (0–1) |
| `ce_operating_percent` | `risk_control_effectiveness` (`status=current`) | Operating CE; scoring uses `effectiveness_likelihood` / `effectiveness_impact` |
| `ce_target_percent` | `risk_control_effectiveness` (`status=planned`) | Target CE |

## Default on link

When a control is assigned to a risk mitigation:

`ce_operating_percent` ← `ce_design_percent` (or maturity fallback)  
`ce_source` = `inherited`

## Risk calculation

`get_risk_scores()` → `ce_scoring_resolve_controls()`:

- With `ce_design_operating_model=1`: **only persisted** `risk_control_effectiveness` rows (no virtual catalog injection at score time).
- **Never** reads `framework_controls.ce_design_percent` in aggregation.

## UI

| Column | Editable |
|--------|----------|
| Design CE | No (catalog) |
| Current CE (L/I) | Yes (`ce_current` POST) |
| Target CE (L/I) | Yes (`ce_planned` POST) |

## ce_source

| Value | Meaning |
|-------|---------|
| `inherited` | Copied from design on link |
| `manual` | User edited operating/target |
| `calculated` | Reconciled from level/percent |

## Settings

- `ce_design_operating_model` — `1` (default) enables model

## Upgrade

App version `20260603-005` — `upgrade_from_20260603004`

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```
