# 05 — Decision Dossier: BLK-04 — Other Legacy Orphan Data

Ba nhóm dữ liệu orphan/dangling dưới đây có bản chất, lịch sử và tác động khác nhau nên được tách thành **3 quyết định phê duyệt riêng biệt** (`BLK-04A`, `BLK-04B`, `BLK-04C`). Không gộp chung một phương án xử lý.

---

## DECISION `BLK-04A` — Legacy `risk_controls` Orphan Data (`200` / `200` dòng)

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Bảng `risk_controls` chứa `200` bản ghi và **100% (`200/200`)** đang trỏ tới các `risk_id` không còn tồn tại trong bảng `risks`.

### 3. Verified Facts
- `[VERIFIED FACT]` `risk_controls` có `200` dòng, `rc_orphan_risk = 200` (`100%` orphan); `ce_risk_controls` có `2` dòng — Nguồn: `01_DATABASE_AUDIT.md §2–§3`, `06_OLD_TO_NEW_MAPPING.md L12-13`.
- `[VERIFIED FACT]` CE Pipeline hiện hành (`phase4_unified`) đọc `risk_control_effectiveness`, không dùng `risk_controls` làm nguồn chính — Nguồn: `03_CE_PIPELINE_AUDIT.md §1`.
- `[NOT VERIFIED]` Chưa xác minh toàn bộ báo cáo legacy hoặc module AI optimizer có truy vấn đọc lịch sử từ `risk_controls` hay không.

### 4. Business Impact
- Không ảnh hưởng trực tiếp tới điểm `598` Risk hiện hữu, nhưng xóa sớm khi chưa kiểm kê toàn bộ truy vấn legacy có thể gây lỗi màn hình phụ hoặc mất dấu vết lịch sử.

### 5. Available Options
- **Option A (Khuyến nghị) — Preserve nguyên trạng (Read-Only Legacy):** Giữ nguyên `200` dòng trong giai đoạn Migration 0–5; không di chuyển sang `cm_*`; chỉ đánh dấu deprecate sau UAT (Migration 6).
- **Option B — Snapshot Archive:** Chụp `mariadb-dump` và lưu bản sao vào bảng archive riêng; chỉ xóa khỏi bảng gốc sau khi có phê duyệt tách biệt ở Migration 6.
- **Option C — Restore Relationship:** **Không khả thi** vì không có bằng chứng Risk cha còn tồn tại.

### 6. Technical Recommendation (`TECHNICAL RECOMMENDATION`)
Chọn **Option A (Preserve nguyên trạng)** cho đến hết UAT (Migration 6); chỉ cân nhắc Snapshot Archive khi có phê duyệt riêng.

### 7. Decision Required (`BUSINESS DECISION REQUIRED`)
- Cấp có thẩm quyền có phê duyệt giữ nguyên trạng (`Option A`) cho `200` dòng orphan trong `risk_controls` và không di chuyển sang mô hình mới không?

### 8. Approval Record
- **Decision:** `[ ] Approve  [ ] Reject  [ ] Defer  [ ] Request Changes`
- **Selected Option:** `____________________________`
- **Approver / Role / Date / Reference:** `____________________________`

### 9. Acceptance Criteria
- `COUNT(risk_controls) = 200` giữ nguyên trong Migration 0–5; `0` dòng orphan từ `risk_controls` bị chèn vào `cm_risk_control_mappings`.

### 10. Implementation Boundary
- **Cho phép:** Ghi nhận trạng thái legacy read-only. **KHÔNG cho phép:** Tự động xóa bảng/dòng hoặc tự tạo lại Risk cha.

### 11. Dependencies
- Đồng bộ nguyên tắc bảo toàn dữ liệu với `BLK-01`.

---

## DECISION `BLK-04B` — `ce_control_library_translations` Orphan Pairs (`37` cặp `en`)

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
`ce_control_library_translations` có `148` dòng (`74` `title` + `74` `description` tiếng Anh), trong khi `ce_control_library` chỉ có `37` Control đang hoạt động → tồn tại **37 cặp bản dịch (`74` dòng)** không khớp với bất kỳ `ce_control_library.control_id` nào hiện có.

### 3. Verified Facts
- `[VERIFIED FACT]` `ce_control_library` = `37` dòng (`active`); `ce_control_library_translations` = `148` dòng (`74` `en/title`, `74` `en/description`), không có FK sang `ce_control_library(control_id)` — Nguồn: `01_DATABASE_AUDIT.md §3`, `02_CONTROL_ARCHITECTURE_AUDIT.md §1`.
- `[VERIFIED FACT]` `74` dòng tương ứng `37` Control hiện hữu hoạt động bình thường; `74` dòng còn lại là `37` cặp orphan — Nguồn: `02_CONTROL_ARCHITECTURE_AUDIT.md §1`.

### 4. Business Impact
- **UI/Reporting:** Không ảnh hưởng đến hiển thị của `37` Control hiện hữu (truy vấn theo `control_id` hiện tại sẽ không đụng `37` cặp orphan).
- **Schema Integrity:** Sẽ chặn việc thêm FK `ce_control_library_translations.control_id → ce_control_library.control_id` nếu chưa tách/archive.

### 5. Available Options
- **Option A (Khuyến nghị) — Preserve nguyên trạng:** Giữ nguyên `148` dòng, không thêm FK cứng trong Migration 1; chỉ sử dụng `37` cặp hợp lệ.
- **Option B — Snapshot Archive trước khi thêm FK:** Xuất snapshot `37` cặp orphan sang bảng/file lưu trữ trước khi chuẩn hóa FK (cần phê duyệt riêng của Control Catalog Owner).
- **Option C — Restore Relationship:** Chỉ xem xét nếu Control Catalog Owner xác nhận `37` Control tương ứng bị thiếu cần khôi phục từ nguồn chuẩn ISO 27001:2022.

### 6. Technical Recommendation (`TECHNICAL RECOMMENDATION`)
Chọn **Option A (Preserve nguyên trạng)** trong Migration 1; giao Control Catalog Owner đối soát xem `37` cặp bản dịch này là các Control ISO cũ đã bỏ hay chưa được nạp, rồi mới quyết định Option B hoặc C.

### 7. Decision Required (`BUSINESS DECISION REQUIRED`)
- Cấp có thẩm quyền chọn Option A (giữ nguyên trạng), Option B (archive sau đối soát), hay yêu cầu đối soát khôi phục Control thiếu (Option C)?

### 8. Approval Record
- **Decision:** `[ ] Approve  [ ] Reject  [ ] Defer  [ ] Request Changes`
- **Selected Option:** `____________________________`
- **Approver / Role / Date / Reference:** `____________________________`

### 9. Acceptance Criteria
- `37` Control hiện hữu giữ đủ `74` dòng bản dịch tiếng Anh; không xóa mất `37` cặp còn lại khi chưa có phê duyệt.

### 10. Implementation Boundary
- **Cho phép:** Tái sử dụng `ce_control_library_translations` ở chế độ an toàn. **KHÔNG cho phép:** Xóa dòng hoặc tự động thêm FK gây lỗi migration.

### 11. Dependencies
- Không phụ thuộc quyết định trước đó; liên quan đến `CC-03` (Control Catalog Ownership).

---

## DECISION `BLK-04C` — `project_risks` Dangling Links (`2` dòng: Risk `2739` & `2997`)

### 1. Decision Status
**`PENDING APPROVAL`**

### 2. Background & Problem Statement
Bảng `project_risks` có đúng `2` bản ghi thuộc Project `937` (`project new for bacpn5`): `id = 28` (`risk_id = 2739`) và `id = 44` (`risk_id = 2997`). Cả hai Risk này đều không còn tồn tại trong bảng `risks`.

### 3. Verified Facts
- `[VERIFIED FACT]` `project_risks` có `2` dòng (`2739`, `2997`), `0` liên kết hợp lệ — Nguồn: `01_DATABASE_AUDIT.md §3`, `00_EXECUTIVE_SUMMARY.md §2`.
- `[VERIFIED FACT]` Theo audit Project 937 (tham chiếu `00_EXECUTIVE_SUMMARY.md §2` & hồ sơ `project-937-reconciliation-audit`), cả `2739` và `2997` đều bị xóa ngày `2026-12-02` trước khi triển khai migration `136_risk_deletion_integrity.sql` (`2026-12-12`).
- `[VERIFIED FACT]` `project_risk_list()` dùng `INNER JOIN risks`, tự động ẩn 2 dòng dangling và không tự sửa.

### 4. Business Impact
- **Project Management & MVP:** Project 937 hiển thị `0` valid linked risks; kiểm thử `project_risk_integration_test.php` báo lỗi ở bước kiểm tra orphan.
- **Control Implementation (Scope = APPLICATION):** Không thể map Control Implementation tới Risk cho Project 937 khi Project chưa có Risk hợp lệ.

### 5. Available Options
- **Option A (Khuyến nghị trong phạm vi Control Management) — Preserve nguyên trạng:** Không đụng tới `project_risks`; để Project Owner (`bacpn5`) xử lý tách biệt theo quy trình Project Management (tạo/gắn Risk mới hợp lệ).
- **Option B — Snapshot Archive riêng cho Project 937:** Sao lưu 2 dòng `project_risks.id IN (28, 44)` và gỡ bỏ trong một change ticket riêng được Project Owner + System Admin phê duyệt.
- **Option C — Restore Relationship:** **Không khả thi** vì `2739` và `2997` đã bị xóa và không có Risk thay thế hợp lệ.

### 6. Technical Recommendation (`TECHNICAL RECOMMENDATION`)
Chọn **Option A (Preserve nguyên trạng)** trong phạm vi dự án Control Management; tách việc xử lý Project 937 (`Option B` hoặc tạo Risk mới) thành quyết định nghiệp vụ riêng của Project Owner.

### 7. Decision Required (`BUSINESS DECISION REQUIRED`)
- Xác nhận tách `2` dòng dangling `project_risks` khỏi phạm vi Migration Control Management (chọn Option A), hay yêu cầu phê duyệt kèm change ticket Archive riêng (Option B)?

### 8. Approval Record
- **Decision:** `[ ] Approve  [ ] Reject  [ ] Defer  [ ] Request Changes`
- **Selected Option:** `____________________________`
- **Approver / Role / Date / Reference:** `____________________________`

### 9. Acceptance Criteria
- Zero tác động ngoài ý muốn tới bảng `project_risks` trong toàn bộ quá trình triển khai Control Management.

### 10. Implementation Boundary
- **Cho phép:** Đọc liên kết Project–Risk hợp lệ qua `INNER JOIN risks`. **KHÔNG cho phép:** Tự động xóa `2739`/`2997` hoặc tự tạo Risk giả trên `mbriskdata`.

### 11. Dependencies
- Độc lập; phối hợp với `CC-04` nếu dùng `APPLICATION` scope.
