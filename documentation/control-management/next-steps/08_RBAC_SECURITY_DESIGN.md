# 08 — RBAC, SECURITY & IMMUTABLE AUDIT DESIGN

**Ngày lập:** 2026-12-17  
**Cơ sở đối chiếu:** `business-approval/06_CROSS_CUTTING_BUSINESS_DECISIONS.md` (`CC-05`), `technical-design/11_RBAC_AUDIT_AND_DESIGN.md`, `code-mbrisk/includes/rbac_unified.php`, `code-mbrisk/includes/rbac_scope.php`, `code-mbrisk/includes/rbac_sod.php`, `code-mbrisk/projects/mvp/includes/authorization.php`.  
**Ranh giới an toàn:** Thiết kế này ở trạng thái **`PENDING APPROVAL (CC-05 & Gate D/E)`** — **KHÔNG** chèn quyền vào `permissions`, **KHÔNG** sửa `role_permissions` hay `role_scopes` trong giai đoạn hiện tại.

---

## 1. Nguyên tắc nền tảng (Unified RBAC Strict Mode)

1. **Một hệ thống phân quyền duy nhất:** Mọi kiểm tra quyền Control Management đi qua `rbac_can(int $user_id, string $permission)` và `get_user_scope(int $user_id)` trên bảng `roles → role_scopes → role_permissions → permissions` với `RBAC_UNIFIED_STRICT = true`.
2. **Cấm sử dụng `permission_to_user`:** Không đọc, không ghi, không fallback sang bảng legacy `permission_to_user` (`2,058` dòng).
3. **Fail-Closed Authorization:** Mọi endpoint UI và JSON API đều mặc định từ chối (`403 Forbidden`) nếu thiếu phiên đăng nhập, thiếu quyền `cm.*`, vượt `role_scopes`, hoặc vi phạm SoD.

---

## 2. Permission Matrix & Role Matrix (10 quyền `cm.*` theo `CC-05`)

| # | Permission Key (`permissions.key`) | Mục đích nghiệp vụ | Phạm vi dữ liệu (`Scope`) | Các Role được cấp (Đề xuất `CC-05`) | Ghi chú SoD / Bảo mật |
| :-: | :--- | :--- | :--- | :--- | :--- |
| 1 | `cm.catalog.view` | Xem Control Catalog, Measure Catalog, lịch sử phiên bản | `GLOBAL` (Read-only) | Tất cả role có `governance.view` hoặc `riskmanagement` + `AUDITOR` | Chỉ đọc |
| 2 | `cm.catalog.manage` | Tạo/sửa bản nháp Control, Measure, Weight_L/I, mapping | `GLOBAL` | `GLOBAL_ADMIN`, `RISK_MANAGER` | Maker — không tự duyệt bản ghi mình tạo |
| 3 | `cm.catalog.approve` | Phê duyệt/từ chối phiên bản Catalog, Measure, Weight, Gate override | `GLOBAL` | `GLOBAL_ADMIN`, `CENTER_DIRECTOR` | Checker — bắt buộc `approved_by <> created_by` |
| 4 | `cm.implementation.manage` | Khởi tạo/cập nhật Control Implementation, Supporting Teams, Measure Status, Team Override | `CENTER` / `TEAM` | `GLOBAL_ADMIN`, `RISK_MANAGER`, `TEAM_LEAD`, `ASSET_OWNER` | Bị giới hạn bởi `role_scopes` |
| 5 | `cm.assessment.submit` | Tạo bản nháp Measure Assessment, upload Evidence, Submit | `CENTER` / `TEAM` | `TEAM_LEAD`, `RISK_OWNER`, `RISK_TEAM`, `ASSET_OWNER` | Maker — không được tự duyệt |
| 6 | `cm.assessment.approve` | Kiểm chứng, duyệt/từ chối Measure & Control OCE Assessment | `CENTER` / `GLOBAL` | `RISK_MANAGER`, `CENTER_DIRECTOR`, `risk_approver_l2` | Checker — bắt buộc `approver_id <> assessor_id` |
| 7 | `cm.risk_mapping.manage` | Tạo/sửa Risk–Control Mapping, đề xuất Coverage & giải trình | Risk Scope ∩ Impl Scope | `RISK_OWNER`, `TEAM_LEAD`, `RISK_MANAGER` | Phải có quyền trên cả Risk và Implementation |
| 8 | `cm.risk_mapping.approve` | Phê duyệt Risk–Control Mapping, Applied OCE & kích hoạt CE Adapter | Risk Scope | `RISK_MANAGER`, `risk_approver_l2` | Checker — `approved_by <> submitted_by` |
| 9 | `cm.evidence.view` | Xem và tải xuống tệp bằng chứng (`cm_evidence_attachments`) | `CENTER` / `TEAM` / `GLOBAL` | Các role trong phạm vi + `AUDITOR` (`GLOBAL` read-only) | Chặn IDOR bằng kiểm tra scope + stream proxy |
| 10 | `cm.reports.cross_center` | Xem báo cáo tổng hợp Control/OCE liên Trung tâm & `cm_audit_log` | `GLOBAL` / `CENTER` | `GLOBAL_ADMIN`, `RISK_MANAGER`, `AUDITOR`, `CENTER_DIRECTOR` | `AUDITOR` chỉ đọc toàn bộ |

> **Ghi chú bắt buộc xử lý trước Gate D (`DISC-06`):** `11_RBAC_AUDIT_AND_DESIGN.md:5` ghi nhận `12 active roles` nhưng mới liệt kê `11` role slugs (`GLOBAL_ADMIN`, `RISK_MANAGER`, `AUDITOR`, `USER`, `TEAM_LEAD`, `CENTER_DIRECTOR`, `ASSET_OWNER`, `RISK_TEAM`, `RISK_OWNER`, `risk_reviewer_l1`, `risk_approver_l2`). Trước Migration 1, bắt buộc truy vấn `SELECT id, slug, name FROM roles` trên `mbriskdata` để xác định chính xác role thứ 12 và chốt ma trận phân quyền cho role này (mặc định fail-closed: không gán quyền ghi).

### Tóm tắt chế độ `AUDITOR` (Read-Only tuyệt đối)
- **Được cấp:** `cm.catalog.view`, `cm.evidence.view`, `cm.reports.cross_center`.
- **Cấm tuyệt đối:** Mọi quyền ghi/duyệt (`*.manage`, `*.submit`, `*.approve`), phù hợp với cặp xung đột SoD trong `includes/rbac_sod.php` (`AUDITOR|RISK_OWNER`, `AUDITOR|RISK_MANAGER`, `AUDITOR|TEAM_LEAD`).

---

## 3. Scope Matrix (`role_scopes` ↔ Control Implementation Scope)

| `role_scopes.scope_type` của User | `ORGANIZATION` (`0`) | `CENTER` (`center_id`) | `TEAM` (`team_id`) | `SYSTEM` (`asset_id`) | `APPLICATION` (`project_id`) |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **`GLOBAL`** | Xem / Quản trị (theo quyền `cm.*`) | Xem / Quản trị | Xem / Quản trị | Xem / Quản trị | Xem / Quản trị |
| **`CENTER` (C)** | Chỉ xem Catalog/Impl cấp ORG | Xem / Quản trị nếu `scope_id = C` | Xem / Quản trị nếu Team thuộc Center `C` | Xem / Quản trị nếu Asset thuộc Center `C` | Xem / Quản trị nếu Project thuộc Center `C` |
| **`TEAM` (T)** | Chỉ xem Catalog/Impl cấp ORG | Chỉ xem Impl cấp Center cha (nếu tham gia) | Xem / Quản trị nếu `scope_id = T` hoặc `T` nằm trong `cm_implementation_teams` | Chỉ thao tác nếu `T` là Primary/Supporting Team | Chỉ thao tác nếu `project_in_user_scope()` = true và `T` tham gia |

- **Supporting Teams:** Một thành viên thuộc Supporting Team có quyền xem Implementation và cập nhật các Measure mà Team đó được gán `owner_team_id` (khi `OVERRIDDEN`), nhưng **không** có quyền đổi Primary Team của Control Implementation.

---

## 4. Maker–Checker & Segregation of Duties (SoD)

| Quy trình | Maker | Checker | Ràng buộc kỹ thuật bắt buộc (App + DB) |
| :--- | :--- | :--- | :--- |
| **Phê duyệt Catalog / Measure / Weight (`CC-03`, `BLK-03D`)** | `cm.catalog.manage` | `cm.catalog.approve` | `approved_by <> created_by`; chặn self-approval ngay cả với `GLOBAL_ADMIN` trừ khi có cơ chế break-glass được log rõ (đề xuất: **không cho phép** self-approval) |
| **Phê duyệt Measure & Control OCE (`CC-05`)** | `cm.assessment.submit` | `cm.assessment.approve` | `approver_id <> assessor_id` trên `cm_measure_assessments`; `approved_by <> submitted_by` trên `cm_control_assessments` |
| **Phê duyệt Risk–Control Mapping & CE Sync** | `cm.risk_mapping.manage` | `cm.risk_mapping.approve` | `approved_by <> submitted_by` trên `cm_risk_control_mappings` và `cm_risk_control_assessments` |
| **Phê duyệt Ngoại lệ (`BLK-03B`)** | `create_exception` | `approve_exception` (`RISK_MANAGER` / `CENTER_DIRECTOR` / `CISO`) | `exception_approver_id <> requester_id`; bắt buộc có ngày hết hạn + compensating control |
| **Tích hợp `rbac_sod.php`** | Toàn hệ thống | Governance | Không gán đồng thời role xung đột trên cùng user/scope; khuyến nghị bật `RBAC_SOD_MODES = HARD` hoặc `GRADUAL` cho các quyền `cm.*` |

---

## 5. Bảo mật API, Chống tấn công & Kiểm soát Truy cập Bằng chứng

1. **CSRF Protection:** Bắt buộc xác thực `validate_csrf_token()` cho mọi form POST và header `X-CSRF-Token` cho mọi API ghi (`POST`/`PUT`/`PATCH`/`DELETE`), nhất quán với `projects/mvp/includes/authorization.php`.
2. **IDOR Protection:** Mọi endpoint nhận `implementation_id`, `measure_id`, `assessment_id`, `mapping_id`, `evidence_id` đều phải truy vấn đối tượng đích và kiểm tra `user_can_access_scope($uid, $entity->scope_type, $entity->scope_id)` trước khi trả dữ liệu hoặc ghi; trả `403`/`404` đồng nhất để không lộ sự tồn tại của đối tượng ngoài scope.
3. **SQL Injection Protection:** 100% truy vấn sử dụng PDO Prepared Statements với parameter binding; tuyệt đối không nội suy biến vào SQL (`ORDER BY`/filter whitelist cứng).
4. **Concurrency / Anti-TOCTOU:** Mọi thao tác cập nhật/duyệt thực thi trong `DB Transaction` với `SELECT ... FOR UPDATE` hoặc `UPDATE ... WHERE id = :id AND row_version = :v AND workflow_status = :expected_status`, trả `409 Conflict` khi đụng độ.
5. **Evidence Access Control (`cm_evidence_attachments`):**
   - Lưu file ngoài webroot (không truy cập trực tiếp qua URL tĩnh).
   - Whitelist MIME & extension (PDF, PNG, JPG, XLSX, DOCX, TXT, CSV), giới hạn kích thước, quét/kiểm tra magic bytes, tính `sha256_checksum` khi upload.
   - Endpoint tải file (`/api/cm/evidence/download.php?id=...`) bắt buộc kiểm tra: phiên đăng nhập + `rbac_can($uid, 'cm.evidence.view')` + quyền phạm vi trên Implementation/Risk cha + ghi nhận sự kiện tải xuống (nếu bật audit truy cập nhạy cảm); luôn trả `Content-Disposition: attachment` + `X-Content-Type-Options: nosniff`.

---

## 6. Thiết kế Immutable Audit (`cm_audit_log`)

- **Phạm vi ghi nhận bắt buộc:**
  - Catalog Created / Updated / Versioned / Approved / Deprecated.
  - Measure Created / Updated / Weight or Criticality Changed.
  - Implementation Created / Scope Changed / Primary or Supporting Team Changed / Option C Cascade & Override.
  - Measure Implementation Status Changed.
  - Evidence Uploaded / Verified / Archived.
  - Assessment Created / Submitted / Approved / Rejected / Superseded.
  - Exception Requested / Approved / Expired (auto-revert).
  - Risk–Control Mapping Created / Updated / Approved.
  - CE Adapter Sync (`CE_SYNC`) & Shadow Calculation Audit.
  - RBAC-sensitive actions (thông qua `rbac_scope_audit` & `permission_log` hiện hữu).
- **Cơ chế chống giả mạo (Tamper-Proof):**
  - Bảng `cm_audit_log` chỉ cho phép `INSERT`.
  - Tạo 2 MariaDB triggers: `trg_cm_audit_log_no_update` (`BEFORE UPDATE`) và `trg_cm_audit_log_no_delete` (`BEFORE DELETE`) gọi `SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cm_audit_log is immutable'` (cùng chuẩn với `permission_log` và `rbac_menu_access_log`).
  - Không sửa, không xóa `audit_log`, `ce_change_log`, `ce_effectiveness_audit_log`, `target_risk_audit_log`.
  - Chính sách lưu giữ (Retention Policy, ví dụ tối thiểu 5 năm theo quy định ngân hàng) cần được chốt chính thức trong `CC-05`.
