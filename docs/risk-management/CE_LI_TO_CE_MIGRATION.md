# L/I BASE → CE BASE Migration (Option A: Pseudo Control)

**Status:** Implemented — schema upgrade `20260745-001`; data migration via CLI  
**Module:** `includes/ce_li_to_ce_migration.php`  
**Related:** [CE_DESIGN_OPERATING.md](./CE_DESIGN_OPERATING.md), [CE_INCREMENTAL_PRODUCT_ENGINE.md](./CE_INCREMENTAL_PRODUCT_ENGINE.md), [CE_RISK_CALCULATION_FLOW.md](./CE_RISK_CALCULATION_FLOW.md)

---

## 1. Objective

Convert risks that store **current L/I directly** on `risk_scoring` into the **CE model** (Option 2: `DE + OCE → runtime CE`) without changing:

- Current likelihood / impact (discrete 1–5)
- Current risk score (1–25)
- Relationships or history tables

Each eligible risk receives **one shared pseudo control** with `DE = 0` and **per-risk OCE** derived from inherent vs current levels.

---

## 2. Strategy (Option A)

| Layer | Value |
|-------|--------|
| **Definition** | Single global `framework_controls` row: *Migrated Control (Auto)* |
| **DE** | `0` (catalog + split columns when present) |
| **OCE** | Derived per risk from stored L/I |
| **Application** | `risk_control_effectiveness` row `status = current` |
| **Mitigation link** | `mitigation_to_controls` (creates mitigation if missing) |

With `DE = 0`, Option 2 reduces to `CE ≈ OCE`, and layered scoring uses:

```
L_current = snap(L₀ × (1 − OCE_L))
```

OCE is solved with **binary search** so `snap()` matches stored discrete levels (not only the linear `1 − Lc/L₀` approximation).

---

## 3. Phases

| Phase | Action |
|-------|--------|
| **P0** | **DB backup** (required before production run) |
| **P1** | Schema: `risk_scoring.ce_migrated`; create/reuse pseudo control |
| **P2** | Derive OCE from `CLASSIC_*` (inherent) vs `current_*` |
| **P3** | Link control + insert RCE + optional product backfill |
| **P4** | Validate via `get_risk_scores()` — **no drift** on L/I/score |
| **P5** | Set `ce_migrated = 1`, enable CE settings, log completion |

---

## 4. Schema

```sql
ALTER TABLE risk_scoring ADD COLUMN ce_migrated TINYINT(1) NOT NULL DEFAULT 0;
```

Applied by upgrade **`20260745-001`** (`upgrade_from_20260744001`).

Settings:

| Name | Purpose |
|------|---------|
| `ce_li_migration_pseudo_control_id` | Cached global pseudo control id |
| `ce_li_to_ce_migration_complete` | ISO timestamp when CLI run succeeded |
| `ce_design_operating_model` | Set to `1` on successful migration |
| `risk_scoring_engine` | Set to `control_effectiveness` |

Reference SQL: `migrations/20260745_ce_li_to_ce_migration.sql`

---

## 5. OCE derivation

### Linear (spec reference)

```
CE_L = clamp(1 − (Lc / L₀), 0, 1)   when L₀ > 0
CE_I = clamp(1 − (Ic / I₀), 0, 1)   when I₀ > 0
```

### Engine-faithful (implementation)

Uses `ce_li_migration_derive_oce()` → snap-aware search so recomputed legs match stored discrete `current_likelihood` / `current_impact`.

### Edge cases

| Case | Behavior |
|------|----------|
| L₀ = 0 | OCE = 0 |
| Lc ≥ L₀ | OCE = 0 |
| Lc = 1, L₀ = 5 | OCE → high enough for snap to 1 |

---

## 6. Skip rules

Risks are **not** given a pseudo control when:

| Condition | Action |
|-----------|--------|
| `manual_override_current = 1` | Skip |
| `ce_migrated = 1` (unless `--force`) | Skip |
| Already has RCE or mitigation controls | Skip insert; mark migrated (already CE-based) |

Use `--include-controlled` only for exceptional cases (can double-count CE).

---

## 7. CLI

```bash
# 1. Backup database first

# 2. Apply schema
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php

# 3. Dry run
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_li_to_ce_migration.php --dry-run

# 4. Migrate (batch 200)
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_li_to_ce_migration.php --batch-size=200

# 5. Audit drift on migrated risks
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_li_to_ce_migration.php --audit

# Options
#   --validate-only   Compute OCE only, no writes
#   --force           Re-process ce_migrated rows
#   --limit=N         Process N risks
#   --offset=N        Batch offset
```

---

## 8. Validation

After each risk migration:

```php
ce_li_migration_validate_risk_scores($internal_id, $old_l, $old_i, $old_score);
```

Compares `get_risk_scores()` current leg to **pre-migration** stored values. Any failure aborts that risk with `failed_validation` and is counted in `failed_ids`.

Post-migration audit:

```bash
php scripts/run_li_to_ce_migration.php --audit
```

---

## 9. Success criteria

- 100% eligible risks migrated or explicitly skipped (already controlled)
- Zero validation failures on migrated set
- Each migrated L/I-only risk has ≥ 1 control (pseudo)
- Recomputed scores match stored snapshots
- `ce_li_to_ce_migration_complete` set

---

## 10. Post-migration (Phase 2.1)

Replace pseudo controls with real catalog controls over time:

1. Add real controls on Mitigation tab
2. Set DE + OCE explicitly
3. Remove pseudo control from mitigation when redundant
4. Re-validate scores after each refinement

Pseudo control identifier: `control_number = MIGRATED-AUTO-001`

---

## 11. Tests

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_li_to_ce_migration_test.php
```

Covers OCE edge cases and snap fidelity for representative L/I pairs.

---

## 12. File map

| File | Role |
|------|------|
| `includes/ce_li_to_ce_migration.php` | Core migration + validation |
| `scripts/run_li_to_ce_migration.php` | CLI entry |
| `migrations/20260745_ce_li_to_ce_migration.sql` | Schema reference |
| `includes/upgrade.php` | `upgrade_from_20260744001` |

---

*Last updated: 2026-07-13*
