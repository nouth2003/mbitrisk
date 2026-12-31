# V2 Simulation API & Analysis UI

**Status:** Active (2026-07)  
**Engine SSOT:** `v2_build_scores_package()` / `get_risk_scores_v2()`  
**Read-only simulation:** `POST /api/risk/simulate_v2`  
**UI location:** Tab Mitigation → Explain Risk Calculation (expand panel)

Tài liệu mô tả API simulation V2 (read-only), payload contract, và ba module phân tích phía client: **Scenario Comparison**, **Sensitivity Analysis**, **Risk Optimizer**.

---

## 1. Nguyên tắc bắt buộc

| Quy tắc | Mô tả |
|---------|--------|
| Không duplicate scoring | UI **không** tính điểm; chỉ gọi `simulate_v2` hoặc render payload cached |
| Read-only | Simulation **không** ghi DB, **không** cập nhật cache production |
| Luôn recompute (API) | `simulate_v2` **không** đọc `v2_try_load_cached_scores()` |
| Deterministic | Cùng input + overrides → cùng output (engine V2) |
| Payload SSOT | Output tương thích schema `risk_score_payload` / `get_risk_scores()` V2 |

**Bật V2:** setting `risk_scoring_v2_enabled = 1` (và CE engine `risk_scoring_engine = control_effectiveness`).

---

## 2. API — `POST /api/risk/simulate_v2`

**Route:** `api/index.php` → `api_risk_simulate_v2()` (`includes/api.php`)

### 2.1 Request

```http
POST /api/risk/simulate_v2
Content-Type: application/json
X-CSRF-Token: {csrf}
```

```json
{
  "risk_id": 6394,
  "mode": "current",
  "trace_level": "full",
  "overrides": {
    "direct_exposure": { "current": 0.1, "target": 0.5 },
    "de_current": 0.0,
    "de_target": 0.5,
    "control_effectiveness": {
      "current": { "L": 0.6, "I": 0.6 },
      "target": { "L": 0.2, "I": 0.3 }
    },
    "controls": {
      "current": [
        { "control_id": 905395, "effectiveness_likelihood": 0.5, "effectiveness_impact": 0.5 }
      ],
      "planned": []
    }
  }
}
```

| Field | Bắt buộc | Mô tả |
|-------|----------|--------|
| `risk_id` | Có | Display risk ID (vd. 6394) |
| `mode` | Không | `current` \| `target` \| `both` (mặc định `both`) |
| `trace_level` | Không | `minimal` \| `full` (mặc định `full`) |
| `overrides` | Không | Whitelist — xem §2.3 |

### 2.2 Response

```json
{
  "status": 200,
  "data": {
    "success": true,
    "data": {
      "engine": "v2",
      "risk_id": 6394,
      "inherent": { "...": "..." },
      "current": { "...": "..." },
      "target": { "...": "..." },
      "score_explain": { "...": "..." },
      "meta": {
        "simulation": true,
        "from_cache": false,
        "mode": "current",
        "trace_level": "full",
        "warnings": [],
        "controls_used": { "current": [], "planned": [] },
        "simulated_input_hash": "sha256..."
      },
      "policy": { "from_cache": false }
    }
  }
}
```

### 2.3 Overrides whitelist (`v2_simulation_apply_overrides`)

| Override | Range | Ghi chú |
|----------|-------|---------|
| `direct_exposure.current` / `.target` | [0, 1] | DE theo leg |
| `de_current` / `de_target` | [0, 1] | Alias DE |
| `control_effectiveness.{current\|target}.L` / `.I` | [0, 1] | Aggregate CE — thay thế leg bằng synthetic control |
| `controls.current` / `controls.planned` | array | Full replacement; mỗi row: `control_id>0`, `effectiveness_likelihood`, `effectiveness_impact`, optional `ce_confidence` |

Giá trị ngoài [0, 1] → HTTP 400.

### 2.4 Auth & permission

- `api_guard_risk_view($risk_id)` — cần quyền `viewrisks` + scope risk
- Session hoặc API key như các endpoint `/api/*` khác

### 2.5 Pipeline server (không persist)

```text
v2_load_scoring_inputs(internal)
  → v2_load_controls(internal)
  → v2_simulation_apply_overrides(row, controls, overrides)
  → v2_build_scores_package(internal, display_id, row, controls)
  → attach meta.simulation, meta.from_cache=false
  → JSON response
```

**Không gọi:** `persist_risk_scores_v2()`, `v2_try_load_cached_scores()`.

---

## 3. Truy cập UI trên trang Risk View

### 3.1 URL đúng

Hash `#mitigation` **không** được server đọc khi render (CE hydration defer inactive tab).

**Dùng query `tab=mitigation`:**

```text
/management/view.php?type=1&id={DISPLAY_ID}&tab=mitigation#mitigation
```

Ví dụ: `/management/view.php?type=1&id=6394&tab=mitigation#mitigation`

### 3.2 Điều kiện hiển thị CE unified panel

| Điều kiện | Kiểm tra |
|-----------|----------|
| Table `risk_control_effectiveness` | `SHOW TABLES LIKE 'risk_control_effectiveness'` |
| CE engine | `settings.risk_scoring_engine = control_effectiveness` (hoặc rỗng) |
| V2 explain | `risk_scoring_explain_enabled = 1` + `score_explain` trong payload |

Class panel: `.mitigation-ce-unified-panel` (`#mitigation-ce-unified-r{risk_id}`).

### 3.3 Vị trí Analysis UI

Trong **Explain Risk Calculation** (expand collapse):

```text
Explain panel (.risk-flow-explain-body)
├─ V2 score explain UI (.v2-score-explain-ui)     ← renderer JS
├─ Scenario comparison (.v2-scenario-compare-host)
├─ Sensitivity analysis (.v2-sensitivity-host)
└─ Risk Optimizer (.v2-optimizer-host)
```

Payload cached embed: `<script type="application/json" class="v2-risk-scores-payload">` (server render trong `ce_render_risk_explain_panel_body`).

Mount lúc load trang: `mitigation_ce.js` → `afterSaveRiskScores()` (không cần Save).

---

## 4. Module JavaScript

| Module | Export | File |
|--------|--------|------|
| Explain renderer | `window.V2ExplainRenderer` | `js/simplerisk/pages/mitigation_ce.js` |
| Scenario Comparison | `window.V2ScenarioCompare.mount($host, basePayload, riskId, opts)` | `js/simplerisk/pages/risk_scenarios_v2.js` |
| Sensitivity Analysis | `window.V2Sensitivity.mount($host, basePayload, riskId, opts)` | `js/simplerisk/pages/risk_sensitivity_v2.js` |
| Risk Optimizer | `window.V2Optimizer.mount($host, basePayload, riskId, opts)` | `js/simplerisk/pages/risk_optimizer_v2.js` |

Scripts load từ `display_mitigation_ce_unified_script()` (`includes/ce_mitigation_controls_ui.php`).

### 4.1 Scenario Comparison

- **Base column:** payload cached (immutable) — không gọi API
- **Các cột khác:** `POST /api/risk/simulate_v2` với `overrides` riêng
- Debounce 300ms, `AbortController`, chỉ re-render cột thay đổi
- Default scenarios: Base, Best, Worst (+ Add Scenario / Clone / Duplicate / Reset)

### 4.2 Sensitivity Analysis (Tornado)

- One-factor-at-a-time: mỗi factor tạo low/high (±step%, mặc định 20%)
- Factors global: `direct_exposure.{mode}`, `control_effectiveness.{mode}.L/I`
- Per-control (top N): cần `meta.controls_used` từ `simulate_v2(trace_level=full)`
- Δ so với base: score hoặc impact; ranking table + tornado bars
- Cache client theo `(factor, side, mode, metric, overrides)`

### 4.3 Risk Optimizer

- Sinh atomic actions (giảm DE, tăng CE, boost/disable control)
- Đánh giá từng action qua `simulate_v2`; rank theo improvement
- Greedy combine top-K → **Best combination**
- Click action → Explain full (`trace_level=full`)
- Badge: **Simulation (not saved)**

---

## 5. Payload contract (Explain UI)

`mapExplainData(payload)` chuẩn hóa:

| Leg | Fields dùng render |
|-----|-------------------|
| inherent | `L0`, `I0`, `score` |
| current / target | `L`, `I`, `score`, `impact.{inherent,after_ce,after_de}`, `score_trace.{pre_de,final}` |

Fallback: thiếu `impact` / `score_trace` → hiển thị final score only (không crash).

Meta flags:

| Field | Ý nghĩa UI |
|-------|------------|
| `policy.from_cache` / `meta.from_cache` | Badge "Cached result" |
| `meta.simulation` | Badge "Simulation (not saved)" |
| `meta.simulated_input_hash` | Memoize renderer / cache key |

---

## 6. Cache SSOT (production vs simulation)

| Luồng | Cache |
|-------|-------|
| Production `get_risk_scores_v2()` | `risk_input_hash`, `risk_output_hash`, `risk_score_payload` (DB) |
| `simulate_v2` | Không đọc/ghi cache DB |
| UI analysis modules | In-memory cache per session (key từ overrides + mode) |

Migrations liên quan: `038`–`040` (`risk_score_version_tag`, `risk_input_hash`, `risk_output_hash`, `risk_score_payload`).

---

## 7. Kiểm thử

```bash
# Unit (includes SIM-* overrides tests)
php tests/ce_risk_scoring_v2_test.php

# E2E + cache (cần DB)
php tests/risk_ssot_v2_e2e_test.php

# Release gate
php scripts/risk_ssot_v2_release_gate.php
```

**Manual checklist (risk 6394):**

1. Mở `?type=1&id=6394&tab=mitigation#mitigation`
2. Expand **Explain Risk Calculation**
3. Thấy V2 explain UI + 3 panel phân tích
4. Scenario: chỉnh DE/CE → debounce → cột simulation cập nhật
5. Sensitivity: Recompute → tornado + bảng ranking
6. Optimizer: Run → top actions + best combination
7. Network: chỉ `simulate_v2` cho simulation (không persist API)

---

## 8. Troubleshooting

| Triệu chứng | Nguyên nhân | Cách xử lý |
|-------------|-------------|------------|
| Không thấy unified panel | Thiếu `tab=mitigation` → hydration defer | Thêm `&tab=mitigation` vào URL |
| Chỉ thấy text explain cũ, không có UI JS | Cache JS / payload không parse | Hard refresh; kiểm tra `.v2-risk-scores-payload` trong DOM |
| `simulate_v2` 403 | Scope / permission | `viewrisks` + `user_can_access_risk_in_scope` |
| Per-control sensitivity trống | Thiếu `controls_used` | Gọi với `trace_level=full` |
| Badge "Cached" trên simulation | Bug meta | Phải có `meta.simulation=true`, `from_cache=false` |

---

## 9. File tham chiếu

```text
includes/
├── api.php                          # api_risk_simulate_v2()
├── ce_risk_scoring_v2.php           # v2_build_scores_package, v2_simulation_apply_overrides
├── ce_mitigation_controls_ui.php    # explain panel + script includes + JSON embed
└── risk_score_cache.php             # production cache only

js/simplerisk/pages/
├── mitigation_ce.js                 # V2ExplainRenderer, afterSaveRiskScores, mount hooks
├── risk_scenarios_v2.js
├── risk_sensitivity_v2.js
└── risk_optimizer_v2.js

api/index.php                        # Route POST /risk/simulate_v2

tests/
├── ce_risk_scoring_v2_test.php      # SIM-*, HASH-*, CACHE-*
└── risk_ssot_v2_e2e_test.php
```

---

## 10. Liên kết

- [RISK_VIEW_MITIGATION_TAB.md](./RISK_VIEW_MITIGATION_TAB.md) — Cấu trúc tab Mitigation
- [CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md](./CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md) — Công thức Inherent / Current / Target
- [SSOT_PHASE1_RELEASE_GATE.md](./SSOT_PHASE1_RELEASE_GATE.md) — Release gate Phase 1 (V1); V2 gate: `scripts/risk_ssot_v2_release_gate.php`
