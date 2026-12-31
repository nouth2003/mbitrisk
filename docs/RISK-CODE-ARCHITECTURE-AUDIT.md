# MBIT-RISK-CODE-AUDIT-01
# RISK CODE, CENTER CODE & TEAM OWNERSHIP ARCHITECTURE — INDEPENDENT READ-ONLY AUDIT REPORT

**System:** MBIT Risk Management System  
**Repository:** `/Users/code_prj/mbrisk/code-mbrisk`  
**Database:** `mbriskdata` (MariaDB `10.11.16-MariaDB-ubu2204`, container `mbrisk-db`)  
**Audit Date:** 2026-12-22  
**Audit Mode:** STRICT READ-ONLY (Zero DB writes, zero schema/code/config modifications)  
**Implementation Authorization:** NOT GRANTED  
**Final Audit Status:** `PASS — ARCHITECTURE FULLY UNDERSTOOD`

---

## 1. Executive Summary

Cuộc kiểm toán độc lập (strict read-only) đối với cơ chế định danh Risk (`risks.risk_code`), mối phụ thuộc vào Center Code (`centers.prefix`), và mô hình sở hữu Tổ chức → Khối/Trung tâm → Phòng/Nhóm → Rủi ro (`BLOCK/CENTER → Team → Risk`) trên hệ thống MBIT Risk Management System đã xác minh đầy đủ toàn bộ luồng mã nguồn và dữ liệu thực tế trên `mbriskdata`.

### Các phát hiện cốt lõi

1. **Cơ chế sinh Risk Code hiện tại (`PREFIX-<risks.id>`):**
   - Toàn bộ **598/598** Risk hiện hữu mang định dạng `<centers.prefix>-<risks.id>` (ví dụ: `CNTT-1071`, `TTVHDVCN-1581`), **không** phải `CNTT-R-001` và **không** dùng sequence riêng theo từng Center.
   - Phần số phía sau là **khóa chính toàn cục `risks.id` (`AUTO_INCREMENT`)**, giúp loại trừ nguy cơ trùng lặp khi tạo đồng thời, đồng thời được bảo vệ thêm bởi `UNIQUE KEY uk_risk_code (risk_code)` ở tầng database.
   - Tuy nhiên, `generate_risk_code()` được gọi **ngoài transaction** của `INSERT INTO risks` (`includes/functions.php:7424-7463`), tạo ra một cửa sổ hẹp mà `risk_code` tạm thời là `NULL` trước khi lệnh `UPDATE` hoàn tất.

2. **Bất biến (Immutable) sau khi tạo nhưng phụ thuộc Center lúc khởi tạo:**
   - Khi Risk cập nhật `team_id`/`center_id` (`update_risk()`), hoặc khi Center đổi tên / đổi `prefix` (`save_center.php`, `save_center_simple.php`), hệ thống **không** tự động đổi `risk_code` đã cấp.
   - Dữ liệu thực tế xác nhận **596/598** Risk có prefix khớp với `centers.prefix` hiện tại; **2/598** Risk (`TTQTCNTT-1539`, `TTQTCNTT-1543`) mang prefix `TTQTCNTT` nhưng hiện thuộc `center_id = 9` (`TTHT`, `team_id = 38` — Phòng Hạ tầng máy chủ). Đây là **dữ liệu lịch sử hợp lệ do tính bất biến của `risk_code`** sau khi chuyển/nhân bản (`TTHT-2998`, `TTHT-2999`) và đóng Risk ngày `2026-12-02`, không phải lỗi hỏng khóa.

3. **Mức độ gắn kết lịch sử và truy xuất (Traceability):**
   - Trong `mbriskdata`, có **81 bảng/view** chứa cột `risk_id` (nhưng chỉ **2 bảng** có Foreign Key vật lý tới `risks.id`: `risk_review_snapshots` và `risk_team_relations`).
   - Có **7 bảng** chứa cột `risk_code` (`risks`, `risk_review_snapshots`, `risk_review_snapshot_archive`, `risk_access_log`, `risk_code_audit`, `backup_risks`, và `vendor_risk_items` thuộc phân hệ VRM độc lập).
   - **Rủi ro toàn vẹn lịch sử lớn nhất:** Bảng `audit_log` (**277,917** bản ghi) nhúng trực tiếp chuỗi `risk_code` vào nội dung text của cột `message` tại **18,344** bản ghi; ngoài ra `risk_review_snapshots` lưu bản sao cứng `risk_code` và `prefix_code` cho **157/157** snapshot, và URL canonical của hệ thống dùng `/management/view.php?code=<risk_code>`. Nếu **ghi đè (overwrite)** `risk_code` cũ mà không có cơ chế alias/mapping hoặc giữ nguyên mã cũ cho dữ liệu lịch sử, khả năng đối chiếu audit trail, báo cáo xuất Excel/CSV cũ, và bookmark/API tích hợp sẽ bị đứt gãy.

4. **Khuyến nghị kiến trúc tổng quát:**
   - **Khuyến nghị có điều kiện: Option C (Hybrid Display — Risk Code độc lập bất biến `RSK-000001` cho Risk mới + hiển thị động Center Code `RSK-000001 | TTHT`)**, đi kèm chính sách **Grandfathering (giữ nguyên mã cũ cho 598 Risk lịch sử)** hoặc **Bảng Alias (`risk_code_aliases`) + Dual-Read** nếu tổ chức yêu cầu chuẩn hóa lại toàn bộ mã cũ.
   - Nếu mục tiêu ngắn hạn là ổn định vận hành với rủi ro thay đổi bằng 0, **Option A (giữ nguyên hiện trạng + vá lỗ hổng transaction trong `submit_risk()`)** vẫn an toàn về mặt kỹ thuật vì `risk_code` hiện đã bất biến và không dùng sequence theo Center.

---

## 2. Environment Baseline (Phase 0)

**Mức độ tin cậy:** Cao (Xác minh trực tiếp từ git, Docker daemon và truy vấn SQL trên `mbriskdata`).

| Hạng mục | Giá trị xác minh thực tế | Ghi chú / Đối chiếu Baseline |
|---|---|---|
| Repository Path | `/Users/code_prj/mbrisk/code-mbrisk` | Bind-mounted vào `mbrisk-web:/var/www/simplerisk` |
| Git Branch & Working Tree | Branch `main` (`No commits yet on main`, toàn bộ file untracked trong `code-mbrisk`; thư mục cha `/Users/code_prj/mbrisk` không phải git repo) | Không có thay đổi nào được thực hiện trong quá trình audit |
| Docker Containers đang chạy | `mbrisk-db` (`mariadb:10.11`, Up 7 days, healthy), `mbrisk-web` (`simplerisk/simplerisk-minimal:latest`, Up 6 days, healthy), `mbrisk-nginx` (`nginx:alpine`, Up 6 days) | Đầy đủ 3 service chính |
| Database Engine & Name | `mbriskdata` — `10.11.16-MariaDB-ubu2204` | Kết nối qua `mbrisk-db` (port 3306) |
| **Total Risks (`risks`)** | **598** | Khớp baseline (598); `AUTO_INCREMENT = 3036` |
| **Total Centers (`centers`)** | **16** | Khớp baseline (16): 2 `BLOCK` (`KDL`, `CNTT`) + 14 `CENTER` |
| **Total Teams (`team`)** | **57** | Khớp baseline (57); 57/57 Team đều có `center_id` hợp lệ |

### Schema các cột định danh cốt lõi (Database Evidence)

- **Bảng `risks`:**
  - `id` `int(11) NOT NULL AUTO_INCREMENT` (`PRIMARY KEY`)
  - `risk_code` `varchar(50) DEFAULT NULL` (`UNIQUE KEY uk_risk_code (risk_code)`)
  - `prefix_id` `int(11) DEFAULT NULL` (`KEY fk_risks_prefix_id` — **0/598** bản ghi có giá trị, cột di sản không còn sử dụng)
  - `team_id` `int(11) NOT NULL` (`KEY idx_risks_team_id_id (team_id, id)` — không có FK vật lý)
  - `center_id` `int(11) NOT NULL` (`KEY idx_risks_center_id_id (center_id, id)` — không có FK vật lý)
  - `external_id` `varchar(100) DEFAULT NULL` (`UNIQUE KEY uq_risks_external_id`)
  - `reference_id` `varchar(20) NOT NULL DEFAULT ''`
  - `duplicated_from_risk_id` `int(11) DEFAULT NULL` (`KEY idx_risks_duplicated_from`)
- **Bảng `centers`:**
  - `id` `int(11) NOT NULL AUTO_INCREMENT` (`PRIMARY KEY`)
  - `name` `varchar(255) DEFAULT NULL`
  - `unit_type` `enum('BLOCK','CENTER') NOT NULL DEFAULT 'CENTER'`
  - `parent_center_id` `int(11) DEFAULT NULL` (`FK fk_centers_parent -> centers(id) ON UPDATE CASCADE`)
  - `prefix` `varchar(20) DEFAULT NULL` (`UNIQUE KEY prefix (prefix)`)
- **Bảng `team`:**
  - `value` `int(11) NOT NULL AUTO_INCREMENT` (`PRIMARY KEY`)
  - `name` `varchar(50) NOT NULL`
  - `center_id` `int(11) DEFAULT NULL` (`FK fk_team_center -> centers(id) ON DELETE SET NULL ON UPDATE CASCADE`)
  - `team_leader_user_id` `int(11) DEFAULT NULL`

---

## 3. Current Risk Code Generation Mechanism (Phase 1)

**Mức độ tin cậy:** Cao (Truy vết toàn bộ đường dẫn mã nguồn PHP, trigger, routine và migration).

### 3.1 Bản đồ các điểm khởi tạo và tác động đến `risk_code`

| Luồng nghiệp vụ | File & Line Number | Hành vi đối với `risk_code` |
|---|---|---|
| **Hàm sinh mã trung tâm** | `code-mbrisk/includes/functions.php:30886-30925` (`generate_risk_code($risk_id)`) | Đọc `risks.team_id` → `team.center_id` → `centers.prefix`. Trả về `$center['prefix'] . '-' . $risk_id` (fallback `'RISK-' . (int)$risk_id` nếu Center thiếu prefix; trả về `null` nếu thiếu `team_id` hoặc `center_id`). |
| **Risk Creation (UI/API)** | `code-mbrisk/includes/functions.php:7255-7463` (`submit_risk()`) | Lock row `team` (`FOR UPDATE`), `INSERT INTO risks` và `COMMIT` tại dòng `7424`. Sau đó **ngoài transaction** gọi `generate_risk_code($last_insert_id)` tại dòng `7457` và `UPDATE risks SET risk_code = :risk_code WHERE id = :id AND risk_code IS NULL` (dòng `7459-7462`). |
| **Risk Import (Excel/CSV)** | `code-mbrisk/includes/import/ImportService.php:1441-1450`, `3345-3391` (`ensureRiskCode()`, `setRiskCode()`) | Gọi `submit_risk()`. Nếu sau đó vẫn chưa có `risk_code`, gọi `generate_risk_code($risk_id)`; nếu vẫn `null`, fallback lấy prefix từ `$row['prefix_code']` / `risk_code_old` / `reference_id` + `'-' . $risk_id` hoặc `'RISK-' . $risk_id`. Ghi bằng `UPDATE risks SET risk_code = :code WHERE id = :id`. Import UPSERT khớp theo `external_id` / `reference_id` / `(subject, assessment, team_id)` (`ImportService.php:1744-1783`), **không** cho phép ghi đè `risk_code` thủ công. |
| **Risk Duplication** | `code-mbrisk/includes/risk_duplicate.php:483-558`, `633-659` | Không sao chép `risk_code` từ Risk nguồn. Gọi `submit_risk()` để tạo bản ghi mới, nhận `id` mới và `risk_code` mới theo Center của Team mới chọn; ghi `audit_log`: `Risk duplicated to "<new_code>"`. |
| **Risk Update / Team & Center Reassignment** | `code-mbrisk/includes/functions.php:9562-9762` (`update_risk()`) | Comment dòng `9563`: `// risk_code is immutable and cannot be updated after creation`. Khi đổi `team`, hàm tự suy ra `center_id` mới (`get_center_id_for_team()`, dòng `9594`) và `UPDATE risks SET team_id=..., center_id=...`, **tuyệt đối không sửa `risk_code`**. |
| **Center Update / Prefix Change** | `code-mbrisk/api/save_center.php:131-179`, `code-mbrisk/api/save_center_simple.php:97-127` | Chỉ `UPDATE centers SET name=?, prefix=?, unit_type=?, parent_center_id=?` và `UPDATE team SET center_id=?` (có khóa kiểm tra `team_integrity_apply_center_team_changes`). **Không** cập nhật `risks.risk_code`. |
| **Risk Approval** | `code-mbrisk/includes/risk_approval.php:211-895`, `code-mbrisk/includes/approval_workflow_engine.php:205-871` | Chỉ đọc `risk_code` để hiển thị/ghi log; không sửa `risk_code`. |
| **Risk Versioning** | Bảng `risk_versions` | Chỉ khóa theo `risk_id` và `version_no`, không lưu và không sửa `risk_code`. |
| **Risk Deletion / Archival** | `code-mbrisk/includes/risk_delete_integrity.php:25-116`, Trigger `trg_risks_archive_review_snapshots` | Trước khi `DELETE FROM risks`, trigger `BEFORE DELETE` sao lưu `risk_review_snapshots` (bao gồm `risk_code`, `prefix_code`) vào `risk_review_snapshot_archive`. Các bảng audit (`audit_log`, `risk_access_log`, `risk_code_audit`, `risk_versions`, `backup_risks`) được giữ lại (`retain`). Không có cơ chế soft-delete/restore chính thức trên bảng `risks`. |
| **Database Triggers & Stored Procedures** | `INFORMATION_SCHEMA.TRIGGERS`, `INFORMATION_SCHEMA.ROUTINES` | **0** Stored Procedure/Function. **0** trigger sinh hoặc sửa `risk_code` trên `INSERT`/`UPDATE`. Chỉ có 1 trigger `BEFORE DELETE ON risks` (`trg_risks_archive_review_snapshots`). |
| **VRM Module (Phân hệ riêng)** | `code-mbrisk/vrm/includes/vrm_risk_code.php:45-195` | Bảng `vendor_risk_items` có cột `risk_code` (`UNIQUE`) riêng, sinh theo timestamp đánh giá + sequence toàn cục có dùng MySQL advisory lock (`GET_LOCK('vrm_risk_code_<prefix>')`). Độc lập hoàn toàn với `risks.risk_code`. |

### 3.2 Trả lời 6 câu hỏi kiểm toán bắt buộc (Phase 1)

1. **Risk Code được sinh tự động hay nhập thủ công?**
   - **Sinh tự động 100%** bởi `generate_risk_code($risk_id)` sau khi `INSERT INTO risks`. Không có input nhập thủ công trên form tạo/sửa hay import.
2. **Risk Code lấy prefix từ Center Code hay Team Code?**
   - Lấy từ **Center Code (`centers.prefix`)**, thông qua chuỗi tham chiếu `risks.team_id -> team.center_id -> centers.prefix` (`code-mbrisk/includes/functions.php:30891-30924`). Bảng `team` hiện **không** có cột `team_code`.
3. **Sequence được quản lý toàn hệ thống hay riêng theo Center?**
   - **Toàn hệ thống**, sử dụng trực tiếp giá trị `AUTO_INCREMENT` của khóa chính `risks.id` (`<centers.prefix>-<risks.id>`).
4. **Có nguy cơ duplicate khi hai người tạo Risk đồng thời không?**
   - **Không** có nguy cơ duplicate đối với đường dẫn tạo mới chuẩn, vì `risks.id` là InnoDB `AUTO_INCREMENT` duy nhất toàn cục. Tuy nhiên, nếu tồn tại kịch bản thủ công/import fallback ghép cùng `prefix` + `id` đã tồn tại, DB sẽ chặn bằng `UNIQUE KEY uk_risk_code`.
5. **Có cơ chế transaction hoặc locking khi sinh mã không?**
   - **Không có transaction/locking bao trùm bước sinh và ghi `risk_code`.** `submit_risk()` chỉ mở transaction và `SELECT ... FOR UPDATE` trên bảng `team` cho câu lệnh `INSERT INTO risks`, sau đó `COMMIT` tại dòng `7424`, rồi mới gọi `generate_risk_code()` (mở connection mới) và `UPDATE risks SET risk_code` tại dòng `7457-7462`. Nếu lỗi xảy ra giữa dòng `7424` và `7462`, Risk sẽ bị lưu với `risk_code = NULL`.
6. **Có kiểm soát UNIQUE ở database không?**
   - **Có:** `UNIQUE KEY uk_risk_code (risk_code)` trên bảng `risks`, và `UNIQUE KEY prefix (prefix)` trên bảng `centers`.

---

## 4. Center Code Dependency Audit (Phase 2)

**Mức độ tin cậy:** Cao (Truy vấn trực tiếp trên 598 bản ghi `risks`, 16 `centers`, và đối chiếu `audit_log`).

### 4.1 Bảng thống kê dữ liệu thực tế (`mbriskdata`)

```sql
SELECT
  COUNT(*) AS total_risks,
  SUM(CASE WHEN c.id IS NOT NULL THEN 1 ELSE 0 END) AS risks_with_valid_center,
  SUM(CASE WHEN c.id IS NULL THEN 1 ELSE 0 END) AS risks_without_valid_center,
  SUM(CASE WHEN c.id IS NOT NULL AND c.prefix IS NOT NULL AND c.prefix != '' AND r.risk_code LIKE CONCAT(c.prefix, '-%') THEN 1 ELSE 0 END) AS matching_current_center,
  SUM(CASE WHEN c.id IS NOT NULL AND (c.prefix IS NULL OR c.prefix = '' OR r.risk_code NOT LIKE CONCAT(c.prefix, '-%')) AND r.risk_code IS NOT NULL AND TRIM(r.risk_code) != '' THEN 1 ELSE 0 END) AS not_matching_current_center,
  SUM(CASE WHEN r.risk_code IS NULL OR TRIM(r.risk_code) = '' THEN 1 ELSE 0 END) AS null_or_empty_risk_code
FROM risks r
LEFT JOIN centers c ON c.id = r.center_id;
```

| Metric | Kết quả thực tế |
|---|---:|
| Total Risks | **598** |
| Risks with valid Center | **598** |
| Risks without Center | **0** |
| Risk Code matching current Center | **596** |
| Risk Code not matching current Center | **2** |
| Duplicate Risk Codes | **0** |
| NULL/empty Risk Codes | **0** |
| Pattern `PREFIX-NUMBER` (`^[A-Za-z0-9_]+-[0-9]+$`) | **598 (100%)** |

### 4.2 Phân tích hành vi khi thay đổi Center

- **Khi đổi `center_id` của Risk (qua đổi Team trong `update_risk()`):** `risk_code` **KHÔNG** thay đổi (`includes/functions.php:9563`).
- **Khi Center đổi tên (`centers.name`):** `risk_code` **KHÔNG** thay đổi (`api/save_center.php:132-146`).
- **Khi Center đổi Code (`centers.prefix`):** `risk_code` của các Risk cũ **KHÔNG** thay đổi; các Risk tạo mới sau thời điểm đổi sẽ mang prefix mới → phát sinh trạng thái **hai thế hệ prefix song song** cho cùng một Center.
- **Khi Risk chuyển Center, dữ liệu lịch sử có giữ nguyên không?** **Có** — toàn bộ `audit_log`, `risk_versions`, `risk_review_snapshots`, `risk_approvals` đều gắn theo `risk_id` và giữ nguyên `risk_code` cũ.

### 4.3 Xác minh 2 bản ghi lệch Prefix (`TTQTCNTT-1539`, `TTQTCNTT-1543`)

| `risks.id` | `risk_code` | `team_id` / Team hiện tại | `center_id` hiện tại (`prefix`) | `import_batch_id` | Bằng chứng `audit_log` |
|---:|---|---|---|---|---|
| `1539` | `TTQTCNTT-1539` | `38` — Phòng Hạ tầng máy chủ | `9` (`TTHT`) | `import_20260904_154501_483e3661` | Import ngày `2026-09-04 15:45:50` với `TTQTCNTT-1539`; ngày `2026-12-02 13:39:56` được nhân bản sang `TTHT-2998` và đóng (`Closed`) lúc `13:46:17` dưới mã `TTQTCNTT-1539`. |
| `1543` | `TTQTCNTT-1543` | `38` — Phòng Hạ tầng máy chủ | `9` (`TTHT`) | `import_20260904_154501_483e3661` | Import ngày `2026-09-04 15:45:51` với `TTQTCNTT-1543`; ngày `2026-12-02 13:50:53` được nhân bản sang `TTHT-2999` và đóng (`Closed`) lúc `13:59:11` dưới mã `TTQTCNTT-1543`. |

**Kết luận phân loại:** Đây là **dữ liệu lịch sử hợp lệ** phản ánh quy trình chuyển giao/tổ chức lại giữa Trung tâm Quản trị CNTT (`TTQTCNTT`) và Trung tâm Hạ tầng (`TTHT`), **không phải lỗi hỏng dữ liệu**. Tuy nhiên, chính 2 bản ghi này là bằng chứng sống cho thấy **nhược điểm ngữ nghĩa của Option A**: nhìn vào `TTQTCNTT-1539`, người dùng dễ hiểu nhầm Risk thuộc `TTQTCNTT` dù thực tế đang thuộc `TTHT`.

---

## 5. Database Reference Mapping & Audit Integrity (Phase 3)

**Mức độ tin cậy:** Cao (Quét toàn bộ `INFORMATION_SCHEMA.COLUMNS`, `KEY_COLUMN_USAGE`, `TRIGGERS`, và `code-mbrisk`).

### 5.1 Phân loại tham chiếu theo 5 nhóm (A–E)

| Nhóm | Tiêu chí | Bằng chứng Database (`mbriskdata`) | Bằng chứng Source Code (`code-mbrisk`) |
|---|---|---|---|
| **A. Chỉ sử dụng `risk_id`** | Liên kết khóa số nguyên tới `risks.id` | **75+ bảng/view**, bao gồm các bảng lõi: `risk_versions` (701), `risk_approvals` (12,278), `risk_approval_history` (6,840), `risk_controls` (200), `risk_control_effectiveness` (1,329), `ce_risk_controls` (2), `cm_risk_control_mappings` (2), `review_cycle_risks` (175), `project_risks` (2), `risk_to_team` (600), `risk_team_relations` (0, có FK), `mitigations`, `mgmt_reviews`, `closures`, `jira_issues` (0), `risk_scoring_history`, `ce_*`. *(Lưu ý: chỉ 2 bảng có FK vật lý tới `risks.id` là `risk_review_snapshots` và `risk_team_relations`.)* | Toàn bộ logic nội bộ (RBAC, scoring, approval, CE calculation, delete policy trong `includes/risk_delete_integrity.php:25-116`) đều join và thao tác theo `risk_id` (`risks.id`). |
| **B. Chỉ sử dụng `risk_code`** | Tra cứu/định danh trực tiếp bằng chuỗi mã | Không có bảng quan hệ nghiệp vụ nào trong `mbriskdata` dùng `risk_code` làm FK duy nhất. Bảng `vendor_risk_items` (41 dòng) có `risk_code` riêng của phân hệ VRM (liên kết ngược mẫu qua `template_risk_id`). | URL canonical `/management/view.php?code=<risk_code>` (`management/view.php:118-188`, `includes/functions.php:30998-31013`); REST API `GET /management/risk/view_by_code?code=...` (`api/index.php:89`, `api/v2/index.php:135`, `includes/api.php:944-971`). |
| **C. Lưu bản sao `risk_code` (Snapshot / Archive / Backup)** | Lưu cứng chuỗi `risk_code` tại thời điểm phát sinh | `risk_review_snapshots` (**157** dòng — 157/157 có cả `risk_code` và `prefix_code`), `risk_review_snapshot_archive` (0 dòng — được nạp bởi trigger `trg_risks_archive_review_snapshots`), `backup_risks` (5 dòng). | `includes/review_cycles.php:866-898`, `includes/review_cycle_retention.php:144-160`, trigger `BEFORE DELETE ON risks`. |
| **D. Sử dụng cả `risk_id` và `risk_code`** | Lưu song song cả ID số và mã chữ | `risks` (598), `risk_review_snapshots` (157), `risk_review_snapshot_archive` (0), `risk_access_log` (54), `risk_code_audit` (0), và **`audit_log`** (277,917 dòng — có cột `risk_id` + nhúng chuỗi `risk_code` trong `message` ở **18,344** dòng). | `includes/middleware.php:238`, `api/security_timeline.php:70`, `includes/risk_id_helper.php:167-191` (lọc theo cả `risk_code` và `id`). |
| **E. Tham chiếu qua API, Báo cáo, Export & External** | Xuất dữ liệu ra ngoài hệ thống | Không phát hiện bảng webhook/outbox ngoài chứa `risk_code`; `jira_issues` hiện 0 dòng. | REST API v1/v2 `view_by_code` và JSON response các endpoint list/view (`includes/api.php:1925`, `8461-16056`); Xuất Excel/CSV báo cáo (`reports/dynamic/export_dynamic_my_risks_xlsx.php`, `reports/export_report_my_risks.php`, `includes/import/ImportService.php:707-718`); Tài liệu nội bộ/biên bản kiểm toán ngoài hệ thống trích dẫn mã như `TTHT-2998`, `KDL-1045`. |

### 5.2 Đánh giá tính toàn vẹn lịch sử Audit (Historical Audit Integrity)

- **Audit history có lưu Risk Code tại thời điểm phát sinh không?**
  - **Có.** `audit_log` lưu chuỗi `risk_code` trực tiếp trong cột text `message` ở **18,344 / 277,917** bản ghi (ví dụ: `A new risk ID "TTQTCNTT-1543" was submitted...`, `Risk duplicated to "TTHT-2998"...`, `Risk ID "TTQTCNTT-1539" was marked as closed...`). Ngoài ra `risk_review_snapshots` (157 dòng) và `risk_access_log` (54 dòng) lưu cột `risk_code` tường minh.
- **Nếu thay đổi `risk_code` hiện hữu có làm mất khả năng truy xuất lịch sử không?**
  - **Không mất liên kết kỹ thuật theo `risk_id`** (vì 75+ bảng lõi vẫn join bằng `risks.id`), **NHƯNG sẽ làm đứt gãy truy xuất theo mã hiển thị (`risk_code`)** giữa: (1) `audit_log.message` (18,344 dòng), (2) `risk_review_snapshots` (157 dòng), (3) các file Excel/báo cáo đã xuất gửi Ban lãnh đạo/Kiểm toán nội bộ, và (4) các URL `/management/view.php?code=...` đã lưu/chia sẻ — **trừ khi** hệ thống triển khai bảng mapping alias (`old_risk_code -> risk_id`) và cơ chế redirect/dual-read.

---

## 6. Risk Ownership Architecture (Phase 4)

**Mức độ tin cậy:** Cao (Xác minh từ schema `centers`, `team`, `risks`, `risk_to_team`, `risk_team_relations` và `includes/team_integrity.php`).

### 6.1 Mô hình phân cấp thực tế trong hệ thống

```
Organization
  └── BLOCK (centers.unit_type = 'BLOCK', parent_center_id IS NULL) — 2 khối: Khối CNTT (CNTT), Khối Dữ liệu (KDL)
        └── CENTER (centers.unit_type = 'CENTER', parent_center_id -> BLOCK hoặc NULL như KVH) — 14 trung tâm
              └── TEAM (team.value, team.center_id -> centers.id) — 57 phòng/nhóm (57/57 đều thuộc 1 Center/Block)
                    └── RISK (risks.team_id, risks.center_id) — 598 rủi ro (598/598 có risks.center_id == team.center_id)
```

### 6.2 Trả lời các câu hỏi kiến trúc sở hữu (dựa trên Schema & Source Code)

1. **Center là đơn vị quản lý hay chỉ là đơn vị phân loại?**
   - **Là đơn vị quản lý có hiệu lực vận hành thực sự**, không chỉ là nhãn phân loại: `centers` được dùng làm phạm vi phân quyền RBAC (`role_scopes.center_id` có FK `fk_role_scopes_center`), phạm vi chu kỳ rà soát (`risk_review_cycles.center_id`), và chuỗi phê duyệt cấp Trung tâm/Khối.
2. **Team là đơn vị chịu trách nhiệm thực tế hay không?**
   - **Có.** `risks.team_id` (`NOT NULL`) là đơn vị sở hữu chính (Primary Team), quyết định `team.team_leader_user_id` cho phê duyệt cấp 1 và quyết định `risks.center_id` (được tự động suy diễn từ `team.center_id` trong cả `submit_risk()` và `update_risk()`). Dữ liệu thực tế cho thấy **598/598** Risk có `risks.center_id = team.center_id` (0 bản ghi lệch).
3. **Một Risk có thể liên quan nhiều Team không? Primary Team và Supporting Teams được quản lý thế nào?**
   - **Có ở tầng thiết kế, nhưng chưa được sử dụng thực tế trong dữ liệu hiện tại:**
     - **Primary Team:** Lưu tại `risks.team_id` (1 giá trị duy nhất) và đồng bộ 1-1 sang bảng `risk_to_team` (hiện có 600 dòng: 598 dòng khớp 1-1 với 598 Risk + **2 dòng orphan** không còn Risk tương ứng).
     - **Supporting / Related Teams:** Lưu tại bảng `risk_team_relations(risk_id, team_id)` (có FK tới `risks.id` và `team.value`), được ghi trong `submit_risk()` (`includes/functions.php:7471-7481`) và đọc trong `risk_duplicate.php`. Tuy nhiên, bảng `risk_team_relations` hiện có **0 bản ghi** trên `mbriskdata`.
4. **Việc thay đổi Center có bắt buộc phải thay đổi Team không?**
   - **Có — bị cưỡng chế nghiêm ngặt bởi `team_integrity.php`!**
   - Theo `includes/team_integrity.php:9-173`: **một Team đang sở hữu >= 1 Risk bị CHẶN không cho chuyển sang Center khác và không cho xóa.**
   - Do đó, muốn chuyển một Risk sang Center khác, người dùng **bắt buộc** phải đổi `risks.team_id` sang một Team thuộc Center đích (khi đó `update_risk()` tự động cập nhật `risks.center_id = get_center_id_for_team($primary_team_id)`).
5. **Risk có thể tồn tại khi Center thay đổi hoặc bị giải thể không?**
   - Theo `api/delete_center.php:31-66`, hệ thống **CHẶN xóa Center** nếu còn: child Center, Team thuộc Center, Risk thuộc Center, hoặc Review Cycle gắn với Center. Vì vậy Risk không thể "mồ côi" khi Center bị giải thể, nhưng việc giải thể/tái cơ cấu Center bắt buộc phải di chuyển toàn bộ Risk sang Team/Center mới trước — càng nhấn mạnh lý do **Risk Identifier không nên gắn cứng với cấu trúc tổ chức**.

---

## 7. Control Family & Control Measure Consistency Assessment (Phase 6)

**Mức độ tin cậy:** Cao (Xác minh trực tiếp schema & dữ liệu `cm_control_families`, `cm_measure_catalog`, `cm_control_implementations`, `cm_implementation_teams`, `cm_implementation_measures`, `cm_legacy_control_registry`).

### 7.1 Hiện trạng định danh Control Management trong `mbriskdata`

- `cm_control_families`: mới có **2 bản ghi** thử nghiệm (`family_code = '5235'`, `'2334'`), nhập tay tự do (`varchar(64) UNIQUE`), có cột `owner_team_id` (`11`, `14`), quan hệ M:N với `ce_control_library` (`cm_control_family_map`, 3 dòng) và `framework_controls` (`cm_control_family_framework_map`, 9 dòng).
- `cm_measure_catalog`: có **6 bản ghi** (`CM-A515-M01`, `CM-A515-M02`, `CM-A518-M01`, `CM-A518-M02`, `CM-A512-M01` và 1 bản ghi test `'control bắc'`), nhập tay qua `includes/cm/CmCatalogService.php:254-285`. Measure thuộc **Library Control** (`cm_control_measure_map`, M:N), sau đó được triển khai theo `cm_control_implementations` (có `primary_team_id` và bảng `cm_implementation_teams` phân biệt `assignment_type = 'PRIMARY'` vs supporting).
- `cm_legacy_control_registry`: có **3,052 bản ghi**, trong đó **1,050/1,050** bản ghi `IMPORTED` hiện đang ở trạng thái `scope_type = 'UNASSIGNED'`, `classification = 'UNKNOWN'`, và `1,992` bản ghi `SYNTHETIC` cũng đang `UNASSIGNED`.

### 7.2 Đánh giá các câu hỏi kiến trúc định danh Control Family & Control Measure

| Câu hỏi kiến trúc | Đánh giá & Khuyến nghị |
|---|---|
| **1. Family Code có nên phụ thuộc Primary Team (`TEAM-CF-001`)?** | **KHÔNG khuyến nghị gắn Team Code vào `family_code`.** Thứ nhất, bảng `team` hiện chưa có cột `team_code`. Thứ hai, gắn `TEAM` vào `family_code` sẽ lặp lại chính xác điểm yếu phụ thuộc tổ chức của `CENTER-ID` ở Risk Code (khi đổi tên/sáp nhập phòng ban hoặc chuyển quyền sở hữu Family, mã bị lỗi thời). Nên phân loại theo **tầng quản trị ổn định** (`CF-001` hoặc `ENT-CF-001` / `OP-CF-001` / `IMP-CF-001`) và quản lý Primary Team qua cột `owner_team_id`. |
| **2. Supporting Team có ảnh hưởng Family Code không?** | **KHÔNG.** Supporting Team chỉ là quan hệ phối hợp thực thi (`cm_implementation_teams`), mang tính động theo từng kỳ triển khai và tuyệt đối không được đưa vào mã định danh. |
| **3. Nếu chuyển Primary Team, Family Code có đổi không?** | **KHÔNG được đổi.** `family_code` phải là immutable identifier (tương tự nguyên tắc của Risk Code) để bảo toàn tham chiếu từ `cm_audit_log`, báo cáo tuân thủ ISO 27001 và các Control Mapping. |
| **4. Imported Control chưa mapping Team (`1,050` bản ghi `UNASSIGNED`) nên xử lý thế nào?** | Giữ nguyên trong vùng staging/registry (`cm_legacy_control_registry` với `scope_type = 'UNASSIGNED'`), có thể gán mã tạm theo nguồn `IMP-CF-xxx` (hoặc `IMP-CTL-xxxxxx`) cho đến khi hoàn tất quy trình phân loại (`governance_status = 'APPROVED'`) và map vào Enterprise Control / Control Family chính thức. Không gán cưỡng bức vào Team khi chưa có xác nhận sở hữu. |
| **5. Control Measure có cần giữ nguyên mã khi chuyển Family không?** | **CÓ — bắt buộc giữ nguyên.** Trong schema hiện tại, `cm_measure_catalog` gắn với `ce_control_library` (qua `cm_control_measure_map` — M:N), còn `cm_control_families` lại gom nhóm các `ce_control_library` (qua `cm_control_family_map` — M:N). Một Measure có thể liên quan nhiều Family hoặc một Control có thể chuyển Family. Nếu dùng định dạng `FAMILY-CODE-M01`, việc chuyển Family sẽ gây mâu thuẫn mã giống hệt `CENTER-ID`. Định dạng hiện có trong DB (`CM-A515-M01`, `CM-A518-M01` hoặc độc lập `MSR-000001` / `CM-M0001`) ổn định hơn nhiều so với `FAMILY-CODE-M01`. |

**Nhận xét tổng hợp về tính nhất quán:** Để hệ thống GRC thực sự nhất quán và bền vững trước tái cơ cấu tổ chức, nên áp dụng **một nguyên tắc định danh thống nhất (Unified Immutable Surrogate Key Principle)**:
- Mọi thực thể nghiệp vụ có vòng đời dài (**Risk**, **Control Family**, **Control Measure**) đều dùng **mã độc lập bất biến không chứa mã đơn vị tổ chức** (`RSK-000001`, `CF-0001` hoặc `ENT-CF-001`/`IMP-CF-001`, `MSR-000001` hoặc `CM-<STD>-M01`).
- **Center Code** (`centers.prefix`) và **Team Code** (nếu bổ sung sau này) đóng vai trò **thuộc tính sở hữu động (Dynamic Ownership Metadata)**, được hiển thị kèm trên UI/Báo cáo (Hybrid Display) nhưng **không** nhúng vào khóa định danh.

---

## 8. Option A / B / C Comparison (Phase 5)

| Tiêu chí đánh giá | Option A: Giữ Center-based (`<PREFIX>-<id>`) | Option B: Independent (`RSK-000001`) | Option C: Hybrid Display (`RSK-000001` + `RSK-000001 \| TTHT`) |
|---|---|---|---|
| **Nhận diện Center ngay trên giao diện/báo cáo** | Cao (nhưng **sai lệch** khi Risk chuyển Center — đã xảy ra ở `TTQTCNTT-1539`, `TTQTCNTT-1543`) | Thấp (phải nhìn cột Center riêng) | **Cao & luôn chính xác 100%** (Center Code lấy động từ `centers.prefix` hiện tại) |
| **Ổn định khi tái cơ cấu (đổi Center/prefix, tách/nhập phòng)** | Kém về ngữ nghĩa (sinh nhiều thế hệ prefix cho cùng 1 Center; mã cũ gây hiểu nhầm) | **Tuyệt đối ổn định** | **Tuyệt đối ổn định** |
| **Tác động lên DB & 75+ bảng `risk_id`** | Không (0 thay đổi) | Thấp ở tầng FK (`risk_id` giữ nguyên), **Trung bình–Cao** ở lớp mapping mã cũ (`audit_log`, `risk_review_snapshots`, URL) | Giống Option B + thêm 1 lớp helper format hiển thị UI/Export |
| **Tác động lên URL, API & Export** | Không | Cần đổi generator + hỗ trợ alias/redirect cho mã cũ | Cần đổi generator + hỗ trợ alias/redirect + cập nhật template hiển thị badge/cột Center |
| **Rủi ro đứt gãy Audit Trail (18,344 dòng `audit_log` + 157 snapshot)** | Không | **Cao** nếu rewrite mã cũ không có alias; **Thấp** nếu áp dụng Grandfathering hoặc bảng Alias | **Thấp** nếu áp dụng Grandfathering (chỉ áp dụng cho Risk mới) hoặc bảng Alias + Dual-Read |
| **Chi phí triển khai & kiểm thử** | Rất thấp (chỉ cần vá transaction trong `submit_risk()`) | Trung bình | Trung bình (+ nhẹ phần UI/Export) |
| **Tính đồng bộ với Control Family & Control Measure** | Kém (tạo tiền lệ nhúng cơ cấu tổ chức vào mã) | Tốt | **Tốt nhất** (tách bạch Identity và Ownership trên toàn nền tảng GRC) |

---

## 9. Recommended Architecture

Dựa trên bằng chứng kiểm toán, báo cáo đề xuất **lộ trình kiến trúc ưu tiên: Option C (Hybrid Display)**, với **hai biến thể triển khai** để Ban quản trị dự án phê duyệt tùy theo khẩu vị rủi ro:

1. **Khuyến nghị chính — Option C1 (Hybrid Display + Grandfathering cho 598 Risk lịch sử):**
   - **Risk mới:** Sinh mã độc lập bất biến `RSK-000001` (padding 6 chữ số từ `risks.id` hoặc sequence riêng, thực hiện **bên trong cùng transaction** tạo Risk).
   - **598 Risk hiện hữu:** **Giữ nguyên `risk_code` cũ** (`TTVHDVCN-1581`, `TTQTCNTT-1539`, ...) — không đụng chạm 18,344 bản ghi `audit_log`, 157 `risk_review_snapshots`, 54 `risk_access_log`, hay bất kỳ biên bản/báo cáo nào đã phát hành.
   - **Hiển thị thống nhất trên UI & Báo cáo:** Hiển thị `risk_code | <current centers.prefix>` (ví dụ `RSK-003036 | TTHT` và `TTQTCNTT-1539 | TTHT` — giúp loại bỏ hoàn toàn sự nhầm lẫn của 2 bản ghi lịch sử mà không phải sửa dữ liệu quá khứ).
   - **Ưu điểm:** Rủi ro migration gần bằng **0**, bảo toàn 100% tính toàn vẹn kiểm toán lịch sử, đồng thời đạt chuẩn kiến trúc cho toàn bộ dữ liệu tương lai.

2. **Phương án thay thế nếu bắt buộc chuẩn hóa 100% mã cũ — Option C2 (Hybrid Display + Alias Table & Dual-Read):**
   - Chuyển đổi toàn bộ 598 mã cũ sang `RSK-000001` (hoặc `RSK-<6-digit id>`), đồng thời tạo bảng bất biến `risk_code_aliases(old_code UNIQUE, risk_id, migrated_at)` để `get_risk_by_code()`, `/management/view.php?code=...`, `GET /management/risk/view_by_code`, và bộ lọc tìm kiếm chấp nhận cả mã cũ lẫn mã mới (301/302 redirect từ mã cũ sang mã mới).
   - Không sửa nội dung `audit_log.message` và `risk_review_snapshots` (giữ nguyên tính bất biến pháp chứng — forensic immutability).

3. **Phương án bảo thủ (Zero-Change) — Option A (nếu không được phê duyệt đổi chuẩn mã):**
   - Giữ nguyên `<centers.prefix>-<risks.id>`, nhưng **bắt buộc** khắc phục 2 điểm kỹ thuật đã phát hiện: (a) đưa bước ghi `risk_code` vào trong cùng transaction với `INSERT INTO risks`, và (b) bổ sung hiển thị rõ cột/badge `Current Center` để tránh hiểu nhầm ở các Risk đã chuyển Center.

---

## 10. Migration Risk Assessment (Phase 7 — Chỉ lập kế hoạch, CHƯA triển khai)

### 10.1 Đánh giá tác động theo 10 khía cạnh (nếu chọn Option B hoặc C)

| Khía cạnh | Mức độ tác động | Phân tích chi tiết |
|---|---|---|
| **1. Database** | Thấp–Trung bình | `risks.risk_code` (`varchar(50) UNIQUE`) đã đủ độ dài cho `RSK-000001`. Nếu chọn C2, cần thêm bảng `risk_code_aliases` (có `UNIQUE(alias_code)` và index `risk_id`). Không cần sửa 75+ bảng dùng `risk_id`. |
| **2. Application** | Trung bình | Cập nhật `generate_risk_code()` (`includes/functions.php:30886`), `submit_risk()` (đưa vào transaction), `ImportService::ensureRiskCode()` (`includes/import/ImportService.php:3345`), `get_risk_by_code()` (thêm fallback alias nếu C2), và helper hiển thị Hybrid (`RSK-000001 \| PREFIX`). `validate_risk_code_format()` (`/^[A-Z0-9][A-Z0-9\-]{1,48}[A-Z0-9]$/`) **đã tương thích sẵn** với `RSK-000001`. |
| **3. API** | Thấp–Trung bình | `GET /management/risk/view_by_code` và các response JSON trả về `risk_code` vẫn giữ nguyên contract chuỗi. Nếu C2, cần tra cứu qua `risk_code_aliases` để client cũ gọi mã cũ không bị HTTP 404. |
| **4. Import / Export** | Trung bình | Import hiện khớp theo `external_id`/`reference_id`/`(subject, assessment, team)` nên ít rủi ro phá vỡ UPSERT; cần cập nhật `ensureRiskCode()` và các file export Excel/CSV (`reports/dynamic/export_dynamic_my_risks_xlsx.php`, `reports/export_report_my_risks.php`) để xuất tách bạch cột `Risk Code` và cột `Current Center Code`. |
| **5. Reporting** | Trung bình | Các báo cáo động, dashboard v2 (`risk_dashboard_v2.php`), `reporting.php` sort theo `risk_code` — với `RSK-000001` (zero-padded 6 chữ số), thứ tự sort chữ cái sẽ khớp hoàn hảo thứ tự số học (tốt hơn hiện tại vì `TTHT-999` vs `TTHT-1000` đang sort sai theo chuỗi). |
| **6. Audit Trail** | **Cao (nếu rewrite mã cũ)** | 18,344 dòng `audit_log.message`, 157 `risk_review_snapshots`, 54 `risk_access_log` đang lưu mã cũ. **Tuyệt đối không UPDATE `audit_log`** (vi phạm tính bất biến bằng chứng kiểm toán). Phải dùng Grandfathering (C1) hoặc bảng Alias (C2). |
| **7. Integration** | Thấp | `jira_issues` hiện 0 dòng; VRM (`vendor_risk_items`) dùng mã độc lập. Cần rà soát các bookmark/tài liệu ngoài đang lưu URL `?code=<OLD_CODE>`. |
| **8. Historical Data** | Cao (nếu C2) / Không (nếu C1) | Cần bảo toàn liên kết truy xuất ngược giữa `risk_review_snapshots.risk_code` và `risks.id`. |
| **9. Performance** | Không đáng kể | `risk_code` và `alias_code` đều có `UNIQUE` index (B-Tree O(log n) trên 598 dòng). Join lấy `centers.prefix` cho Hybrid Display đã sẵn có trong hầu hết truy vấn danh sách Risk. |
| **10. Backward Compatibility** | Trung bình–Cao | Đảm bảo tìm kiếm bằng mã cũ (`risk_matches_id_filter()`), URL `?code=<OLD_CODE>`, và API `view_by_code` đều hoạt động thông suốt. |

### 10.2 Chiến lược Migration đề xuất (8 bước — Chỉ thực thi sau khi có phê duyệt)

1. **Backup:** Thực hiện full logical dump `mariadb-dump --single-transaction --routines --triggers mbriskdata` kèm checksum SHA-256 trước mọi thay đổi.
2. **Mapping Old Code ↔ New Code:** (Áp dụng cho C2) Tạo bảng `risk_code_aliases (id, risk_id, alias_code UNIQUE, is_primary, created_at, reason)` và xuất bảng đối chiếu CSV (598 dòng) được ký duyệt trước khi chạy.
3. **Backward Compatibility:** Cập nhật `get_risk_by_code()`, `management/view.php?code=`, `viewriskByCode()`, và `risk_matches_id_filter()` hỗ trợ tra cứu 2 tầng (`risks.risk_code` → `risk_code_aliases.alias_code`).
4. **Dual-Read / Alias Strategy:** Trong ít nhất 12 tháng (hoặc vĩnh viễn), mọi truy vấn theo mã cũ tự động resolve ra `risks.id` và chuyển hướng/trả về `risk_code` mới, đồng thời hiển thị chú thích *"Former Code: TTQTCNTT-1539"* trên trang chi tiết Risk.
5. **Validation:** Kiểm tra tự động: `COUNT(risks) = 598`, `0 NULL/empty risk_code`, `0 duplicate`, 100% URL cũ resolve đúng `risks.id`, 100% snapshot & audit log khớp `risk_id`, test đồng thời (concurrency test) tạo Risk mới trong cùng transaction.
6. **Rollback:** Giữ snapshot DB pre-migration + script rollback khôi phục `risks.risk_code` từ `risk_code_aliases` (vì `audit_log` và `risk_review_snapshots` không bị chỉnh sửa, rollback sạch 100%).
7. **Audit Evidence:** Lưu lại bản dump checksum, bảng mapping 598 dòng, log kết quả validation, và biên bản nghiệm thu trong thư mục chứng từ kiểm toán.
8. **Acceptance Criteria:**
   - 100% Risk mới sinh mã theo chuẩn mới trong cùng transaction (`0` cửa sổ `risk_code IS NULL`).
   - 100% mã cũ vẫn truy cập được qua UI và API (không lỗi 404).
   - 0 dòng `audit_log` hoặc `risk_review_snapshots` bị sửa đổi nội dung lịch sử.
   - 100% bộ test hiện hữu (`tests/audit_duplicate_risk_code.php`, `tests/review_cycle_retention_test.php`, `scripts/tests/rbac_auditor_detail_regression.php`) pass.

---

## 11. Open Issues

| ID | Mức độ | Mô tả vấn đề phát hiện trong quá trình audit | Bằng chứng |
|---|---|---|---|
| **OI-01** | **Trung bình** | **Cửa sổ `risk_code IS NULL` ngoài transaction:** `submit_risk()` commit `INSERT INTO risks` trước rồi mới gọi `generate_risk_code()` (mở kết nối DB riêng) và `UPDATE risks SET risk_code`. Nếu crash giữa chừng, Risk tồn tại mà không có `risk_code`. | `code-mbrisk/includes/functions.php:7423-7463` |
| **OI-02** | **Thấp–Trung bình** | **2 bản ghi orphan trong `risk_to_team`:** `risk_to_team` có 600 dòng trong khi `risks` có 598 dòng (2 dòng tham chiếu `risk_id` không còn tồn tại trong `risks`). | SQL: `SELECT COUNT(*) FROM risk_to_team rtt LEFT JOIN risks r ON r.id = rtt.risk_id WHERE r.id IS NULL` → `2` |
| **OI-03** | **Thấp** | **Cột di sản `risks.prefix_id` không còn dùng** (`0/598` bản ghi có dữ liệu) và bảng `risk_code_audit` trống (`0` dòng) nhưng vẫn nằm trong schema và `risk_delete_integrity.php`. | SQL: `SELECT COUNT(*) FROM risks WHERE prefix_id IS NOT NULL` → `0`; `risk_code_audit` → `0` |
| **OI-04** | **Trung bình** | **79/81 bảng chứa `risk_id` không có Foreign Key vật lý** tới `risks.id`; tính toàn vẹn phụ thuộc hoàn toàn vào ứng dụng PHP (`risk_delete_integrity.php`). | `INFORMATION_SCHEMA.KEY_COLUMN_USAGE` (chỉ có 2 FK: `risk_review_snapshots`, `risk_team_relations`) |
| **OI-05** | **Thấp–Trung bình** | **Định danh `cm_control_families` và `cm_measure_catalog` chưa có chuẩn hóa tự động:** Hiện cho phép nhập tay tự do (`family_code = '5235'`, `'2334'`; `measure_code = 'control bắc'`), và có **1,050** `IMPORTED` legacy controls ở trạng thái `UNASSIGNED`. | SQL trên `cm_control_families`, `cm_measure_catalog`, `cm_legacy_control_registry` |
| **OI-06** | **Thấp** | **Lỗi trùng lặp `risk_id` lịch sử trong `audit_log`:** `audit_log` của `risk_id = 1539` chứa bản ghi ngày `2026-08-27` mang mã `TTAI-1539` (rủi ro cũ đã xóa/reset trước đợt import ngày `2026-09-04` tạo `TTQTCNTT-1539`). | SQL trên `audit_log WHERE risk_id = 1539` |

---

## 12. Final Decision Recommendation & Acceptance Gates

### 12.1 Khuyến nghị quyết định cuối cùng

Đề nghị Ban quản trị dự án xem xét phê duyệt một trong hai hướng sau (ưu tiên theo thứ tự):

1. **Khuyến nghị số 1 (Ưu tiên): Phê duyệt Option C1 — Hybrid Display (`RSK-000001 | <CENTER_PREFIX>`) với cơ chế Grandfathering cho 598 Risk lịch sử**, kết hợp đưa bước sinh `risk_code` vào trong cùng transaction của `submit_risk()`.
   - Tách bạch triệt để **Định danh bất biến (Identity)** khỏi **Cơ cấu tổ chức động (Ownership)**, đồng bộ nguyên tắc với Control Family và Control Measure, trong khi **không** tạo rủi ro đứt gãy 18,344 dòng `audit_log` và 157 `risk_review_snapshots`.
2. **Khuyến nghị số 2 (Nếu yêu cầu đồng nhất 100% định dạng mã trên toàn hệ thống): Phê duyệt Option C2 — Hybrid Display + bảng `risk_code_aliases` + Dual-Read**, thực hiện theo đúng chiến lược 8 bước ở Mục 10.2.
3. **Phương án dự phòng (Zero-Disruption): Giữ Option A** nếu tổ chức chưa sẵn sàng thay đổi quy ước mã, nhưng vẫn cần 1 đợt sửa nhỏ để đóng lỗ hổng transaction (OI-01) và hiển thị bổ sung cột Current Center.

### 12.2 Bảng đánh giá Acceptance Gates

| Gate | Acceptance Criteria | Trạng thái | Bằng chứng xác nhận |
|---|---|---|---|
| **G0** | Environment verified | **PASS** | `mbriskdata` (MariaDB 10.11.16), 3 Docker containers healthy, 598 Risks / 16 Centers / 57 Teams |
| **G1** | Risk Code generation fully traced | **PASS** | `generate_risk_code()`, `submit_risk()`, `ImportService::ensureRiskCode()`, `risk_duplicate.php`, `update_risk()`, 0 triggers/routines sinh mã |
| **G2** | Center dependency verified | **PASS** | 596/598 khớp prefix, 2/598 lệch lịch sử (`TTQTCNTT-1539`, `TTQTCNTT-1543`), 0 NULL, 0 duplicate |
| **G3** | Database references mapped | **PASS** | 81 bảng/view `risk_id`, 7 bảng `risk_code`, 2 FK vật lý, 1 trigger archive, API/Export/URL đã phân loại A–E |
| **G4** | Historical audit integrity assessed | **PASS** | 18,344 / 277,917 dòng `audit_log` nhúng `risk_code`, 157 `risk_review_snapshots`, 54 `risk_access_log` |
| **G5** | Ownership model verified | **PASS** | 2 BLOCK + 14 CENTER + 57 Team (57/57 có Center), 598/598 khớp `team.center_id`, `team_integrity.php` chặn move/delete |
| **G6** | Control Family consistency assessed | **PASS** | `cm_control_families` (2), `cm_measure_catalog` (6), `cm_legacy_control_registry` (3,052; 1,050 IMPORTED UNASSIGNED) |
| **G7** | Options A/B/C evaluated | **PASS** | So sánh khách quan 7 tiêu chí trên hệ thống thực tế |
| **G8** | Migration risks documented | **PASS** | Đánh giá 10 chiều tác động + chiến lược 8 bước đầy đủ |
| **G9** | Independent conclusion supported by evidence | **PASS** | Mọi kết luận gắn file path, số dòng, truy vấn SQL và số liệu thực tế |

---

**FINAL STATUS:** `PASS — ARCHITECTURE FULLY UNDERSTOOD`

> **STRICT STOP CONDITION:** Báo cáo kiểm toán đã hoàn tất ở chế độ **STRICT READ-ONLY**. Không có bất kỳ thay đổi nào được thực hiện trên source code, database, schema, hoặc cấu hình Docker. Kết quả audit này **không** phải là phê duyệt triển khai; hệ thống dừng tại đây để chờ người dùng xem xét và phê duyệt phương án kiến trúc.
