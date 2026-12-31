# Dynamic Risk Report — Export tất cả risks

## Mục tiêu

Trên trang **Reporting Admin → Dynamic Risk Report** (`/reports/dynamic_risk_report.php`), cho phép tải xuống **toàn bộ risks** trong hệ thống (không chỉ risks của owner hiện tại), với đủ các trường dữ liệu giống hai chức năng export gốc trên **My Dynamic Risk Report**.

| Chức năng gốc (My Risks) | Chức năng mới (All Risks) |
|--------------------------|---------------------------|
| `export_dynamic_my_risks_xlsx.php` | `export_dynamic_all_risks_xlsx.php` |
| `export_report_my_risks.php` | `export_report_all_risks.php` |
| `get_my_risks_with_filters_cloned()` | `get_all_risks_with_filters_cloned()` |

---

## Trang và nút bấm

### Reporting Admin — `dynamic_risk_report.php`

| Nút UI | ID | Endpoint | Mô tả |
|--------|-----|----------|-------|
| Download all risks | `#export-risks-xlsx` | `export_dynamic_all_risks_xlsx.php` | Export XLSX theo **bộ cột cố định** (117 cột, thứ tự cố định) |
| Download Custom Report | `#export-my-risks-custom` | `export_report_all_risks.php` | Export XLSX theo **bộ cột custom cố định** (~30 trường tiếng Việt), tôn trọng filter Team / Risk Owner / Control Regulation |

Trang có hidden field:

```html
<input type="hidden" id="export_scope" value="all">
```

JS dùng `export_scope=all` để phân biệt admin (all risks) và user (my risks).

### My Reporting — `dynamic_my_risk_report.php`

| Nút UI | Endpoint | Phạm vi |
|--------|----------|---------|
| Download Custom Report (`#export-my-risks-custom`) | `export_report_my_risks.php` | Chỉ risks của user hiện tại |

Trang này **không** có `#export_scope`, nên luôn export my risks.

---

## Luồng xử lý

```
[User bấm nút download]
        │
        ▼
js/simplerisk/dynamic.js
  • #export-risks-xlsx → export_dynamic_all_risks_xlsx.php
  • #export-my-risks-custom + export_scope=all → export_report_all_risks.php
  • #export-my-risks-custom (không export_scope) → export_report_my_risks.php
        │
        ▼
Wrapper PHP (define RISK_XLSX_EXPORT_ALL_RISKS = true)
        │
        ▼
File export gốc (đã patch)
  • export_dynamic_my_risks_xlsx.php  (trong reports/dynamic/)
  • export_report_my_risks.php
        │
        ▼
get_all_risks_with_filters_cloned()
  → get_risks_with_filters_cloned(..., scope='all')
        │
        ▼
PhpSpreadsheet → file .xlsx (all_risks_YYYY-MM-DD_HHMMSS.xlsx)
```

---

## Kiến trúc file

### Wrapper (entry point mới)

| File | Vai trò |
|------|---------|
| `reports/export_dynamic_all_risks_xlsx.php` | `define('RISK_XLSX_EXPORT_ALL_RISKS', true)` rồi `require` implementation |
| `reports/export_report_all_risks.php` | Tương tự, delegate sang `export_report_my_risks.php` |

### Implementation (dùng chung, patch scope)

| File | Thay đổi khi `RISK_XLSX_EXPORT_ALL_RISKS` |
|------|-------------------------------------------|
| `reports/dynamic/export_dynamic_my_risks_xlsx.php` | Gọi `get_all_risks_with_filters_cloned()`, sheet title `All Risks`, filename `all_risks_*` |
| `reports/export_report_my_risks.php` | Tương tự cho custom report |

Constant:

```php
define('RISK_XLSX_EXPORT_ALL_RISKS', true);
```

Trong file export, kiểm tra:

```php
$export_all_risks = defined('RISK_XLSX_EXPORT_ALL_RISKS') && RISK_XLSX_EXPORT_ALL_RISKS;
```

### Data layer

| Hàm | File | Mô tả |
|-----|------|-------|
| `get_risks_with_filters_cloned($scope, ..., $risks_by_team, $teams, $owners, $regulations, $optional_filters)` | `includes/cloned_functions.php` | Query chung; `scope='my'` lọc `a.owner = :user_id`, `scope='all'` không lọc owner |
| `get_my_risks_with_filters_cloned()` | Cùng file | Wrapper `scope='my'` |
| `get_all_risks_with_filters_cloned(...)` | Cùng file | Wrapper `scope='all'`, hỗ trợ thêm `teams`/`owners`/`regulations`/`optional_filters` |
| `get_risks_by_team_with_filters_cloned(...)` | Cùng file | Wrapper `scope='by_team'` + `risks_by_team=1` (report "Open Risks by Team") |

Khi `scope='all'` và bật **Team Separation** extra, query áp dụng `get_user_teams_query('a')` để giới hạn theo team của user (nếu có).

### Lọc Team / Owner / Regulation (mirror `make_full_risks_sql`)

- `risks_by_team=1`: report "Open Risks by Team" — khi không chọn team, mặc định theo membership của user; giới hạn theo `allowed_team_ids` (RBAC scope + center expansion).
- `optional_filters=1`: dynamic risk report — filter tùy chọn, **empty = không lọc** (không đổi scope).
- Team: `EXISTS (SELECT 1 FROM risk_to_team rtt WHERE rtt.risk_id = a.id AND rtt.team_id IN (...))`; chọn `0` → `NOT EXISTS` (unassigned).
- Owner: `a.owner IN (:owner_bt0, ...)`.
- Regulation: chọn `0` → `(a.regulation IS NULL OR a.regulation = 0 OR a.regulation = '')`; ngược lại `FIND_IN_SET(a.regulation, :reg_bt)`.

### Cột risk mapping bổ sung

Query clone trả thêm `risk_mapping_risk` (`rc.number`) và `risk_mapping_description` (`rc.description`) để phục vụ bản export cột cố định.

### Frontend

| File | Thay đổi |
|------|----------|
| `js/simplerisk/dynamic.js` | Handler `#export-risks-xlsx`; `#export-my-risks-custom` chọn endpoint theo `#export_scope`, và khi có `#dynamic_optional_filters` thì gửi thêm `teams`/`owners`/`regulations`/`optional_filters` |
| `reports/dynamic_risk_report.php` | Thêm `#export_scope`, nút `#export-risks-xlsx`, panel filter Team / Risk Owner / Control Regulation (`#dynamic_optional_filters`) |

---

## Phân quyền

| Endpoint | Quyền yêu cầu |
|----------|----------------|
| Export my risks | Session hợp lệ (`access = 1` hoặc `granted`) |
| Export all risks | Session hợp lệ **+** `reporting_admin_access` |

Trang `dynamic_risk_report.php` đã dùng `require_reporting_admin.php` (`check_reporting_admin`). Endpoint export all kiểm tra thêm:

```php
if (!has_permission('reporting_admin_access')) {
    // HTTP 403 Forbidden
}
```

Xem thêm: [REPORTING_ADMIN_RBAC.md](./REPORTING_ADMIN_RBAC.md).

---

## Tham số POST

Cả hai loại export nhận cùng tham số như bản my risks:

| Tham số | Mô tả |
|---------|-------|
| `status` | `0` = Open, `1` = Closed, `2` = All |
| `sort` | Kiểu sắp xếp (theo form) |
| `group` | Nhóm (theo form) |
| `columnFilters` | JSON mảng `[["field", ["value1", ...]], ...]` |
| `columns` | *(chỉ XLSX dynamic)* JSON mảng tên cột đã chọn trên form |
| `teams` | *(dynamic_risk_report.php)* CSV các team id từ multiselect Team |
| `owners` | *(dynamic_risk_report.php)* CSV các owner id từ multiselect Risk Owner |
| `regulations` | *(dynamic_risk_report.php)* CSV các regulation id từ multiselect Control Regulation |
| `optional_filters` | *(dynamic_risk_report.php)* `1` khi bật filter tùy chọn (Team/Owner/Regulation) |

Export custom **không** dùng `columns` từ POST — luôn dùng `$custom_columns` cố định trong `export_report_my_risks.php`.

> **Lưu ý:** Nút **Download Custom Report** trên `dynamic_risk_report.php` gửi thêm `teams`/`owners`/`regulations`/`optional_filters` (lấy từ multiselect Team / Risk Owner / Control Regulation) để file export **khớp chính xác các risk đang hiển thị** trong risk table bên dưới. Khi `optional_filters=1` và các filter để trống → không lọc (giữ nguyên scope).

---

## Cột Custom Report (cố định)

Thứ tự và nhãn tiếng Việt trong `$custom_columns`:

| Field key | Header |
|-----------|--------|
| `id` | ID |
| `regulation` | Nguyên tắc Kiểm soát |
| `subject` | Tên Rủi ro |
| `risk_assessment` | Mô tả chi tiết về rủi ro |
| `affected_assets` | Tài sản bị ảnh hưởng |
| `CLASSIC_impact` | Mức độ tác động ban đầu |
| `CLASSIC_likelihood` | Khả năng xảy ra ban đầu |
| `calculated_risk` | Rủi ro ban đầu |
| `category` | Nhóm Rủi ro |
| `risk_mapping` | Danh mục Mối nguy |
| `source` | Nguồn gốc Rủi ro |
| `location` | Nơi/Địa Điểm |
| `team` | Team |
| `owner` | Chủ sở hữu Rủi ro |
| `additional_stakeholders` | Các bên liên quan khác |
| `confidentiality_impact` | Tính bảo mật |
| `integrity_impact` | Tính toàn vẹn |
| `availability_impact` | Tính sẵn sàng |
| `reference_id` | Tham chiếu tới ID bên ngoài |
| `control_number` | Số kiểm soát |
| `additional_notes` | Các ghi chép thêm |
| `current_impact` | Mức độ ảnh hưởng hiện tại |
| `current_likelihood` | Khả năng xảy ra hiện tại |
| `current_risk` | Rủi ro hiện tại |
| `current_solution` | Giải pháp hiện tại |
| `planning_strategy` | Chiến lược hoạch định |
| `target_impact` | Tác Động Mục Tiêu |
| `target_likelihood` | Khả Năng Mục Tiêu |
| `residual_risk_new` | Rủi ro kỳ vọng |
| `mitigation_owner` | Chịu trách nhiệm giảm thiểu |
| `mitigation_team` | Nhóm thực hiện |
| `security_requirements` | Yêu cầu an ninh |
| `security_recommendations` | Khuyến nghị về an ninh |

Logic format (lookup user/category/source, risk code, v.v.) dùng chung `$format_export_value` trong cùng file export.

> **Likelihood / Impact / Score → mức độ:** Các cột `CLASSIC_likelihood` / `CLASSIC_impact` / `calculated_risk` / `current_likelihood` / `current_impact` / `current_risk` / `target_likelihood` / `target_impact` / `residual_risk_new` được export ra **tên mức độ** (Rất thấp / Thấp / Trung bình / Cao / Rất cao) thay vì giá trị số. Likelihood/Impact map qua `get_name_by_value('likelihood'|'impact', value)`; score map qua `get_risk_level_name_from_levels(score, levels, impact, likelihood)` (truyền kèm L/I của từng leg để hỗ trợ phương pháp matrix/likelihood).

---

## Nguồn dữ liệu cột scoring (fix data drift)

Cột scoring trong export đọc từ `risk_scoring`, trong đó mục tiêu (target) lưu ở **hai cột cùng ý nghĩa**:

| Cột | Vai trò |
|-----|---------|
| `target_risk` | **Chuẩn (canonical)** — SSOT, dùng sau migration CE |
| `residual_risk_new` | Legacy (tên cũ), có thể **stale** sau khi cập nhật target |

### 1. Cột target risk (`residual_risk_new` → "Rủi ro kỳ vọng")

Query export trong `includes/cloned_functions.php` (`get_risks_with_filters_cloned`) **đọc `target_risk` rồi gán alias `residual_risk_new`**, thay vì đọc trực tiếp cột legacy:

```sql
b.target_risk AS residual_risk_new,
```

Lý do: khi target risk được tính lại (VD đổi 9 → 4), chỉ `target_risk` được cập nhật; cột `residual_risk_new` có thể giữ giá trị cũ → export hiển thị sai mức rủi ro (VD ghi "Trung bình" thay vì "Thấp").

### 2. Cột `target_likelihood` / `target_impact`

Sau migration CE Phase 4/5, hai cột rời rạc này bị khai tử và không còn được ghi lại. Hàm `persist_risk_scores_from_ce_impl()` (`includes/ce_risk_scoring.php`) trước đây **bỏ qua** ghi target L/I khi `target_ce_phase5_complete = 1`, khiến cột lưu giữ giá trị cũ (không kế thừa từ current L/I).

Fix: bỏ cờ skip, luôn đồng bộ `target_likelihood`/`target_impact` với SSOT target leg (`$scores['target']['L']` / `$scores['target']['I']`), khớp đường ghi v2 (`persist_risk_scores_v2`).

### Đồng bộ `residual_risk_new` khi ghi target

Các đường persist đồng bộ `residual_risk_new = target_risk` để tránh drift:

- `includes/ce_risk_scoring.php` — `persist_risk_scores_from_ce_impl()`
- `includes/ce_risk_scoring_v2.php` — `persist_risk_scores_v2()`
- `includes/risk_target_treatment.php` — cập nhật target thủ công

---

## Export XLSX dynamic (Download all risks)

Handler JS gom các multiselect trên form:

- `#risk_columns`
- `#mitigation_columns`
- `#review_columns`
- `#scoring_columns`
- `#unassigned_columns`
- `#risk_mapping_columns`

Gửi JSON `columns` qua POST.

> **Thứ tự cột cố định:** Khi `RISK_XLSX_EXPORT_ALL_RISKS` (nút **Download all risks**), backend **bỏ qua** thứ tự `columns` gửi từ form và áp dụng **danh sách cột cố định** trong `reports/dynamic/export_dynamic_my_risks_xlsx.php` (117 cột). Thứ tự nhóm chính:
>
> `id` → `regulation` → `risk_status` → `subject` → `risk_mapping_risk` → `risk_mapping_description` → `risk_mapping_risk_grouping` → `category` → `risk_mapping_function` → `source` → `control_number` → `reference_id` → `risk_mapping` → `threat_mapping` → `risk_tags` → `additional_notes` → `comments` → `team` → `location` → `affected_assets` → `technology` → `additional_stakeholders` → `owner` → `submitted_by` → `submission_date` → `scoring_method` → CIA → `CLASSIC_likelihood`/`CLASSIC_impact` → `calculated_risk`(+30/60/90) → `current_likelihood`/`current_impact` → CE (`de`/`ce_l`/`ce_i`/`total_ce`) → `residual_risk` → `current_risk` → `residual_risk`(+30/60/90) → mitigation (`planning_strategy` → `treatment_*` → `mitigation_*`) → target (`target_likelihood`/`target_impact`/`target_ce_*`/`residual_risk_new`) → review (`management_review` → `reviewer` → `review_date` → `next_review_date`) → `days_open` → `closure_date` → `closed_by` → `close_reason` → `close_out` → CVSS/DREAD/OWASP → `Contributing_Likelihood` → `Contributing_Impact_*`.

Dữ liệu được tải theo chunk 1000 bản ghi/lần để tránh hết memory.

---

## Output file

| Loại | Sheet title | Filename pattern |
|------|-------------|------------------|
| My risks | `My Risks` | `my_risks_YYYY-MM-DD_HHMMSS.xlsx` |
| All risks | `All Risks` | `all_risks_YYYY-MM-DD_HHMMSS.xlsx` |

---

## Test nhanh

1. Đăng nhập user có `reporting_admin_access`.
2. Mở `/reports/dynamic_risk_report.php`.
3. Chọn status / filter cột nếu cần.
4. **Download all risks** — kiểm tra file có risks của nhiều owner, cột khớp form.
5. **Download Custom Report** — kiểm tra ~30 cột VN, dữ liệu toàn hệ thống.
6. Mở `/reports/dynamic_my_risk_report.php` — Custom Report chỉ chứa risks của user hiện tại.
7. User không có `reporting_admin_access` gọi trực tiếp `export_dynamic_all_risks_xlsx.php` → HTTP 403.

Debug export (nếu lỗi): thêm `?debug=1` vào URL endpoint; log tại `reports/simplerisk_export_my_risks_xlsx_error.log`.

---

## Mở rộng / bảo trì

- **Thêm cột custom:** sửa mảng `$custom_columns` trong `reports/export_report_my_risks.php` (áp dụng cho cả my và all).
- **Đổi thứ tự cột Download all risks:** sửa danh sách cột cố định trong `reports/dynamic/export_dynamic_my_risks_xlsx.php` (block `if ($export_all_risks) { $selected_columns = array_merge([...], $contributing_columns); }`).
- **Thêm field query:** sửa SQL trong `get_risks_with_filters_cloned()` — cả my và all dùng chung query.
- **Trang export all mới:** tạo wrapper `define('RISK_XLSX_EXPORT_ALL_RISKS', true)` + `require` file implementation hiện có; tránh copy toàn bộ logic export.
