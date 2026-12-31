# 02 — DISC-08: FINAL RCE & `risk_controls` REMEDIATION PLAN

**Ngày lập:** 2026-12-17  
**Cơ sở đối chiếu:** `preflight-closure/02_DISC08_DEPENDENCY_SCAN_EVIDENCE.md` (scan `7,291` `.php`, `2,147` `.js`, `151` `.sql`) + kiểm toán sâu dòng-lệnh 9 đường ghi `rce` & 2 deletion guards `risk_controls`.  
**Trạng thái DISC-08:** **`OPEN — REMEDIATION PLAN READY (CHƯA ĐÓNG DO GATE E CHƯA ĐƯỢC CẤP)`** *(không sửa source code trong phiên này)*.

---

## 1. Phân loại toàn bộ đường đọc `risk_control_effectiveness` không `JOIN risks` & Quyết định xử lý riêng biệt

*(Không áp dụng một quy tắc lọc chung cho tất cả — phân biệt rõ truy vấn nghiệp vụ vs kiểm toán/lịch sử vs bảo trì.)*

| Nhóm phân loại | File & Function (Line) | Có thể đọc orphan? | Đọc orphan có chủ đích? | Ảnh hưởng Risk nghiệp vụ / Nguy cơ mất Audit? | Quyết định xử lý đề xuất (Sau Gate E — M5) |
| :--- | :--- | :---: | :---: | :--- | :--- |
| **API / Governance (Runtime)** | `includes/api.php:6293-6295` (`updateControlResponse`) | **CÓ** | **Không** | **CAO:** Thổi phồng `reuse_count`, chặn giả xác nhận `>= 10` (`400 requires_confirmation`). Không ảnh hưởng audit lịch sử. | **SỬA (Bổ sung `INNER JOIN risks r ON r.id = rce.risk_id`)** để chỉ đếm live Risks. |
| **API v2 (Runtime)** | `includes/ce_p5_api.php:319-327` (`api_v2_control_definition_reuse_count`) | **CÓ** | **Không** | **CAO:** API trả số lượng Risk tái sử dụng sai lệch do cộng cả 1.316 orphan. | **SỬA (Bổ sung `INNER JOIN risks r ON r.id = rce.risk_id`)**. |
| **Control Mgmt / Analytics (Runtime)** | `includes/ce_control_normalization.php:568-585` (`ce_p3_analytics_control_reuse`) | **CÓ** | **Không** | **CAO:** Sai lệch `risk_count` & `avg_oce_l/i` giữa analytics cũ và CM. | **SỬA (Bổ sung `INNER JOIN risks r ON r.id = rce.risk_id`)**. |
| **CE Pipeline / AI Suggestion (Runtime)** | `includes/ce_control_suggestion_engine.php:137-151` (`ce_suggest_load_historical_ce`) | **CÓ** | **Không** | **TRUNG BÌNH:** Làm nhiễu `avg_CE_L/I` và `std_dev` gợi ý bằng Risk đã xóa. | **SỬA (Bổ sung `INNER JOIN risks r ON r.id = rce.risk_id`)**. |
| **Control Mgmt / Global Fan-Out (Runtime)** | `includes/ce_control_enhancement.php:77-81` (`ce_enhancement_affected_risk_ids`) | **CÓ** | **Không** | **CAO:** Fan-out nâng cấp control quét cả `risk_id` đã xóa! | **SỬA (Bổ sung `INNER JOIN risks r ON r.id = rce.risk_id`)**. |
| **Target CE / Audit Helper** | `includes/ce_control_helper.php:1053-1058, 1118` (`ce_synthetic_target_audit_load_catalog`, `..._distinct_linked_ids`) | **CÓ** | **Một phần** (audit toàn bảng) | **TRUNG BÌNH:** Dùng để kiểm toán synthetic controls; nếu lọc bỏ hết có thể che giấu orphan cần báo cáo. | **GIỮ NGUYÊN truy vấn audit**, bổ sung cột phân tách `live_count` vs `orphan_count` thay vì ẩn dữ liệu. |
| **Audit / History** | `includes/risk_treatment_audit.php:176-182` (`risk_treatment_count_invalid_states`) | **CÓ** (nếu `mitigations` orphan) | **Không** | **THẤP:** Có thể thổi phồng bộ đếm trạng thái sai nếu có `mitigations` orphan. | **SỬA NHẸ (`INNER JOIN risks r ON r.id = m.risk_id`)** để báo cáo đúng live Risks, không xóa dữ liệu audit. |
| **Cleanup / One-off Migration** | `includes/ce_target_li_migration.php:346-357`, `includes/ce_phase5_cleanup.php:43-374`, `scripts/migrate_target_baseline.php:40`, `ownership_migration_health.php:49`, `run_ce_control_level_migration.php:12-38` | **CÓ** | **Có** (công cụ bảo trì/migration) | **THẤP:** Không chạy trong runtime nghiệp vụ; sửa bừa có thể làm sai chức năng dọn dẹp/kiểm kê orphan. | **GIỮ NGUYÊN** (không chạy tự động; chỉ dùng khi có quyết định Data Owner ở M6). |
| **Report / Export / Security Gate** | `includes/project_risk.php:336`, `security_gate.php:587,614`, `security_reporting.php:538-820`, `reporting.php:12161` | **KHÔNG** | N/A | Đều đã `INNER JOIN risks` hoặc lọc theo `$risk_id` sống. | **GIỮ NGUYÊN** (đã an toàn). |
| **Views (`risk_control_instances`, `ce_audit_view`)** | `includes/upgrade.php:4194` & `2308` | `risk_control_instances`: CÓ (`0` caller); `ce_audit_view`: KHÔNG | N/A | Không có rủi ro runtime hiện tại; `ce_audit_view` đọc `ce_change_log` (bảo toàn lịch sử). | **GIỮ NGUYÊN** (không đụng `ce_audit_view`). |

---

## 2. Phương án khắc phục 2 Deletion Guards của `risk_controls` (Chỉ lập phương án — Chưa sửa code)

- **Bằng chứng lỗi chặn xóa giả đã xác minh:**
  1. `code-mbrisk/admin/delete_iso_controls.php:50-51`: `SELECT COUNT(*) FROM risk_controls WHERE control_id = :id` (`:id` là `ce_control_library.id` kiểu INT).
  2. `code-mbrisk/includes/ce_control_library_db.php:1885-1886` (`ce_control_library_ids_in_use()`): `SELECT COUNT(*) FROM risk_controls WHERE control_id = :id`.
  - Vì `risk_controls.risk_id` lưu `risks.id` nội bộ (xác minh tại `includes/risk_duplicate.php:710-730`), bất kỳ dòng nào trong **200 dòng orphan** có `control_id = :id` đều làm hàm trả về `> 0` và chặn xóa giả (`ControlsInUseCannotDelete`), trong khi không còn Risk sống nào sử dụng.
- **Đề xuất sửa tối thiểu (áp dụng tại M5 sau Gate E):**
  ```sql
  SELECT COUNT(*)
  FROM risk_controls rc
  INNER JOIN risks r ON r.id = rc.risk_id
  WHERE rc.control_id = :id
  ```
  *(Áp dụng tương tự nếu cần kiểm tra `ce_risk_controls` tại `ce_control_library_db.php:1876` sau khi kiểm tra live.)*
- **Bảo toàn nguyên tắc:** Không xóa 200 dòng orphan, không sửa dữ liệu lịch sử, giữ 100% cơ chế chặn xóa đối với mọi Control thực sự đang liên kết với Risk còn tồn tại.
- **Test cases dự kiến (`DISC-08-DEL-01..02` trên `mbrisk_test123`):**
  1. Control chỉ có dòng `risk_controls` orphan (Risk đã xóa) → `ce_control_library_ids_in_use()` không chặn xóa; 200 orphan vẫn nguyên vẹn.
  2. Control có ít nhất 1 dòng `risk_controls` trỏ tới Risk sống → vẫn bị chặn xóa chính xác.

---

## 3. Tiêu chí chính thức để đóng `DISC-08`

`DISC-08` **chỉ được chuyển sang `CLOSED`** khi đồng thời đạt 4 điều kiện sau (sau Gate E):
1. Toàn bộ 5 hàm đọc `rce` + 2 deletion guards `risk_controls` + `risk_treatment_audit.php` đã được sửa kèm code review.
2. Ma trận quyền sở hữu ghi (`03_RCE_READ_WRITE_OWNERSHIP_MATRIX.md`) được áp dụng trong `CmCeAdapterService` ở M5 (chặn ghi cạnh tranh từ 8 đường ghi cũ đối với Risk đã quản lý bởi CM).
3. Test cases `DISC-08-DEL-01..02`, `DISC-08-RCE-01..05`, và `REG-01` chạy và **PASS thực tế** trên `mbrisk_test123`.
4. Shadow Calculation 598 Risks chứng minh `0` regression ngoài dự kiến.
