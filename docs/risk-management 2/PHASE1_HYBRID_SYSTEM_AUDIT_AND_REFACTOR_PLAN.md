# Phase 1 — Hybrid Model: Full System Audit & Refactor Plan

**Platform:** Customized SimpleRisk (mbrisk)  
**Scale:** ~500 risks · 29 teams · 100 users  
**Phase 1 model:** HYBRID — Likelihood × Impact scoring; CE not yet standardized (unstructured Excel import)  
**Phase 2/3 target:** CE-based engine (DE / CE / TE)  
**Date:** 2026-06-28  
**Related:** [PHASE1_CORE_RISK_ENGINE_ARCHITECTURE_REVIEW.md](./PHASE1_CORE_RISK_ENGINE_ARCHITECTURE_REVIEW.md)

---

## Executive summary

Phase 1 hybrid scoring is **partially implemented and partially correct**. The intended SSOT read path exists (`get_risk_scores()` → route `li` → stored L/I legs), but **reports, list SQL, and reassessment writes bypass or contradict it**. CE infrastructure is already wired (tables, UI, engine) but must stay **inactive for imported/hybrid risks** until Phase 2.

| Area | Status | Phase 2 blocker? |
|------|--------|------------------|
| 3-layer L/I storage | ✅ Present | No |
| Central read (`get_risk_scores`) | ✅ Present | No |
| UI / API / Reports consistency | ❌ Split paths | **Yes** |
| Control linking (current/target) | ⚠️ Split tables | Medium |
| Strategy / plug-in engine | ❌ Procedural only | **Yes** |
| Version contract | ✅ `risk_versions.scoring_mode` | No |
| Performance at 500 risks | ⚠️ OK with caveats | Low |

---

## PART 1 — Current model validation (HYBRID)

### 1.1 Risk calculation logic

**Canonical formula (Phase 1):**

```text
Inherent Risk  = L(inherent) × I(inherent)   → CLASSIC_likelihood × CLASSIC_impact
Current Risk   = L(current)  × I(current)    → current_likelihood  × current_impact
Target Risk    = L(target)   × I(target)     → target_likelihood   × target_impact
```

**Primitive:** `calculateRisk()` in `includes/risk_calculation.php`  
**Wrapper:** `ce_score_from_discrete()` in `includes/ce_risk_scoring.php`  
**LI leg builder:** `risk_build_scores_from_stored_li()` in `includes/risk_import_mode.php`

**Routing:** `risk_version_resolve_scoring_route()` (`includes/risk_version_scoring.php`):

| `scoring_mode` | Route | Behavior |
|----------------|-------|----------|
| `LI_BASED` | `li` | Stored L/I only |
| `HYBRID_IMPORT` | `li` | Same as LI; `import_locked: true` |
| `CE_BASED` + no stored override | `ce` | CE engine (Phase 2) |
| `CE_BASED` + `manual_override_current` | `li` | Stored L/I wins |

### 1.2 Three layers — validation

| Layer | L column | I column | Score column | Exists? |
|-------|----------|----------|--------------|---------|
| Inherent | `risk_scoring.CLASSIC_likelihood` | `CLASSIC_impact` | `calculated_risk` | ✅ |
| Current | `current_likelihood` | `current_impact` | `current_risk` | ✅ |
| Target | `target_likelihood` | `target_impact` | `target_risk` | ✅ |

**Version overlay** (`risk_versions`): `initial_*` → inherent; `residual_*` / `current_*` → current; `target_*` → target.

**Gap vs ideal schema:** Column names use `CLASSIC_*` not `inherent_*`; import/version uses `residual_*` synonym for current — naming drift only, not missing data.

### 1.3 Risk matrix (L/I → Risk Level)

**Display level** is separate from **score calculation**:

- Setting: `risk_level_method` (`includes/risk_level_method.php`)
- Values: `score` | `likelihood` | `hybrid` | `matrix_*`
- Used by: `get_risk_level_name()`, `reporting.php`, heatmaps

**Finding:** Matrix grouping is **consistent within each caller** but **not unified** — reports use inline SQL + PHP (`sql_hybrid_risk_level_display_from_columns` in `reporting.php`); risk detail uses `get_risk_level_by_method()`. No single `RiskMatrixService`.

**Risk:** Changing `risk_level_method` affects reports and widgets differently if thresholds diverge.

### 1.4 Consistency: UI vs DB vs API vs Reports

| Surface | Score source | Consistent? |
|---------|--------------|-------------|
| Risk detail (`display.php` `view_score_html`) | `get_risk_scores()` | ✅ |
| CE panels / hydration API | `get_risk_scores()` | ✅ |
| `my_open_risk_datatable()` (`api.php` ~13691) | Inline SQL + `calculate_risk_score()` fallback | ❌ |
| `get_risks()` sort_order=0 (`functions.php` ~10548) | CASE on `current_risk` → `residual_risk_new` → `calculated_risk` | ❌ misses `target_risk` |
| `get_risks()` sort_order≥1 (mitigation queues) | Legacy `mitigation_percent` math | ❌ **wrong for hybrid** |
| `get_residual_risk()` | `get_risk_scores()` target leg | ✅ |
| Import (`ImportService::syncImportedScoreFields`) | Direct L×I write | ⚠️ bypasses read path |

**Critical column drift:** Migration renamed `residual_risk_new` → `target_risk`, but reports/API still read `residual_risk_new` (`api.php` ~13911). `ce_target_risk_column()` requires `target_risk`.

**Duplicated fallback** (`api.php` ~13900–13918):

```php
$current_risk_value = calculate_risk_score((int)$risk['current_impact'], (int)$risk['current_likelihood']);
$target_risk_value = ... $risk['residual_risk_new'] ... // not target_risk
```

### 1.5 Centralization & versioning

**Central read (exists):**

```text
get_risk_scores()
  → ce_get_risk_scores_compute()
    → risk_version_resolve_scoring_route()
      → li: risk_version_compute_li_scores() / risk_try_build_stored_li_scores()
      → ce: CE pipeline (Phase 2)
```

**Not centralized:** report datatables, `get_risks()` list SQL, import write path, reassessment persist.

**Version-safe (partially ready):**

- `risk_versions.scoring_mode`: `LI_BASED` | `HYBRID_IMPORT` | `CE_BASED`
- `risk_versions.requires_ce_rebuild` flags import risks for Phase 2 conversion
- `convert_risk_to_ce_based()` entry point exists (`risk_import_li_hybrid.php`)

**Gap:** No `RiskCalculationService` interface — routing is procedural `if/else` inside `ce_get_risk_scores_compute()`.

---

## PART 2 — Control model (simplified for hybrid)

### 2.1 Structure

| Concern | Table | Phase 1 role |
|---------|-------|----------------|
| Control catalog | `framework_controls` | Definition only |
| Current control link | `mitigation_to_controls` | AS-IS membership |
| Effect values (future CE) | `risk_control_effectiveness` | `status=current\|planned`; **nullable / inactive for hybrid import** |

**Current vs target:**

- **Current:** `mitigation_to_controls` + optional `risk_control_effectiveness` (`status=current`)
- **Target:** `risk_control_effectiveness` (`status=planned`) only — not in `mitigation_to_controls`

Guards: `includes/ce_control_lifecycle.php`

### 2.2 Behavior in hybrid mode

For `RISK_BASED` / `HYBRID_IMPORT` risks:

- Scores use **stored L/I**, not CE aggregation (`policy.import_locked: true`)
- CE UI **visible but read-only** (`display.php` ~1730, `ce_mitigation_controls_ui.php` ~1327)
- Controls **do not modify scores** in Phase 1 — correct for hybrid
- Controls **may be linked** for documentation; effectiveness fields unused in `li` route

**Finding:** `ce_ui_is_active()` checks table + global setting only — **not** per-risk hybrid mode. CE panels render even when scoring ignores them (acceptable if clearly labeled).

### 2.3 Sub-controls

**No parent-child control hierarchy** in `framework_controls` (no `parent_id`).  
Parent-child exists only for **frameworks** (`frameworks.parent`), not controls.

**Phase 1:** N/A. **Phase 2:** Do not infer hierarchy from `family` / `control_class` without explicit schema.

### 2.4 Coupling

Controls are stored independently of formula — **good**.  
**Bad coupling:** `get_risks()` mitigation queues still join `mitigation_percent` on controls — legacy coupling of control definition to score.

---

## PART 3 — Data model & schema check

### 3.1 Actual schema vs requested ideal

| Ideal (spec) | Actual | Notes |
|--------------|--------|-------|
| `inherent_likelihood` | `CLASSIC_likelihood` | Rename optional Phase 2 |
| `inherent_impact` | `CLASSIC_impact` | |
| `current_*` / `target_*` | Same names | ✅ |
| `risk_control_mapping` | `mitigation_to_controls` + `risk_control_effectiveness` | Split, not single M:N |
| `control_type` on control | `risk_control_effectiveness.status` | On effect row, not catalog |

### 3.2 CE fields — nullable / safe for Phase 1

`risk_control_effectiveness` CE columns are **optional at application level**:

- Hybrid import: no CE rows required; `requires_ce_rebuild=1` on version
- `LI_BASED` route never reads CE for score

**Safe:** CE tables can exist empty per risk.  
**Unsafe:** Hybrid autofill (`ce_hybrid_scoring.php`) may synthesize virtual CE — disable for Phase 1 strict hybrid.

### 3.3 Per-risk mode columns (`risks`)

| Column | Values |
|--------|--------|
| `risk_mode` | `RISK_BASED` \| `CONTROL_BASED` |
| `calculation_method` | `LI_BASED` \| `CE_BASED` |
| `ce_source` / `te_source` | `IMPORTED` \| `CONTROL` |

Indexes present: `idx_risks_risk_mode`, `idx_risks_calculation_method`, `idx_risks_import_batch`

### 3.4 Performance indexes (500 risks)

| Table | Index | Adequate? |
|-------|-------|-----------|
| `risk_scoring` | `calculated_risk`, `CLASSIC_*` | ✅ for sort |
| `risk_control_effectiveness` | `(risk_id, status)` | ✅ |
| `mitigation_to_controls` | `(mitigation_id)`, `(control_id)` | ✅ |
| `mitigations` | `risk_id` | ✅ |
| `risks` | `status`, `owner` | ✅ |

**Missing (low priority at 500):** composite on `(current_likelihood, current_impact)` for matrix reports.

**Redundant columns:** `residual_risk_new` coexists with `target_risk` after partial migration — **remove after SQL path migration**.

---

## PART 4 — UI/UX consistency

### 4.1 Layer separation

| UI | Inherent | Current | Target |
|----|----------|---------|--------|
| `view_score_html()` | Green panel | Blue | Orange |
| Details tab | CLASSIC L/I edit | Reassess (LI) | Target tab L/I |
| Mitigation tab | — | Controls + CE (locked if import) | — |
| Target tab | — | Current read-only | Target controls |

**Generally clear** on risk detail page.

### 4.2 CE / DE terminology

Hybrid risks show **"CE inactive — scores from imported L/I"** banner — good.  
**Risk:** P5/P6 panels still expose CE fields labeled as operating effectiveness — may confuse users before Phase 2.  
**Recommendation:** Add `phase1_hybrid_ui_mode` setting to hide CE input columns, show controls as metadata-only.

### 4.3 Editing flows

| Flow | Path | Issue |
|------|------|-------|
| Inherent L/I edit | `update_risk_scoring()` | Mutates baseline — no lock after controls linked |
| Current reassess | `reassessRisk` API → `risk_reassessment.php` | **Bug:** wrong score persisted (see Critical #3) |
| Target L/I | `update_current_target_assessments_for_risk()` | Generally correct |
| Control assign | `save_mitigation_controls()` | Does not affect hybrid score — OK |

**Reload / state:** CE hydration (`ce_hydration.js`) uses API `hydrate-scores` — consistent with `get_risk_scores()`. Reports do not use hydration — inconsistency.

---

## PART 5 — Preparation for Phase 2 (CE migration)

### 5.1 Future formulas (already implemented in CE path)

```text
L_r = L₀ × (1 − CE_L)   per axis, then snap
I_r = I₀ × (1 − CE_I)
Score = L × I
```

Implemented in `ce_build_leg()` / `ce_compute_ce()` — **not used** for `LI_BASED` / `HYBRID_IMPORT` today.

### 5.2 Required abstraction (missing)

**Current:** Procedural routing in `ce_get_risk_scores_compute()` — no interface.

**Target architecture:**

```php
interface RiskCalculationStrategy {
    public function calculate(int $internalRiskId, array $context): RiskScoreResult;
}

class LikelihoodImpactStrategy implements RiskCalculationStrategy { ... }
class ControlEffectivenessStrategy implements RiskCalculationStrategy { ... }

class RiskCalculationService {
    public function __construct(RiskCalculationStrategy $strategy) {}
    public function getScores(int $riskId): RiskScoreResult;
}
```

**Factory:** `RiskCalculationStrategyFactory::forRisk($internalId)` reads `risk_version_resolve_scoring_route()`.

**Phase 2 switch:** `risks.calculation_method = CE_BASED` + `convert_risk_to_ce_based()` — **no full rewrite** if reports/lists call `RiskCalculationService` instead of inline SQL.

### 5.3 Migration hooks (exist)

| Hook | Location |
|------|----------|
| `requires_ce_rebuild` | `risk_versions` |
| `convert_risk_to_ce_based()` | `risk_import_li_hybrid.php` |
| `scoring_mode` transition audit | `risk_treatment_audit.php` |
| Implicit control on conversion | import hybrid module |

### 5.4 Phase 2 blockers from Phase 1 debt

1. Reports/lists not using `get_risk_scores()` — CE migration won't fix display until unified
2. Legacy `mitigation_percent` SQL — will show wrong residuals after CE conversion
3. `HYBRID_IMPORT` normalizes to `LI_BASED` in `risk_version_normalize_scoring_mode()` — may lose import provenance
4. Virtual CE hybrid autofill — will activate CE scores without user-standardized data

---

## PART 6 — Performance & scalability

**Scale:** 500 risks · 29 teams · 100 users — **well within single-DB PHP capacity** if queries are sane.

| Path | Pagination | N+1 | Verdict |
|------|------------|-----|---------|
| `my_open_risk_datatable()` | SQL `LIMIT` ✅ | Single query ✅ | Good |
| `myRisksDynamicForm()` | PHP `array_slice` after full load ❌ | No PHP N+1 | **Fix before 2k+ risks** |
| `get_risks_with_filters_cloned` | Optional LIMIT | Heavy subqueries in one SQL | Monitor |
| Risk detail `get_risk_scores()` | N/A | 1 risk | Fine |
| Dashboard aggregates | `reporting.php` | Varies | Profile if >2s |

**Caching:** `ce_event_state_cache.php`, `ce_incremental_scoring.php` — CE-oriented; **not needed for pure LI hybrid** at 500 risks.

**Recommendations:**

1. Fix `myRisksDynamicForm` to pass `$start`/`$length` to SQL
2. Add DB-level pagination to any report loading all open risks
3. Defer CE cache complexity until Phase 2 CE rollout

---

## PART 7 — Findings & plan

### 7.1 Critical issues (fix now)

| ID | Issue | Location | Impact |
|----|-------|----------|--------|
| **C-01** | Dual scoring path: reports use inline SQL + `residual_risk_new`, not `get_risk_scores()` / `target_risk` | `api.php` ~13900; `functions.php` ~10548 | Wrong target/current in lists vs detail |
| **C-02** | Legacy `mitigation_percent` residual in `get_risks()` sort≥1 | `functions.php` ~10624+ | Mitigation queues show pre-CE math |
| **C-03** | Reassessment persists **inherent** score as `current_risk` | `risk_reassessment.php` ~182 | `risk_mode_scores_from_legs($classic_l, $classic_i, $new_l, $new_i)['current']` uses CLASSIC L/I for `current` key |
| **C-04** | `ce_residual_risk_select_sql()` defined but **never used** in list queries | `ce_risk_scoring.php` ~1624 | Modern helper bypassed |
| **C-05** | Three "hybrid" concepts conflated | `HYBRID_IMPORT` vs `risk_level_method=hybrid` vs `ce_hybrid_scoring.php` | Misconfiguration in ops/docs |

**C-03 fix (one line):**

```php
// Before (wrong):
$current_score = risk_mode_scores_from_legs($classic_l, $classic_i, $new_l, $new_i)['current'];
// After (correct):
$current_score = risk_mode_score_from_legs($new_l, $new_i);
```

### 7.2 Architecture gaps (blocking Phase 2)

| ID | Gap | Blocker severity |
|----|-----|------------------|
| **A-01** | No `RiskCalculationStrategy` / service interface | High — reports need one switch point |
| **A-02** | Write paths bypass read contract (import, reassess) | High — CE conversion data drift |
| **A-03** | Split control linkage (`mitigation_to_controls` + RCE) | Medium — CE effect model incomplete |
| **A-04** | Inherent L/I editable without version event | Medium — breaks DE immutability in Phase 2 |
| **A-05** | `HYBRID_IMPORT` → `LI_BASED` normalization loses metadata | Low — audit trail |
| **A-06** | CE UI active globally while hybrid ignores CE | Low — UX / training |

### 7.3 Refactoring plan (step-by-step)

#### Sprint 1 — Correctness (Phase 1 stability)

1. **Fix C-03** reassessment score bug + add unit test `risk_mode_score_from_legs($new_l, $new_i)`.
2. **Unify report target column:** replace `residual_risk_new` with `target_risk` (or `COALESCE(target_risk, residual_risk_new)`) in `api.php`, `reporting.php`, `get_risks()`.
3. **Replace mitigation_percent residual** in `get_risks()` sort≥1 with same CASE as sort_order=0 (or join materialized `current_risk`).
4. **Add consistency test:** sample 50 risks — compare `get_risk_scores()` vs datatable output; fail CI on drift.
5. **Document** three "hybrid" terms in admin glossary.

#### Sprint 2 — Centralization facade

1. Create `includes/risk_calculation_service.php`:
   - `risk_calculation_get_scores($riskId)` → wraps `get_risk_scores()`
   - `risk_calculation_get_scores_bulk($ids)` → batch for reports
2. Refactor `my_open_risk_datatable()` to call bulk helper for score columns (or SQL subquery from materialized columns after reconcile).
3. Run `risk_li_reconcile_stored_scores()` on all `LI_BASED` risks post-deploy to sync `current_risk`/`target_risk`.

#### Sprint 3 — Strategy pattern (Phase 2 prep)

1. Extract `LikelihoodImpactStrategy` from `risk_build_scores_from_stored_li()`.
2. Extract `ControlEffectivenessStrategy` from `ce_get_risk_scores_compute()` CE branch.
3. `RiskCalculationStrategyFactory::resolve($internalId)` uses `risk_version_resolve_scoring_route()`.
4. `get_risk_scores()` becomes thin wrapper over factory — **no caller changes**.

#### Sprint 4 — Hybrid UX hardening

1. Setting `phase1_hide_ce_inputs_for_li_risks` — hide CE % columns when `import_locked`.
2. Lock inherent L/I after first control link (or require reassessment version).
3. Disable `ce_hybrid_scoring` virtual rows when `calculation_method=LI_BASED`.

#### Sprint 5 — Phase 2 pilot (10–20 risks)

1. Standardize CE in Excel template → import CE columns.
2. `convert_risk_to_ce_based()` on pilot batch.
3. Validate `CE_BASED` route vs manual L/I override policy.
4. Expand team-by-team.

### 7.4 Suggested DB improvements

```sql
-- 1. Backfill target column alias (idempotent)
UPDATE risk_scoring
SET target_risk = residual_risk_new
WHERE (target_risk IS NULL OR target_risk = 0)
  AND residual_risk_new IS NOT NULL AND residual_risk_new > 0;

-- 2. Reconcile LI scores (run via PHP risk_li_reconcile_stored_scores per risk)

-- 3. Optional view for reports (single source column names)
CREATE OR REPLACE VIEW v_risk_scores AS
SELECT
  rs.id AS risk_id,
  rs.CLASSIC_likelihood AS inherent_likelihood,
  rs.CLASSIC_impact AS inherent_impact,
  rs.calculated_risk AS inherent_risk,
  rs.current_likelihood,
  rs.current_impact,
  rs.current_risk,
  rs.target_likelihood,
  rs.target_impact,
  COALESCE(rs.target_risk, rs.residual_risk_new, 0) AS target_risk,
  r.calculation_method,
  r.risk_mode
FROM risk_scoring rs
JOIN risks r ON r.id = rs.id;

-- 4. Phase 2: deprecate residual_risk_new column after all SQL migrated

-- 5. Optional: inherent lock
ALTER TABLE risk_scoring
  ADD COLUMN inherent_locked_at DATETIME NULL DEFAULT NULL;
```

### 7.5 Code-level recommendations

| Priority | File | Action |
|----------|------|--------|
| P0 | `risk_reassessment.php:182` | Fix current_score calculation |
| P0 | `api.php` ~13911 | Use `target_risk` not `residual_risk_new` |
| P0 | `functions.php` `get_risks()` | Remove `mitigation_percent` residual; use `target_risk` in CASE |
| P1 | New `risk_calculation_service.php` | Facade + bulk read |
| P1 | `reporting.php` | Delegate score display to service or `v_risk_scores` |
| P1 | `risk_import_mode.php` | Preserve `HYBRID_IMPORT` in normalize (don't map to `LI_BASED`) |
| P2 | `ce_hybrid_scoring.php` | Skip when `risk_calculation_method_is_li_based()` |
| P2 | `display.php` | Hide CE inputs when `policy.import_locked` |
| P2 | New strategies | `LikelihoodImpactStrategy`, `ControlEffectivenessStrategy` |

### 7.6 Risk of migration to CE model

| Risk | Likelihood | Impact | Mitigation |
|------|------------|--------|------------|
| Excel CE data inconsistent | **High** | Wrong CE/TE after conversion | Standardize template; validation import; pilot batch |
| Dual path reports show old scores | **High** | Management decisions on wrong data | Sprint 1–2 before any CE conversion |
| Users expect L/I to remain editable | Medium | Process conflict | Training; keep `manual_override_*` documented |
| Implicit virtual CE from maturity | Medium | Scores change on conversion without user input | Disable autofill; require explicit CE per control |
| `incremental` target mode layers TE on CE | Low (if `independent` default) | TE ≠ f(DE, target CE) | Lock `ce_target_calculation_mode=independent` |
| Performance regression (CE compute) | Low at 500 | Slow page load | Batch preload exists; enable after reports unified |
| Inherent re-baselining hides control effect | Medium | Audit failure | `inherent_locked_at` + version on change |

**Overall migration risk:** **Medium-High** without Sprint 1–2. **Low-Medium** after report unification + CE data standardization.

---

## Appendix — Key file map

| Concern | File |
|---------|------|
| SSOT read | `includes/ce_risk_scoring.php` → `get_risk_scores()` |
| Route resolver | `includes/risk_version_scoring.php` |
| LI build | `includes/risk_import_mode.php` |
| L×I primitive | `includes/risk_calculation.php` |
| Hybrid import | `includes/risk_import_li_hybrid.php` |
| Control lifecycle | `includes/ce_control_lifecycle.php` |
| UI scores | `includes/display.php` |
| Reports datatable | `includes/api.php` → `my_open_risk_datatable()` |
| Risk matrix display | `includes/risk_level_method.php` |
| CE engine (Phase 2) | `includes/ce_compute_ce.php`, `ce_build_leg()` |

---

## Verdict

**Phase 1 hybrid is deployable for 500 risks** after fixing **C-03 (reassessment bug)** and **C-01/C-02 (report/list path drift)**.  

**Phase 2 CE migration is blocked** until:

1. All score reads go through one facade (`get_risk_scores` / `RiskCalculationService`)
2. CE data is standardized in import template
3. Virtual CE autofill is disabled for LI risks
4. Strategy pattern extracted (configuration switch, not rewrite)
