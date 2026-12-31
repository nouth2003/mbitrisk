# Hybrid LI Import Mode (Safe Import → CE Conversion)

Import risks using **explicit Likelihood / Impact** legs without control effectiveness (CE) rows, preserve file scores, enforce **treatment strategy** rules at import time, and convert safely to **CE_BASED** scoring later.

> **Related:** [TREATMENT_STRATEGY_CONTRACT.md](./TREATMENT_STRATEGY_CONTRACT.md) (strategy authority), [CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md](./CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md) (scoring legs), [RISK_VIEW_MITIGATION_TAB.md](./RISK_VIEW_MITIGATION_TAB.md) (UI badge / notice), [RISK_VERSIONED_ARCHITECTURE_UPGRADE.md](./RISK_VERSIONED_ARCHITECTURE_UPGRADE.md) (DB upgrade), [RISK_VERSION_ORCHESTRATOR_HARDENING.md](./RISK_VERSION_ORCHESTRATOR_HARDENING.md) (idempotency / orchestrator)

---

## 1. Overview

| Phase | Mode | Behavior |
|-------|------|----------|
| **Import** | LI-based hybrid | Store inherent + current + target L/I; manual overrides; **no** `risk_control_effectiveness` rows |
| **Later** | CE-based | `convert_risk_to_ce_based()` derives synthetic CE, creates implicit control, recomputes via CE engine |

**Design goals:**

- Import without CE columns or control library linkage
- Preserve exact L/I scores from the spreadsheet
- Reject invalid strategy/target combinations (no silent fixes)
- Full compatibility with strategy guard, DB triggers, cache, and scoring router

### Schema mapping (code vs spec)

| Spec term | DB / code |
|-----------|-----------|
| `risk_mode = 'LI_BASED'` | `risks.risk_mode = RISK_BASED` |
| CE_BASED after conversion | `risks.risk_mode = CONTROL_BASED`, `calculation_method = CE_BASED` |

---

## 2. Import pipeline

**Entry:** `governance/import_risks_new.php` → `includes/import/ImportService.php`

**Flow:**

```text
Upload → Map columns → Preview (validate) → Execute import
                              │
                              ├─► risk_import_hybrid_validate_row()
                              │       strategy rules + L/I legs
                              │
                              └─► syncImportedScoreFields()
                                      ├─ persist L/I to risk_scoring
                                      ├─ manual_override_current/target = 1
                                      ├─ risk_import_mode_mark_imported() → RISK_BASED + LI_BASED
                                      ├─ mitigations.treatment_strategy
                                      └─ NO CE rows
```

### Required / recommended columns

| Column | Aliases (MappingEngine) | Role |
|--------|-------------------------|------|
| `likelihood` | inherent L | Inherent leg L₀ |
| `impact` | inherent I | Inherent leg I₀ |
| `current_likelihood` | current L | Current leg (defaults to inherent) |
| `current_impact` | current I | Current leg |
| `target_likelihood` | target L | Target leg (strategy-defaulted) |
| `target_impact` | target I | Target leg |
| `treatment_strategy` | `planning_strategy` fallback | mitigate \| avoid \| transfer \| accept |

**CE columns** (`ce_current`, `ce_target`, `ce_likelihood`, …) produce a **preview warning** and are **ignored**.

### Persisted fields (`risk_scoring`)

| Field | Value on import |
|-------|-----------------|
| `CLASSIC_likelihood` / `CLASSIC_impact` | Inherent |
| `current_likelihood` / `current_impact` | From file (validated) |
| `target_likelihood` / `target_impact` | From file or strategy default |
| `manual_override_current` | `1` |
| `manual_override_target` | `1` |
| `current_risk` / `target_risk` | L × I from legs |
| `calculated_risk` | DE (from L×I or explicit DE column) |

### Persisted fields (`risks`)

| Field | Value |
|-------|-------|
| `risk_mode` | `RISK_BASED` |
| `calculation_method` | `LI_BASED` |
| `ce_source` / `te_source` | `IMPORTED` |
| `import_batch_id` / `import_note` | Via `risk_import_mode_mark_imported()` |

### Version record (`risk_versions`) — requires DB `20260730-001`

After import, a version row is created (see [RISK_VERSIONED_ARCHITECTURE_UPGRADE.md](./RISK_VERSIONED_ARCHITECTURE_UPGRADE.md)):

| Field | Value |
|-------|-------|
| `source` | `IMPORT` |
| `scoring_mode` | `HYBRID_IMPORT` |
| `scoring_source` | `IMPORT` |
| `requires_ce_rebuild` | `1` |
| `initial_likelihood` / `initial_impact` | Inherent legs |
| `residual_likelihood` / `residual_impact` | Current legs |
| `approval_status` | `DRAFT` (or `APPROVED` if `import_version_auto_approve = 1`) |

Conversion uses `convert_li_to_ce_version()` → new version with `scoring_mode = CE_BASED`, `approval_status = DRAFT`.

**Module:** `includes/risk_import_li_hybrid.php`

| Function | Role |
|----------|------|
| `risk_import_hybrid_resolve_strategy()` | `treatment_strategy` > `planning_strategy` |
| `risk_import_hybrid_resolve_legs_bundle()` | Explicit L/I only (no CE inference) |
| `risk_import_hybrid_validate_strategy_li()` | Strategy enforcement |
| `risk_import_hybrid_validate_row()` | Preview + execute validation |
| `risk_import_hybrid_persist_treatment_strategy()` | Writes `mitigations.treatment_strategy` |

---

## 3. Strategy validation (import report)

Validation runs in **preview** and **execute**. Invalid rows are **rejected** with errors in the import validation report.

| Strategy | Explicit target in file | Rule |
|----------|-------------------------|------|
| **avoid** | Yes, ≠ 1,1 | **Reject** row |
| **avoid** | Missing | Default target → **1, 1** |
| **accept** / **transfer** | Yes, ≠ current L/I | **Reject** row |
| **accept** / **transfer** | Missing | Default target → **current L/I** |
| **mitigate** | Any | Target must be **≤ current** L and I; custom target allowed |

**Tests:** `tests/risk_import_li_hybrid_test.php`

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/risk_import_li_hybrid_test.php
```

---

## 4. Scoring behavior (LI_BASED)

Scoring **formulas are unchanged**. LI-based imported risks bypass CE aggregation on read.

```text
get_risk_scores() / ce_get_risk_scores_compute()
    │
    ├─► risk_try_build_stored_li_scores()     ← stored L/I from DB
    │       (when RISK_BASED or manual_override / LI_BASED)
    │
    └─► ce_scores_apply_strategy_target_routing()
            avoid     → target forced 1,1
            accept/transfer → target frozen to current
            mitigate  → stored target L/I
```

**Not bypassed:** `strategy_guard_before_write()`, DB triggers, cache invalidation, audit.

**Source tags** on score legs: `imported_manual` / `imported` when `risk_mode_is_risk_based()`.

---

## 5. UI indicators

| Element | Location | Function |
|---------|----------|----------|
| Badge **"LI-Based (Imported)"** | Risk view header / score areas | `risk_import_mode_render_badge()` |
| Warning **CE inactive** | Mitigation tab (view + edit) | `risk_import_hybrid_render_ce_inactive_notice()` |
| Convert to CE-based | Detached POST form | `risk_import_mode_render_convert_form()` → `management/convert_import_risk.php` |

**Mitigation tab:** CE unified controls may still render; the warning clarifies that CE editing does not drive scores until conversion.

**Lang keys (fallbacks in code):**

| Key | Default EN |
|-----|------------|
| `ImportHybridLIBasedBadge` | LI-Based (Imported) |
| `ImportHybridLIBasedBadgeTitle` | Scores from imported L/I; control effectiveness inactive until conversion |
| `ImportHybridCeInactiveNotice` | Control Effectiveness is not active for this risk… |

---

## 6. Conversion to CE_BASED

**Function:** `convert_risk_to_ce_based($internal_risk_id, $user_id)` — `includes/risk_import_li_hybrid.php`

**Wrapper:** `risk_import_mode_convert_to_control_based()` — `includes/risk_import_mode.php`

### Steps

1. Read stored L/I from `risk_scoring`
2. Derive synthetic CE per dimension: `CE ≈ 1 − (L / inherent_L)` via `ce_import_derive_ce_from_levels()`
3. Ensure implicit control (`ce_implicit_create_control`) + link to mitigation
4. Upsert `risk_control_effectiveness`:
   - `status = 'current'` — CE_current
   - `status = 'planned'` — CE_target (mitigate + target differs from current)
5. Clear `manual_override_current` / `manual_override_target`
6. Set `risk_mode = CONTROL_BASED`, `calculation_method = CE_BASED`
7. `persist_risk_scores_from_ce()` — recompute via CE engine
8. Audit: `risk_converted_to_ce_based`

### Safety

| Check | Behavior |
|-------|----------|
| Transaction | Full conversion wrapped in `BEGIN` / `COMMIT` |
| Non-implicit controls | **Block** if real linked controls exist |
| Strategy guard | Bypass only during controlled CE upsert; planned CE respects `strategy_guard_before_ce_planned_write()` |
| Cache | `ce_cache_invalidate_by_risk()` after commit |

### Eligibility

`risk_import_hybrid_can_convert_to_ce()` — true when `risk_mode = RISK_BASED` or `calculation_method = LI_BASED`.

---

## 7. CLI batch conversion

```bash
# Preview eligible risks (no writes)
php scripts/convert_imported_risks_to_ce.php --dry-run

# Single risk (internal id or display risk ID)
php scripts/convert_imported_risks_to_ce.php --risk-id=3930

# Batch with limit
php scripts/convert_imported_risks_to_ce.php --limit=50
```

**Docker:**

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/convert_imported_risks_to_ce.php --dry-run
```

---

## 8. File map

| File | Role |
|------|------|
| `includes/risk_import_li_hybrid.php` | Validation, strategy persist, conversion, UI notice |
| `includes/risk_import_mode.php` | Mode detection, badge, convert form, `risk_try_build_stored_li_scores` |
| `includes/import/ImportService.php` | Preview/execute validation + `syncImportedScoreFields()` |
| `includes/import/MappingEngine.php` | `treatment_strategy` column aliases |
| `includes/display.php` | CE inactive notice on mitigation tab |
| `management/convert_import_risk.php` | HTTP convert endpoint |
| `scripts/convert_imported_risks_to_ce.php` | Batch CLI |
| `tests/risk_import_li_hybrid_test.php` | Strategy validation smoke tests |
| `governance/import_risks_new.php` | Import UI + help text |

---

## 9. What is NOT changed

- CE scoring formulas (`ce_build_leg`, snap, L×I)
- `strategy_guard_before_write()` and DB triggers
- Treatment strategy behavior matrix (post-import edits use normal Treatment tab APIs)
- `ce_get_risk_scores_compute()` math for CE_BASED risks

---

## 10. Troubleshooting

| Symptom | Cause | Action |
|---------|-------|--------|
| Import rejects avoid row with target 2,2 | Strategy rule | Set target 1,1 or omit target columns |
| Import rejects accept with lower target | Target must equal current | Align target L/I to current or omit |
| CE columns in file have no effect | By design in hybrid mode | Use L/I columns; convert later for CE |
| Convert fails: non-implicit controls | Real controls linked | Unlink or resolve before conversion |
| Scores differ after conversion | CE derived from L/I ratio | Expected; CE engine recomputes from synthetic CE |
| Badge shows LI-Based but CE panel visible | UI shows controls; scores use L/I | Convert when ready to activate CE scoring |

---

## 11. Future work (optional)

- Lang keys in `languages/en/lang.en.php` / `languages/vi/lang.vi.php`
- Reimport path review (`reimportRisk()` score sync)
- Import path with explicit CE columns (separate from hybrid LI mode)
