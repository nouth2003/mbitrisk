# 06 — Cross-Cutting Business Decisions (`CC-01` – `CC-05`)

Rà soát 14 tài liệu Technical Design cho thấy ngoài `BLK-01`..`BLK-04`, có **5 quyết định nghiệp vụ xuyên suốt** cần được chốt trước khi chuyển sang Implementation. Tất cả mặc định ở trạng thái **`PENDING APPROVAL`**.

---

## DECISION `CC-01` — Chiến lược Bridge với `framework_controls` (`1.801` / `1.802` `is_implicit = 1`)
*(Tham chiếu `12_OPEN_ISSUES_AND_DECISIONS.md`: `BLK-03`)*

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
`risk_control_effectiveness.control_id` hiện trỏ tới `framework_controls.id`. Tuy nhiên `framework_controls` có `3.051` dòng (`1.802` live), trong đó **`1.801` / `1.802` dòng live có `is_implicit = 1`** (auto-generated implicit controls) và không có FK sang `ce_control_library`. Cần chốt cơ chế liên kết từ `cm_control_implementations` sang `framework_controls` khi đồng bộ vào `risk_control_effectiveness` mà không làm ô nhiễm `ce_control_library` và không đổi ID cũ.

### 3. Verified Facts
- `[VERIFIED FACT]` `framework_controls` = `3.051` dòng (`1.802` live, `1.249` deleted); `1.801` live có `is_implicit = 1`, chỉ `1` dòng live có `is_implicit = 0` — Nguồn: `01_DATABASE_AUDIT.md §2–§3`, `02_CONTROL_ARCHITECTURE_AUDIT.md §2`.
- `[PROPOSED DESIGN]` `cm_control_implementations.framework_control_id` đóng vai trò cầu nối (bridge) 1:1 cho các Implementation đã duyệt để đồng bộ sang `rce.control_id`, không bulk-convert `1.801` dòng implicit vào `ce_control_library` — Nguồn: `05_DATABASE_DESIGN.md §2.3`, `06_OLD_TO_NEW_MAPPING.md L8`.

### 4. Business Impact
- Bảo toàn 100% tính tương thích với CE Pipeline (`rce.control_id`), `control_definitions` view, và các báo cáo hiện có mà vẫn giữ `ce_control_library` sạch.

### 5. Available Options
- **Option A (Khuyến nghị):** Giữ nguyên `framework_controls`; mỗi `cm_control_implementations` được duyệt tạo/gắn 1 `framework_control_id` chuẩn để đồng bộ vào `rce.control_id`. Không đưa `1.801` dòng implicit vào `ce_control_library`.
- **Option B:** Đổi `risk_control_effectiveness.control_id` sang trỏ trực tiếp `ce_control_library.id` (Rủi ro cao: phá vỡ toàn bộ CE Pipeline, views và reports hiện tại).

### 6. Technical Recommendation
Chọn **Option A** để giữ nguyên 100% CE Pipeline và `framework_controls` IDs.

### 7. Decision Required
- Xác nhận chọn Option A (dùng `cm_control_implementations.framework_control_id` làm bridge, không bulk-convert `1.801` dòng implicit vào `ce_control_library`)?

### 8. Approval Record
- **Decision / Selected Option / Approver / Role / Date / Reference:** `____________________________`

### 9. Acceptance Criteria
- Không thay đổi bất kỳ `framework_controls.id` hiện có; `0` dòng `is_implicit = 1` bị tự động chèn vào `ce_control_library`.

### 10. Implementation Boundary
- **Cho phép:** Áp dụng cơ chế bridge trong tầng đồng bộ. **KHÔNG cho phép:** Xóa hoặc đổi ID `framework_controls`.

### 11. Dependencies
- Phụ thuộc `BLK-01`.

---

## DECISION `CC-02` — Chính sách Grandfathering cho `12` dòng Live `rce` ở trạng thái `draft`
*(Tham chiếu `12_OPEN_ISSUES_AND_DECISIONS.md`: `BLK-05`)*

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Toàn bộ `12` dòng `risk_control_effectiveness` còn sống (thuộc `7` Risk: `1046, 1059, 1061, 1062, 1064, 1555, 2998`) hiện đều ở trạng thái `lifecycle_status = 'draft'`. Mô hình mới yêu cầu chỉ dữ liệu đã `APPROVED` mới được đồng bộ vào `rce`. Cần chốt cách xử lý `12` dòng live này để tránh nhảy điểm bất ngờ trong giai đoạn chuyển đổi.

### 3. Verified Facts
- `[VERIFIED FACT]` `12` dòng live RCE trên `7` Risk đều có `lifecycle_status = 'draft'` — Nguồn: `00_EXECUTIVE_SUMMARY.md §2`, `01_DATABASE_AUDIT.md §3`.

### 4. Business Impact
- Nếu ép loại bỏ `12` dòng `draft` ngay khi bật Control Management mới, điểm `current_risk`/`target_risk` của `7` Risk sống sẽ tăng đột ngột ngoài dự kiến.

### 5. Available Options
- **Option A (Khuyến nghị — Grandfathering + Shadow Reconciliation):** Giữ nguyên `12` dòng live này ở chế độ legacy grandfathering trong suốt Migration 4–5; chỉ chuyển sang quản trị theo `cm_*` khi Risk Owner/Risk Manager hoàn tất đánh giá và phê duyệt trên mô hình mới.
- **Option B — Force Re-assessment trước Cutover:** Bắt buộc đánh giá lại toàn bộ `7` Risk trước khi bật hệ thống mới.

### 6. Technical Recommendation
Chọn **Option A** để đảm bảo zero surprise score jumps tại thời điểm cutover.

### 7. Decision Required
- Phê duyệt Option A (grandfathering có kiểm soát) hay Option B (bắt buộc đánh giá lại 7 Risk trước cutover)?

### 8. Approval Record
- **Decision / Selected Option / Approver / Role / Date / Reference:** `____________________________`

### 9. Acceptance Criteria
- Báo cáo Shadow Mode (Migration 5) cho thấy `0` sai lệch ngoài dự kiến trên `7` Risk sống.

### 10. Implementation Boundary
- **Cho phép:** Giữ chế độ đồng tồn tại an toàn với `12` dòng legacy live. **KHÔNG cho phép:** Tự động đổi `draft` thành `approved` không có người duyệt.

### 11. Dependencies
- Phụ thuộc `BLK-02` và `CC-01`.

---

## DECISION `CC-03` — Quyền sở hữu, Versioning & Quy trình phê duyệt Control / Measure Catalog

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
`ce_control_library` hiện không có cột `version` và không có quy trình phê duyệt khi thêm/sửa Control, Measure, trọng số hay criticality. Cần chốt đơn vị chủ quản (Catalog Owner) và quy trình quản trị vòng đời Catalog cấp toàn MB.

### 3. Verified Facts
- `[VERIFIED FACT]` `ce_control_library` có `37` Control ISO/IEC 27001:2022, không có cột `version`, `control_objective`, `approved_by/at` — Nguồn: `02_CONTROL_ARCHITECTURE_AUDIT.md §1`, `05_DATABASE_DESIGN.md §1.1`.
- `[PROPOSED DESIGN]` `cm.catalog.manage` (`GLOBAL_ADMIN`, `RISK_MANAGER`) và `cm.catalog.approve` (`GLOBAL_ADMIN`, `CENTER_DIRECTOR`, SoD ≠ creator) — Nguồn: `11_RBAC_AUDIT_AND_DESIGN.md §2–§3`.

### 4. Business Impact
- Quyết định ai có quyền chuẩn hóa danh mục toàn MB và ngăn việc chỉnh sửa tự do làm sai lệch khung đánh giá liên đơn vị.

### 5. Available Options
- **Option A (Khuyến nghị):** Đơn vị Quản trị Rủi ro (`RISK_MANAGER`) làm chủ quản đề xuất (`cm.catalog.manage`); Lãnh đạo Trung tâm/CISO (`CENTER_DIRECTOR`/`GLOBAL_ADMIN`, ≠ người tạo) phê duyệt (`cm.catalog.approve`); mọi thay đổi cấu trúc tạo `version` mới có `effective_from`.
- **Option B:** Chỉ `GLOBAL_ADMIN` được tạo/sửa trực tiếp không qua bước phê duyệt riêng (không đáp ứng Maker–Checker SoD).

### 6. Technical Recommendation
Chọn **Option A** (Maker–Checker + Versioning + Effective Date).

### 7. Decision Required
- Xác nhận đơn vị chủ quản Control & Measure Catalog và phê duyệt quy trình Maker–Checker (`Option A`)?

### 8. Approval Record
- **Decision / Selected Option / Approver / Role / Date / Reference:** `____________________________`

### 9. Acceptance Criteria
- Catalog chỉ kích hoạt phiên bản mới khi có bản ghi `approved_by ≠ created_by` và audit trail đầy đủ.

### 10. Implementation Boundary
- **Cho phép:** Áp dụng vào đặc tả workflow & RBAC. **KHÔNG cho phép:** Tự động thay đổi dữ liệu `ce_control_library` hiện có.

### 11. Dependencies
- Liên kết với `CC-05` và `BLK-03D`.

---

## DECISION `CC-04` — Phạm vi triển khai (`Scope Taxonomy`) & Kế thừa Team (Option C)
*(Tham chiếu `12_OPEN_ISSUES_AND_DECISIONS.md`: `PROP-05`)*

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Thiết kế đề xuất 5 loại phạm vi cho `cm_control_implementations`: `ORGANIZATION`, `CENTER`, `TEAM`, `SYSTEM` (`assets`), `APPLICATION` (`projects`), kết hợp cơ chế kế thừa Team **Option C** (`INHERITED` / `OVERRIDDEN`). Hiện bảng `assets` mới có `5` dòng và `projects` mới có `1` dòng. Cần xác nhận phạm vi nào được kích hoạt ngay ở Phase 1.

### 3. Verified Facts
- `[VERIFIED FACT]` `centers` = `16`, `team` = `57`, `assets` = `5`, `projects` = `1` trong `mbriskdata` — Nguồn: `01_DATABASE_AUDIT.md §2`.
- `[VERIFIED FACT]` Mẫu kế thừa Team Option C đã được kiểm chứng trong `projects/mvp/` (`MvpProjectControlService` / `MvpProjectMeasureService`) — Nguồn: `13_SOURCE_TRACEABILITY.md L20`.

### 4. Business Impact
- Xác định mức độ chi tiết khi vận hành Control Implementation và tránh tạo scope mà hệ thống chưa có danh mục master đầy đủ.

### 5. Available Options
- **Option A (Khuyến nghị):** Hỗ trợ đủ 5 `scope_type` trong schema (`ORGANIZATION`, `CENTER`, `TEAM`, `SYSTEM`, `APPLICATION`) nhưng ưu tiên vận hành Phase 1 trên `ORGANIZATION` / `CENTER` / `TEAM` (nơi master data đã đầy đủ), mở rộng `SYSTEM`/`APPLICATION` khi danh mục `assets`/`projects` hoàn thiện; áp dụng Option C Team Inheritance cho toàn bộ Implementation.
- **Option B:** Chỉ hỗ trợ `CENTER` và `TEAM` trong schema (hạn chế mở rộng cho hệ thống/ứng dụng về sau).

### 6. Technical Recommendation
Chọn **Option A** để schema bền vững mà không bị nghẽn bởi master data `assets`/`projects` hiện còn ít.

### 7. Decision Required
- Phê duyệt 5 loại `scope_type` và lộ trình áp dụng (`Option A`) cùng cơ chế Option C Team Inheritance?

### 8. Approval Record
- **Decision / Selected Option / Approver / Role / Date / Reference:** `____________________________`

### 9. Acceptance Criteria
- Test case `REUSE-03` pass `100%`; mọi `scope_id` được kiểm tra tồn tại trên bảng master tương ứng.

### 10. Implementation Boundary
- **Cho phép:** Chốt danh mục `scope_type` cho schema `cm_control_implementations`. **KHÔNG cho phép:** Tự tạo synthetic `assets` hoặc `projects` trên `mbriskdata`.

### 11. Dependencies
- Không phụ thuộc quyết định trước đó.

---

## DECISION `CC-05` — RBAC `cm.*`, Maker–Checker SoD & Chính sách Lưu giữ Audit Bất biến

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Hệ thống dùng Unified RBAC (`roles → role_scopes → role_permissions → permissions`, `RBAC_UNIFIED_STRICT=true`, không dùng `permission_to_user`). Thiết kế đề xuất bổ sung `10` permission key `cm.*`, áp dụng Maker–Checker SoD (`approver_id ≠ assessor_id`) và tạo bảng `cm_audit_log` bất biến (có trigger chặn `UPDATE`/`DELETE`).

### 3. Verified Facts
- `[VERIFIED FACT]` Unified RBAC hiện có `12` roles, `137` permissions, `396` `role_scopes`, `411` `role_permissions`; `permission_log` và `rbac_menu_access_log` đã có trigger chặn `UPDATE`/`DELETE` — Nguồn: `01_DATABASE_AUDIT.md §2`, `11_RBAC_AUDIT_AND_DESIGN.md §1`.

### 4. Business Impact
- Bảo đảm phân tách nhiệm vụ (SoD), quyền chỉ đọc cho `AUDITOR`, và tính toàn vẹn kiểm toán (chống sửa/xóa lịch sử đánh giá OCE và đồng bộ CE).

### 5. Available Options
- **Option A (Khuyến nghị):** Phê duyệt bộ `10` quyền `cm.*` gắn theo ma trận vai trò trong `11_RBAC_AUDIT_AND_DESIGN.md §2`, bật Maker–Checker SoD cứng (cấm self-approval), giữ `AUDITOR` chỉ đọc, và tạo `cm_audit_log` bất biến (trigger chặn `UPDATE`/`DELETE`).
- **Option B:** Tái sử dụng hoàn toàn các quyền cũ (`add_new_controls`, `modify_controls`, `governance.view`) không thêm `cm.*` (Hạn chế: không tách biệt được quyền đánh giá Measure với quyền phê duyệt OCE/đồng bộ CE).

### 6. Technical Recommendation
Chọn **Option A** để đáp ứng kiểm toán và nguyên tắc tối thiểu đặc quyền trên Unified RBAC.

### 7. Decision Required
1. Phê duyệt ma trận `10` quyền `cm.*` và phân bổ vai trò tại `11_RBAC_AUDIT_AND_DESIGN.md §2`?
2. Xác nhận chính sách SoD cứng (`approver ≠ assessor`, `approver ≠ catalog_creator`) và thời hạn lưu giữ dữ liệu `cm_audit_log` / assessment history?

### 8. Approval Record
- **Decision / Selected Option / Approver / Role / Date / Reference:** `____________________________`

### 9. Acceptance Criteria
- Không sử dụng `permission_to_user`; mọi nỗ lực self-approval hoặc `UPDATE`/`DELETE` trên `cm_audit_log` đều bị chặn ở tầng ứng dụng và DB.

### 10. Implementation Boundary
- **Cho phép:** Chốt ma trận quyền và yêu cầu audit. **KHÔNG cho phép:** Chèn quyền vào bảng `permissions` hoặc sửa `role_permissions` trước Gate E.

### 11. Dependencies
- Là điều kiện tiên quyết cho `CC-03` và `BLK-03D`.
