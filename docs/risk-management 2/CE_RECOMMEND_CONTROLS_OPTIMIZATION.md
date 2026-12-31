# Recommend Controls (Optimization) — Tài liệu thay đổi

Tài liệu này mô tả toàn bộ thay đổi liên quan đến panel **Recommend Controls (Optimization)** trên trang chi tiết rủi ro, tích hợp với engine tối ưu hóa CE (`ce_optimize_controls`).

**Phạm vi:** `code-mbrisk/`  
**Trang chính:** `/management/view.php?code=...` (tab Mitigation)  
**Ngày:** 2026-05-29

---

## 1. Mục tiêu

Cho phép người dùng:

- Nhập ràng buộc (ngân sách, số kiểm soát tối đa, thời gian triển khai, điểm rủi ro mục tiêu tùy chọn, chiến lược tối ưu)
- Chạy tối ưu hóa qua API (không ghi DB từ UI)
- Xem tối đa **3 phương án** kiểm soát được đề xuất
- Hiểu **lý do** từng kiểm soát được chọn (explainability)
- So sánh **baseline vs optimized** (thanh tiến trình + % giảm)
- (Tùy chọn) Xem **đóng góp từng kiểm soát** hiện có
- **Xem trước kịch bản** (simulate) khi áp dụng một tập kiểm soát — read-only

---

## 2. Kiến trúc tổng quan

```
management/view.php
    └── display.php → display_mitigation_tab_ce_footer()
            ├── display_control_effectiveness_section()   (CE hiện có)
            └── display_ce_optimization_panel()           (MỚI)

ce_optimization.js  ──POST JSON──►  api/optimize_controls.php
                                        ├── ce_optimize_controls()
                                        ├── ce_rank_control_contribution()
                                        └── ce_simulate_scenarios()
```

**Lưu ý:** Không sửa công thức trong `get_risk_scores()`, `ce_build_leg()`, `ce_finalize_leg_from_continuous()`, `ce_compute_aggregate_from_controls()`. Engine tối ưu chỉ **đọc** và **tính lại** qua `ce_recompute_from_controls()`.

---

## 3. File mới

| File | Vai trò |
|------|---------|
| `includes/ce_optimization_ui.php` | UI panel PHP, build candidate controls, format response API |
| `api/optimize_controls.php` | Endpoint AJAX POST (optimize / rank / simulate) |
| `js/simplerisk/pages/ce_optimization.js` | Logic client: validate, fetch, render solutions |
| `tests/ce_optimization_logic_test.php` | Unit test engine (đã có từ trước; dùng chung với layer optimization) |

---

## 4. File đã chỉnh sửa

| File | Thay đổi |
|------|----------|
| `includes/display.php` | Gọi `display_ce_optimization_panel()` sau section CE, chỉ ở mode `view` |
| `management/view.php` | Nạp `ce_optimization.js` khi `ce_ui_is_active()` |
| `includes/ce_optimization.php` | Hỗ trợ `strategy`: `auto`, `greedy`, `optimal` |
| `languages/en/lang.en.php` | Khóa i18n cho panel optimization |
| `languages/vi/lang.vi.php` | Bản dịch tiếng Việt |

---

## 5. Vị trí UI

Card **Recommend Controls (Optimization)** được chèn **ngay dưới**:

1. Current Risk Score (trong overview / score boxes)
2. **Control Effectiveness** (bảng CE theo từng kiểm soát)

Chỉ hiển thị khi:

- `ce_ui_is_active()` — bảng `risk_control_effectiveness` tồn tại và engine = `control_effectiveness` (hoặc mặc định)
- Tab mitigation ở chế độ **xem** (`view`), không phải edit

---

## 6. Panel nhập liệu (Section 1)

| Trường | HTML `id` | Mặc định / ghi chú |
|--------|-----------|-------------------|
| Budget | `opt_budget` | Placeholder `e.g. 50000`, value mặc định `50000` |
| Max Controls | `opt_max_controls` | `5` |
| Max Implementation Time (days) | `opt_time` | `90` |
| Target Risk Score (optional) | `opt_target_score` | Để trống = không ràng buộc mục tiêu |
| Strategy Mode | `opt_strategy` | `auto` (default), `greedy`, `optimal` |

**Nút:** `btn_run_optimization` — Run Optimization  
**Nút phụ:** `btn_show_contribution` — Show Control Contribution

Panel có thể thu gọn qua Bootstrap collapse (`#ce-opt-input-collapse`).

---

## 7. Kết quả (Section 2 & 3)

### 7.1 Thanh so sánh

- Baseline Risk / Optimized Risk / Reduction (%)
- Progress bar: đỏ (baseline) + xanh (optimized)

### 7.2 Mỗi solution (tối đa 3)

- Header: `Solution #N` + badge **Best** cho phương án đầu
- Metrics: Risk Score, Risk Reduction (%), Total Cost, Total Time (days)
- Bảng: Control ID, Type, Effect (L/I %), Cost
- **Why selected:** danh sách lý do + badge impact (`high` / `medium` / `low`)
- **Apply Scenario Preview:** gửi tập `control_id` lên API simulate (read-only)

### 7.3 Empty state

`Run optimization to see recommended controls` — khi chưa chạy.

---

## 8. Nguồn candidate controls

`ce_optimization_build_candidates()` lấy danh sách từ **kiểm soát đã gắn mitigation** (`mitigation_controls` / `mitigation_to_controls`):

- `effectiveness_likelihood` / `effectiveness_impact` từ bảng CE; nếu cả hai = 0 → mặc định 15% / 15%
- **Cost** và **implementation_time** heuristic theo `control_priority` trên `framework_controls`:
  - Priority cao (≤2): $15 000 / 60 ngày
  - Trung bình (≤4): $10 000 / 45 ngày
  - Thấp hơn: $5 000 / 30 ngày
- `applies_to`: suy ra từ L/I (`L`, `I`, hoặc `both`)

Nếu không có kiểm soát mitigation → cảnh báo và disable nút chạy tối ưu.

---

## 9. API `api/optimize_controls.php`

### 9.1 Bảo mật

- `api_secure_init(true)` — session + **CSRF** bắt buộc
- Header: `X-CSRF-Token` (hoặc `csrf_token` trong body)
- `check_risk_access_permission($risk_id)` trước mọi thao tác
- Không có thao tác INSERT/UPDATE mitigation hay CE từ endpoint này

### 9.2 Request mặc định (optimize)

```http
POST /api/optimize_controls.php
Content-Type: application/json
X-CSRF-Token: <token>

{
  "risk_id": 2719,
  "constraints": {
    "budget_max": 50000,
    "max_controls": 5,
    "time_max": 90,
    "target_risk_score": null,
    "strategy": "auto"
  }
}
```

**Validation server-side:** `budget_max > 0`, `max_controls > 0`; `time_max` mặc định 90 nếu ≤ 0.

### 9.3 Response (thành công)

```json
{
  "success": true,
  "risk_id": 2719,
  "baseline_score": 16.0,
  "strategy": "knapsack+greedy",
  "solutions": [
    {
      "rank": 1,
      "is_best": true,
      "controls": [36, 37],
      "control_rows": [...],
      "risk_score": 9.0,
      "risk_reduction": 7.0,
      "risk_reduction_percent": 43.8,
      "total_cost": 15000,
      "total_time": 60,
      "why_selected": [...]
    }
  ]
}
```

### 9.4 Actions bổ sung

| `action` | Mô tả |
|----------|--------|
| *(mặc định)* | `ce_optimize_controls()` |
| `rank_contribution` | `ce_rank_control_contribution()` → `contributions` |
| `simulate_preview` | Body thêm `controls: [id, ...]` → `ce_simulate_scenarios()` với scenario `add_control` |

### 9.5 Mã lỗi thường gặp

| `error` | Ý nghĩa |
|---------|---------|
| `invalid_risk_id` | `risk_id` ≤ 0 |
| `access_denied` | Không có quyền xem rủi ro |
| `ce_not_active` | CE engine không bật |
| `invalid_constraints` | Budget hoặc max_controls không hợp lệ |
| `no_candidates` | Không có kiểm soát mitigation để tối ưu |
| `risk_not_found` | Engine không load được context |

---

## 10. Chiến lược tối ưu (`includes/ce_optimization.php`)

| `strategy` | Hành vi |
|------------|---------|
| `auto` | ≤20 candidates: brute-force subsets + greedy + local search; >20: greedy + local search (như trước) |
| `greedy` | Chỉ greedy + local search |
| `optimal` | Brute-force khi ≤20 candidates; nếu không đủ điều kiện thì fallback greedy |

Response field `strategy` phản ánh chiến lược thực tế (ví dụ `knapsack+greedy` khi `auto`).

---

## 11. JavaScript (`ce_optimization.js`)

- Thu thập input, validate client (budget > 0, max_controls > 0)
- `fetch()` POST JSON tới `data-api-url` (`../api/optimize_controls.php`)
- CSRF: `#ce_opt_csrf_token`, fallback parse `#_token_value` nếu cần
- Timeout request **120 giây** (`AbortController`)
- Parse JSON an toàn (tránh kẹt spinner khi server trả HTML lỗi)
- `finally` luôn tắt `#ce-opt-loading`
- Render solution cards với animation fade-in; highlight solution best (`border-success`)
- Tooltip `title` trên dòng bảng: L/I %, cost, mô tả ngắn

---

## 12. Sửa lỗi quan trọng (trang chỉ hiện loading)

### Triệu chứng

`/management/view.php?code=DEV-1719` (và rủi ro CE khác) chỉ hiển thị overlay loading toàn trang; nội dung phía dưới không render.

### Nguyên nhân

`display_ce_optimization_panel()` gọi `require csrf.php` **không** định nghĩa `IN_SIMPLERISK`. File `includes/csrf.php` kết thúc request bằng `exit` khi constant chưa được set → PHP dừng giữa chừng khi render mitigation tab → script `$.unblockUI()` ở cuối trang không chạy.

### Cách sửa (giữ lại trong code)

Trong `ce_optimization_ui.php`:

```php
if (!defined('IN_SIMPLERISK')) {
    define('IN_SIMPLERISK', true);
}
if (!function_exists('get_csrf_token')) {
    require_once realpath(__DIR__ . '/csrf.php');
}
$csrf = get_csrf_token();
```

**Xác minh:** Sau sửa, `display_ce_optimization_panel(2719, ...)` render ~5.6 KB HTML có `id="ce-optimization-panel"`.

---

## 13. Internationalization

Khóa mới (en/vi), ví dụ:

- `CERecommendControlsTitle`, `CERecommendControlsEmpty`, `CERecommendControlsNoCandidates`
- `CEOptBudget`, `CEOptMaxControls`, `CEOptMaxTime`, `CEOptTargetScore`, `CEOptStrategy`
- `CEOptRun`, `CEOptShowContribution`, `CEOptBaselineRisk`, `CEOptOptimizedRisk`, `CEOptReduction`
- `CEOptWhySelected`, `CEOptApplyPreview`, `CEOptBest`, `CEOptSolution`, …

---

## 14. Kiểm thử

### 14.1 Unit test

```bash
php code-mbrisk/tests/ce_optimization_logic_test.php
```

Hoặc trong Docker (đường dẫn container có thể khác):

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/ce_optimization_logic_test.php
```

### 14.2 Kiểm thử thủ công

1. Mở rủi ro CE có ít nhất một kiểm soát mitigation (ví dụ `?code=DEV-1719`).
2. Tab Mitigation → card **Recommend Controls (Optimization)**.
3. Run Optimization → thấy comparison bar + tối đa 3 solutions.
4. Show Control Contribution → bảng contribution.
5. Apply Scenario Preview → alert kết quả simulate (không đổi DB).

---

## 15. Phụ thuộc / module liên quan (đã có sẵn)

| Module | File |
|--------|------|
| CE scoring | `includes/ce_risk_scoring.php` |
| CE UI | `includes/ce_risk_scoring_ui.php` |
| Analytics | `includes/ce_analysis.php` (`ce_simulate_scenarios`, `ce_rank_control_contribution`, `ce_recompute_from_controls`) |
| Optimization engine | `includes/ce_optimization.php` |

---

## 16. Giới hạn đã biết

- Candidates chỉ từ **kiểm soát mitigation đã liên kết**, không quét toàn bộ framework.
- Cost/time là **heuristic**, chưa đọc trường cost riêng trên control (nếu có trong tương lai cần map DB).
- Với số lượng candidate lớn + `strategy=auto`/`optimal`, request có thể chậm; dùng `greedy` hoặc giảm pool controls.
- Scenario preview hiện dùng `alert()`; có thể nâng cấp modal Bootstrap sau.

---

## 17. Dọn dẹp debug (đã thực hiện)

Đã gỡ instrumentation debug tạm thời:

- Hàm `ce_opt_api_debug_log` và ghi NDJSON trong `api/optimize_controls.php`
- `debugLog` / ingest endpoint trong `ce_optimization.js`

Logic sản xuất (CSRF fix, timeout, `finally`, parse JSON) được **giữ nguyên**.

---

## 18. Tóm tắt một dòng

Thêm panel tối ưu kiểm soát CE trên trang xem rủi ro, API POST read-only, JS render 3 phương án, và sửa lỗi `csrf.php`/`IN_SIMPLERISK` khiến trang view kẹt loading.
