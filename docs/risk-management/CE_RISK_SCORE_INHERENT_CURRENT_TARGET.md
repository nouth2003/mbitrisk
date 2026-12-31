# Tính điểm rủi ro: Inherent → Current → Target

Tài liệu mô tả **cách hệ thống mbrisk tính Risk Score** ở ba giai đoạn: **Inherent (vốn có)**, **Current (hiện tại)** và **Target (mục tiêu / residual)**.

> **Nguồn mã chính:** `includes/ce_risk_scoring.php` → `get_risk_scores()`  
> **Công thức lõi:** `includes/ce_risk_calculation_flow.php`  
> **Tài liệu kỹ thuật (EN):** [CE_RISK_CALCULATION_FLOW.md](./CE_RISK_CALCULATION_FLOW.md)

| Module | File | Vai trò |
|--------|------|---------|
| Scoring engine | `ce_risk_scoring.php` | Inherent / current / target legs |
| P4 validation | `ce_risk_validation.php`, `risk_validation.php` | Non-degradation enforcement, floor |
| P5 explain | `ce_risk_explain.php`, `risk_explain.php` | Narrative + decision summary |
| P6 simulation | `ce_risk_simulation.php`, `risk_simulation.php` | Sensitivity, ranking, scenarios, AI explain |
| Union merge | `ce_risk_controls_engine.php` | P5 merge + dedupe |
| Hybrid resolver | `ce_hybrid_scoring.php` | Target-only planned từ DB |
| UI | `ce_mitigation_controls_ui.php` | Explain panel + simulation panel |
| P6.1b planning | `ce_risk_target_planning.php`, `ce_target_planning_ui.php`, `control_proposal_engine.php` | Target Preview + lifecycle pipeline (proposal → active) |
| P6.2 target UI | `ce_target_planning_controls.php` | Unified control planning panel (Target tab) |
| P6.2b dedup | `ce_control_lifecycle.php`, `ce_risk_controls_engine.php` | Target ≠ Current overlap; selector guard |
| P6.3 contributions | `ce_risk_contributions.php` | Per-control Δ risk (sequential + marginal) |
| P6.4 enhancement | `ce_control_enhancement.php`, `ce_p64_api.php` | Local vs global CE upgrade + approval |
| P6.5 proposals | `control_proposal_engine.php`, `ce_p65_api.php`, `ce_proposal_ui.php` | Proposal lifecycle + promotion to library |
| P6.6 reuse | `ce_control_reuse_engine.php`, `ce_p66_api.php` | Similarity matching + reuse vs create-new |
| P7 suggestions | `ce_p7_control_suggestion_engine.php`, `ce_p7_api.php`, `ce_p7_suggestions_ui.php` | Auto control mapping + realistic CE bands (decision support) |
| P-Core CE | `ce_compute_ce.php` | Unified CE wrapper (`product` / `overlap` / `union` / `incremental` / `p7_projection`) |
| Lifecycle | `ce_control_lifecycle.php` | Current vs planned separation, API guardrails |
| API | `ce_p6_api.php`, `ce_p61b_api.php` | `/api/v2/simulate-risk`, `previewTargetRisk` |

---

## 1. Tổng quan

```text
┌─────────────────────────────────────────────────────────────────┐
│  INHERENT RISK                                                  │
│  L₀, I₀ từ đánh giá ban đầu (CLASSIC_*)                         │
│  Score = L₀ × I₀                                                │
└────────────────────────────┬────────────────────────────────────┘
                             │ giảm bởi CE controls (status=current)
                             ▼
┌─────────────────────────────────────────────────────────────────┐
│  CURRENT RISK                                                   │
│  CE_current = 1 − Π(1 − CE_i)  trên controls hiện tại           │
│  L = snap(L₀ × (1 − CE_current_L))                              │
│  Score = L × I                                                   │
└────────────────────────────┬────────────────────────────────────┘
                             │ giảm thêm bởi controls mục tiêu (planned)
                             ▼
┌─────────────────────────────────────────────────────────────────┐
│  TARGET RISK                                                    │
│  CE_target = tích lũy current + planned (theo nhánh tính)       │
│  Score = L_target × I_target                                    │
└─────────────────────────────────────────────────────────────────┘
```

| Giai đoạn | Tiếng Anh | Nguồn dữ liệu chính | Cột DB (risk_scoring) |
|-----------|-----------|---------------------|------------------------|
| Inherent | Inherent Risk | `CLASSIC_likelihood`, `CLASSIC_impact` | `calculated_risk` |
| Current | Current Risk | Controls `status = current` | `current_risk`, `current_likelihood`, `current_impact` |
| Target | Target / Residual Risk | Controls `status = planned` + current | `target_risk`, `target_likelihood`, `target_impact` |

**Thang điểm:** Likelihood và Impact dùng thang **1–5**; Risk Score = **L × I** → thang **1–25**.

### Lớp P4 → P6 (sau khi tính score)

```text
get_risk_scores()
    │
    ├─► P2/P3  CE engine + intelligence enrich
    │
    ├─► P4     ce_risk_enforce_target_integrity()   ← floor / clamp nếu vi phạm
    │
    ├─► P5     ce_risk_build_explain_narrative()    ← narrative khớp calculation
    │
    └─► P6     ce_risk_build_decision_intelligence()
               ce_risk_build_ai_explain_sections()  ← simulation + AI explain
               ce_risk_build_control_contributions() ← P6.3 per-control ΔR
```

---

## 2. Ký hiệu

| Ký hiệu | Ý nghĩa |
|---------|---------|
| **L₀, I₀** | Likelihood / Impact vốn có (inherent), từ đánh giá rủi ro |
| **CE_L, CE_I** | Control Effectiveness theo từng trục (0–1 hoặc 0–100%) |
| **DE_L, DE_I** | Design Effectiveness (hiệu quả thiết kế) từ catalog |
| **Eff** | Hiệu quả giảm thiểu thực tế của 1 control sau quy tắc DE×CE |
| **CE_current** | CE tổng hợp từ controls đang vận hành |
| **CE_incremental** | CE cải thiện thêm từ controls mục tiêu (planned) |
| **CE_target** | CE tổng sau khi tính cả current + planned |

---

## 3. Hiệu quả từng control (per-control)

### 3.1. Chế độ tính CE

Cấu hình: **Risk Configuration → Control effectiveness in risk scoring**

| Chế độ | Công thức (fraction 0–1) |
|--------|--------------------------|
| `CE_ONLY` (mặc định) | `Eff = CE` |
| `DE_CE` | `Eff = DE × CE` khi DE > 0; ngược lại `Eff = CE` |

**Quy tắc nhập liệu:** Nếu giá trị > 1 → hệ thống coi là % và chia 100.

**Hàm:** `ce_risk_calculate_effectiveness_fraction()` — `includes/ce_risk_mode.php`

### 3.2. CE confidence (nếu có)

Khi cột `ce_confidence` tồn tại:

```
CE_effective_i = CE_stored_i × confidence_i
```

---

## 4. Gộp nhiều controls (mô hình bổ sung)

Các control được coi **độc lập**. **Không cộng** CE trực tiếp (tránh vượt 100%).

```
CE_total_L = 1 − Π(1 − Eff_L_i)
CE_total_I = 1 − Π(1 − Eff_I_i)
```

Luôn giới hạn: `0 ≤ CE_total ≤ 1`.

**Hàm:** `ce_compute_aggregate_from_controls()` — `includes/ce_risk_scoring.php`

---

## 5. Inherent Risk (Rủi ro vốn có)

### 5.1. Đầu vào

- `CLASSIC_likelihood` → L₀ (1–5)
- `CLASSIC_impact` → I₀ (1–5)

### 5.2. Công thức

```
L₀ = CLASSIC_likelihood
I₀ = CLASSIC_impact
Inherent Score = L₀ × I₀
```

**Không áp dụng CE** (`apply_ce = false`).

### 5.3. Mã nguồn

```php
$inherent = ce_build_leg($classicL, $classicI, 0.0, 0.0, false);
```

Nếu DB có `calculated_risk > 0`, UI có thể hiển thị qua `score_display`.

### 5.4. Ví dụ

| L₀ | I₀ | Inherent Score |
|----|----|----|
| 4 | 5 | 20 |
| 3 | 3 | 9 |

---

## 6. Current Risk (Rủi ro hiện tại)

### 6.1. Nguồn controls

| Nguồn | Điều kiện |
|-------|-----------|
| `risk_control_effectiveness` (`status = current`) | Mặc định |
| Hybrid D resolver | `mitigation_to_controls` **+** mọi row trong `risk_control_effectiveness` (kể cả target-only) |
| P5 `ce_risk_controls` (`phase = current`) | Khi P5 Risk Intelligence bật |

Tab chỉnh sửa: **Mitigation** (current controls).

### 6.2. Các bước tính

**Bước 1 — Gộp CE current:**

```
CE_current_L = 1 − Π(1 − Eff_L_i)   // chỉ controls status=current
CE_current_I = 1 − Π(1 − Eff_I_i)
```

**Bước 2 — Giảm L/I liên tục từ inherent:**

```
L_continuous = L₀ × (1 − CE_current_L)
I_continuous = I₀ × (1 − CE_current_I)
```

**Bước 3 — Snap về thang rời rạc 1–5:**

```
L_current = ce_snap_to_level(L_continuous)
I_current = ce_snap_to_level(I_continuous)
```

Ngưỡng snap (mặc định): `≥ 4.5 → 5`, `≥ 3.5 → 4`, `≥ 2.5 → 3`, `≥ 1.5 → 2`, còn lại → 1.

**Bước 4 — Tính điểm:**

```
Current Score = L_current × I_current
```

### 6.3. Mã nguồn

```php
$ceLc = ce_intelligence_aggregate_ce($current_controls, 'likelihood');
$ceIc = ce_intelligence_aggregate_ce($current_controls, 'impact');
$current = ce_build_leg($classicL, $classicI, $ceLc, $ceIc, true);
```

### 6.4. Trường hợp đặc biệt

| Tình huống | Kết quả |
|------------|---------|
| Không có current controls | Current = Inherent |
| Manual override (`manual_override_current`) | Dùng `current_likelihood` / `current_impact` từ DB |
| **Hybrid LI import** (`risk_mode = RISK_BASED`, `LI_BASED`) | Luôn dùng stored L/I; **bỏ qua** CE aggregation; strategy routing vẫn áp dụng trên read |

**Hybrid import scoring path:**

```text
ce_get_risk_scores_compute()
  → risk_try_build_stored_li_scores()
  → ce_scores_apply_strategy_target_routing()   # avoid 1,1; accept/transfer freeze target
```

Không tạo CE rows lúc import. Chuyển sang CE: [HYBRID_LI_IMPORT.md](./HYBRID_LI_IMPORT.md) §6.

### 6.5. Ví dụ số

**Đầu vào:** L₀ = 4, I₀ = 5

| Control | CE_L | CE_I |
|---------|------|------|
| C1 | 30% | 30% |
| C2 | 30% | 30% |

```
CE_current_L = 1 − (1−0.3)(1−0.3) = 0.51
L_continuous = 4 × (1 − 0.51) = 1.96 → snap → L = 2
I_continuous = 5 × (1 − 0.51) = 2.45 → snap → I = 2
Current Score = 2 × 2 = 4
```

---

## 7. Target Risk (Rủi ro mục tiêu)

### 7.1. Nguồn controls

| Nguồn | Mô tả |
|-------|-------|
| `risk_control_effectiveness` (`status = planned`) | Controls trên tab **Target Risk** |
| Hybrid D / P5 | Maturity, learning; merge current+target; **target-only** (chỉ `planned`, không có trong mitigation) |

**Nguyên tắc lưu trữ:** Current và Planned **tách riêng** trong DB — không ghi đè lẫn nhau khi lưu.

Tab chỉnh sửa planned: **Target Risk**. Current controls trên tab này **chỉ đọc** (read-only) — xem **§7.10 P6.2** (một panel thống nhất). Target chỉ thêm control **mới** (không trùng current) — **§7.11 P6.2b**.

### 7.2. Target calculation (Phase 4 — unified pipeline)

> **SSOT:** Target is the **future posture** = current controls ∪ planned controls
> (`ce_merge_controls_for_target_future_state()`), aggregated by `compute_ce_pipeline_stages()`.
> Legacy `union` / `incremental` target modes remain removed from scoring
> (`ce_p5_target_calculation_mode()` always returns `independent`).

| # | Path | Function |
|---|------|----------|
| ★ | **Future-state union** (current ∪ planned) | `compute_ce_pipeline_stages()` → `ce_build_target_leg_independent()` |

```
Future-state controls = current rows, overlaid by planned rows with the same control_id
CE_L_target = aggregate(future-state OCE_L)
CE_I_target = aggregate(future-state OCE_I)
L_target = L₀ × (1 − CE_L_target)
I_target = I₀ × (1 − CE_I_target)
```

**Merge cùng `control_id` — non-degradation (mặc định):**

| Tình huống (theo từng trục L/I) | Hành vi |
|--------------------------------|---------|
| `planned_CE ≥ current_CE` | Dùng CE planned (target được cải thiện) |
| `planned_CE < current_CE` + degradation OFF | **Giữ CE current**, đánh dấu `ce_non_degradation_ignored` |
| `planned_CE < current_CE` + `ce_target_allow_degradation = 1` | Dùng CE planned (cho phép target tăng) |

- No planned rows → Target mirrors Current
- DE does not affect Target Risk (control-detail metadata only)
- Anti-patterns removed: Target ≠ Current+Planned **stacking** (no incremental double count); no `CE = DE × OCE` in scoring

**Implemented:** `ce_merge_controls_for_target_future_state()` +
`ce_pipeline_target_row_apply_non_degradation()` — `includes/ce_pipeline.php`;
`ce_build_target_leg_independent()` — `includes/ce_risk_scoring.php`.

**Cache invalidation:** `risk_ce_state_cache.ce_hash_controls` includes
`CE_EVENT_CACHE_HASH_VERSION` (`includes/ce_event_state_cache.php`). Bump that constant whenever
current/target CE aggregation semantics change so previously cached target CE values are recomputed
instead of being served stale.

Legacy helpers `ce_build_target_leg_layered_on_current()` / `ce_build_target_leg_accumulated()` /
`ce_p5_build_target_leg_union()` are **deprecated** and must not be used by `get_risk_scores()`.

---

### 7.3. (Archived) Layered Lifecycle — superseded by §7.2

The incremental Δ / Current+Planned stacking model below is **historical only** (pre–Phase 3).

#### Bước 1: Tính CE incremental (Δ) theo control (legacy)

Với mỗi control planned, so sánh với current (cùng `control_id`):

| Tình huống | ΔCE |
|------------|-----|
| Control **mới** (chỉ có ở planned) | `Δ = CE_planned` |
| Control **đã có** ở current | `Δ = CE_planned − CE_current` |
| Planned **yếu hơn** current (mặc định) | `Δ = 0` (bỏ qua, không tăng rủi ro) |
| Planned yếu hơn + **degradation ON** | `Δ` âm (cho phép tăng rủi ro) |

Gộp các Δ dương (mô hình bổ sung):

```
CE_incremental = 1 − Π(1 − Δ_i)    // chỉ Δ > 0
```

**Hàm:** `ce_compute_incremental_axis_detail()` — `includes/ce_risk_scoring.php`

#### Bước 2: Tính CE target tổng

```
CE_target = 1 − (1 − CE_current) × (1 − CE_incremental)     // cải thiện dương
CE_target = clamp(CE_current + CE_incremental, 0, 1)        // degradation (âm)
```

**Hàm:** `ce_resolve_target_axis_effectiveness()` — `includes/ce_risk_calculation_flow.php`

#### Bước 3: Tính L/I target (xếp lớp trên current)

```
L_target_continuous = L_current_continuous × (1 − CE_incremental_L)
I_target_continuous = I_current_continuous × (1 − CE_incremental_I)
L_target = snap(L_target_continuous)
I_target = snap(I_target_continuous)
Target Score = L_target × I_target
```

Khi **degradation** bật và Δ âm:

```
L_target_continuous = L₀ × (1 − CE_target_L)    // quay về inherent base
```

**Hàm:** `ce_risk_calc_target_continuous_from_current()` — `includes/ce_risk_calculation_flow.php`

#### Bảng kết quả theo tình huống

| Tình huống | Target Score |
|------------|--------------|
| Không có planned controls | = Current |
| Planned = current (Δ = 0) | = Current |
| Thêm / cải thiện planned | < Current (giảm rủi ro) |
| Planned yếu hơn (mặc định) | = Current (không tăng) |
| Planned yếu hơn + degradation ON | có thể > Current |

---

### 7.4. Nhánh B — P5 Union

> **Phase 4 runtime (default):** `get_risk_scores()` uses `compute_ce_pipeline_stages()` →
> `ce_merge_controls_for_target_future_state()` (current ∪ planned) and applies the per-axis
> non-degradation rule below (`ce_pipeline_target_row_apply_non_degradation()`).
> `ce_p5_merge_target_controls()` is kept for P5 / legacy adapters.

Khi **P5 Risk Intelligence** bật và mode = `union`:

```
merged_controls = ce_p5_merge_target_controls(current, target_only)
                  // current luôn giữ; target-only được thêm vào merged set

CE_target_L = 1 − Π(1 − Eff_L_i) trên merged_controls
CE_target_I = 1 − Π(1 − Eff_I_i) trên merged_controls

L_target_continuous = L₀ × (1 − CE_target_L)
I_target_continuous = I₀ × (1 − CE_target_I)
Target Score = snap(L) × snap(I)
```

**Merge cùng `control_id` (P4 non-degradation):**

| Tình huống | Hành vi |
|------------|---------|
| `planned_CE ≥ current_CE` (theo trục) | Dùng CE planned |
| `planned_CE < current_CE` (degradation OFF) | **Giữ CE current**, đánh dấu `ce_non_degradation_ignored` |
| Current controls **locked** (review cycle) | Planned không được giảm CE dưới current |

**Khóa dedupe:** `ce_p5_control_row_key()` ưu tiên `cid_{control_id}` trước `id_{row_id}` — tránh đếm trùng hybrid virtual + DB row.

**Đặc điểm:** Tính **trực tiếp từ inherent** với bộ control đầy đủ (current + target), không xếp lớp trên `L_current`.

**Hàm:** `ce_p5_merge_target_controls()` + `ce_p5_build_target_leg_union()` — `includes/ce_risk_controls_engine.php`

---

### 7.5. Chính sách Target Degradation

Cấu hình: **Risk Configuration → Target risk degradation policy**

| Setting | Hành vi |
|---------|---------|
| Tắt (mặc định) | Planned CE yếu hơn current → **bỏ qua**, target không tăng |
| Bật (`ALLOW_DEGRADATION`) | Cho phép target risk **tăng** khi planned CE giảm |

**Hàm:** `ce_target_degradation_allowed()` — `includes/ce_target_policy.php`

---

### 7.6. P4 — Target integrity enforcement

Sau khi build target leg, `get_risk_scores()` gọi `ce_risk_enforce_target_integrity()` (`includes/ce_risk_validation.php`).

**Invariants (degradation OFF):**

| Kiểm tra | Hành vi khi vi phạm |
|----------|---------------------|
| `CE_target < CE_current` (một trục) | Clamp CE về current hoặc rebuild leg |
| `target_score < current_score` mà ΔCE = 0 | **Floor** target = current (`_integrity_floored`) |
| Manual target override | Bỏ qua enforcement |

Wrapper public: `includes/risk_validation.php`.

---

### 7.7. P5 — Explain & decision support

`ce_risk_build_explain_narrative()` (`includes/ce_risk_explain.php`) tạo narrative khớp với kết quả tính:

- Inherent / Current / Target scores + CE
- Controls bị bỏ qua (non-degradation)
- Appetite gap (`within_appetite`, `gap`)
- Gợi ý khi target > appetite

Trả về trong `get_risk_scores()`:

```json
{
  "validation": { "valid": true, "improved": false, "enforced": false },
  "explain_narrative": {
    "narrative": "...",
    "decision_summary": "...",
    "ignored_controls": [],
    "appetite": { "within_appetite": true, "gap": -2 }
  }
}
```

Wrapper public: `includes/risk_explain.php`. UI: inline trong Risk Flow Card (`ce_mitigation_render_risk_flow_card` → `ce_render_risk_explain_panel`, full width).

---

### 7.8. Hybrid D — target-only planned controls

`ce_hybrid_resolve_controls_for_scoring()` (`includes/ce_hybrid_scoring.php`) trước đây chỉ lặp `mitigation_to_controls`.

**Sửa (2026-06):** Bổ sung:

1. Row `status = planned` trong DB **không** có trong mitigation (thêm trên Target tab)
2. Row `status = current` trong DB **không** có trong mitigation (edge case)

**Ví dụ risk #2903:** Control 39 (current, mitigation-linked) + control 37 (planned target-only) → hybrid planned = `[39, 37]`; target score giảm hợp lệ khi 37 là control mới.

---

### 7.9. P6 — Simulation panel & decision intelligence

**Engine:** `includes/ce_risk_simulation.php` (wrapper `risk_simulation.php`)

#### 7.9.1. Thành phần backend

| Thành phần | Hàm | Mô tả |
|------------|-----|-------|
| Simulate CE → score | `ce_risk_simulate_from_ce_fractions()` | `L=snap(L₀×(1−CE_L))`, score = L×I, floor ≥ 1 |
| Live override | `ce_risk_simulate_request()` | Clamp CE ≥ current khi non-degradation |
| Sensitivity | `ce_risk_sensitivity_analysis()` | +20% mỗi trục, so sánh delta score |
| Xếp hạng control | `ce_risk_control_contribution_ranking()` | Bỏ từng control → `risk_delta` |
| Kịch bản | `ce_risk_build_whatif_scenarios()` | Failure −20%, enhancement +20%, partial L |
| Lộ trình CE | `ce_risk_build_recommendation_options()` | Moderate / Balanced / Aggressive (không ép 100%) |
| AI Explain | `ce_risk_build_ai_explain_sections()` | 6 section: summary, drives, works, not works, next, why |
| Orchestrator | `ce_risk_build_decision_intelligence()` | Gộp tất cả vào một payload |

#### 7.9.2. Presets (UI)

| Preset | CE nguồn | Mục đích |
|--------|----------|----------|
| Current State | `CE_current_L/I` | Baseline hiện tại |
| Planned State | `CE_target_L/I` | Trạng thái mục tiêu đã tính |
| Optimized | Moderate path (L≥70%, I≥50%) | Gợi ý cải thiện vừa phải |
| Worst Case | Current − 20% | Mô phỏng suy giảm control |

#### 7.9.3. UI — Mitigation tab

**Hàm:** `ce_render_whatif_panel()` — `includes/ce_mitigation_controls_ui.php`

| Tính năng | Hành vi |
|-----------|---------|
| CE sliders L/I | Cập nhật **tức thì** bằng JS (không reload) |
| Snap matrix | JS dùng cùng ngưỡng PHP (`ce_snap_to_level`) |
| Appetite badge | Xanh ≤ threshold, vàng gần ngưỡng, đỏ vượt |
| Explain toggle | OFF → sensitivity/ranking/scenarios; ON → AI narrative 6 phần |
| Non-degradation | Slider không cho CE < current khi policy OFF |

#### 7.9.4. Validation (P6.8)

| Rule | Enforcement |
|------|-------------|
| Simulation không degrade CE | JS `data-non-degradation` + `ce_risk_simulate_request()` |
| Locked controls | Giữ trong baseline scoring (P4 merge) |
| Score floor | CE 100% → score tối thiểu 1 (không 0) |

#### 7.9.6. P6.1b — Target Planning Mode (Guided Preview)

**Module:** `includes/ce_risk_target_planning.php`, UI `ce_target_planning_ui.php`

| Tính năng | Hàm / API |
|-----------|-----------|
| Live preview | `ce_target_planning_preview()` — POST `/api/management/risk/previewTargetRisk` |
| So sánh Current vs Target | `ce_target_planning_compare()` |
| Validation gate (save) | `ce_target_planning_validate_commit()` trong `saveTargetRiskForm()` |
| Explain (planning) | `ce_target_planning_explain()` |
| Confidence score | `ce_target_planning_confidence_score()` |
| What-if nhẹ | Nút +10% L/I (không slider — tránh trùng P6) |
| Bridge P6 → Target | `Apply Simulation Result` đọc `sessionStorage` từ Mitigation simulation |

**UX:** Panel **Target Preview** trên tab Target Risk, **dưới** panel **Control Effectiveness Planning** (P6.2). Ba cột: **Current vs Target** | **Live Target metrics** | **Plan insight** (narrative + Confidence Score). Δ risk theo control nằm trong bảng planning (§7.12), không còn bảng breakdown riêng trong preview.

Luồng: chỉnh CE target → Preview (debounced) → Validate → Commit.

**Test:** `tests/ce_risk_p61b_target_planning_test.php`

#### 7.9.5. Payload `get_risk_scores()`

```json
{
  "decision_intelligence": {
    "baseline": { "current_score": 9, "CE_current_L": 0.5, "classic_L": 5 },
    "presets": {
      "current": { "CE_L": 0.5, "CE_I": 0.5, "label": "Current State" },
      "planned": { "CE_L": 0.55, "CE_I": 0.55, "label": "Planned State" },
      "optimized": { "CE_L": 0.7, "CE_I": 0.5 },
      "worst_case": { "CE_L": 0.3, "CE_I": 0.3 }
    },
    "sensitivity": [
      { "axis": "likelihood", "from_ce": 0.5, "to_ce": 0.7, "from_score": 9, "to_score": 4, "summary": "..." }
    ],
    "sensitivity_conclusion": "Likelihood controls have higher marginal impact...",
    "control_ranking": [{ "id": 39, "name": "...", "risk_delta": 16 }],
    "low_value_controls": [],
    "scenarios": [{ "id": "control_failure", "score": 16, "summary": "..." }],
    "recommendation_options": [
      { "id": "moderate", "CE_L": 0.7, "CE_I": 0.5, "estimated_risk": 6, "within_appetite": true }
    ],
    "appetite_threshold": 8
  },
  "ai_explain": {
    "sections": {
      "summary": "...",
      "what_drives_risk": "...",
      "what_works": "...",
      "what_does_not_work": "...",
      "what_to_do_next": "...",
      "why_this_matters": "..."
    },
    "narrative": "Summary: ...\n\nWhat drives risk: ..."
  }
}
```

#### 7.9.6. API

```http
GET  /api/v2/simulate-risk?risk_id=2903
POST /api/v2/simulate-risk
     { "risk_id": 2903, "CE_L": 0.7, "CE_I": 0.6 }
```

Response gồm `decision_intelligence`, `ai_explain`, và `live_simulation` (khi có CE override).

**File:** `includes/ce_p6_api.php` → `api_v2_simulate_risk()`

#### 7.9.7. Test

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p6_simulation_test.php
```

14 assertions: presets, sensitivity, ranking, scenarios, recommendations, non-degradation clamp, AI sections, CE 100% floor.

---

### 7.10. P6.2 — Target Tab Control Panel Unification

**Mục tiêu:** Gộp hai panel CE trùng lặp trên tab Target Risk thành **một** bảng lập kế hoạch, tách rõ baseline (current) và lớp planning (target).

**Module:** `includes/ce_target_planning_controls.php`  
**Entry UI:** `display_target_unified_controls_panel()` — gọi từ `display_target_tab_ce_below_risk_flow_card()` trong `display.php`

#### 7.10.1. Trước / sau refactor

| Trước (trùng lặp) | Sau (P6.2) |
|-------------------|------------|
| Panel A: *Edit control effectiveness* (current, khóa) | Một panel: **Control Effectiveness Planning** |
| Panel B: *Edit planned control effectiveness* (target, sửa) | Cùng bảng, hai lớp logic (current → target) |

#### 7.10.2. Cấu trúc bảng

| Cột | Mô tả |
|-----|-------|
| Control | Tên / mã control |
| Control Type | Loại framework (catalog) |
| Source | `Current (Locked)` hoặc `Target (Planned)` |
| CE (L), CE (I) | % hiệu quả vận hành |
| Eff (L), Eff (I) | DE×CE (khi bật DE mode) |
| Status | Locked / Editable |
| Contribution | % scalar từ Eff L/I (góp phần CE) |
| Type | Vai trò CE: preventive / detective / corrective (P6.3) |
| Risk reduction | Δ risk đóng góp (−N hoặc 0) (P6.3) |
| Impact | Likelihood / Impact / No effect (P6.3) |
| Action | Remove — chỉ dòng **Target** |

**Sắp xếp:** Dòng current (nền xám, icon khóa) → divider → dòng target (nền highlight, chỉnh sửa được).

**Chỉ báo L/I / Risk Score:** Ô heatmap màu (ordinal 1–5) trong Target Preview, risk flow, và cột score — cập nhật live qua AJAX không mất màu.

#### 7.10.3. Hai lớp control

| Lớp | Nguồn DB | UI | Ghi chú |
|-----|----------|-----|---------|
| **Current (baseline)** | `mitigation_to_controls` + `risk_control_effectiveness` (`status=current`) | Read-only | Chỉ sửa CE trên tab **Mitigation** |
| **Target (planning)** | `risk_control_effectiveness` (`status=planned`) — **strict**, không fallback CSV mitigation | Editable, Add/Remove | Chỉ control **chưa có** trong current — §7.11 |

**Hàm build rows:** `ce_target_build_planning_rows()` + `ce_target_sanitize_planned_control_ids()` — gộp current + planned; loại overlap với baseline.

#### 7.10.4. Luồng tính toán

```
CE_current  ← chỉ controls current (locked)
CE_target   ← current + target-only planned (intersection = ∅, §7.11)
              + non-degradation: CE_target ≥ CE_current (mặc định)
```

Mỗi thay đổi CE target → **P6.1b** `ce_target_planning_preview()` (debounced) → panel Target Preview cập nhật L/I/score/delta.

#### 7.10.5. Tích hợp P4 / P5 / P6 / P6.1b

| Lớp | Tích hợp P6.2 |
|-----|----------------|
| **P4** | `ce_control_lifecycle_block_invalid_target_changes()` — chặn sửa current từ Target tab; `ce_mitigation_save_control_ce()` enforce non-degradation khi `status=planned` |
| **P5** | Explain + decision support; Δ risk per control qua P6.3 |
| **P6** | Bridge *Apply Simulation Result* (sessionStorage từ Mitigation tab) → Target Preview |
| **P6.1b** | Preview / validate / explain / confidence; input `ce_planned[…]` trigger refresh |
| **P6.3** | Cột Type / Risk reduction / Impact trong bảng planning; engine `ce_risk_build_control_contributions()` |

#### 7.10.6. Backend & lifecycle

| Thành phần | File / hàm |
|------------|------------|
| Panel context | `ce_target_planning_panel_context()` |
| Render bảng | `ce_target_render_planning_controls_table()`, `ce_target_render_planning_table_row()` |
| Sync multiselect | `ce_mitigation_sync_planned_controls()` → tbody unified qua `ce_target_render_planning_table_body()` |
| Parse POST unified | `ce_control_lifecycle_parse_unified_controls_payload()` — `controls[]` với `source: current \| target` |
| Guard API | `ce_control_lifecycle_block_invalid_target_changes()` |
| Resolve sync path | `ce_control_lifecycle_resolve_sync_path()` — `CE_SYNC_FORBIDDEN_TARGET_CURRENT` |

**Mô hình dữ liệu (hướng thống nhất):** logic UI dùng `control_source` trên từng row; DB vẫn tách `status=current` / `planned` (không gộp bảng vật lý).

#### 7.10.7. Quy tắc toàn vẹn

| Rule | Enforcement |
|------|-------------|
| Current immutable trên Target tab | UI read-only + API `block_invalid_target_changes` |
| Target CE ≥ Current CE | `ce_target_planning_validate_preview()`, save CE planned |
| Không trùng current ↔ target | P6.2b: API + selector + `ce_p5_filter_target_only_rows()` |
| CE bounds 0–100% | Input + `ce_scale_reconcile_dimension_input()` |

#### 7.10.8. Acceptance criteria (P6.2)

- [x] Một panel CE duy nhất trên tab Target
- [x] Current locked, target editable
- [x] Add / remove target controls
- [x] Target CE aggregate + non-degradation qua preview
- [x] Explain / validation P6.1b phản ánh hành vi thực

#### 7.10.9. Test

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p62_target_planning_controls_test.php
```

9+ assertions: lifecycle block, unified payload parse, live planning rows, current `row_editable=false`.

---

### 7.11. P6.2b — Target Control Deduplication & Selection Guard

**Mục tiêu:** Tách nghiêm baseline (current) và lớp cải thiện (target). Target **chỉ** chứa control bổ sung — không chọn lại control đã có ở Current.

**Module:** `includes/ce_control_lifecycle.php`, `includes/ce_risk_controls_engine.php`

#### 7.11.1. Quy tắc lõi

```text
intersection(current_control_ids, target_control_ids) = ∅

available_for_target = all_controls − current_control_ids
```

| Rule | Mô tả |
|------|-------|
| No duplicate | Control có trong Current **không** được thêm vào Target |
| Target = additive | Cải thiện CE control hiện có → tab **Mitigation**, không add lại Target |
| Simulation | `ce_p5_merge_target_controls()` lọc overlap trước merge |

#### 7.11.2. UI

| Thành phần | Hành vi |
|------------|---------|
| **Add Target Control** | Multiselect loại trừ `current_control_ids` (`mitigation_controls_dropdown` + `exclude_control_ids`) |
| Current rows | Hiển thị, khóa, không selectable |
| Empty state | *"No additional controls available. Consider improving existing control effectiveness."* |
| JS sync | `collectTargetControlIds()` lọc baseline; hiển thị lỗi `duplicate_control` |

**Data attribute:** `data-current-control-ids` trên `.ce-target-planning-panel-wrap`.

#### 7.11.3. Backend

| Hàm | Vai trò |
|-----|---------|
| `ce_control_lifecycle_current_control_ids()` | Baseline từ `mitigation_to_controls` |
| `ce_control_lifecycle_validate_target_control_ids()` | Trả `error: duplicate_control` |
| `ce_control_lifecycle_block_invalid_target_changes()` | Thêm tham số `control_id` + `current_control_ids` |
| `ce_mitigation_sync_planned_controls()` | Từ chối sync nếu trùng |
| `ce_target_sanitize_planned_control_ids()` | Prune hàng `planned` stale trùng current |
| `ce_p5_filter_target_only_rows()` / `ce_p5_filter_target_only_ids()` | Lọc trước merge / simulation |

**API response (400):**

```json
{
  "error": "duplicate_control",
  "message": "Control already exists in Current. Use effectiveness improvement instead.",
  "duplicate_ids": [39]
}
```

**Endpoint:** `POST /api/management/risk/ce/sync-controls`

#### 7.11.4. Acceptance criteria (P6.2b)

- [x] Không chọn current control trong target selector
- [x] API từ chối duplicate control IDs
- [x] Bảng không hiển thị target trùng current
- [x] Merge / contribution engine: intersection rỗng

#### 7.11.5. Test

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p62b_target_dedup_test.php
```

---

### 7.12. P6.3 — Control Contribution Engine (Explain Mode)

**Mục tiêu:** Tính **đóng góp giảm rủi ro từng control** (ΔR) — phục vụ Explain Mode, Decision Support, Simulation.

**Module:** `includes/ce_risk_contributions.php`

#### 7.12.1. Mô hình tính

```text
R_inherent = L₀ × I₀
R_current  = simulate(current_controls)
R_target   = simulate(current + target_only)

ΔR_i = R(without control_i) − R(with all controls)   [marginal validation]
```

**Thuật toán hybrid:**

| Bước | Phương pháp | Mục đích |
|------|-------------|----------|
| Attribution | **Sequential** — sort preventive → detective → corrective | UI explain, tránh double-count |
| Validation | **Marginal** — bỏ từng control, tính lại | Đảm bảo ΔR ≥ 0 |

**Guardrails:**

| Rule | Enforcement |
|------|-------------|
| ΔR_i ≥ 0 | Clamp |
| Target CE = Current CE | Mọi target control ΔR = 0 + messaging no-improvement |
| Current baseline | Contribution current ≥ 0 |
| P6.2b overlap | `planned_controls` lọc qua `ce_p5_filter_target_only_rows()` |

#### 7.12.2. API / payload

**Hàm chính:** `ce_simulate_with_contributions()`, `ce_risk_build_control_contributions()`, `simulate_target_risk()`

```json
{
  "control_contributions": [
    {
      "control_id": 101,
      "name": "WAF",
      "type": "preventive",
      "source": "current",
      "ce_l": 50,
      "ce_i": 0,
      "delta_risk": 8,
      "effective": true,
      "impact_axis": "likelihood"
    }
  ],
  "contribution_messaging": {
    "case": "partial",
    "message": "Risk reduced mainly by: WAF (−8); ..."
  }
}
```

**Tích hợp:**

| Consumer | File |
|----------|------|
| `get_risk_scores()` | `ce_risk_intelligence.php` — `control_contributions` trên scores |
| Target preview | `ce_target_planning_preview()` — merge vào cột bảng planning |
| P6 simulation | `decision_intelligence.control_contributions` |
| Explain panel | `ce_render_risk_explain_panel_body()` — breakdown table |

**UI:** Cột **Type**, **Risk reduction**, **Impact** trong bảng **Control Effectiveness Planning** (không bảng riêng trong Target Preview). AJAX preview cập nhật qua `ceTpUpdatePlanningTableContributions()`.

#### 7.12.3. Messaging

| Case | Message |
|------|---------|
| No improvement | *"No valid improvement detected. All target controls have zero contribution."* |
| Partial | *"Risk reduced mainly by: …"* + minor contributions |
| Overlap | *"Some controls provide overlapping protection…"* |

#### 7.12.4. Acceptance criteria (P6.3)

- [x] Mỗi control có Δ risk
- [x] Sum(ΔR) ≈ tổng giảm inherent→current / current→target
- [x] Không contribution âm
- [x] Explain / preview khớp simulation

#### 7.12.5. Test

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p63_contributions_test.php
```

9 assertions: engine exists, non-negative Δ, no-improvement case, sum validation.

---

### 7.13. P6.4 — Control Enhancement Model (Local + Global Approval)

**Mục tiêu:** CE theo ngữ cảnh rủi ro (mặc định) + tùy chọn nâng cấp control toàn hệ thống có phê duyệt.

**Nguyên tắc:**

```text
Control = đối tượng dùng chung (framework_controls)
CE = ngữ cảnh theo rủi ro (risk_control_effectiveness)
```

| Mode | Hành vi | Phê duyệt |
|------|---------|-----------|
| **Local** (mặc định) | Chỉ cập nhật CE rủi ro hiện tại (`status=current` hoặc `planned`) | Không |
| **Global** | Cập nhật CE current trên **mọi** rủi ro dùng control | Bắt buộc |

#### 7.13.1. Schema

| Bảng | Vai trò |
|------|---------|
| `risk_control_effectiveness` | SSOT per-risk CE (thay cho `risk_controls` trong spec) |
| `framework_controls` | Thư viện control |
| `control_global_effectiveness` | CE tham chiếu toàn cục + `version` |
| `control_upgrade_requests` | Workflow pending / approved / rejected |

#### 7.13.2. API

| Endpoint | Mô tả |
|----------|-------|
| `POST …/ce/preview-control-enhancement` | Impact preview (số rủi ro, CE cũ/mới) |
| `POST …/ce/submit-control-upgrade` | Tạo request pending |
| `POST …/ce/approve-control-upgrade` | Phê duyệt + propagate |
| `POST …/ce/reject-control-upgrade` | Từ chối |
| `POST …/ce/save-control` + `enhancement_scope=global` | Shortcut submit request |

**Phê duyệt:** `admin`, `risk_governance`, hoặc `accept_mitigation`.

#### 7.13.3. UI

Trong expand panel mỗi control (khi chỉnh CE):

```text
Apply change:
(•) Only this risk
( ) Apply to all risks (requires approval)
```

Chọn **Global** → modal impact → **Submit for approval**. Cải thiện control hiện có trên baseline → tab **Mitigation** (local); thêm control mới → tab **Target** (P6.2b).

#### 7.13.4. Tích hợp P4 / P5 / P6

| Lớp | Tích hợp |
|-----|----------|
| **P4 Explain** | `ce_enhancement_explain_line()` — local vs global narrative |
| **P6 Simulation** | Local dùng CE planned/current của rủi ro; global sau approve dùng CE current mới |
| **P6.3 Contribution** | Local → ΔR gán cho rủi ro đó; global → propagate rồi tính lại scores |

#### 7.13.5. Test

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p64_enhancement_test.php
```

---

### 7.14. P6.5 — Control Proposal & Promotion Engine

**Mục tiêu:** Theo dõi control ứng viên (từ Target / Recommendation / Implementation Plan) **tách khỏi** thư viện `framework_controls` cho đến khi được phê duyệt và promote.

#### 7.14.1. Lifecycle

```text
draft → under_review → approved → promoted
                    ↘ rejected
```

| Status | Simulation | Promote |
|--------|------------|---------|
| draft / under_review / approved | Có (target + explain) | Chỉ khi `approved` + `validated` |
| rejected / promoted | Không / đã có control | — |

#### 7.14.2. Schema

| Bảng | Vai trò |
|------|---------|
| `control_proposals` | Đề xuất + CE + status |
| `control_proposal_risk_map` | Liên kết proposal ↔ rủi ro (internal id) |
| `control_promotion_log` | Audit promote |
| `framework_controls.source_proposal_id` | Trace nguồn sau promote |

Synthetic `control_id` = `1000000000 + proposal_id` — chỉ dùng trong target simulation / explain (không ghi `risk_control_effectiveness`).

#### 7.14.3. API

| Endpoint | Mô tả |
|----------|-------|
| `GET …/ce/control-proposals` | Danh sách theo rủi ro |
| `POST …/ce/control-proposals/create` | Tạo (draft hoặc submit) |
| `POST …/ce/control-proposals/submit` | Gửi review |
| `POST …/ce/control-proposals/approve` | Phê duyệt (P6.4 RBAC) |
| `POST …/ce/control-proposals/reject` | Từ chối |
| `POST …/ce/control-proposals/promote` | Admin → `framework_controls` |
| `POST …/ce/control-proposals/detect-duplicate` | Gợi ý reuse |

**Quyền:** tạo = `plan_mitigations`; approve = `admin` / `risk_governance` / `accept_mitigation`; promote = `admin`.

**Không retroactive:** promote tạo 1 control mới, **không** auto-gắn rủi ro hiện có.

#### 7.14.4. UI

- Tab **Target**: panel **Control Proposals** + nút **Create Proposal** (cạnh Add Control).
- Modal: title, description, CE L/I, source (manual / recommended).
- Recommendations: cột **Proposal** mở modal pre-fill.
- Explain / contribution breakdown: source **Proposed** + status badge.

#### 7.14.5. Test

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p65_proposals_test.php
```

#### 7.14.6. Upgrade DB

| Từ | Đến | Nội dung |
|----|-----|----------|
| `20260611-001` | `20260612-001` | `control_proposals`, `control_proposal_risk_map`, `control_promotion_log`, `framework_controls.source_proposal_id` |

Hàm upgrade: `upgrade_from_20260611001()` → `ce_upgrade_p65_control_proposal_schema()`.

---

### 7.15. P6.6 — Control Reuse Intelligence Engine

**Mục tiêu:** Phát hiện control/proposal tương tự, gợi ý reuse thay vì tạo trùng, tăng tính nhất quán Explain Mode.

#### 7.15.1. Luồng quyết định

```text
Incoming control → Normalize → Similarity → Score → Decide (reuse | suggest | new)
```

| Score | Quyết định |
|-------|------------|
| ≥ 85 | `reuse` (auto) |
| 60–84 | `suggest` |
| < 60 | `new` |

Trọng số: title 40%, tags 20%, CE 20%, framework 20%.

#### 7.15.2. Schema

| Cột / bảng | Vai trò |
|------------|---------|
| `framework_controls.normalized_title`, `tags`, `framework_mapping` | Index reuse |
| `control_proposals.normalized_title`, `tags` | Index proposal reuse |
| `control_similarity_cache` | Cache score theo `source_hash` |

#### 7.15.3. API

| Endpoint | Mô tả |
|----------|-------|
| `POST /api/control/reuse/check` | Kiểm tra similarity (alias `…/ce/control-reuse/check`) |
| `POST …/ce/control-reuse/log-decision` | Audit REUSE_ACCEPTED / REJECTED / FORCED_NEW |
| `GET …/ce/control-reuse/rank-available` | Xếp hạng control khả dụng cho Target (P6.1b) |

#### 7.15.4. Tích hợp

- **P6.5:** Modal Create Proposal — realtime check khi nhập title/CE; nút Reuse / Create New.
- **P6.1b:** Dropdown Add Target Control — ưu tiên match theo ngữ cảnh rủi ro.
- **P6.3:** Explain payload có `reuse_decisions` khi có metadata reuse.

**Audit:** `REUSE_DECISION_MADE`, `REUSE_ACCEPTED`, `REUSE_REJECTED`, `FORCED_NEW_CONTROL`.

#### 7.15.5. Test

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p66_reuse_test.php
```

#### 7.15.6. Upgrade DB

| Từ | Đến | Nội dung |
|----|-----|----------|
| `20260612-001` | `20260613-001` | `normalized_title`, `tags`, `framework_mapping` trên `framework_controls`; `normalized_title`, `tags` trên `control_proposals`; bảng `control_similarity_cache`; backfill `normalized_title` |

Hàm upgrade: `upgrade_from_20260612001()` → `ce_upgrade_p66_control_reuse_schema()`.

**Phiên bản app hiện tại:** `APP_VERSION` = `20260614-001` (`includes/version.php`).

| `20260613-001` | `20260614-001` | P6.1b lifecycle: `control_proposal_risk_map.activation_*`, `risk_control_effectiveness.source_proposal_id` |

---

### 7.16. P6.1b — Control Lifecycle Pipeline (Proposal → Approved → Active)

**Mục tiêu:** Mở rộng Target Planning thành pipeline đầy đủ:

```text
Simulation → Proposal → Approval → Active (current CE on risk)
```

| Trạng thái | Ý nghĩa | Ảnh hưởng current risk |
|------------|---------|------------------------|
| **PROPOSED** (planned) | Draft / under review | Không |
| **APPROVED** | Sẵn sàng kích hoạt | Không (chỉ preview/simulation) |
| **ACTIVE** | Ghi `risk_control_effectiveness` `status=current` | Có — `persist_risk_scores_from_ce()` |

**Khác P6.5 promote library:** `POST …/control-proposals/promote` chỉ tạo `framework_controls`. **`POST …/control-proposals/activate`** gắn control vào rủi ro + cập nhật current CE.

#### 7.16.1. API

| Endpoint | Mô tả |
|----------|-------|
| `POST …/ce/control-proposals/activate` | Approved → ACTIVE trên rủi ro + recalc current |

#### 7.16.2. Target Preview (cập nhật)

`ce_target_planning_resolve_target_ce()` merge proposals (`ce_proposal_merge_into_planned_controls`). Explain lifecycle: `ce_proposal_lifecycle_explain_context()`.

#### 7.16.3. UI

Panel Control Proposals chia 3 section: **Proposed** | **Approved (Ready)** | **Active on Risk**. Nút **Promote to Active Control** trên hàng approved.

#### 7.16.4. Validation

- Chỉ proposal `approved` + `validated` được activate
- Sau activate: assert `current_risk_new <= current_risk_old` (reject nếu tăng rủi ro)

#### 7.16.5. Target CE strict layering (P7-integrated)

| `control_state` | Target CE | Current CE |
|-----------------|-----------|------------|
| `suggested` (P7) | ❌ ghost only | ❌ |
| `planned` | ✅ | ❌ |
| `proposal` | ❌ workflow | ❌ |
| `approved` | ⚙️ `ce_target_include_pre_approved` | ❌ |
| `active` | ❌ | ✅ |

`ce_target_planning_resolve_target_ce()` chỉ merge `planned` (+ approved nếu config). Preview trả `lifecycle_explain` với `planned_controls_used`, `excluded_controls`, `decision_flags` (`no_change` | `improvement` | `invalid_plan`). CE cap 90%.

**UI order (Target tab):** Current/Planned panel → Proposals → Suggested (P7) → Target Preview → supplementary panels.

#### 7.16.6. Test

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p61b_lifecycle_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p61b_lifecycle_layering_test.php
```

---

### 7.17. P7 — Auto Control Mapping & Realistic CE Suggestion Engine

**Mục tiêu:** Hỗ trợ quyết định (không tự động áp dụng) — gợi ý control phù hợp từ catalog ISO/CIS/INTERNAL, CE thực tế theo loại control, tích hợp simulation P6 và lifecycle P6.1b.

| Thành phần | File |
|------------|------|
| Catalog & matching | `includes/ce_p7_suggestion_catalog.php` |
| Engine | `includes/ce_p7_control_suggestion_engine.php` |
| API | `includes/ce_p7_api.php` |
| UI panel | `includes/ce_p7_suggestions_ui.php` |

#### 7.17.1. Matching

`MATCH_SCORE = asset_match (0–2) + threat_match (0–3) + vulnerability_match (0–3) + CIA_match (0–2)`. Ngưỡng mặc định ≥ 4 (`ce_p7_match_threshold` setting, tùy chọn). Loại trừ control đã có trong current/planned; gộp domain trùng.

#### 7.17.2. CE bands (không gợi ý 100% mặc định)

| Loại | CE_L | CE_I |
|------|------|------|
| Preventive | 40–70% | 0–20% |
| Detective | 20–50% | 0–30% |
| Corrective | 0–30% | 40–80% |

Điều chỉnh theo maturity thấp (`×0.8`), bonus pattern (vd. monitoring +10% L). Tổng hợp: `CE_total = 1 − Π(1 − CE_i)`, clamp ≤ 90%.

#### 7.17.3. API

| Endpoint | Mô tả |
|----------|-------|
| `GET …/ce/control-suggestions` | Payload đầy đủ: `suggested_controls`, `aggregated_projection`, `explain` |
| `POST …/ce/control-suggestions/simulate` | Ghost controls + `simulation` (baseline target vs with ghosts) |

Ghost ID: `2000000000 + crc32(pattern_id)` khi chưa map library.

#### 7.17.4. UI (Target tab)

Panel **Suggested Controls (AI-assisted)** — checkbox bật/tắt ghost, **Add to Plan** (dropdown Target), **Proposal** (prefill modal P6.5), **Compare Impact** (simulate).

Lifecycle gợi ý: `suggested` → user **Add to Plan** / **Proposal** → `planned` / `approved` (P6.5) → **Active** (§7.16).

#### 7.17.5. Test

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p7_suggestions_test.php
```

---

### 7.18. P-Core — Unified CE Computation Wrapper

**File:** `includes/ce_compute_ce.php`

Entry point: `ce_compute_ce($controls, $dimension, $options)` — thin router, không đổi công thức lõi.

| `options.mode` | Router |
|----------------|--------|
| `product` (default) | `ce_compute_aggregate_from_controls()` |
| `overlap` | `ce_intelligence_aggregate_ce()` |
| `union` | `ce_p5_aggregate_ce()` |
| `incremental` | `ce_compute_incremental_axis_detail()` — cần `current_controls` |
| `p7_projection` | P7 product aggregate (hoặc `p7_ctx` + `ce_p7_aggregate_projection`) |

Post-process: clamp ≤ 90%, normalize [0,1], `round(, 4)`. `trace => true` → `{ value, source, controls_used }`.

**Migration:** Phase 1 — wrapper. Phase 2 — P6.1b / P7. Phase 3 — scoring/P5/intelligence. **Phase 3.5:** `ce_policy_finalize()`, simulation→`product`, incremental consistency (±0.01), enriched `trace`.

#### 7.18.1. Policy & trace (Phase 3.5)

| API | Role |
|-----|------|
| `ce_policy_finalize()` | Clamp ≤ `ce_max_fraction` (default 0.9), normalize [0,1], round 4dp |
| `ce_policy_check_incremental_consistency()` | `CE_inc + CE_cur ≈ CE_product(current∪planned)` |
| `context=simulation` | Force `product` mode (P7 ghost alignment) |
| `trace=true` | `{ value, mode, controls_count, contributions, clamp_applied, incremental_consistency }` |

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_compute_ce_test.php
```

#### 7.18.2. Product marginal decomposition (`ce_compute_ce_incremental_detail`)

| API | Role |
|-----|------|
| `ce_product_marginal_decompose()` | O(n) marginal contributions; Σ `normalized_contribution` = `ce_total` |
| `ce_compute_ce_incremental_detail()` | Merges current+planned → product CE via `ce_compute_ce()`; per-control `details[]` |
| `incremental` (legacy) | Complementary stack on current: `1 − (1−CE_target)/(1−CE_current)`; signed when degradation |

Anti-patterns removed: loop `ce_after − ce_before`, complementary-only deltas without product alignment, order-dependent accumulation.

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_compute_ce_incremental_detail_test.php
```

#### 7.18.3. P6.2c — Control optimization (incremental + cost)

| API | Role |
|-----|------|
| `ce_optimize_controls_incremental()` | Budget / target / ranking modes; ΔCE via product model |
| `ce_opt_engine_marginal_gain()` | Per-candidate marginal gain (raw CE for decisions) |
| `ce_optimize_controls_for_risk()` | Load current controls from risk + optimize |
| `ce_p7_rank_suggestions_by_marginal_ce()` | P7 suggestion ranking hook |

Modes: **budget** (max ΔCE under cost), **target** (min cost for `target_ce`, exact subset n≤50), **ranking** (ΔCE/cost).

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimization_engine_test.php
```

API: `POST /api/ce_optimize_controls.php` or `POST /api/optimize_controls.php` with `"engine":"incremental"`.

#### 7.18.4. P6.2d — Multi-risk portfolio optimization

| API | Role |
|-----|------|
| `ce_optimize_portfolio_controls()` | Global budget allocation across risks |
| `ce_portfolio_flatten_pairs()` | Risk×control pairs with weighted ΔCE |
| `ce_portfolio_apply_selection()` | Global control apply (cost once, CE on all affected risks) |
| `ce_optimize_portfolio_for_risks()` | Load risks from DB + optimize |

Allocation modes: `global_greedy` (default), `risk_balanced`, `priority_first`, `beam`.

Portfolio score: `Σ (ΔCE × risk_weight × asset_weight)`; sort by `weighted_delta/cost`.

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_portfolio_optimization_engine_test.php
```

API: `POST /api/ce_optimize_portfolio.php`

#### 7.18.5. P6.2d-A — API wiring + UI hook

| Component | Path |
|-----------|------|
| Validation layer | `ce_portfolio_api_validate_request()` in `ce_portfolio_optimization_api.php` |
| API | `POST /api/ce_optimize_portfolio.php` |
| UI panel | `display_ce_portfolio_optimization_panel()` on Risk Analytics dashboard |
| JS | `js/simplerisk/pages/ce_portfolio_optimization.js` |

Payload: `budget`, `allocation_mode`, `risk_ids` (DB load) or inline `risks[]`, `constraints`, `explain`. Optional `include_target_planning_hook` for P6.1b (read-only).

#### 7.18.6. Phase 3 — ΔR Control Optimization Engine

> **Tài liệu đầy đủ:** [CE_CONTROL_OPTIMIZER.md](./CE_CONTROL_OPTIMIZER.md)

Engine mới tại `modules/ce_optimizer/` — tối ưu theo **risk score reduction (ΔR)** qua `ce_recompute_from_controls`, không thay thế P6.2c/d ngay lập tức.

| Phase | Module | Capability |
|-------|--------|------------|
| 3 | `ce_optimizer_core.php`, `ce_optimizer_solver.php` | Impact table, greedy/exact optimize, simulate |
| 3.1 | `ce_optimizer_interaction.php`, `ce_optimizer_constraints.php` | Overlap/synergy, deps/exclusions, QKP |
| 3.2 | `ce_optimizer_explain.php`, `ce_optimizer_ui.php` | Explainable UI trên Mitigation tab |
| 3.3 | `ce_optimizer_frontier.php`, `ce_optimizer_decision_log.php`, `ce_optimizer_global.php` | Pareto frontier, audit log, cross-risk global |

**API (alias `/api/optimizer/*`, `/api/management/risk/optimizer/*`):**

| Method | Endpoint | Mô tả |
|--------|----------|-------|
| GET | `/impact` | Per-control ΔR, ROI, interactions |
| POST | `/optimize` | Single-risk portfolio optimize |
| POST | `/simulate` | What-if add/remove controls |
| GET | `/frontier` | Pareto trade-offs (cost vs ΔR) |
| POST | `/frontier/apply` | Apply frontier option + log |
| GET/POST | `/decision-log` | Audit trail |
| POST | `/global` | Cross-risk budget allocation (ΔR-based) |

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_engine_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_interaction_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_explain_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_ui_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimizer_phase33_test.php
```

**UI:** `display_ce_optimizer_panel()` trong tab Mitigation (view mode); `js/simplerisk/pages/ce_optimizer.js`.

**Nguyên tắc:** UI không recompute risk — engine là single source of truth.

#### 7.19. P6.3 — Auto promotion engine (P7 → P6 → Current)

| Component | Path |
|-----------|------|
| Engine | `ce_promote_controls()` in `ce_control_promotion_engine.php` |
| API | `POST /api/ce_promote_controls.php` |
| Audit | `control_promotion_log` (+ P6.3 lifecycle columns) |

**Principles:** state transitions only; CE validated and carried forward (`meta.ce_recomputed: false`); never calls `ce_compute_ce()`.

Actions: `approve` (P7→P6 planned), `activate` (P6→current via `ce_proposal_activate_on_risk`), `reject`, `batch_promote` (risk_id ASC, control_id ASC).

Sources: `p7_suggestions`, `p6_2d_portfolio`, `manual`. ISO control refs (e.g. `A.8.16`) preserved via `ce_promotion_preserve_control_id()`.

UI hooks: P7 **Promote to Plan**, portfolio **Create Proposal → P6**, proposal tab **Activate Control** (P6.1b).

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_control_promotion_engine_test.php
```

#### 7.20. P6.3.2C — Event-driven CE pipeline

| Component | Path |
|-----------|------|
| Event bus | `ce_emit_event()` in `ce_event_dispatcher.php` |
| Handlers | `ce_event_handlers.php` |
| Incremental CE | `ce_apply_control_delta_event()` in `ce_incremental_state_update.php` |
| State cache | `risk_ce_state_cache` via `ce_event_state_cache.php` |
| Worker | `scripts/ce_event_worker.php` |

Modes (`ce_event_pipeline_mode` setting): `shadow` (default) | `hybrid` | `full`.

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_event_pipeline_test.php
```

---

## 8. So sánh hai nhánh Target chính

| Tiêu chí | Layered (A) | P5 Union (B) |
|----------|-------------|--------------|
| Base tính L/I liên tục | `L_current` (đã giảm) | `L₀` (inherent) |
| Input controls | current + Δ planned (target-only) | merge(current, target-only) — P6.2b: `intersection = ∅` |
| CE target metadata | `CE_current` + `CE_incremental` + `CE_total` | `ce_likelihood`, `ce_impact` |
| Phù hợp khi | Lifecycle 3D matrix | P5 / ISO control refs |

---

## 9. Ví dụ đầy đủ (nhánh Layered)

**Đầu vào:**

- L₀ = 4, I₀ = 5
- Current: C1 (CE_L=30%), C2 (CE_L=30%)
- Target thêm: C3 (CE_L=20%) — control mới

**Inherent:**

```
Score = 4 × 5 = 20
```

**Current:**

```
CE_current_L = 1 − (0.7 × 0.7) = 0.51
L_cont = 4 × 0.49 = 1.96 → L = 2
I_cont = 5 × 0.49 = 2.45 → I = 2
Score = 4
```

**Target:**

```
CE_incremental_L = 0.20          (control mới → full CE)
CE_target_L = 1 − (1−0.51)(1−0.20) = 0.608
L_target_cont = 1.96 × (1−0.20) = 1.568 → L = 2
Score = 4 (có thể giảm thêm nếu snap L xuống 1 hoặc I giảm)
```

> Snap có thể làm score rời rạc không giảm tuyến tính — đây là hành vi có chủ đích của ma trận 3D.

---

## 10. Metadata trả về (`get_risk_scores()`)

```json
{
  "inherent": { "L": 4, "I": 5, "score": 20 },
  "current":  { "L": 2, "I": 2, "score": 4,  "CE_L": 0.51, "CE_I": 0.51 },
  "target":   { "L": 2, "I": 2, "score": 4,
                "CE_current_L": 0.51, "CE_incremental_L": 0.20,
                "CE_total_L": 0.608 },
  "audit": {
    "CE_current_L": 0.51,
    "CE_incremental_L": 0.20,
    "CE_target_L": 0.608
  },
  "validation": { "valid": true, "improved": true, "enforced": false },
  "explain_narrative": { "narrative": "...", "decision_summary": "..." },
  "decision_intelligence": { "presets": {}, "sensitivity": [], "control_ranking": [], "scenarios": [], "recommendation_options": [] },
  "ai_explain": { "sections": {}, "narrative": "..." },
  "policy": { "degradation_allowed": false, "current_controls_locked": false },
  "delta": { "current_score": 4, "target_score": 4, "current_vs_inherent": -16 },
  "appetite": { "within_appetite": true, "gap": -4, "threshold": 8 },
  "recommendation": { "suggested_CE_L": 0.7, "estimated_risk": 6 },
  "risk_trace": { "model": "layered_3d_lifecycle", "formula": { ... } }
}
```

**Giải thích UI (Mitigation / Treatment Risk Flow Card):**

| Thành phần | Hàm / file |
|------------|------------|
| Risk Flow Card layout | `ce_mitigation_render_risk_flow_card()` — header + **Explain full width** (`col-12`); không còn cột L/I riêng hay CE aggregate trong card |
| Công thức chi tiết | `ce_build_risk_calculation_explain()` — `ce_target_policy.php` |
| Explain panel | `ce_render_risk_explain_panel()` inline trong card — narrative P5 + attribution + breakdown |
| Narrative P5 | `ce_risk_build_explain_narrative()` — `ce_risk_explain.php` |
| Simulation panel P6 | `ce_render_whatif_panel()` — sliders, presets, intelligence (below card) |
| AI Explain toggle | `ce_render_p6_simulation_intel_body()` + `ai_explain` sections |

---

## 11. Vòng đời controls (lifecycle)

| Loại | `status` DB | Tab chỉnh sửa | Tham gia tính |
|------|-------------|---------------|---------------|
| Current controls | `current` | Mitigation | Current Risk |
| Target controls | `planned` | Target Risk | Target Risk |

Sau khi **approve review cycle**, current controls có thể bị **khóa** (snapshot). Planned vẫn chỉnh sửa được trên Target tab.

Chi tiết: [CONTROL_LIFECYCLE_AND_LAYERED_RISK.md](./CONTROL_LIFECYCLE_AND_LAYERED_RISK.md)

---

## 12. Persist & tái tính

Sau khi thay đổi CE, hệ thống gọi:

```php
persist_risk_scores_from_ce($display_risk_id);
```

Ghi vào `risk_scoring`: `current_risk`, `target_risk`, `current_likelihood/impact`, `target_likelihood/impact`.

Tái tính hàng loạt:

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/recalc_risk_scores_from_ce.php
```

### 12.1. Nâng cấp database (Docker + `.env`)

Trước khi dùng P6.4–P6.6, **phiên bản DB** (`settings.db_version`) phải khớp **phiên bản app** (`APP_VERSION` trong `includes/version.php`).

#### Thông tin kết nối (từ `.env` gốc dự án)

| Biến | Ví dụ | Ghi chú |
|------|-------|---------|
| `MYSQL_DATABASE` | `mbriskdata` | Tên database |
| `MYSQL_USER` | `mbriskuser` | User ứng dụng |
| `MYSQL_PASSWORD` | *(trong `.env`)* | Mật khẩu user |
| `MYSQL_PORT` | `3306` | Port host → container `mbrisk-db` |

Trong Docker Compose, `mbrisk-web` kết nối qua host `mbrisk-db` (không cần chỉnh `config.php` khi chạy stack chuẩn).

#### Chuỗi phiên bản P6 (tham chiếu)

| Phiên bản DB | Module |
|--------------|--------|
| `20260610-001` | P6.4 control enhancement |
| `20260611-001` | P6.4 schema bổ sung |
| `20260612-001` | P6.5 control proposals |
| `20260613-001` | P6.6 control reuse engine |
| `20260614-001` | P6.1b control lifecycle (activate on risk) |
| `20260743-001` | Control Lifecycle Implementation Pack (definition vs application) |
| `20260744-001` | O(1) CE product aggregation (`product_l`, `product_i`, `control_count`) — see [CE_INCREMENTAL_PRODUCT_ENGINE.md](./CE_INCREMENTAL_PRODUCT_ENGINE.md) |

#### Cách 1 — CLI (khuyến nghị)

```bash
# Từ thư mục gốc repo (nơi có docker-compose.yml + .env)
docker exec mbrisk-web php /var/www/simplerisk/scripts/run_db_upgrade_cli.php
```

Script tự gọi `upgrade_database()` lặp cho đến khi `db_version` = `APP_VERSION`.

#### Cách 2 — Kiểm tra / chạy thủ công

```bash
# Kiểm tra phiên bản DB (thay mật khẩu bằng giá trị MYSQL_PASSWORD trong .env)
docker exec mbrisk-db mariadb -u mbriskuser -p'<MYSQL_PASSWORD>' mbriskdata \
  -e "SELECT name, value FROM settings WHERE name='db_version';"

# Chạy upgrade đầy đủ (khi app > db)
docker exec mbrisk-web php -r "
require '/var/www/simplerisk/includes/functions.php';
require '/var/www/simplerisk/includes/upgrade.php';
upgrade_database();
"
```

#### Cách 3 — UI

Đăng nhập user có quyền `system_admin` → **`/admin/upgrade.php`**.

#### Xác minh sau upgrade P6.6

```bash
docker exec mbrisk-db mariadb -u mbriskuser -p'<MYSQL_PASSWORD>' mbriskdata -e "
  SELECT value FROM settings WHERE name='db_version';
  SHOW COLUMNS FROM framework_controls LIKE 'normalized_title';
  SHOW TABLES LIKE 'control_similarity_cache';
"

docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p66_reuse_test.php
```

Kết quả mong đợi: `db_version` = `20260613-001`, cột `normalized_title` tồn tại, test P6.6 pass.

---

## 13. Bảng ánh xạ hàm ↔ giai đoạn

| Giai đoạn | Hàm build leg | Gộp CE |
|-----------|---------------|--------|
| Inherent | `ce_build_leg(L₀, I₀, 0, 0, false)` | — |
| Current | `ce_build_leg(L₀, I₀, CE_cur_L, CE_cur_I, true)` | `ce_compute_aggregate_from_controls()` |
| Target (layered) | `ce_build_target_leg_layered_on_current()` | `ce_compute_incremental_axis_detail()` |
| Target (union) | `ce_p5_build_target_leg_union()` | `ce_p5_aggregate_ce()` |
| P4 integrity | `ce_risk_enforce_target_integrity()` | `ce_risk_validate_target_integrity()` |
| P5 explain | `ce_risk_build_explain_narrative()` | — |
| P6 simulation | `ce_risk_build_decision_intelligence()` | sensitivity, ranking, scenarios |
| P6 AI explain | `ce_risk_build_ai_explain_sections()` | 6 structured sections |
| P6.3 contributions | `ce_simulate_with_contributions()` | Sequential + marginal ΔR |
| P6.2b dedup | `ce_p5_filter_target_only_rows()` | Loại overlap current/target |
| P6.5 proposals | `ce_proposal_apply_to_scoring_layers()` | Synthetic ID target-only |
| P6.6 reuse | `ce_reuse_check()`, `ce_reuse_score()` | Similarity + reuse decision |
| P7 suggestions | `ce_p7_suggest_for_risk()`, `ce_p7_simulate_ghost_impact()` | Weighted mapping + CE bands + ghost simulate |
| P-Core CE | `ce_compute_ce()` | Unified router + clamp/normalize |
| Hybrid resolve | `ce_hybrid_resolve_controls_for_scoring()` | target-only planned từ DB |
| Snap + score | `ce_finalize_leg_from_continuous()` | `ce_score_from_discrete()` |

---

## 14. Test liên quan

| File test | Nội dung |
|-----------|----------|
| **`tests/ce_risk_stateful_consistency_test.php`** | **TEST 01–12: stateful consistency, control inheritance, global invariants** |
| **`tests/ce_risk_stateful_db_integration_test.php`** | **Integration DB thật (mbriskdata): risk #2903/#2904, TEST04/06** |
| **`tests/ce_risk_p4_p5_integrity_test.php`** | **P4 floor/clamp, non-degradation merge, locked controls, P5 narrative** |
| **`tests/ce_risk_p6_simulation_test.php`** | **P6 sensitivity, ranking, scenarios, recommendations, AI explain** |
| `tests/ce_risk_lifecycle_test.php` | Layered lifecycle, no planned → target = current |
| `tests/ce_target_accumulation_test.php` | Tích lũy CE target, degradation, multi-control |
| `tests/ce_risk_calculation_flow_test.php` | Công thức flow + stacking |
| `tests/ce_p5_risk_intelligence_test.php` | P5 union merge, dedupe `cid_` (U4) |
| `tests/ce_control_separation_test.php` | Tách current vs planned trong DB |
| **`tests/ce_risk_p61b_target_planning_test.php`** | **P6.1b preview, compare, validate, explain, confidence** |
| **`tests/ce_risk_p61b_lifecycle_test.php`** | **P6.1b lifecycle buckets, activate API surface** |
| **`tests/ce_risk_p61b_lifecycle_layering_test.php`** | **P6.1b control_state, strict target CE, lifecycle_explain** |
| **`tests/ce_risk_p62_target_planning_controls_test.php`** | **P6.2 unified panel, lifecycle guardrails** |
| **`tests/ce_risk_p62b_target_dedup_test.php`** | **P6.2b dedup, selector guard, merge filter** |
| **`tests/ce_risk_p63_contributions_test.php`** | **P6.3 contribution engine, messaging, validation** |
| **`tests/ce_risk_p64_enhancement_test.php`** | **P6.4 local/global scope, explain lines, schema** |
| **`tests/ce_risk_p65_proposals_test.php`** | **P6.5 validation, synthetic IDs, enrich contributions** |
| **`tests/ce_risk_p66_reuse_test.php`** | **P6.6 normalize, score, decide, duplicate wrapper** |
| **`tests/ce_risk_p7_suggestions_test.php`** | **P7 matching, CE bands, aggregate, ghost rows, determinism** |
| **`tests/ce_pipeline_hardening_test.php`** | **Phase 4 Hardening: governance lock, golden snapshot, AI explain fields** |
| **`tests/ce_pipeline_phase4_test.php`** | **Unified pipeline contracts (stages, DE ignored, legacy throws)** |
| **`tests/ce_compute_ce_test.php`** | **P-Core wrapper modes, clamp, trace, validation** |

Chạy bộ test đầy đủ:

```bash
# Unit stateful (TEST 01–12)
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_stateful_consistency_test.php

# Integration DB (mbriskdata)
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_stateful_db_integration_test.php

# P4/P5 integrity
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p4_p5_integrity_test.php

# P6 simulation
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p6_simulation_test.php

# P6.1b target planning preview
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p61b_target_planning_test.php

# P6.1b control lifecycle (proposal → active)
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p61b_lifecycle_test.php

# P6.2 unified target control panel
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p62_target_planning_controls_test.php

# P6.2b target deduplication
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p62b_target_dedup_test.php

# P6.3 control contribution engine
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p63_contributions_test.php

# P6.4 control enhancement
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p64_enhancement_test.php

# P6.5 control proposals
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p65_proposals_test.php

# P6.6 control reuse intelligence
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p66_reuse_test.php

# P7 control mapping suggestions
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_risk_p7_suggestions_test.php

# P-Core unified CE wrapper
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_compute_ce_test.php

# Phase 4 Hardening (governance + golden snapshot — must pass in CI)
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_pipeline_hardening_test.php
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_pipeline_phase4_test.php

# P5 union + dedupe
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_p5_risk_intelligence_test.php

# Tái tính scores sau thay đổi policy
docker exec mbrisk-web php /var/www/simplerisk/scripts/recalc_risk_scores_from_ce.php
```

### Bug đã sửa (2026-06)

#### 1. Double-count control trong P5 union

**Triệu chứng (risk #2903):** ΔCE = 0 nhưng `target_risk = 1` trong khi `current_risk = 9`; `CE_target = 75%` thay vì `50%`.

**Nguyên nhân:** `ce_p5_control_row_key()` dùng `id_269` và `id_0` cho **cùng** `control_id=39`.

**Sửa:** Ưu tiên `cid_{control_id}` — `includes/ce_risk_controls_engine.php`.

#### 2. Planned CE yếu hơn ghi đè current (union merge)

**Triệu chứng:** Planned 30% < current 50% → `target_risk = 16` > `current_risk = 9` (hoặc ngược lại score sai); P4 phải floor.

**Sửa:** `ce_p5_merge_target_controls()` áp non-degradation **tại merge** (không chỉ khi `lock_current_ce`).

> **Lưu ý P6.2b (2026-06):** Cùng `control_id` trong current và target **không còn merge CE** — target row bị lọc (`ce_p5_filter_target_only_rows()`). Cải thiện CE control hiện có chỉ qua tab Mitigation.

#### 3. Target-only planned không có trong hybrid resolver

**Triệu chứng:** Control 37 (`status=planned`) có trong DB nhưng không trong `mitigation_to_controls` → `planned_missing_from_hybrid: [37]`.

**Sửa:** `ce_hybrid_resolve_controls_for_scoring()` bổ sung planned/current từ DB ngoài mitigation — `includes/ce_hybrid_scoring.php`.

#### Ví dụ risk #2903 sau sửa

| Metric | Giá trị |
|--------|---------|
| Current | 9 (control 39 @ 50%) |
| Target | 4 (current 39 + planned 37 @ 10% → CE aggregate 55%) |
| Source | `p5_union_aggregate` |

---

## 15. Tài liệu liên quan

- [HYBRID_LI_IMPORT.md](./HYBRID_LI_IMPORT.md) — Import L/I without CE, conversion to CE_BASED
- [CE_RISK_CALCULATION_FLOW.md](./CE_RISK_CALCULATION_FLOW.md) — spec kỹ thuật (EN)
- [CE_AGGREGATION.md](./CE_AGGREGATION.md) — mô hình gộp CE
- [CE_DESIGN_OPERATING.md](./CE_DESIGN_OPERATING.md) — DE vs CE
- [CONTROL_LIFECYCLE_AND_LAYERED_RISK.md](./CONTROL_LIFECYCLE_AND_LAYERED_RISK.md) — UI + lifecycle
- [ADVANCED_RISK_INTELLIGENCE.md](./ADVANCED_RISK_INTELLIGENCE.md) — P3/P5 intelligence

---

## 16. Changelog

| Ngày | Phiên bản | Nội dung |
|------|-----------|----------|
| 2026-06-10 | P4 | Target integrity enforcement, non-degradation floor |
| 2026-06-10 | P5 | Explain narrative, ignored controls, appetite gap |
| 2026-06-10 | P5 fix | Union dedupe `cid_`, merge non-degradation, hybrid target-only |
| 2026-06-10 | P6 | Simulation panel, sensitivity, ranking, scenarios, AI explain, API |
| 2026-06-11 | P6.1b | Target Planning Mode: live preview, validate gate, explain, P6 bridge |
| 2026-06-11 | P6.2 | Unified Target tab control panel; lifecycle `block_invalid_target_changes` |
| 2026-06-11 | P6.3 | Control Contribution Engine; Δ risk columns trong bảng planning; explain integration |
| 2026-06-11 | P6.2b | Target dedup guard; selector filter; API `duplicate_control`; merge intersection = ∅ |
| 2026-06-11 | UX | Target Preview 3 cột; Plan insight tách breakdown; heatmap L/I + Risk Score |
| 2026-06-11 | P6.4 | Local/global CE enhancement; upgrade requests; approval workflow |
| 2026-06-12 | P6.5 | Control proposals; promotion to library; target simulation isolation |
| 2026-06-13 | P6.6 | Control reuse engine; similarity cache; proposal/target reuse UI |
| 2026-06-13 | Docs | §12.1 hướng dẫn upgrade DB Docker + `.env`; §7.14.6 / §7.15.6 migration notes |
| 2026-06-14 | P6.1b | Control lifecycle pipeline; activate on risk; grouped UI; preview merge proposals |
| 2026-06-14 | P7 | Auto control mapping; realistic CE suggestion engine; ghost simulation; Target tab UI |
| 2026-06-11 | P-Core | `ce_compute_ce()` unified CE wrapper; Phases 1–3.5 (policy finalize, simulation alignment) |
| 2026-06-11 | P6.2c | Incremental CE optimizer (`ce_optimization_engine.php`); budget/target/ranking |
| 2026-06-24 | Import | Hybrid LI import mode: stored L/I, no CE rows; `risk_try_build_stored_li_scores` + strategy routing; see [HYBRID_LI_IMPORT.md](./HYBRID_LI_IMPORT.md) |
| 2026-06-11 | P6.2d | Portfolio optimizer (`ce_portfolio_optimization_engine.php`); multi-risk budget |
| 2026-07-07 | UX | Risk Flow Card: bỏ cột Current risk (L/I) và Current control effectiveness; Explain Risk Calculation full width — xem [RISK_VIEW_MITIGATION_TAB.md](./RISK_VIEW_MITIGATION_TAB.md) §4.2 |
| 2026-07-07 | V2 | `POST /api/risk/simulate_v2` (read-only); Scenario / Sensitivity / Optimizer UI trên Mitigation tab — xem [V2_SIMULATION_API_AND_ANALYSIS_UI.md](./V2_SIMULATION_API_AND_ANALYSIS_UI.md) |
| 2026-07-13 | Phase 3 | ΔR Control Optimization Engine (`modules/ce_optimizer/`); greedy/exact/QKP solvers — xem [CE_CONTROL_OPTIMIZER.md](./CE_CONTROL_OPTIMIZER.md) |
| 2026-07-13 | Phase 3.1 | Interaction model (overlap/synergy), constraints, `control_interactions` cache |
| 2026-07-13 | Phase 3.2 | Explainable UI: impact columns, sandbox simulate, optimization panel |
| 2026-07-13 | Phase 3.3 | Pareto frontier, `ce_optimizer_decision_log`, cross-risk global optimizer |

---

*Tài liệu phản ánh implementation tại `get_risk_scores()` và các module P4–P7 + Phase 3 optimizer. Cập nhật lần cuối: 2026-07-13.*
