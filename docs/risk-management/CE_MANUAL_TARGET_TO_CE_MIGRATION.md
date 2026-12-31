# Manual Target L/I → Target CE Migration (Phase 4)

## Goal

Convert stored manual **Target Likelihood / Impact** into **Target CE** (`ce_l_target` / `ce_i_target`) so Target Risk is always `f(CE)` under the Phase 4 unified pipeline.

## Formula

```
CE_L_target = 1 − (L_t / L₀)
CE_I_target = 1 − (I_t / I₀)
```

Clamp to `[0, 1]`. If `L_t > L₀` (or I), set CE = `0` and flag `invalid_input`.

## Storage (`risk_scoring`)

| Column | Purpose |
|--------|---------|
| `ce_l_target` | Stored Target CE (likelihood) |
| `ce_i_target` | Stored Target CE (impact) |
| `ce_source` | `migrated_manual` \| `planned_controls` |
| `ce_pipeline_version` | `phase4_unified` |
| `ce_migration_flags` | warnings / invalid_input |

`target_likelihood` / `target_impact` are **soft-deprecated** (kept for audit; drop in a later release).

## Scoring priority

1. Planned controls → pipeline CE  
2. Else stored `ce_source=migrated_manual` → stored CE  
3. Else → Target mirrors Current CE  

Manual `manual_override_target` L/I is **ignored** by default (`ce_manual_target_li_enabled=0`).

## Run migration

```bash
# Dry-run
docker exec mbrisk-web php /var/www/simplerisk/scripts/migrate_manual_target_to_ce.php --dry-run

# Apply
docker exec mbrisk-web php /var/www/simplerisk/scripts/migrate_manual_target_to_ce.php

# Recompute even if CE already stored
docker exec mbrisk-web php /var/www/simplerisk/scripts/migrate_manual_target_to_ce.php --force-recompute
```

Log: `logs/ce_migration.log`

## Schema upgrade

DB upgrade `20260759-001 → 20260760-001` adds columns (or the script calls `ce_manual_target_to_ce_ensure_schema()`).

## UI

- Target Likelihood/Impact editors disabled  
- Calculation Summary shows Target CE  
- Badge when `ce_source=migrated_manual`

## Tests

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_manual_target_to_ce_test.php
```
