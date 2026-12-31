# 29 — POST-GO-LIVE SHADOW MODE VERIFICATION PLAN & REPORT (READ-ONLY)

**Timestamp kiểm chứng:** `2026-12-18 13:24 (+07:00)`  
**Môi trường:** Production (`mbriskdata` + `mbrisk-web`) — **100% Read-Only Verification (`0` ghi vào `mbriskdata`)**.

---

## 1. Kết quả 6 Hạng mục Kiểm tra Shadow Mode (Read-Only)

### 1.1 Kiểm tra toàn bộ đường đọc/ghi của CM, API, UI, Cron & Background Jobs
- **`cron/`:** **`0` file** tham chiếu `cm_*` hay `risk_control_effectiveness`.
- **`scripts/`:** Chỉ `scripts/cm_shadow_calculation_598.php` (100% chỉ đọc).
- **`includes/cm/` (`6` services):** Mọi thao tác ghi (`CmCatalogService`, `CmEvidenceService`, `CmImplementationService`, `CmOceEngine`, `CmRiskMappingAndAdapterService`) đều ghi `CmAuditService::record()` vào `cm_audit_log`.
- **`control-management/` (`7` UI/API files):** Hiện `risk_mappings.php:23` khóa cứng `$shadowOnly = true` → **`cm_synced_rce_rows = 0`** trên `mbriskdata`.

### 1.2 Kiểm tra 4 Gate Policy Rules & Tác động tới OCE
- **Xác minh live trên `mbriskdata.cm_gate_policy_rules`:**
  1. `critical` + `NOT_IMPLEMENTED` → `cap_l = 0.1000`, `cap_i = 0.1000`
  2. `critical` + `FAILED` → `cap_l = 0.1000`, `cap_i = 0.1000`
  3. `critical` + `NOT_ASSESSED` → `cap_l = 0.3000`, `cap_i = 0.3000`
  4. `critical` + `APPROVED_EXCEPTION` → `cap_l = 0.3000`, `cap_i = 0.3000`
- **Khả năng tác động tới OCE:** **CÓ (đúng theo thiết kế Gate A `BLK-03A`/`BLK-03B`).** Khi Control có bất kỳ Measure `critical` nào ở 1 trong 4 trạng thái trên, `CmOceEngine::computeControlOce()` giới hạn `Final_OCE_L = min(Weighted_OCE_L, cap_l)` và `Final_OCE_I = min(Weighted_OCE_I, cap_i)` (lấy `min` chặt nhất từng trục). Trong Shadow Mode, các rule này chỉ tác động trong tầng `cm_control_assessments` / `cm_risk_control_assessments` và **chưa** ghi vào `risk_control_effectiveness`.

### 1.3 Đối chiếu Migration 143 với Schema & RBAC thực tế trên Production (`mbriskdata`)
- **`ce_control_library`:** Đủ `9/9` cột mở rộng additive (`control_objective`, `owner_user_id`, `version`, `effective_from`, `approval_status`, `created_by`, `approved_by`, `approved_at`, `row_version`); giữ nguyên `37` controls gốc.
- **`risk_control_effectiveness`:** Đủ `2/2` cột traceability nullable (`cm_risk_control_assessment_id`, `sync_hash`), `0` FK cứng, `0` xóa `1,316` orphan.
- **`cm_*` Tables & FKs:** Đủ `12/12` bảng `cm_*` (`341` base tables tổng), `12` Foreign Keys.
- **Unified RBAC:** Đủ `10/10` quyền `cm.*` map trên `11/11` Production roles (`AUDITOR = 3` chỉ đọc); **`legacy_ptu_cm_rows = 0`** (`0` dùng `permission_to_user`).

### 1.4 Kiểm tra tính bất biến của `cm_audit_log` & Khả năng ghi nhận Audit
- Xác minh trực tiếp `ACTION_STATEMENT` trong `information_schema.TRIGGERS` trên `mbriskdata`:
  - `trg_cm_audit_log_no_update` (`BEFORE UPDATE`): `SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cm_audit_log is immutable: UPDATE denied'`
  - `trg_cm_audit_log_no_delete` (`BEFORE DELETE`): `SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cm_audit_log is immutable: DELETE denied'`
- Toàn bộ 100% điểm ghi trong `includes/cm/` và `control-management/` đều gọi `CmAuditService::record()`.

### 1.5 Shadow Calculation (Read-Only, không Live Sync) trên `mbriskdata`
- `db = mbriskdata`, `read_only = true`, `live_risks = 598`, `orphan_rce_excluded = 1,316`, `grandfathered_draft_rows = 12`, `phase4_unified = 598/598`, `uses_de_false = 598/598`, **`unexpected_deltas = 0`**, **`status = PASS`**.

---

## 2. Danh sách 3 Blocker còn lại trước khi chuyển từ Shadow Mode sang Active Mode (Live Sync)

| # | Blocker | Mô tả kỹ thuật | Cách khắc phục trước khi kích hoạt |
| :-: | :--- | :--- | :--- |
| **B1** | **Thiếu Feature Flag / Kill-Switch (`cm_ce_live_sync_enabled`)** | `control-management/risk_mappings.php:23` đang khóa cứng `$shadowOnly = true`; chưa có cờ cấu hình để bật Active Mode và tắt khẩn cấp về Shadow Mode. | Thêm `CmRiskMappingAndAdapterService::isLiveSyncEnabled(PDO $db)` đọc `settings.name = 'cm_ce_live_sync_enabled'` (mặc định `'0'`, kill-switch tức thì). |
| **B2** | **Row-Level Ownership Guard trên 2 đường ghi legacy (`ce_lifecycle_control.php`, `ce_autofill.php`)** | `ce_ui_prune_controls()` đã có `AND cm_risk_control_assessment_id IS NULL`, nhưng `ce_lifecycle_set_risk_state()` (`L538`) và `ce_autofill_update_from_maturity()` (`L255-276`) chưa bỏ qua dòng CM-managed. | Bổ sung điều kiện `AND cm_risk_control_assessment_id IS NULL` (có kiểm tra `field_exists_in_table`) cho cả 2 hàm. |
| **B3** | **Batch Cache Invalidation sau Live Sync** | Sau khi `syncApprovedAssessmentToRce(..., $shadowOnly = false)` commit vào `rce`, cần gọi `ce_risk_batch_invalidate_control_effectiveness($risk_id)` để cache danh sách Risk đồng bộ tức thì. | Bổ sung gọi `ce_risk_batch_invalidate_control_effectiveness()` ngay sau khi commit Live Sync trong `CmRiskMappingAndAdapterService.php`. |


---

## 3. KẾT QUẢ KHẮC PHỤC 3 BLOCKER & KÍCH HOẠT ACTIVE MODE (`2026-12-18 13:26 +07:00`)

- **B1 — Feature Flag / Kill-Switch:** Đã bổ sung `CmRiskMappingAndAdapterService::isLiveSyncEnabled(PDO $db)` đọc `settings.cm_ce_live_sync_enabled` (và env `CM_CE_LIVE_SYNC_ENABLED`), hiển thị badge `ACTIVE MODE — Live CE Sync Enabled` và nút `Sync to CE (Active)` (yêu cầu quyền `cm.risk_mapping.approve` + Maker–Checker SoD) trên `control-management/risk_mappings.php`.
- **B2 — Row-Level Ownership Guard bổ sung:** Đã thêm `AND cm_risk_control_assessment_id IS NULL` (bọc `field_exists_in_table`) vào `ce_lifecycle_set_risk_state()` (`includes/ce_lifecycle_control.php:538`) và `ce_autofill_update_from_maturity()` (`includes/ce_autofill.php:255-281`).
- **B3 — Batch Cache Invalidation:** Đã gọi `ce_risk_batch_invalidate_control_effectiveness()` ngay sau khi commit Live Sync trong `CmRiskMappingAndAdapterService.php`.
- **Kiểm thử trước & sau kích hoạt:** `4/4` `php -l` **PASS**, `cm_control_management_test.php` **`24/24 PASS`**, `ce_pipeline_hardening_test.php` **PASS**, `ce_aggregation_test.php` **PASS**.
- **Kích hoạt Production (`mbriskdata`):** Đã bật `settings.cm_ce_live_sync_enabled = '1'` trên `mbrisk_test123`, `mbrisk_uat`, và `mbriskdata` (`PROD_LIVE_SYNC_ENABLED = TRUE`); `6/6` `CHECKSUM TABLE` lõi trên `mbriskdata` khớp 100%.
- **Kill-Switch Rollback tức thì (quay về Shadow Mode trong < 1 giây):**
  ```sql
  UPDATE settings SET value = '0' WHERE name = 'cm_ce_live_sync_enabled';
  ```
