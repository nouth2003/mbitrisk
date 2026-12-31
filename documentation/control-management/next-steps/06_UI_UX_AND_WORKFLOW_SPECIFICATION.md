# 06 — UI/UX & WORKFLOW SPECIFICATION (CONTROL MANAGEMENT)

**Ngày lập:** 2026-12-17  
**Phong cách thiết kế:** Đồng nhất với giao diện MBIT Risk Management System (Bootstrap / SimpleRisk layout + tiêu chuẩn cô lập như `projects/mvp/assets/css/mvp.css`), ưu tiên minh bạch trách nhiệm (Primary/Supporting Team), tách bạch trạng thái triển khai vs kiểm chứng vs hiệu quả OCE, và hỗ trợ Maker–Checker không thể nhầm lẫn.

---

## 1. Kiến trúc điều hướng & Ma trận 6 phân hệ màn hình

| Phân hệ | Đường dẫn đề xuất (Sau Gate E) | Quyền tối thiểu (`cm.*`) | Đối tượng sử dụng chính |
| :--- | :--- | :--- | :--- |
| **A. Control Catalog** | `/control-management/catalog/` | `cm.catalog.view` | Toàn bộ người dùng có quyền xem; `RISK_MANAGER` (tạo/sửa); `CENTER_DIRECTOR`/`GLOBAL_ADMIN` (duyệt) |
| **B. Control Detail** | `/control-management/catalog/detail.php?id=...` | `cm.catalog.view` | Risk Manager, Center Director, Auditor, Team Lead |
| **C. Control Implementation** | `/control-management/implementations/` | `cm.implementation.manage` (ghi) / `cm.catalog.view` (xem theo scope) | Team Lead, Asset Owner, Risk Manager |
| **D. OCE Assessment** | `/control-management/assessments/` | `cm.assessment.submit` (Maker) / `cm.assessment.approve` (Checker) | Team Lead, Risk Owner, Risk Team, Risk Manager, Center Director, `risk_approver_l2` |
| **E. Risk–Control Mapping** | `/control-management/risk-mappings/` (+ Tab trên Risk Detail) | `cm.risk_mapping.manage` / `cm.risk_mapping.approve` | Risk Owner, Team Lead, Risk Manager, `risk_approver_l2` |
| **F. Project Control** | `/projects/mvp/` (MVP cô lập) → tích hợp tab Enterprise Control (Phase 2) | `project.view` / `project.update` (+ `cm.*` ở Phase 2) | Project Owner, PM, Security Team, Risk Team |

---

## 2. Đặc tả chi tiết 6 nhóm màn hình nghiệp vụ

### A. Control Catalog (Danh mục kiểm soát tập trung)
- **Bộ lọc & Tìm kiếm:** Tìm kiếm toàn văn (`control_id`, `title`, `description`, `tags`, `threats`), lọc theo `Framework`, `Domain`, `Control Class`, `CSF Function`, `Capability`, `CIA`, `Approval Status` (`Draft`, `Review`, `Approved`, `Deprecated`), `Version`.
- **Bảng danh sách:** Hiển thị `Control ID`, `Title`, `Framework`, `Domain`, `Số Measures`, `Version / Effective Date`, `Owner`, `Approval Status` (badge màu chuẩn), `Số Implementations active`, `Số Risks đang dùng`.
- **Hành động quản trị:**
  - `Tạo mới Control` / `Tạo phiên bản mới` (`cm.catalog.manage`): mở form tạo bản nháp `Draft`, **không** tự động sửa bản `Approved` đang hiệu lực.
  - `Gửi phê duyệt` (`Draft → Review`).
  - `Phê duyệt / Từ chối` (`cm.catalog.approve`): nút ẩn hoặc vô hiệu hóa kèm tooltip SoD nếu `current_user_id === created_by`.
  - `Ngừng áp dụng (Deprecate)`: chặn nếu còn Implementation `active` mà chưa xác nhận kế hoạch thay thế.

### B. Control Detail (Chi tiết Control & Bức tranh 360°)
- **Header KPI:** `Control ID`, `Version`, `Approval Status`, `Effective Date`, `Control Objective`, `Owner`, `AI Summary` & `Implementation Guidance` (collapsible).
- **Tab 1 — Measures cấu thành:** Danh sách `cm_control_measure_map` hiển thị `Measure Code`, `Measure Name`, `Criticality` (`normal`/`high`/`critical`), `Mandatory`, `Weight_L`, `Weight_I`, `Gate Cap` (hiển thị từ policy hiện hành), `Effective Date`. Cho phép so sánh diff trọng số giữa các phiên bản.
- **Tab 2 — Implementations theo phạm vi:** Bảng danh sách tất cả `cm_control_implementations` theo `Scope Type` (`ORGANIZATION`/`CENTER`/`TEAM`/`SYSTEM`/`APPLICATION`), `Primary Team`, `Supporting Teams`, `Tiến độ triển khai Measures (X/Y IMPLEMENTED)`, `OCE kỳ gần nhất (Final OCE_L / OCE_I)`.
- **Tab 3 — Related Risks:** Danh sách toàn bộ Risk đang ánh xạ tới Control này (`Risk Code`, `Stage: Current/Target`, `Coverage_L/I`, `Applied OCE_L/I`, `Sync Status`).
- **Tab 4 — Related Projects:** Danh sách các Project đang sử dụng Control (từ `mvp_project_risk_controls` và `cm_control_implementations` `scope_type='APPLICATION'`).
- **Tab 5 — Version & Audit History:** Lịch sử phiên bản bất biến (`cm_audit_log`), ai tạo, ai duyệt, ngày hiệu lực.

### C. Control Implementation (Triển khai thực tế & Phân công Team Option C)
- **Tạo / Chọn Control Implementation:** Chọn Control `Approved` từ Catalog → chọn `Scope Type` (`ORGANIZATION`, `CENTER`, `TEAM`, `SYSTEM`, `APPLICATION`) & `Scope ID` (dropdown chỉ hiển thị đối tượng nằm trong `role_scopes` của người dùng) → chọn `Primary Team` (bắt buộc 1) & `Supporting Teams` (0..N, tự động lọc trùng với Primary Team) → chọn `Assessment Cycle` & `Next Review Date`.
- **Quản lý Measure Implementation & Team Inheritance (Option C):**
  - Bảng Measures hiển thị rõ: `Measure Name`, `Applicability`, `Owner Team` kèm badge **`INHERITED`** (xanh nhạt) hoặc **`OVERRIDDEN`** (cam), `Implementation Status` (`NOT_IMPLEMENTED`, `IN_PROGRESS`, `IMPLEMENTED`, `NOT_APPLICABLE`), `Planned Date`, `Actual Date`, `Validation Status` (`PENDING`, `VALIDATED`, `FAILED`), `Evidence Count`, `Exception Badge`.
  - **Cảnh báo trực quan khi đổi Primary Team của Control:** Modal xác nhận liệt kê chính xác: *"Sẽ tự động cập nhật `N` Measure đang ở chế độ `INHERITED`; giữ nguyên `M` Measure đang ở chế độ `OVERRIDDEN`."*
  - Nút thao tác trên từng Measure: `Override Team` (chuyển `OVERRIDDEN`) và `Khôi phục kế thừa (Restore Inheritance)` (trả về `INHERITED`).
- **Tách bạch trạng thái UI (Bắt buộc):** Không bao giờ gộp cột `Implementation Status` và `Validation Status`. Khi một Measure là `IMPLEMENTED` nhưng `Validation Status = PENDING`, hiển thị rõ nhãn cảnh báo *"Đã triển khai — Chưa kiểm chứng (OCE chưa được tính là Validated)"*.
- **Quản lý Evidence & Findings:** Upload file bằng chứng (kiểm tra định dạng, dung lượng, hiển thị SHA-256), ghi nhận `Findings` khi kiểm chứng `FAILED`, hoặc gắn `Approved Exception` (hiển thị ngày hết hạn đếm ngược).

### D. OCE Assessment (Đánh giá hiệu quả kiểm soát theo kỳ)
- **Màn hình chấm điểm Measure (`cm_measure_assessments`):**
  - Chọn kỳ đánh giá (`assessment_period`, ví dụ `2026-Q4`).
  - Với từng Measure: chọn `Assessment State` (`VALIDATED`, `NOT_IMPLEMENTED`, `FAILED`, `NOT_ASSESSED`, `NOT_APPLICABLE`, `APPROVED_EXCEPTION`), nhập `OCE_L` và `OCE_I` theo thang chuẩn (`0.1 / 0.3 / 0.5 / 0.7 / 0.9`; tự động khóa = `0.0` nếu `NOT_IMPLEMENTED`/`FAILED`/`NOT_ASSESSED`), nhập `DE %` (gắn nhãn rõ *"Chỉ tham khảo — không tham gia công thức CE"*), đính kèm bằng chứng bắt buộc (nếu `OCE > 0.70` mà không có bằng chứng, UI + Server chặn nút `Submit`).
- **Bảng tổng hợp Control-Level OCE (Real-time Preview trước khi Submit/Approve):**
  - Hiển thị minh bạch từng bước tính toán:
    1. `Weighted_OCE_L` & `Weighted_OCE_I` (kèm bảng phân rã `weight × OCE / Σw`).
    2. `Critical Measure Gate`: tô đỏ các Measure trọng yếu kích hoạt Gate (`gate_triggered_measure_ids_json`), hiển thị `Gate_L` / `Gate_I` từ `cm_gate_policy_rules`.
    3. `Final_OCE_L = min(Weighted_OCE_L, Gate_L)` và `Final_OCE_I = min(Weighted_OCE_I, Gate_I)`.
    4. Cảnh báo chặn duyệt nếu `INCOMPLETE_ASSESSMENT` (`Σw = 0`) hoặc có Exception đã hết hạn.
- **Luồng Maker–Checker:**
  - `Maker` (`cm.assessment.submit`): `Draft → Submitted`.
  - `Checker` (`cm.assessment.approve`, bắt buộc `approver_id ≠ assessor_id`): `Submitted → Approved` (đóng băng snapshot bất biến) hoặc `Rejected` (bắt buộc nhập lý do).
- **Assessment History:** Cho phép xem lại mọi kỳ trước (`2026-Q1`, `Q2`, `Q3`...) dạng chỉ đọc, giữ nguyên trọng số và kết quả tại thời điểm duyệt.

### E. Risk–Control Mapping (Ánh xạ đa Risk & Applied OCE)
- **Hai góc nhìn đối xứng:**
  - Từ màn hình **Risk Detail** (tab *Control Management*): thấy toàn bộ Control Implementations đang xử lý Risk này, tách 2 tab rõ ràng **`Current Controls`** và **`Target / Planned Controls`**.
  - Từ màn hình **Risk–Control Mapping Matrix**: quản lý tập trung tất cả cặp `(Risk, Control Implementation, Stage)`.
- **Thông tin hiển thị trên từng dòng Mapping:** `Risk Code`, `Control Title`, `Implementation Scope`, `Stage (Current/Target)`, `Applicability`, `Control-Level OCE (L/I)` (chỉ lấy từ `cm_control_assessments` đã `approved` & còn hạn), `Coverage_L / Coverage_I` (hiển thị theo phương án được duyệt tại `BLK-03C`), `Applied OCE_L / OCE_I`, `Justification` (bắt buộc nếu `Coverage < 1.0` hoặc `not_applicable`), `Risk-Specific Evidence`, `Sync Status` (`Not Synced` / `Shadow Ready` / `Synced to RCE`).
- **Cảnh báo bảo vệ Current/Target & Treatment:** Nếu Risk có treatment `accept`/`transfer` và người dùng cố gán `stage = target`, UI cảnh báo sớm trước khi DB trigger (`rce_treatment_guard_planned_*`) chặn.

### F. Project Control Management (Phương án C: Catalog + Project-Local)
- **Phạm vi MVP hiện hữu (`code-mbrisk/projects/mvp/`):** Giữ nguyên luồng đã kiểm chứng `Project Overview → Project Risks → Primary Controls (LIBRARY / PROJECT_LOCAL) → Measures (INHERITED / OVERRIDDEN) → Primary / Supporting Teams → Audit Trail`.
- **Mở rộng Phase 2 (sau khi hoàn tất Enterprise CM):**
  - Bổ sung trạng thái triển khai, Evidence và OCE Assessment trực tiếp cho các Catalog-based Project Controls (`scope_type = 'APPLICATION'`).
  - Bổ sung nút **"Đề xuất đưa vào Enterprise Catalog"** trên các `PROJECT_LOCAL` Control (tạo Promotion Request gửi `RISK_MANAGER`, không tự động chèn vào `ce_control_library`).

---

## 3. Quy tắc UX an toàn & Xử lý lỗi đồng thời

1. **Chống TOCTOU (`409 Conflict`):** Mọi form chỉnh sửa/duyệt gửi kèm `row_version` ẩn; nếu bản ghi đã bị người khác cập nhật, UI hiển thị banner cảnh báo *"Dữ liệu đã thay đổi bởi người dùng khác — Vui lòng tải lại trước khi lưu"* thay vì ghi đè.
2. **Fail-Closed UI + Server:** Ẩn nút theo quyền `cm.*` chỉ để hỗ trợ UX; mọi endpoint API/POST đều xác thực lại `rbac_can()`, `role_scopes`, SoD, và `validate_csrf_token()` phía server.
3. **Chế độ Chỉ đọc cho `AUDITOR`:** Toàn bộ form/nút ghi bị vô hiệu hóa; `AUDITOR` chỉ thấy dữ liệu, bằng chứng (`cm.evidence.view`), báo cáo (`cm.reports.cross_center`) và `cm_audit_log`.
