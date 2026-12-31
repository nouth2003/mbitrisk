# CE Control Optimization Engine (Phase 3 — 3.3+)

Tài liệu mô tả **Risk Optimization Platform** — engine tối ưu kiểm soát dựa trên ΔR (risk reduction), tích hợp vào tab Mitigation, với lớp giải thích và audit.

> **Nguyên tắc:** Engine (`ce_recompute_from_controls`) là **single source of truth** cho mọi risk score. UI **không** tự tính CE/ΔR — chỉ gọi API.

---

## 1. Kiến trúc tổng quan

```text
┌─────────────────────────────────────────────────────────────────┐
│  Mitigation Tab UI (ce_optimizer_ui.php + ce_optimizer.js)      │
│  • Impact table columns (ΔR, Cost, ROI, Interaction, Sandbox)   │
│  • Optimization panel (budget, constraints, frontier, global)   │
└───────────────────────────┬─────────────────────────────────────┘
                            │ REST API
┌───────────────────────────▼─────────────────────────────────────┐
│  modules/ce_optimizer/                                          │
│  ce_optimizer_core.php      — context, marginal ΔR              │
│  ce_optimizer_math.php      — Π(1−CE), ROI                      │
│  ce_optimizer_solver.php    — greedy + exact + QKP                │
│  ce_optimizer_interaction.php — overlap / synergy               │
│  ce_optimizer_constraints.php — deps, exclusions, group caps  │
│  ce_optimizer_simulation.php — what-if add/remove/portfolio     │
│  ce_optimizer_explain.php   — human-readable reasoning          │
│  ce_optimizer_frontier.php  — Pareto trade-offs (Phase 3.3)   │
│  ce_optimizer_decision_log.php — audit trail (Phase 3.3)        │
│  ce_optimizer_global.php    — cross-risk knapsack (Phase 3.3)   │
│  ce_optimizer_api.php       — REST handlers                     │
│  ce_optimizer_ui.php        — PHP panel + table columns         │
└───────────────────────────┬─────────────────────────────────────┘
                            │
┌───────────────────────────▼─────────────────────────────────────┐
│  ce_recompute_from_controls()  (includes/ce_analysis.php)       │
│  Canonical CE model (Phase 2C)                                  │
└─────────────────────────────────────────────────────────────────┘
```

### Phân biệt với engine cũ

| Engine | Module | Metric | UI |
|--------|--------|--------|-----|
| **P6.2c incremental** | `ce_optimization_engine.php` | ΔCE (product model) | `ce_optimization_ui.php` (legacy Recommend Controls) |
| **P6.2d portfolio CE** | `ce_portfolio_optimization_engine.php` | weighted ΔCE | Risk Analytics dashboard |
| **Phase 3 ΔR optimizer** | `modules/ce_optimizer/` | ΔR via recompute | Mitigation tab unified panel |

Phase 3 engine dùng **risk score reduction** (ΔR = baseline − optimized), không phải ΔCE thuần túy.

---

## 2. Module map

| File | Phase | Vai trò |
|------|-------|---------|
| `ce_optimizer_math.php` | 3 | Π(1−CE_i), marginal factor, ROI |
| `ce_optimizer_core.php` | 3 | `ce_optimizer_load_context()`, `ce_optimizer_compute_impacts()` |
| `ce_optimizer_solver.php` | 3 | `ce_optimizer_optimize()`, greedy / exact / QKP |
| `ce_optimizer_simulation.php` | 3 | `ce_optimizer_run_simulation()` — sandbox what-if |
| `ce_optimizer_interaction.php` | 3.1 | Pairwise I(i,j), ΔR_adj, `control_interactions` cache |
| `ce_optimizer_constraints.php` | 3.1 | Dependencies, exclusions, group caps |
| `ce_optimizer_explain.php` | 3.2 | Per-control + portfolio reasoning |
| `ce_optimizer_ui.php` | 3.2 | Panel, table columns, script emit |
| `ce_optimizer_api.php` | 3 | REST handlers + schema bootstrap |
| `ce_optimizer_frontier.php` | 3.3 | Pareto frontier builder |
| `ce_optimizer_decision_log.php` | 3.3 | `ce_optimizer_decision_log` table + R/W |
| `ce_optimizer_global.php` | 3.3 | Cross-risk global knapsack |

**Client:** `js/simplerisk/pages/ce_optimizer.js`

---

## 3. REST API

Tất cả route có alias dưới:
- `/api/optimizer/*`
- `/api/management/risk/optimizer/*`
- `/api/risks/optimizer/*`

### 3.1 Impact table

```http
GET /api/optimizer/impact?risk_id={id}
```

Trả về per-control ΔR, cost, ROI, interaction summary, và `explain` payload (tooltip, drivers).

### 3.2 Single-risk optimize

```http
POST /api/optimizer/optimize
```

```json
{
  "risk_id": 5459,
  "budget": 50000,
  "use_interactions": true,
  "precompute_interactions": true,
  "constraints": {
    "max_controls": 5,
    "enforce_dependencies": true,
    "enforce_exclusions": true,
    "apply_group_caps": false
  }
}
```

Response bao gồm `explanation` (headline, per-control reasons) và `decision_log_id` (auto-logged).

### 3.3 What-if simulate

```http
POST /api/optimizer/simulate
```

```json
{
  "risk_id": 5459,
  "remove_controls": [12, 34]
}
```

Hoặc `add_controls` cho candidate controls. Score luôn từ engine recompute.

### 3.4 Interactions

```http
GET  /api/optimizer/interactions?risk_id={id}&top_k=5
POST /api/optimizer/interactions/precompute
```

### 3.5 Pareto frontier (Phase 3.3)

```http
GET /api/optimizer/frontier?risk_id={id}&budget=50000
```

```json
{
  "frontier": [
    {
      "cost": 20000,
      "delta_r": 3,
      "controls": [1, 2],
      "explain": {
        "marginal_delta_r": null,
        "drivers": [{ "control_id": 1, "name": "Firewall", "delta_r": 2 }],
        "summary": "Cost $20,000 → ΔR 3.0"
      }
    }
  ],
  "headline": "3 Pareto-efficient trade-offs found"
}
```

**Thuật toán:**
- n ≤ 20: enumerate all valid subsets
- n > 20: greedy sampling at budget tiers
- Filter Pareto-efficient set → sort cost ASC → keep strictly increasing ΔR
- Cap ≤ 20 points

```http
POST /api/optimizer/frontier/apply
```

Ghi decision log + trả simulation payload khi user chọn một frontier option.

### 3.6 Decision log (Phase 3.3)

```http
GET  /api/optimizer/decision-log?risk_id={id}&limit=10
POST /api/optimizer/decision-log
```

**Bảng:** `ce_optimizer_decision_log`

| Column | Type | Mô tả |
|--------|------|-------|
| `id` | INT | PK |
| `risk_id` | INT | Risk |
| `user_id` | INT | User thực hiện |
| `event_type` | VARCHAR(32) | `optimize`, `frontier_apply`, `test`, … |
| `selected_controls` | JSON | Control IDs được chọn |
| `rejected_controls` | JSON | Control IDs bị loại |
| `total_cost` | DECIMAL | Tổng chi phí |
| `total_delta_r` | DECIMAL | Tổng giảm risk |
| `reasoning` | JSON | Mảng chuỗi giải thích |
| `confidence_score` | DECIMAL | Optional |
| `context_json` | JSON | Algorithm, scores, metadata |
| `created_at` | DATETIME | Timestamp |

**Triggers tự động:**
- `POST /optimizer/optimize` → log `optimize` (trừ khi `skip_decision_log: true`)
- `POST /optimizer/frontier/apply` → log `frontier_apply`

### 3.7 Cross-risk global (Phase 3.3)

```http
POST /api/optimizer/global
```

```json
{
  "risk_ids": [101, 102, 103],
  "budget": 100000,
  "constraints": { "max_controls_per_risk": 5 }
}
```

```json
{
  "portfolio": [
    { "risk_id": 101, "controls": [1, 2], "delta_r": 6, "cost": 40000 }
  ],
  "total_cost": 98000,
  "total_delta_r": 15,
  "explanation": {
    "headline": "2 risks — 15.0 total ΔR for $98,000 (98% of budget)",
    "per_risk": [...],
    "top_drivers": [...]
  }
}
```

Flatten pool `(risk_id, control_id, cost, delta_r)` → global knapsack (exact n≤40, greedy fallback) → verify per-risk via recompute.

> **Lưu ý:** Khác với P6.2d (`ce_portfolio_optimization_engine.php`) dùng weighted ΔCE. Global optimizer Phase 3.3 dùng **ΔR từ recompute**.

---

## 4. UI — Mitigation tab

### 4.1 Impact table columns (view mode, current controls)

Khi `ce_optimizer_ui_enabled()` và `mode=view`, bảng controls thêm 5 cột:

| Cột | Nguồn | Mô tả |
|-----|-------|-------|
| ΔR | `/impact` | Base risk reduction |
| Cost | `/impact` | `cost_estimate` hoặc heuristic |
| ROI | `/impact` | ΔR / cost |
| Interaction | `/impact` | Badge: overlap / synergy / Independent |
| Sandbox | Toggle | ON/OFF → debounced `/simulate` |

Tooltip interaction: Base ΔR, adjustment, final ΔR_adj, top 2 drivers.

### 4.2 Optimization panel

**Hàm:** `display_ce_optimizer_panel()` — thay `display_ce_optimization_panel()` trong unified UI.

**Container:** `#ce-optimizer-panel-v32`

| Thành phần | API |
|------------|-----|
| Budget slider + max controls | Input cho optimize |
| Constraint toggles | deps / exclusions / group caps |
| Optimize Portfolio | `POST /optimize` |
| Explore Trade-offs | `GET /frontier` |
| What-if Sandbox summary | `POST /simulate` (250ms debounce) |
| Last decision | `GET /decision-log?limit=1` |
| Cross-Risk Portfolio | `POST /global` |

**Script load:** `ce_optimizer_emit_script_once()` từ `display_mitigation_ce_unified_script()`.

### 4.3 UX rules

| DO | DON'T |
|----|-------|
| Show top 1–2 interactions | Expose formulas |
| Explain selections | Overwhelm with math |
| Highlight conflicts (overlap) | Hide decision logic |
| Guide, don't block | Recompute risk on client |

---

## 5. Interaction model (Phase 3.1)

Pairwise interaction score `I(i,j)` điều chỉnh ranking; **final pick luôn verify bằng engine recompute**.

| Type | Badge | Ý nghĩa |
|------|-------|---------|
| `overlap` | ⚠️ Overlaps with X | Combined benefit thấp hơn tổng marginal |
| `synergy` | ⚡ Synergy with Y | Combined benefit cao hơn |
| `independent` | Independent | Không có interaction đáng kể |

**Cache:** bảng `control_interactions` (risk-scoped PK: `risk_id, control_id_a, control_id_b`).

**Schema columns** (auto-migrate via `ce_optimizer_ensure_schema()`):
- `framework_controls`: `cost_estimate`, `dependency_group`, `requires_control_id`, `excludes_control_id`, …

---

## 6. Explainability (Phase 3.2+)

Mọi output optimize/frontier/global đều có `explanation`:

**Per-control:**
- `base_delta_r`, `interaction_adjustment`, `final_delta_r`
- `drivers[]` — type, with, impact (max 2)
- `reasons[]` / `summary` — human-readable

**Portfolio:**
- `headline` — tóm tắt quyết định
- `total_base_reduction`, `total_interaction_adjustment`, `net_reduction`

**Frontier point:**
- `marginal_delta_r`, `marginal_cost` vs previous point on curve

---

## 7. Validation & tests

```bash
# Phase 3 core
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_engine_test.php

# Phase 3.1 interactions
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_interaction_test.php

# Phase 3.2 explain + UI consistency
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_explain_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_ui_test.php

# Phase 3.3 frontier, decision log, global
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_phase33_test.php

# CE drift (scoring integrity)
docker exec mbrisk-web php /var/www/simplerisk/scripts/ce_drift_harness.php snapshot /tmp/ce2c/final.json
```

| Test | Kiểm tra |
|------|----------|
| Consistency | `simulate` score = engine recompute |
| Monotonicity | Thêm control không tăng risk |
| Frontier | Không có dominated solutions trong chain |
| Decision log | Write/read integrity |
| Global | `total_cost ≤ budget`, recompute ΔR |
| Explainability | User trả lời "why this control?" |

---

## 8. Data flow

```text
1. Load risk + controls (hydrate-panel / page render)
2. ce_optimizer.js → GET /impact
3. Fill table cells (ΔR, cost, ROI, interaction badges)
4. User actions:
   a. Toggle sandbox → POST /simulate (debounced)
   b. Optimize Portfolio → POST /optimize → explanation + decision log
   c. Explore Trade-offs → GET /frontier → click option → POST /frontier/apply
   d. Global portfolio → POST /global
5. ce:hydrated event → re-bind + reload impact
```

---

## 9. Troubleshooting

| Triệu chứng | Nguyên nhân | Fix |
|-------------|-------------|-----|
| hydrate-panel 500 | PHP error trong table render | Check `$panel_status` defined before use; verify `ce_optimizer_ui.php` loaded |
| Impact columns empty | JS chưa load hoặc API 403 | Verify `ce_optimizer_emit_script_once()`; check risk access |
| `no_candidates` on optimize | Tất cả candidates đã linked | Engine chỉ đề xuất controls **chưa** có trong mitigation |
| Frontier empty | Không có candidate pool | Cần framework controls chưa gắn risk |
| Scores mismatch UI vs API | Client-side recompute | UI **không** được tính score — chỉ hiển thị API response |

---

## 10. Changelog

| Ngày | Phase | Thay đổi |
|------|-------|----------|
| 2026-07-13 | 3 | ΔR-based optimizer: core, solver, simulation, API |
| 2026-07-13 | 3.1 | Interaction model, constraints, QKP solver |
| 2026-07-13 | 3.2 | Explain layer, mitigation UI (impact/simulate/optimize), `ce_optimizer.js` |
| 2026-07-13 | 3.2 | Fix `$panel_status` ordering bug (hydrate-panel 500) |
| 2026-07-13 | 3.3 | Pareto frontier, decision log, cross-risk global optimizer |

---

## 11. Liên kết

- [RISK_VIEW_MITIGATION_TAB.md](./RISK_VIEW_MITIGATION_TAB.md) — Cấu trúc tab Mitigation, intelligence panels
- [CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md](./CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md) — Canonical CE model (Phase 2C), P6.2c/d legacy optimizers
- [V2_SIMULATION_API_AND_ANALYSIS_UI.md](./V2_SIMULATION_API_AND_ANALYSIS_UI.md) — V2 Scenario/Sensitivity/Optimizer (read-only `simulate_v2`)

---

*Tài liệu phản ánh implementation tại `modules/ce_optimizer/`. Cập nhật lần cuối: 2026-07-13.*
