# CE Incremental Product Engine (O(1) Update)

**Status:** Implemented (upgrade `20260744-001`)  
**Module:** `includes/ce_incremental.php`  
**Related:** [CE_AGGREGATION.md](./CE_AGGREGATION.md), [CONTROL_LIFECYCLE_AND_LAYERED_RISK.md](./CONTROL_LIFECYCLE_AND_LAYERED_RISK.md), [RISK_VERSION_ORCHESTRATOR_HARDENING.md](./RISK_VERSION_ORCHESTRATOR_HARDENING.md)

---

## 1. Objective

Replace full CE recomputation over all controls with **incremental product aggregation** when Control Lifecycle is enabled:

| Before | After |
|--------|-------|
| OCE change → mark dirty → recompute all controls O(n) | OCE change → O(1) product update |
| Wrapper always runs `ce_recompute_all_dirty()` | Wrapper skips recompute when state is already consistent |
| Full scan on every flush | Full recompute only as **fallback** (edge cases, drift) |

Exact math is preserved:

```
CE = 1 − Π(1 − OCEᵢ)
```

In lifecycle mode, per-control fractions use **OCE only** (no DE leakage). See `ce_row_axis_aggregate_fraction()` when `control_lifecycle_enabled()`.

---

## 2. Stored state (`risk_scoring`)

| Column | Default | Meaning |
|--------|---------|---------|
| `product_l` | `1` | Survival product on likelihood axis: `Π(1 − OCE_L_i)` |
| `product_i` | `1` | Survival product on impact axis: `Π(1 − OCE_I_i)` |
| `control_count` | `0` | Number of current controls in the aggregate |

Derived CE (not stored as separate columns):

```
CE_L = 1 − product_l
CE_I = 1 − product_i
```

**Setting:** `ce_incremental_product_enabled` = `1` (set by migration). Requires `control_lifecycle_enabled()` and schema columns.

**Migration:** `upgrade_from_20260743001()` → `20260744-001`; reference SQL: `migrations/20260744_ce_incremental_product.sql`.

---

## 3. O(1) update formula

When one control changes from `old` → `new` on an axis:

```
product_new = product_old / (1 − old) × (1 − new)
CE         = 1 − product_new
```

Implementation: `ce_incremental_update($internal_risk_id, $old_l, $old_i, $new_l, $new_i, $options)`.

| Mutation | Arguments |
|----------|-----------|
| **Add control** | `old_l = null`, `old_i = null`, `new_*` = OCE values |
| **Update OCE** | all four values set |
| **Remove control** | `old_*` = previous OCE, `new_l = 0`, `new_i = 0` |

`control_count` increments on add (`old` null), decrements on remove (`new` zero with `old` set).

---

## 4. Core functions

| Function | Role |
|----------|------|
| `ce_incremental_enabled()` | Lifecycle + schema + setting gate |
| `ce_incremental_update()` | O(1) product step + persist + clear dirty |
| `ce_incremental_safe_divide()` | Avoid divide-by-zero when `old → 1` |
| `ce_incremental_clamp_product()` | Clamp survival product to `[0, 1]` |
| `ce_compute_full()` | Full recompute baseline from RCE rows |
| `ce_full_recompute()` | Rebuild products + scores (O(n) fallback) |
| `ce_incremental_detect_drift()` | Compare stored products vs `ce_compute_full()` |
| `ce_incremental_persist_scores()` | Write `current_risk` / L/I from aggregate CE without control scan |
| `ce_incremental_get_rce_oce()` | Read prior OCE before upsert |

---

## 5. Fallback to full recompute

Triggered when:

- `old_l` or `old_i` ≥ `1 − ε` (division impossible)
- `safe_divide` hits near-zero denominator
- Post-update **drift** > `0.0001` vs full compute
- `status !== 'current'` (planned axis uses full recompute for now)
- Schema not ready or incremental disabled

```php
if ($old_l == 1 || ce_incremental_detect_drift($risk_id)) {
    ce_full_recompute($risk_id);
}
```

Drift and score mismatches are logged; wrapper post-flush still runs `ce_assert_no_scoring_drift_batch()`.

---

## 6. Integration points

### 6.1 Control Lifecycle (OCE mutations)

**File:** `includes/control_lifecycle.php`

| Flow | Behavior |
|------|----------|
| `control_lifecycle_update_oce()` | Read existing OCE → upsert RCE → `ce_incremental_update()` |
| `control_lifecycle_add_control_to_risk()` | After new RCE seed only → `ce_incremental_update(null, null, 0, 0)` |

Replaces the previous pattern of `persist_risk_scores_from_ce()` + dirty-only deferral for lifecycle current-axis updates.

### 6.2 Version flush wrapper

**File:** `includes/risk_version_wrapper.php`

**Before (every mutation):**

```
RECOMPUTE (ce_recompute_all_dirty) → VALIDATE → ENQUEUE → FLUSH → VERIFY
```

**After (incremental enabled):**

```
RESOLVE DIRTY (fallback full recompute only) → VALIDATE → ENQUEUE → FLUSH → VERIFY
```

Normal lifecycle OCE path leaves no dirty flags — scores are persisted in O(1) before flush.

API boundaries still use `with_risk_version_flush()`.

### 6.3 What still marks dirty

`ce_upsert_control_effectiveness()` always calls `risk_version_submit_mark_ce_dirty()`. Incremental path clears dirty via `ce_incremental_note_clean()` after successful update.

Non-lifecycle code paths continue to use `ce_recompute_all_dirty()` in the wrapper.

---

## 7. Lifecycle invariants preserved

| Invariant | How |
|-----------|-----|
| No DE leakage into CE aggregate | Lifecycle uses OCE-only fractions in product |
| No version snapshot from dirty CE | Scores persisted before flush; wrapper validates no dirty |
| Version queue consistency | `ce_incremental_queue_version_sync()` mirrors `persist_risk_scores_from_ce()` |
| Exact complementary formula | Product model equivalent to `ce_compute_aggregate_from_controls()` |

---

## 8. Performance

| Scenario | Complexity |
|----------|------------|
| Single OCE update | **O(1)** |
| 100+ controls on risk | **O(1)** per mutation |
| Batch API (wrapper flush) | No full recompute in normal lifecycle flow |
| Fallback / backfill / drift repair | O(n) |

---

## 9. Tests

```bash
# Pure math + optional DB (needs upgrade 20260744-001)
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_incremental_engine_test.php

# Control lifecycle regression
docker exec mbrisk-web php /var/www/simplerisk/tests/control_lifecycle_full_test.php
```

**Coverage:**

- O(1) vs full recompute (add / replace / delete)
- 120-control stress
- 200-step random mutation sequence
- Drift check after full recompute (DB tier)

---

## 10. Upgrade & verification

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

Verify columns:

```bash
docker exec mbrisk-web php -r "
require '/var/www/simplerisk/includes/functions.php';
echo field_exists_in_table('product_l','risk_scoring') ? 'product_l: ok\n' : 'product_l: missing\n';
echo get_setting('ce_incremental_product_enabled') . \"\n\";
"
```

---

## 11. Related modules (do not confuse)

| Module | Purpose |
|--------|---------|
| `ce_incremental.php` | **This engine** — stored products on `risk_scoring` |
| `ce_incremental_state_update.php` | P6.3.2C event delta on CE cache (`ce_apply_control_delta_event`) |
| `ce_incremental_compute.php` | P6.5 delta compute for score projections |
| `ce_incremental_scoring.php` | P6.5 incremental scoring flag path |

The O(1) product engine is the **lifecycle + version-flush** path for current-axis CE on `risk_scoring`.

---

## 12. Diagram

```
OCE save (lifecycle API)
    │
    ├─ read old OCE from RCE
    ├─ ce_upsert_control_effectiveness()  [marks ce_dirty]
    │
    └─ ce_incremental_update()
           ├─ product_l/i  O(1)
           ├─ ce_incremental_persist_scores()
           ├─ clear ce_dirty
           └─ queue version sync

with_risk_version_flush() at API boundary
    │
    ├─ (no dirty) skip recompute
    ├─ enqueue orphan dirty if any
    ├─ risk_version_submit_flush_or_fail()
    └─ ce_assert_no_scoring_drift_batch()
```

---

*Last updated: 2026-07-08 — Control Lifecycle Implementation Pack + O(1) CE engine.*
