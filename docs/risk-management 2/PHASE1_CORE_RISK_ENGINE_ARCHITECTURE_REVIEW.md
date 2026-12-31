# Phase 1 — Core Risk Engine: Đánh giá kiến trúc

**Phạm vi:** Risk Management — Phase 1 (Core Risk Engine)  
**Ngày:** 2026-06-28  
**Mã nguồn chính:** `code-mbrisk/includes/ce_risk_scoring.php` → `get_risk_scores()`  
**Liên quan:** [CE_UNIFIED_QUALITATIVE.md](./CE_UNIFIED_QUALITATIVE.md) · `code-mbrisk/docs/risk-management/CE_RISK_CALCULATION_FLOW.md` · `code-mbrisk/docs/risk-management/CONTROL_LIFECYCLE_AND_LAYERED_RISK.md`

---

## 1. Bối cảnh & mô hình mong đợi

Hệ thống triển khai mô hình rủi ro 3 trạng thái:

| Ký hiệu (spec) | Trong codebase | Ý nghĩa |
|----------------|----------------|---------|
| **DE** | `inherent` | Rủi ro vốn có — trước kiểm soát |
| **CE** | `current` | Rủi ro hiện tại — sau kiểm soát đang vận hành |
| **TE** | `target` | Rủi ro mục tiêu — sau kiểm soát kế hoạch |

**Luồng kiến trúc đúng (Phase 1):**

```text
Control (định nghĩa)
  → Control Effect (instance áp dụng trên risk)
    → sửa đổi Risk State (CE hoặc TE)
```

**Không được:**

```text
Control → trực tiếp sửa điểm risk
```

### Nguyên tắc thiết kế Phase 1

1. Controls **không** trực tiếp sửa giá trị risk
2. Control Effects tách khỏi định nghĩa Control
3. CE và TE tính **độc lập**
4. CURRENT controls ≠ TARGET controls
5. Một control có thể có nhiều effect: một cho CURRENT, một cho TARGET
6. Tính toán risk **xác định** (deterministic) — không AI trong Phase 1

---

## 2. Ánh xạ codebase

### 2.1. Thực thể dữ liệu

| Khái niệm | Bảng / module | Ghi chú |
|-----------|---------------|---------|
| Risk (3 chân điểm) | `risk_scoring` | `CLASSIC_*` = inherent; `current_*` = CE; `target_*` = TE |
| Control (định nghĩa) | `framework_controls` | Catalog SimpleRisk; có `de_l/de_i`, maturity |
| Liên kết control hiện tại | `mitigation_to_controls` | Chỉ cho AS-IS (Mitigation tab) |
| Control Effect | `risk_control_effectiveness` | `status ENUM('current','planned')`; UNIQUE `(risk_id, control_id, status)` |
| P5 (song song) | `ce_risk_controls` | `phase ENUM('current','target')` — không thuộc Phase 1 lõi |

### 2.2. Pipeline tính toán

```text
risks ──► risk_scoring (CLASSIC L/I = inherent)
              │
mitigation_to_controls ──► framework_controls (DE catalog)
              │
              └──► risk_control_effectiveness
                     ├─ status=current  → Current Risk (CE)
                     └─ status=planned   → Target Risk (TE)

Per control: Eff = f(DE_design, CE_operating)
Aggregate:   Total_Eff = 1 − Π(1 − Eff_i)
Adjust:      L = L₀ × (1 − Total_Eff_L)  → snap 1–5 → score = L × I
```

**Orchestrator:** `ce_get_risk_scores_compute()` trong `ce_risk_scoring.php`.

---

## 3. 🔴 Vấn đề nghiêm trọng (Critical)

### C-01 — Xung đột thuật ngữ DE

**Vấn đề:** Trong spec Phase 1, **DE = Inherent Risk**. Trong codebase, **DE = Design Effectiveness** trên `framework_controls.de_l/de_i`. Comment đầu file `ce_risk_scoring.php` còn ghi inherent lấy từ `DE_L/DE_I` — sai thực tế (inherent lấy từ `CLASSIC_likelihood/CLASSIC_impact`). Module import (`RiskModelEngine`) dùng DE = *Direct Exposure* — nghĩa thứ ba.

**Tại sao sai:** Đọc nhầm DE → sửa nhầm layer, audit sai layer.

**Tác động:** Rủi ro thiết kế liên tục; tài liệu và code không đồng nhất.

---

### C-02 — Control Effect không phải abstraction sạch

**Vấn đề:** Effect bị tách trên nhiều bảng:

- **Membership AS-IS:** `mitigation_to_controls`
- **Giá trị effect:** `risk_control_effectiveness` (`status=current`)
- **TO-BE:** chỉ `risk_control_effectiveness` (`status=planned`)

```text
CURRENT:  mitigation_to_controls + risk_control_effectiveness (status=current)
PLANNED:  risk_control_effectiveness (status=planned) only
```

**Tại sao sai:** Một “control effect instance” không gói gọn trong một thực thể; hai bảng có thể lệch (CE row không có link mitigation, hoặc ngược lại).

**Tác động:** Orphan data, scoring từ dữ liệu suy luận thay vì input rõ ràng.

---

### C-03 — TE vẫn có thể phụ thuộc CE (vi phạm tính độc lập)

**Vấn đề:** Ba chế độ target: `independent` | `incremental` | `union`. Mặc định hiện tại là `independent` (đúng Phase 1), nhưng `incremental` tính TE từ **continuous current leg**, không từ inherent thuần:

```text
L_target = f(L_current_continuous, CE_incremental_planned)
```

Hàm: `ce_build_target_leg_layered_on_current()`.

**Tại sao sai:** Cùng bộ planned effects có thể cho TE khác nhau tùy CE hiện tại và mode.

**Tác động:** So sánh risk giữa kỳ/đơn vị không nhất quán; vi phạm nguyên tắc TE = f(DE, target effects only).

---

### C-04 — Hybrid scoring tạo effect ảo không do người dùng nhập

**Vấn đề:** `ce_hybrid_resolve_controls_for_scoring()`:

- Điền CE từ catalog maturity khi thiếu row DB
- Tự tạo planned row bằng cách **copy CE current** (`ce_source = 'inferred'`, `virtual = 1`)

**Tại sao sai:** Phase 1 yêu cầu effect tường minh; TE có thể ≈ CE mà không có planned row thật.

**Tác động:** Điểm thay đổi âm thầm; audit không truy vết được input.

---

### C-5 — Legacy SQL: control trực tiếp sửa risk (bypass engine)

**Vấn đề:** Nhiều query trong `includes/functions.php` vẫn tính `residual_risk`:

```sql
calculated_risk - (calculated_risk * mitigation_percent / 100)
```

dùng `fc.mitigation_percent`, `validation_mitigation_percent` — **không qua** `risk_control_effectiveness`.

**Tại sao sai:** Anti-pattern cốt lõi: Control → trực tiếp sửa điểm.

**Tác động:** Báo cáo/list view khác `get_risk_scores()` — dual scoring path.

---

### C-06 — Inherent (DE) không bất biến

**Vấn đề:** `CLASSIC_likelihood` / `CLASSIC_impact` có thể sửa qua `update_risk_scoring()` và form edit risk. Không có khóa inherent khi đã gắn control.

**Tại sao sai:** Baseline DE phải immutable (hoặc chỉ đổi qua reassessment có version).

**Tác động:** Giảm risk bằng re-baseline thay vì control — audit mơ hồ.

---

### C-07 — Manual override phá tính xác định

**Vấn đề:** `manual_override_current` / `manual_override_target` thay thế leg tính toán bằng L/I lưu sẵn (`ce_scores_apply_manual_*_override`).

**Tại sao sai:** Phase 1 = deterministic từ effects; override không có công thức từ control.

**Tác động:** CE/TE lệch dữ liệu control mà không giải thích được.

---

## 4. 🟡 Điểm yếu thiết kế (Design Weaknesses)

| ID | Vấn đề | Khuyến nghị |
|----|--------|-------------|
| W-01 | Hai store effect: `risk_control_effectiveness` + `ce_risk_controls` (P5) | Phase 1 chỉ dùng `risk_control_effectiveness`; tắt P5 merge trong core path |
| W-02 | DE (design) gắn trên `framework_controls`, resolve lúc scoring | Chuyển DE sang effect row hoặc snapshot khi link control |
| W-03 | `current_risk`/`target_risk` persist + event cache | Coi là materialized cache; bắt buộc recompute sau mọi effect write |
| W-04 | Nhiều aggregation mode (`product`, `overlap`, `union`, `incremental`) trong `ce_compute_ce()` | Phase 1: một mode `1 − Π(1 − Eff_i)` cho mọi trục |
| W-05 | Route `LI_BASED` (`risk_version_scoring.php`) bỏ qua CE engine | Ghi rõ ngoài phạm vi Phase 1 CE; hoặc chặn khi có CE rows |
| W-06 | Không có sub-control / partial implementation | Hoãn Phase 2; không mô phỏng bằng virtual row |
| W-07 | Test separation yếu (`ce_control_separation_test.php` chỉ resolver CSV) | Thêm integration test: save planned → current không đổi → TE đúng |

---

## 5. 🟢 Đã triển khai đúng

1. **Chuỗi công thức lõi** (khi `independent` + row tường minh): Inherent `L₀×I₀` → aggregate Eff → điều chỉnh L/I → snap → score. Không trừ trực tiếp từ control trong CE path.

2. **`UNIQUE (risk_id, control_id, status)`** — một control, hai effect (current + planned).

3. **Tách `status` current/planned** + lifecycle guards (`ce_control_lifecycle.php`):
   - Target tab không ghi `status=current` (403)
   - Mitigation tab không ghi `status=planned` (403)

4. **`ce_build_target_leg_independent()`** — TE từ inherent + planned CE aggregate only (phù hợp Phase 1).

5. **Aggregation bổ sung:** `CE = 1 − Π(1 − Eff_i)` (`ce_aggregation.php`, `ce_compute_ce.php`).

6. **Đã bỏ** `mitigation_percent` trên `mitigations` (migration 003).

7. **Không có AI trong calculation path** — AI chỉ enrich/explain sau compute.

---

## 6. Anti-patterns — Bảng kiểm tra

| Anti-pattern | Trạng thái | Hành động Phase 1 |
|--------------|------------|-------------------|
| Control sửa CE/TE trực tiếp | CE path: **không**; legacy SQL: **có** | Thay residual SQL bằng `get_risk_scores()` / `ce_residual_risk_select_sql()` |
| Cùng instance current+target không tách | DB: **OK** (2 row/status); hybrid: **copy CE** | Tắt hybrid inference; bắt buộc planned row |
| CE ghi đè thay vì tính | Bug lịch sử Target tab; đã guard | Test integration + single write API |
| TE phụ thuộc CE thay vì DE | `incremental`/`union`: **có**; default `independent`: **không** | Khóa mode `independent` cho Phase 1 |
| Thiếu abstraction Control Effect | Một phần (`risk_control_effectiveness`) | Gộp membership + effect; bỏ split `mitigation_to_controls` |

---

## 7. 🧩 Đề xuất refactor (tối thiểu Phase 1)

### 7.1. Mô hình dữ liệu (mục tiêu)

```text
framework_controls          -- định nghĩa thuần (không field scoring)
risk_control_applications   -- (mới) risk_id, control_id, lifecycle_phase
risk_control_effects        -- tách/đổi tên từ risk_control_effectiveness
risk_inherent_snapshots     -- L₀/I₀ bất biến theo risk_version
risk_scoring_cache          -- current/target materialized (không phải source of truth)
```

**Bước tối thiểu (không đổi schema lớn):**

1. Không đọc `de_l/de_i` từ catalog lúc scoring — copy vào effect row khi link.
2. Trigger/sync: mọi row `mitigation_to_controls` ↔ `risk_control_effectiveness` current.
3. Thêm `inherent_locked_at` khi gắn control đầu tiên.

### 7.2. Logic nghiệp vụ

1. **Khóa** `ce_target_calculation_mode = independent` — vô hiệu `incremental` và `union` trong `get_risk_scores()`.
2. **Tắt** `ce_hybrid_resolve_controls_for_scoring()` cho scoring production — thiếu CE row = effect 0.
3. **Một aggregation mode** — `CE_COMPUTE_MODE_PRODUCT` everywhere.
4. **Invariant:** `ce_upsert_control_effectiveness()` → `get_risk_scores()` → `persist_risk_scores_from_ce()` trong cùng transaction.

### 7.3. Luồng Phase 1 chuẩn

```mermaid
flowchart TD
    DE["DE: Inherent L₀/I₀ (snapshot bất biến)"]
    CC["Current effects: status=current"]
    TC["Target effects: status=planned"]
    CE["CE: f(DE, aggregate current effects)"]
    TE["TE: f(DE, aggregate target effects)"]

    DE --> CE
    CC --> CE
    DE --> TE
    TC --> TE
```

**Không dùng (Phase 1):**

```mermaid
flowchart TD
    DE["Inherent"]
    CE["Current Risk"]
    TC["Planned effects"]
    TE["Target Risk"]

    DE --> CE
    CE --> TE
    TC --> TE
```

---

## 8. Kết luận

| Tiêu chí | Đánh giá |
|----------|----------|
| Skeleton Phase 1 | **Có** — `risk_control_effectiveness`, aggregation, mode `independent` |
| Tách Control / Effect | **Một phần** — split table + hybrid inference |
| CE / TE độc lập | **Có điều kiện** — chỉ khi `independent` và không hybrid |
| Deterministic | **Chưa đủ** — override, cache, legacy SQL, virtual rows |
| Sẵn sàng production GRC core | **Conditional pass** |

**Ưu tiên P0 trước go-live Phase 1:**

1. Tắt hybrid virtual rows cho scoring
2. Khóa target mode = `independent`
3. Thay legacy `residual_risk` SQL trong báo cáo
4. Integration test lifecycle current/planned
5. Chuẩn hóa thuật ngữ: inherent / design effectiveness / direct exposure

---

## 9. Tài liệu & file tham chiếu

| File | Vai trò |
|------|---------|
| `code-mbrisk/includes/ce_risk_scoring.php` | Engine chính |
| `code-mbrisk/includes/ce_control_lifecycle.php` | Guard current vs planned |
| `code-mbrisk/includes/ce_hybrid_scoring.php` | Virtual CE (cần tắt Phase 1 strict) |
| `code-mbrisk/includes/ce_compute_ce.php` | Aggregation + incremental detail |
| `code-mbrisk/includes/ce_de_ce_relationship.php` | DE_design × CE_operating → Eff |
| `code-mbrisk/docs/migrations/003_ce_risk_scoring.sql` | Schema `risk_control_effectiveness` |
| `code-mbrisk/docs/risk-management/CONTROL_LIFECYCLE_AND_LAYERED_RISK.md` | Bug ghi đè CE + layered model |
