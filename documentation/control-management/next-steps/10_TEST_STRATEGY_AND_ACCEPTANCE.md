# 10 — TEST STRATEGY & ACCEPTANCE CRITERIA

**Ngày lập:** 2026-12-17  
**Cơ sở đối chiếu:** `technical-design/10_TEST_PLAN.md` (20 test cases gốc), `code-mbrisk/tests/mvp_project_controls_test.php`, `code-mbrisk/tests/ce_*.php`, `code-mbrisk/tests/rbac_*.php`, `code-mbrisk/tests/project_*.php`.  
**Môi trường kiểm thử bắt buộc:** Cơ sở dữ liệu cô lập `mbrisk_test123` (tuyệt đối không chạy test ghi dữ liệu trên `mbriskdata`).  
**Quy tắc trung thực trạng thái:** Tuyệt đối phân biệt 5 trạng thái (`Test Designed` → `Test Ready` → `Test Executed` → `Test Passed` → `UAT Approved`). **Không báo `Test Passed`** cho bất kỳ kịch bản nào chưa thực sự thực thi.

---

## 1. Ma trận bao phủ kiểm thử toàn diện (27 nhóm kịch bản bắt buộc)

| # | Nhóm kiểm thử | Mã liên kết (`10_TEST_PLAN.md` / Repo) | Loại Test | Kịch bản kiểm chứng cốt lõi | Trạng thái hiện tại |
| :-: | :--- | :--- | :---: | :--- | :---: |
| 1 | **Control Catalog CRUD** | `CM-CAT-01` | AUTO | Tạo/sửa/xem bản nháp Catalog trên `ce_control_library` mở rộng; chặn xóa cứng khi đang có Implementation `active`; 37 controls cũ nguyên vẹn. | `Test Designed` |
| 2 | **Catalog Versioning** | `CM-CAT-02`, `CT-03` | AUTO | Thay đổi cấu trúc/trọng số tạo `version + 1` với `effective_from`; kỳ Assessment đã duyệt theo phiên bản cũ không bị đổi kết quả. | `Test Designed` |
| 3 | **Maker–Checker (Catalog & OCE)** | `CM-SOD-01` | AUTO | Chặn self-approval (`approved_by === created_by` hoặc `approver_id === assessor_id`) ở cả App và DB layer. | `Test Designed` |
| 4 | **Multiple Measures per Control** | `REUSE-01` | AUTO | 1 Control gồm N Measures; 1 Measure tái sử dụng ở 2 Controls với `weight_l`/`weight_i` và `criticality` khác nhau. | `Test Designed` |
| 5 | **Weight Calculation (`Weight_L/I`)** | `OCE-01..04` | AUTO | Trọng số không đều (`OCE_L ≠ OCE_I`), `w_I = 0`, `Σw = 0` → `0.0000` + `INCOMPLETE_ASSESSMENT` (chặn duyệt), `NOT_IMPLEMENTED` giữ ở mẫu số với `0.0`. | `Test Designed` *(Blocked by `BLK-03D`)* |
| 6 | **Critical Measure Gate** | `GATE-01..03`, `GATE-05` | AUTO | Toàn bộ `VALIDATED` → không cap; critical `NOT_IMPLEMENTED`/`FAILED` → cap theo policy; `NOT_ASSESSED` → cap theo policy; nhiều critical → `min(cap)` độc lập từng trục L/I. | `Test Designed` *(Blocked by `BLK-03A`)* |
| 7 | **Approved Exception** | `GATE-04` | AUTO + UAT | Exception hợp lệ (`document_exceptions`, compensating control, SoD) nới/miễn Gate theo policy; tự động hết hạn & hoàn nguyên khi quá `exception_expires_at`. | `Test Designed` *(Blocked by `BLK-03B`)* |
| 8 | **Coverage Calculation** | `REUSE-02`, `RCM-01`, `RCM-03` | AUTO | Áp dụng công thức Coverage theo phương án được duyệt (`BLK-03C`); chặn `coverage = 0` cho `applicable`; chặn `coverage < 1.0` thiếu `justification`. | `Test Designed` *(Blocked by `BLK-03C`)* |
| 9 | **Team Inheritance (Option C)** | `REUSE-03` / `mvp_project_controls_test.php` | AUTO | Measure mới mặc định `INHERITED` theo Primary Team của Control. | `Test Ready` (MVP) / `Test Designed` (Enterprise) |
| 10 | **Team Override (Option C)** | `REUSE-03` / `mvp_project_controls_test.php` | AUTO | `overridePrimary()` chuyển `OVERRIDDEN`; `restoreInheritance()` đưa về `INHERITED`. | `Test Ready` (MVP) / `Test Designed` (Enterprise) |
| 11 | **Parent Primary Team Change** | `REUSE-03` / `mvp_project_controls_test.php` | AUTO | Đổi Primary Team của Control trong 1 transaction chỉ cập nhật Measure `INHERITED`, bảo toàn `OVERRIDDEN`, ghi `cm_audit_log` từng dòng. | `Test Ready` (MVP) / `Test Designed` (Enterprise) |
| 12 | **Primary / Supporting Teams** | `CM-TEAM-01` / `mvp_project_controls_test.php` | AUTO | Chính xác 1 Primary Team + 0..N Supporting Teams; `UNIQUE (implementation_id, team_id)` chặn 1 Team đóng cả 2 vai trò. | `Test Ready` (MVP) / `Test Designed` (Enterprise) |
| 13 | **Multiple Scope Types** | `CM-SCOPE-01` | AUTO | Tạo & kiểm tra `scope_type` (`ORGANIZATION`, `CENTER`, `TEAM`, `SYSTEM`, `APPLICATION`) đối chiếu master tables (`centers`, `team`, `assets`, `projects`). | `Test Designed` *(Blocked by `CC-04`)* |
| 14 | **Project-local Control** | `mvp_project_controls_test.php` | AUTO | Tạo/sửa `PROJECT_LOCAL` trong `mvp_project_risk_controls` mà không ghi vào `ce_control_library`. | `Test Ready` (MVP — chưa chạy trong phiên sandbox) |
| 15 | **Catalog-based Project Control** | `mvp_project_controls_test.php` | AUTO | Gán `LIBRARY` từ `ce_control_library WHERE status='active'`, lưu `snapshot_json`, chặn sửa trực tiếp bản Catalog. | `Test Ready` (MVP — chưa chạy trong phiên sandbox) |
| 16 | **Multiple Risks per Control** | `REUSE-02` | AUTO | 1 Control Implementation ánh xạ tới ≥ 2 Risks với `Coverage` và `Applied OCE` độc lập nhau. | `Test Designed` |
| 17 | **Multiple Controls per Risk** | `CM-MULTI-01` | AUTO | 1 Risk có ≥ 2 Controls đồng bộ sang `rce`, kiểm chứng CE Pipeline áp đúng `ρ = 0.7`, `α = 0.5`, `CE_TOTAL_CAP = 0.95`. | `Test Designed` |
| 18 | **Risk–Control Applied OCE** | `RCM-01..03` | AUTO | `not_applicable` bị loại khỏi `rce`; `cm_control_assessments` hết hạn hoặc chưa duyệt bị chặn sync (`RCM-02`). | `Test Designed` |
| 19 | **Current / Target Isolation** | `CT-01`, `CT-02` | AUTO | Measure/Control ở `stage='target'` không bao giờ làm thay đổi `rce.status='current'` hay `current_risk`; khi `planned` rỗng Target mirror Current; trigger `accept`/`transfer` chặn `planned`. | `Test Designed` *(Blocked by `BLK-02`)* |
| 20 | **CE Adapter & Bridge** | `CM-ADP-01` | AUTO | Đồng bộ qua `framework_control_id` (`CC-01`); kiểm tra idempotency bằng `sync_hash`; `uses_de = false`; không tạo CE Engine thứ 2. | `Test Designed` *(Blocked by `CC-01`)* |
| 21 | **Shadow Calculation (598 Risks)** | `CM-SHD-01` | AUTO + UAT | So sánh toàn bộ 598 Risks (bao gồm 7 Risks có 12 dòng `rce` live `draft` grandfathered theo `CC-02`); `0` delta ngoài dự kiến trước khi bật live sync. | `Test Designed` *(Blocked by M5)* |
| 22 | **Legacy Orphan Separation** | `CM-LEG-01` | AUTO | Xác nhận sau Migration 0–5: `1,316` `rce` orphan, `200` `risk_controls`, `37` cặp translation, `2` `project_risks` (Project 937) còn nguyên vẹn và không lọt vào `cm_*`. | `Test Designed` *(Blocked by `BLK-01`, `BLK-04A/B/C`)* |
| 23 | **RBAC & Security (IDOR/CSRF/SQLi)** | `CM-SEC-01` | AUTO | Kiểm tra đủ 10 quyền `cm.*` qua Unified RBAC (`permission_to_user` bị bỏ qua), `AUDITOR` chỉ đọc, `role_scopes` chặn IDOR, chặn thiếu CSRF token, kiểm tra SQLi & quyền tải Evidence (`cm.evidence.view`). | `Test Designed` *(Blocked by `CC-05`)* |
| 24 | **Immutable Audit (`cm_audit_log`)** | `CM-AUD-01` | AUTO | Mọi thao tác ghi đều sinh `cm_audit_log` kèm `operation_id`/`before_json`/`after_json`; câu lệnh `UPDATE` và `DELETE` trực tiếp bị MariaDB trigger chặn với `SQLSTATE '45000'`. | `Test Designed` *(Blocked by `CC-05`)* |
| 25 | **Concurrent Updates (TOCTOU)** | `CONC-01` | AUTO | 2 phiên đồng thời duyệt cùng 1 Assessment hoặc sửa cùng 1 Mapping → phiên thứ 2 nhận `409 Conflict`; retry sync trả no-op nhờ `sync_hash`. | `Test Designed` |
| 26 | **Rollback & Restore Drill** | `CM-RBK-01` | MANUAL / AUTO | Thực diễn restore `mariadb-dump` M0 trên DB cô lập; rollback từng Migration M1–M5 không làm mất dữ liệu lõi; tắt feature flag M5 trả hệ thống về trạng thái trước sync. | `Test Designed` |
| 27 | **Regression Suites hiện hữu** | `REG-01` (`ce_pipeline_hardening_test.php`, `ce_aggregation_test.php`, `project_management_page_test.php`, `risk_id_invariant_test.php`, `rbac_production_readiness_test.php`, `mvp_project_controls_test.php`) | AUTO | 100% suite hiện hữu giữ nguyên hành vi. *(Ghi chú `DISC-07`: tách biệt `ce_pipeline_phase4_test.php` đang assert raw `0.75` thay vì safeguarded `ρ=0.7, α=0.5`, không tự sửa trước Gate E; lưu ý `project_risk_integration_test.php` hiện fail tại check orphan của Project 937 theo `BLK-04C`.)* | `Test Ready` (chưa thực thi trong phiên sandbox) |

---

## 2. Điều kiện chuyển trạng thái & Nghiệm thu UAT

1. **Từ `Test Designed` → `Test Ready`:** Hoàn tất Gate A–E (Dev/Test Only), cài đặt code/migration trên `mbrisk_test123`, viết đầy đủ PHP test scripts.
2. **Từ `Test Ready` → `Test Executed` → `Test Passed`:** Thực thi 100% kịch bản tự động trên `mbrisk_test123`, lưu log kết quả, 0 lỗi `CRITICAL`/`HIGH`.
3. **Từ `Test Passed` → `UAT Approved`:** Hoàn tất Shadow Calculation trên 598 Risks, Risk Manager + Center Director + Auditor nghiệm thu kịch bản UAT (bao gồm `GATE-04`, Maker–Checker, Evidence, Reporting), ký biên bản UAT trước khi xin **Go-Live Approval** độc lập cho Production.
