# Reports Performance — Precomputed Risk Scores

**Status:** Implemented (2026-07)  
**Migration:** `code-mbrisk/docs/migrations/043_reports_precomputed_risk_scores.sql`  
**Apply script:** `code-mbrisk/scripts/apply_migration_043_reports_precomputed.php`

## Problem

Reports and list endpoints were calling the full CE / SSOT pipeline at read time:

- `get_risk_scores()`
- `risk_calculation_prefetch_ssot_bulk()`
- `risk_calculation_apply_ssot_to_risk_rows()`

With ~200 open risks this caused **N+1 scoring** (~15–30s per request) because:

1. Deferred SSOT sorting disabled SQL `LIMIT` and loaded the full open-risk set.
2. Each row triggered `get_risk_scores()` during render or export.

## Solution

**Write path (unchanged CE logic):** `RiskScoreService` / `persist_risk_scores_from_ce()` writes denormalized columns on `risks` after authoritative SSOT computation.

**Read path (reports):** Use stored columns and `risk_scoring` JOIN fields. SSOT runs only when `?debug_recompute=1` is set.

## Schema (migration 043)

| Column | Table | Purpose |
|--------|-------|---------|
| `risk_score_current` | `risks` | Cached current score (controls applied) |
| `risk_score_residual` | `risks` | Cached residual leg (mirrors current) |
| `risk_score_target` | `risks` | Cached target score |
| `ce_total_l`, `ce_total_i` | `risks` | Cached CE axis totals (0..1) |
| `last_calculated_at` | `risks` | Last cache write timestamp |
| `risk_report_cache` | table | JSON cache for aggregate chart widgets |

Indexes: `risk_score_current`, `status`, `category`, `last_calculated_at`.

Backfill: existing `current_risk_cached` / `target_risk_cached` → `risk_score_*` when migration runs.

## Score mapping for reports

| Logical score | Primary column | Fallback |
|---------------|----------------|----------|
| Inherent | `risk_scoring.calculated_risk` | — |
| Current | `risks.risk_score_current` | `risk_scoring.current_risk` |
| Target / residual | `risks.risk_score_target` | `residual_risk_new` / `target_risk` |
| CE L / I (export) | `risks.ce_total_l`, `ce_total_i` | SSOT only with `debug_recompute` |
| Target CE | `risk_scoring.target_ce_baseline_l/i` | SSOT only with `debug_recompute` |

SQL fallback pattern:

```sql
COALESCE(b.risk_score_current, a.current_risk, 0)
```

## Apply migration

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_043_reports_precomputed.php
```

Verify columns:

```sql
SHOW COLUMNS FROM risks LIKE 'risk_score_%';
SHOW COLUMNS FROM risks LIKE 'ce_total_%';
```

Ensure `risk_scoring_v2_enabled = 1` and denormalized scores are populated (open risks with `NULL` scores should be reconciled via existing recalc hooks / `RiskScoreService`).

## Reports read path (no runtime SSOT)

### API / datatables

| Endpoint / function | Sort | Scores in response |
|---------------------|------|-------------------|
| `POST /api/reports/my_open_risk` → `my_open_risk_datatable()` | SQL `ORDER BY b.risk_score_current` | `risk_calculation_datatable_score_values()` fast path |
| `get_risks_by_appetite()` | SQL + denorm `CASE` for appetite | SSOT bulk only if `debug_recompute=1` |
| `get_owner_risks_by_table()` | Paginated SQL | SSOT bulk only if `debug_recompute=1` |
| `get_my_review_needed_table()` | Owner filter | SSOT bulk only if `debug_recompute=1` |

### Dashboard pages

| Page | Include | Notes |
|------|---------|-------|
| `reports/risk_analytics.php` | `risk_analytics_fetch_open_risks()` | Stored L/I/scores; SSOT only `debug_recompute` |
| `reports/risk_dashboard_v2.php` | `risk_dashboard_v2.php` | Skips `apply_ssot_to_risk_rows` when denorm exists |
| `reports/portfolio_risk_strategy.php` | `ce_portfolio_risk_strategy.php` | Score gap from row columns; CE gap still computed |
| `reports/index.php` | `get_my_open_table()` | DataTable via `my_open_risk` API |

### Reports PHP files (direct)

| File | Change |
|------|--------|
| `reports/ajax_load_risks.php` | Removed `apply_ssot_to_risk_rows`; SQL sort on denorm columns |
| `reports/dynamic/export_dynamic_my_risks_xlsx.php` | CE export from `ce_total_*` / baselines, not SSOT bulk |

**Scan rule:** `grep` under `code-mbrisk/reports/` for `get_risk_scores|prefetch_ssot_bulk|apply_ssot_to_risk_rows` → expect **zero** matches.

## Debug / validation

Force live SSOT for comparison:

- URL: `?debug_recompute=1`
- Or set `$GLOBALS['risk_score_debug_recompute'] = true` in dev.

Reports index sets `window.REPORTS_DEBUG_RECOMPUTE` when the query param is present.

## Performance (reference, ~198 open risks)

| Target | Before | After |
|--------|--------|-------|
| `my_open_risk` API (10 rows) | ~15–30s, ~198× `get_risk_scores` | **~20–40ms**, 0 SSOT calls |
| `risk_analytics_fetch_open_risks()` | ~12s | **~2–5ms** |
| `risk_dashboard_v2` official bundle | ~15s | **~16ms** |
| `portfolio_risk_strategy` collect | ~11s | **~450ms** |
| Full page `portfolio_risk_strategy.php` | ~14s | **~1s** (includes Monte Carlo uncertainty ~900ms) |

## Key code files

| File | Role |
|------|------|
| `includes/services/RiskScoreService.php` | Write denormalized cache from SSOT |
| `includes/risk_calculation.php` | `datatable_score_values`, `datatable_ce_values` fast paths; defer sort off when denorm exists |
| `includes/risk_level_method.php` | `resolve_risk_level_scoring_inputs()` skips SSOT when row has scores |
| `includes/api.php` | `my_open_risk_datatable()` |
| `includes/reporting.php` | Owner / review / appetite tables |
| `includes/risk_analytics.php` | Analytics heatmaps |
| `includes/risk_dashboard_v2.php` | V2 dashboard layers |
| `includes/ce_target_gap_engine.php` | Portfolio target gap without per-row `get_risk_scores` |

## Remaining limitations

1. **`get_risks_by_appetite`** — `HAVING residual_risk > appetite` still evaluates over all open risks before `LIMIT` (~500–800ms). Not CE N+1; optional future: filter on `risk_score_current` in SQL.
2. **Export column `de` (design effectiveness)** — not denormalized; export shows empty unless `debug_recompute=1`.
3. **Portfolio uncertainty dashboard** — Monte Carlo (~500 iterations) is intentional CE simulation, not list N+1.
4. **Cache freshness** — reports show last written `risk_score_*`; authoritative values remain in SSOT / `risk_scoring`. Recalc on risk save / CE events via existing hooks.

## Related docs

- `code-mbrisk/docs/risk-management/CE_RISK_CALCULATION_FLOW.md` — authoritative scoring pipeline
- `code-mbrisk/docs/risk-management/SSOT_PHASE1_RELEASE_GATE.md` — SSOT release criteria
- `docs/risk-management/MY_RISKS_REPORT_CHANGES_SUMMARY.md` — My Risks DataTable history
