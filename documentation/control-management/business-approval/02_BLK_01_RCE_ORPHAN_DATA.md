# 02 — Decision Dossier: BLK-01 — Legacy `risk_control_effectiveness` Orphan Data

## Decision ID & Title
**`BLK-01` — Chính sách quản trị và xử lý 1.316 bản ghi `risk_control_effectiveness` orphan**

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
`risk_control_effectiveness` (RCE) là bảng đầu vào duy nhất cho CE Pipeline hiện hành (`phase4_unified`). Tuy nhiên, kiểm toán DB thực tế cho thấy `1.316` / `1.328` bản ghi (`99,1%`) đang trỏ tới `risk_id` đã bị xóa khỏi bảng `risks`, và `1.304` bản ghi (`98,2%`) trỏ tới `framework_controls.id` không còn tồn tại. Trước khi tích hợp Control Management mới và thiết lập cơ chế đồng bộ vào RCE, cần quyết định rõ cách xử lý khối dữ liệu legacy orphan này để vừa tránh mất lịch sử/audit, vừa không làm nhiễu hoặc khóa quá trình đối soát ở Migration 4–5.

### 3. Verified Facts
- `[VERIFIED FACT]` `risk_control_effectiveness` có tổng `1.328` dòng (`923` `current`, `405` `planned`, `100%` có `lifecycle_status = 'draft'`, `0` trùng lặp `(risk_id, control_id, status)` nhờ `uq_rce_risk_control_status`) — Nguồn: `01_DATABASE_AUDIT.md §2–§3`, `00_EXECUTIVE_SUMMARY.md §2`.
- `[VERIFIED FACT]` `1.316` dòng trỏ tới `risks.id` không tồn tại (`rce LEFT JOIN risks WHERE r.id IS NULL`); `1.304` dòng trỏ tới `framework_controls.id` không tồn tại — Nguồn: `01_DATABASE_AUDIT.md §3`, `13_SOURCE_TRACEABILITY.md L9`.
- `[VERIFIED FACT]` Chỉ có đúng `12` dòng RCE thuộc `7` Risk hiện hữu (`1046, 1059, 1061, 1062, 1064, 1555, 2998`), toàn bộ đều có `framework_controls` tồn tại (`deleted = 0`) — Nguồn: `00_EXECUTIVE_SUMMARY.md §2`, `02_CONTROL_ARCHITECTURE_AUDIT.md §3`.
- `[VERIFIED FACT]` Nguyên nhân gốc: Bảng `risk_control_effectiveness` không có FK sang `risks(id)` hay `framework_controls(id)`, và các thao tác xóa Risk trước khi triển khai `includes/risk_delete_integrity.php` (`2026-12-12`) không xóa dây chuyền RCE — Nguồn: `01_DATABASE_AUDIT.md §3`.
- `[VERIFIED FACT]` Các bảng lịch sử liên quan vẫn còn tồn tại độc lập: `ce_change_log` (`2.706` dòng), `ce_effectiveness_audit_log` (`624` dòng), `target_risk_audit_log` (`92.780` dòng), `risk_scoring_history` (`1.687` dòng), `audit_log` (`315.800` dòng) — Nguồn: `01_DATABASE_AUDIT.md §2`.
- `[NOT VERIFIED]` Chưa truy xuất đầy đủ từng Risk gốc/Control gốc từ các bản backup SQL ngoài DB cho toàn bộ `1.316` dòng orphan, và chưa xác minh liệu có báo cáo quản trị/export lịch sử nào truy vấn trực tiếp `risk_control_effectiveness` không qua `INNER JOIN risks` hay không.

### 4. Business Impact
- **CE Pipeline & Risk Scoring:** CE Pipeline tính theo từng `risk_id` hiện hữu nên các dòng orphan không tham gia tính điểm 598 Risk sống. Tuy nhiên, nếu Migration 4–5 thêm FK hoặc đối soát toàn bảng mà không tách biệt orphan, quá trình kiểm tra toàn vẹn sẽ thất bại.
- **Risk Detail / Review Cycle / Project Risk:** Các màn hình hoạt động trên Risk sống (`INNER JOIN risks`), không hiển thị dòng orphan.
- **Audit & Historical Traceability:** Xóa cứng các dòng orphan có thể làm đứt tham chiếu ngược từ `ce_change_log` / `ce_effectiveness_audit_log` / `ce_audit_view`.
- **Reports / Dashboard / Import-Export:** `[NOT VERIFIED]` các query tổng hợp toàn bảng `risk_control_effectiveness` (nếu thiếu `INNER JOIN risks`) có thể bị sai lệch thống kê bởi `1.316` dòng orphan.
- **Data Governance:** Không được mặc định orphan = dữ liệu rác; cần bằng chứng và quyết định bảo toàn chính thức.

### 5. Available Options

| Tiêu chí | Option A — Preserve nguyên trạng (Khuyến nghị) | Option B — Logical Archive (Đánh dấu trạng thái) | Option C — Archive Snapshot (Tách sang bảng archive sau backup) |
|---|---|---|---|
| **Mô tả** | Giữ nguyên `1.316` dòng trong `risk_control_effectiveness`. Mô hình Control Management mới chỉ đồng bộ và đọc trên phạm vi Risk sống (có `cm_risk_control_assessment_id` hoặc `INNER JOIN risks`). | Thêm cột cờ (vd: `is_archived` / `archive_reason`) trên `risk_control_effectiveness` để gắn nhãn `1.316` dòng orphan mà không di chuyển bản ghi. | Chụp `mariadb-dump` + sao chép nguyên vẹn `1.316` dòng vào `risk_control_effectiveness_archive` (bảo toàn ID, payload, timestamp); chỉ xóa khỏi bảng chính khi có phê duyệt giai đoạn sau. |
| **Ưu điểm** | Rủi ro ghi dữ liệu bằng `0`; giữ 100% lịch sử & liên kết audit; rollback tức thì. | Vẫn giữ nguyên ID và khả năng truy vấn lịch sử; dễ lọc khi báo cáo. | Làm sạch bảng chính, cho phép thiết lập FK/integrity check chặt hơn về sau; có bản đối soát đầy đủ. |
| **Nhược điểm** | Bảng chính còn `99,1%` dòng orphan; không thể thêm FK `risk_id → risks(id)` lên toàn bảng ngay. | Cần `ALTER TABLE` trên bảng core `risk_control_effectiveness` và cập nhật bộ lọc ở mọi query đọc. | Phức tạp hơn; nếu xóa khỏi bảng chính mà chưa rà soát hết `ce_audit_view`/report sẽ gây thiếu dữ liệu lịch sử. |
| **Rủi ro** | Thấp (chỉ cần quy tắc lọc `INNER JOIN risks` rõ ràng). | Trung bình (ảnh hưởng bảng lõi CE Pipeline). | Cao nếu tách/xóa trước khi hoàn tất kiểm kê phụ thuộc báo cáo & audit. |
| **Chi phí / Độ phức tạp** | Rất thấp | Trung bình | Trung bình – Cao |
| **Khả năng Rollback** | Không cần rollback (không sửa dữ liệu) | Cao (bỏ cột cờ) | Cao nếu chỉ copy snapshot; phức tạp nếu đã xóa bản ghi gốc |
| **Tác động dữ liệu lịch sử** | Bảo toàn 100% nguyên trạng | Bảo toàn 100% (có thêm metadata archive) | Bảo toàn trong bảng archive; mất tính liền mạch tại bảng gốc nếu xóa |

### 6. Technical Recommendation (`TECHNICAL RECOMMENDATION`)
Khuyến nghị chọn **Option A — Preserve nguyên trạng** trong toàn bộ giai đoạn Migration 0–5, kết hợp yêu cầu **chụp backup baseline** tại Migration 0 (`09_MIGRATION_PLAN.md`). Không archive tách bảng và tuyệt đối không xóa `1.316` dòng orphan nếu chưa hoàn tất rà soát phụ thuộc báo cáo/audit và chưa có quyết định phê duyệt riêng từ Data Owner.

### 7. Decision Required (`BUSINESS DECISION REQUIRED`)
1. Cấp có thẩm quyền có phê duyệt **Option A (Preserve nguyên trạng)** cho `1.316` dòng RCE orphan trong phạm vi triển khai Control Management không?
2. Nếu chọn Option B hoặc Option C, phạm vi lưu giữ tối thiểu (retention period), quyền truy cập dữ liệu archive và tiêu chí đối soát trước/sau được quy định như thế nào?

### 8. Approval Record
- **Decision:** `[ ] Approve  [ ] Reject  [ ] Defer  [ ] Request Changes`
- **Selected Option:** `____________________________`
- **Conditions:** `____________________________`
- **Approver:** `____________________________`
- **Approver Role:** `____________________________`
- **Approval Date:** `____________________________`
- **Reference / Meeting Minutes:** `____________________________`
- **Comments:** `____________________________`

### 9. Acceptance Criteria
- Tổng số dòng `risk_control_effectiveness` (`1.328`), số dòng live (`12`) và các bảng audit (`ce_change_log`, `ce_effectiveness_audit_log`) không bị thất thoát sau mọi bước triển khai.
- Mọi truy vấn đối soát của Control Management mới phân tách rõ `12` dòng live với `1.316` dòng orphan (không bao giờ trộn lẫn khi đồng bộ CE).
- Bản backup baseline trước Migration 0 được xác minh khả năng restore trên môi trường độc lập.

### 10. Implementation Boundary
- **Cho phép:** Xác lập chính sách xử lý orphan làm đầu vào cho thiết kế Migration 0 và cơ chế lọc của Control Management.
- **KHÔNG cho phép:** Tự động xóa, sửa, gắn FK phá vỡ dữ liệu hiện có, chạy migration hoặc triển khai lên production.

### 11. Dependencies
- Không phụ thuộc quyết định trước đó. Là điều kiện tiên quyết cho `BLK-04A`, `CC-01` và `Gate B (Data Governance)`.
