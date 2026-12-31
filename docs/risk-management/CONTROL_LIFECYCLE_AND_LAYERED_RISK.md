# Vòng đời kiểm soát & Tính toán rủi ro Layered 3D

Tài liệu này mô tả các vấn đề đã xử lý, quy tắc nghiệp vụ, thay đổi kỹ thuật và hướng kiểm thử liên quan đến:

- Tách **Current Controls** (AS-IS) và **Target Controls** (TO-BE)
- Sửa lỗi **Target CE ghi đè Current CE**
- Chuẩn hóa **công thức Layered 3D** (thang 1–25)
- Chuẩn bị **`risk_trace`** cho AI Explain Engine (P4)

**Liên quan:** [CE_RISK_CALCULATION_FLOW.md](./CE_RISK_CALCULATION_FLOW.md), [ADVANCED_RISK_INTELLIGENCE.md](./ADVANCED_RISK_INTELLIGENCE.md)

---

## 1. Vấn đề ban đầu

### 1.1. Xung đột vòng đời kiểm soát

Hệ thống có hai tab chính:

| Tab | Mục đích |
|-----|----------|
| **Mitigation** | Trạng thái hiện tại (AS-IS): kiểm soát đang vận hành, CE hiện tại |
| **Target Risk** | Trạng thái mục tiêu (TO-BE): kiểm soát dự kiến, CE mục tiêu |

**Lỗi nghiệp vụ:** Trên tab Target Risk, người dùng vẫn có thể chỉnh sửa Current Controls và/hoặc lưu CE vào bản ghi `current` trong CSDL → phá vỡ tính toàn vẹn vòng đời rủi ro.

### 1.2. Lỗi ghi đè CE (bug kỹ thuật)

Luồng AJAX lưu CE từ bảng unified UI (`mitigation_ce.js` → `saveMitigationControlCeApi`) **luôn ghi vào `status = current`**, kể cả khi người dùng đang ở tab Target Risk và chỉnh CE mục tiêu.

Hậu quả:

- CE mục tiêu (planned) có thể bị ghi nhầm sang CE hiện tại
- Current Risk và Target Risk không còn phản ánh đúng hai lớp AS-IS / TO-BE

### 1.3. Mô hình tính Target Risk chưa rõ ràng theo lifecycle

Trước đây, target leg thường áp dụng CE tổng hợp lên **L₀/I₀** (inherent). Spec lifecycle yêu cầu:

```
L_target = L_current × (1 − CE_incremental_planned)
```

tức là **xếp lớp** planned CE lên trạng thái current đã giảm rủi ro, không trộn hai lớp CE trong CSDL.

---

## 2. Mô hình nghiệp vụ (Control Lifecycle)

### 2.1. Định nghĩa

| Loại | `status` trong DB | Ý nghĩa | Tab chỉnh sửa |
|------|-------------------|---------|----------------|
| **Current Controls** | `current` | Kiểm soát & CE đang vận hành | **Mitigation** |
| **Target Controls** | `planned` | Kiểm soát & CE mục tiêu / dự kiến | **Target Risk** |

Bảng: `risk_control_effectiveness` — tách hàng theo `status`, **không merge** CE current + planned trong lưu trữ.

### 2.2. Quy tắc cứng

**Tab Mitigation**

- CRUD đầy đủ cho current controls
- Cập nhật CE_L, CE_I → lưu `status = current`
- **Không** cho sửa planned CE (API trả 403)

**Tab Target Risk**

- Current controls: **chỉ xem** (read-only)
- Target controls: CRUD đầy đủ
- Cập nhật CE_L, CE_I → lưu `status = planned`
- **Không** cho sửa current CE (API trả 403)

### 2.3. Nguyên tắc tính toán

- **Không** cộng CE current + CE target
- **Không** ghi đè CE current bằng planned khi lưu
- **Không** cộng dồn CE theo kiểu sum — dùng mô hình nhân bổ sung: `Π(1 − CE_i)`

---

## 3. Thay đổi giao diện (UI)

### 3.1. Tab Target Risk — hai panel

1. **Current Controls (read-only)**
   - Không input/dropdown chỉnh sửa
   - Không nút Add/Edit/Delete
   - Icon khóa + thông báo: *"Current controls can only be edited in the Mitigation tab"*
   - Key i18n: `CurrentControlsMitigationTabOnly`, `CurrentControlsUnifiedTitle`

2. **Target Controls (editable)**
   - Nút **Add Target Control** (`AddTargetControl`)
   - Chỉnh CE (L/I) inline
   - Đồng bộ danh sách kiểm soát qua multiselect

### 3.2. Thuộc tính `data-*` trên panel

| Attribute | Giá trị | Mục đích |
|-----------|---------|----------|
| `data-tab-context` | `mitigation` \| `target_risk` | Ngữ cảnh tab |
| `data-ce-status` | `current` \| `planned` | Loại CE khi lưu |
| `data-controls-readonly` | `1` \| `0` | Khóa panel current trên Target tab |
| `data-can-edit` | `1` \| `0` | Quyền chỉnh sửa theo tab + quyền user |

### 3.3. Tab Mitigation

Giữ nguyên: một panel current controls, full CRUD.

### 3.4. P5 Risk Intelligence panel

Trên Target tab: bảng current chỉ đọc; thêm control mặc định `phase = target`, không cho chọn phase `current`.

---

## 4. Thay đổi backend & API

### 4.1. Lưu CE theo `status`

Hàm `ce_mitigation_save_control_ce()` nhận tham số `$status` (`current` | `planned`):

- `ce_upsert_control_effectiveness(..., $status, ...)`
- `ce_autofill_mark_manual(..., $status)`
- Tái tính summary theo đúng `status`

### 4.2. Guard API (`saveMitigationControlCeApi`, `saveMitigationControlsSyncApi`)

| Điều kiện | HTTP | Thông báo |
|-----------|------|-----------|
| `tab_context=target_risk` + `ce_status=current` | 403 | `CurrentControlsMitigationTabOnly` |
| `tab_context=mitigation` + `ce_status=planned` | 403 | `TargetControlsTargetTabOnly` |

### 4.3. Frontend gửi kèm context

`mitigation_ce.js` khi lưu CE / sync controls:

```javascript
{
  ce_status: 'current' | 'planned',  // từ data-ce-status
  tab_context: 'mitigation' | 'target_risk'
}
```

Panel `data-controls-readonly=1` → không gọi lưu.

### 4.4. Form submit Target Risk

`risk.js` → `updateTargetRisk()`:

- Chỉ gửi `ce_planned[...]`
- `form.delete('ce_current')` — không gửi CE current từ tab Target

---

## 5. Công thức Layered 3D (Lifecycle)

### 5.1. Đầu vào

- **DE_L, DE_I** (inherent): từ đánh giá rủi ro, map L₀/I₀ (thang 1–5 liên tục)
- Mỗi control: **CE_L, CE_I** (0–1), tách theo `status`

### 5.2. Các bước

**A. Inherent**

```
L₀ = DE_L (discrete/continuous 1–5)
I₀ = DE_I
```

**B. Current Risk** (chỉ controls `status = current`)

```
CE_agg_L = 1 − Π(1 − CE_L_i)
L_current_cont = L₀ × (1 − CE_agg_L)
L_current = snap(L_current_cont)   // ngưỡng 1.5, 2.5, 3.5, 4.5
```

(Tương tự cho trục Impact.)

**C. Target Risk** (controls `status = planned` — incremental trên current)

```
CE_incremental = aggregate cải thiện planned so với current (per control)
L_target_cont = L_current_cont × (1 − CE_incremental_L)   // cải thiện dương
L_target = snap(L_target_cont)
```

Với **degradation** (planned yếu hơn current, khi bật policy): quay về áp dụng CE resolved lên L₀ để giữ semantics tăng rủi ro.

**D. Điểm rủi ro**

```
Risk = L × I   (thang 1–25, không dùng legacy 1–10)
```

### 5.3. Hàm lõi mới

| Hàm | File | Vai trò |
|-----|------|---------|
| `ce_risk_calc_apply_controls_to_level()` | `ce_risk_calculation_flow.php` | `base × Π(1 − CE_i)` |
| `ce_risk_calc_target_continuous_from_current()` | `ce_risk_calculation_flow.php` | Target = current × (1 − incr) |
| `ce_build_target_leg_layered_on_current()` | `ce_risk_scoring.php` | Leg target mặc định (3D matrix) |
| `ce_build_risk_trace()` | `ce_risk_trace.php` | Trace cho explain / audit |

`get_risk_scores()` dùng `ce_build_target_leg_layered_on_current()` thay cho `ce_build_target_leg_accumulated()` trên nhánh 3D matrix chuẩn.

**Lưu ý:** Chế độ P5 union và normalized linear vẫn giữ đường tính riêng.

---

## 6. `risk_trace` (chuẩn bị P4 Explain)

Mỗi lần `get_risk_scores()` trả về thêm `risk_trace`:

```json
{
  "model": "layered_3d_lifecycle",
  "formula": { "current": "...", "target": "...", "score": "..." },
  "inherent": { "L", "I", "score" },
  "current": {
    "controls": [ { "control_id", "name", "CE_L", "CE_I", ... } ],
    "CE_L", "CE_I",
    "result": { "L", "I", "continuous_L", "continuous_I", "score" }
  },
  "target": {
    "controls": [ ... ],
    "CE_incremental_L", "CE_incremental_I",
    "result": { ... }
  }
}
```

API phẳng qua `ce_risk_scores_to_api()`:

```json
{
  "inherent_risk": 20,
  "current_risk": 6,
  "target_risk": 4,
  "risk_trace": { ... }
}
```

---

## 7. File đã thay đổi

| File | Nội dung chính |
|------|----------------|
| `includes/ce_mitigation_controls_ui.php` | Dual panel Target tab, flags, readonly UI, `ce_status` khi lưu |
| `includes/displayrisks.php` | `display_target_controls_edit()` |
| `includes/ce_p5_ui.php` | Read-only current trên Target tab |
| `includes/ce_risk_scoring.php` | Target leg layered on current, gắn `risk_trace` |
| `includes/ce_risk_calculation_flow.php` | `apply_controls`, target continuous từ current |
| `includes/ce_risk_trace.php` | **Mới** — builder trace |
| `includes/ce_target_policy.php` | API: `inherent_risk`, `current_risk`, `target_risk`, `risk_trace` |
| `includes/api.php` | Guard 403 theo tab + status |
| `js/simplerisk/pages/mitigation_ce.js` | Gửi `ce_status`, `tab_context`, tôn trọng readonly |
| `js/simplerisk/pages/risk.js` | Xóa `ce_current` khi save Target Risk |
| `languages/en/lang.en.php` | Chuỗi i18n mới |
| `languages/vi/lang.vi.php` | Chuỗi i18n mới |
| `tests/ce_risk_lifecycle_test.php` | **Mới** — test cases lifecycle |

### 7.1. Control Lifecycle Pack + O(1) CE (20260743 / 20260744)

Governance **definition** (`framework_controls`) is separate from risk **application** (`risk_control_effectiveness` OCE). When `control_lifecycle_enabled()`:

- OCE defaults to `0` on quick create / add control (no auto DE→OCE mapping)
- CE aggregate uses OCE only per control
- Current-axis CE updates are **O(1)** via stored products on `risk_scoring`

| Module | Role |
|--------|------|
| `includes/control_lifecycle.php` | Add/update OCE, governance metadata |
| `includes/ce_incremental.php` | Product-based O(1) CE engine |
| `includes/risk_version_wrapper.php` | `with_risk_version_flush()` — skip full recompute when consistent |

**Doc:** [CE_INCREMENTAL_PRODUCT_ENGINE.md](./CE_INCREMENTAL_PRODUCT_ENGINE.md)  
**Tests:** `tests/control_lifecycle_full_test.php`, `tests/ce_incremental_engine_test.php`

---

## 8. Kịch bản kiểm thử

Chạy (cần PHP CLI):

```bash
php tests/ce_risk_lifecycle_test.php
php tests/ce_target_accumulation_test.php
```

| Case | Kỳ vọng |
|------|---------|
| 1. Không control | `current = inherent`, `target = current` |
| 2. Chỉ current | `target = current` (không planned) |
| 3. Thêm target control | `target < current` |
| 4. Sửa current trên Target tab | **Blocked** (403 / UI readonly) |
| 5. Sửa planned trên Mitigation tab | **Blocked** (403) |
| 6. Nhiều control | Hiệu ứng nhân bổ sung `Π(1−CE)` |

**Kiểm thử thủ công UI**

1. Mở risk → tab **Mitigation** → Edit: thêm/sửa control, đổi CE → Save → Current Risk đổi.
2. Tab **Target Risk** → Edit: panel trên (current) khóa; panel dưới (target) sửa CE → Target Risk đổi, Current Risk **không** đổi.
3. DevTools → request `save-control`: có `ce_status=planned` và `tab_context=target_risk` trên Target tab.

---

## 9. Sơ đồ luồng

```
┌─────────────┐     current CE      ┌──────────────┐
│  Inherent   │ ──────────────────► │ Current Risk │
│  L₀, I₀     │   Mitigation tab    │ L_cur, I_cur │
└─────────────┘                     └──────┬───────┘
                                           │ planned CE (incremental)
                                           ▼
                                    ┌──────────────┐
                                    │ Target Risk  │
                                    │ L_tgt, I_tgt │
                                    └──────────────┘
                                           │
                                           ▼
                                    risk_trace → P4 Explain
```

---

## 10. Việc có thể làm tiếp

- Hiển thị `risk_trace` trong panel **Explain Risk Calculation** trên UI
- Endpoint API riêng trả full `get_risk_scores()` + trace
- Hợp nhất một đường target duy nhất (bỏ song song incremental / P5 union) nếu product chốt một semantics
- Ghi snapshot `risk_trace` vào lịch sử khi `persist_risk_scores_from_ce()`

---

*Tài liệu cập nhật theo refactor Control Lifecycle + Layered 3D Risk Engine.*
