# 02 — DISC-08: EXHAUSTIVE STATIC DEPENDENCY SCAN EVIDENCE

**Ngày kiểm chứng:** 2026-12-17  
**Phạm vi quét thực tế (`/Users/code_prj/mbrisk/code-mbrisk/`):** **`7,291` file `.php`**, **`2,147` file `.js`**, **`151` file `.sql`** (kèm `.html`/`.tpl`/`.vue`).  
**Trạng thái DISC-08:** **`PARTIALLY CLOSED — REQUIRES REMEDIATION DECISION FOR 5 LIVE ORPHAN-READING FUNCTIONS & 2 DELETION GUARDS`** *(không tự đóng khi chưa thống nhất xử lý các hàm đọc orphan phát hiện được)*.

---

## 1. Phân tích toàn diện `risk_controls` (200 / 200 dòng orphan — `BLK-04A`)

### 1.1 Phạm vi phát hiện trên toàn Repository
- **Production PHP:** `6` file (`1` chỉ là comment, `5` có SQL).
- **CLI Scripts:** `1` file (`scripts/cleanup_risk_orphans.php`).
- **Tests:** `3` file (`tests/delete_risks_transactional_result_test.php`, `tests/phase4_retention_test.php`, `tests/risk_delete_integrity_test.php`).
- **Evidence/Schema:** `1` PHP (`docs/go-live-closure/G1/evidence/g1_validate_restore.php`), `1` SQL (`recovery_schema_mbrisk_test123.sql`).
- **`reports/`, `api/`, `includes/ce_ai/`, JS, Views, Background Jobs, Exports:** **`0` file**.
  - *Xác minh API v2 `/risk-controls` (`api/v2/index.php:225-227`):* định tuyến tới `api_v2_risk_controls()` (`includes/ce_p5_api.php:75-157`), gọi `get_risk_controls()`, `ce_p5_upsert_risk_control()`, `ce_p5_delete_risk_control()` (`includes/ce_risk_controls_engine.php:16-41, 340, 379`) — **chỉ thao tác bảng `ce_risk_controls`**, không đụng `risk_controls`.

### 1.2 Bảng chi tiết toàn bộ 6 file PHP Production + 1 Script tham chiếu `risk_controls`

| File | Line(s) | Function | SQL Statement / Dynamic SQL | Join `risks`? | Caller gián tiếp | Có thể đọc / bị ảnh hưởng bởi 200 orphan? |
| :--- | :---: | :--- | :--- | :---: | :--- | :--- |
| `admin/delete_iso_controls.php` | `47-55` | Top-level POST handler | `SELECT COUNT(*) FROM risk_controls WHERE control_id = :id` (bọc `table_exists`) | **Không** | UI quản trị xóa ISO Control | **CÓ — RỦI RO THỰC TẾ:** 200 dòng orphan có thể gây chặn xóa giả (`ControlsInUseCannotDelete`) đối với control thực chất không còn Risk nào dùng. |
| `includes/ce_control_library_db.php` | `1866, 1884-1890` | `ce_control_library_ids_in_use()` | `SELECT COUNT(*) FROM risk_controls WHERE control_id = :id` (bọc `table_exists`) | **Không** | `ce_control_library_bulk_soft_delete()` (`L1912`, hiện chưa có caller khác) | **CÓ:** Cùng rủi ro chặn xóa giả nếu hàm bulk soft-delete được gọi. |
| `includes/ce_control_helper.php` | `979, 1114-1132, 1157, 1196-1197, 1423-1424, 1738-1740, 1857-1899` | `ce_synthetic_target_audit_distinct_linked_ids()`, `..._find_orphans()`, `..._link_flags()`, `..._audit_run()`, `..._fix_purge_risk()`, `..._fix_ensure_risk_controls()` | `SELECT DISTINCT control_id FROM risk_controls WHERE control_id IN (...)` (`L1114, 1132`); `SELECT 1` / `DELETE` / dynamic `INSERT INTO risk_controls (...)` | **Không** (`L1114, 1157`); lọc `$risk_id` sống ở `L1196, 1423` | `create_synthetic_target_control_axes()` (`L839`), `ce_synthetic_target_fix_risk()` (`L2289`), `scripts/audit_synthetic_target_controls.php:64` | **CÓ (nhẹ):** `..._find_orphans()` quét không join `risks` có thể che khuất orphan synthetic control. |
| `includes/risk_duplicate.php` | `109, 118-123, 710-736` | `risk_duplicate_fetch_controls()`, `risk_duplicate_copy_controls()` | `SELECT * FROM risk_controls WHERE risk_id = :rid`; dynamic `INSERT INTO risk_controls ({$insert_cols})` | Không (nhưng `$source_risk_id` đã qua `get_risk_by_id()`) | `management/duplicate_risk.php:104, 126` | **Không** (không thể nhân bản Risk đã xóa). |
| `includes/risk_delete_integrity.php` | `46` | `risk_delete_dependency_policy()` | Danh sách bảng `'delete'` khi xóa Risk | N/A | `risk_delete_operational_relationships()`, `scripts/audit_risk_orphans.php:31`, `scripts/production_preflight.php:149` | Không (chính sách định nghĩa xóa theo Risk). |
| `includes/ce_control_enhancement.php` | `12` | Comment only | Không có SQL | N/A | N/A | Không. |
| `scripts/cleanup_risk_orphans.php` | `17, 52` | CLI cleanup | Danh sách `$liveTables` dọn orphan | N/A | Chạy thủ công CLI | Dùng để dọn orphan (không chạy khi chưa duyệt `BLK-04A`). |

> **Đính chính quan trọng so với kết luận sơ bộ trước đó:** Không thể kết luận "regression risk = 0" một cách đơn giản — dù **0 báo cáo/API/AI** phụ thuộc 200 dòng orphan trong `risk_controls`, việc giữ 200 dòng orphan này **đang gây tác dụng phụ chặn xóa giả** tại `admin/delete_iso_controls.php:50` và `includes/ce_control_library_db.php:1885`. Điều này càng củng cố việc cần bổ sung `INNER JOIN risks` ở 2 hàm này (sau Gate E) hoặc archive sạch ở Migration 6.

---

## 2. Phân tích toàn diện `risk_control_effectiveness` + Views (`BLK-01` — 1.316 dòng orphan)

### 2.1 Tổng quan phạm vi & Views liên quan
- **Tổng số file non-test PHP tham chiếu `risk_control_effectiveness`:** **`65` file** (`53` trong `includes/`, `11` trong `scripts/`, `1` script kiểm chứng restore `g1_validate_restore.php`).
- **Direct hits trong `admin/`, `api/`, `reports/`, `management/`, `assessments/`, `governance/`, `projects/`, JS:** **`0` file** (tất cả gọi gián tiếp qua `includes/`).
- **View `risk_control_instances` (`includes/upgrade.php:4194-4206`):** `SELECT ... FROM risk_control_effectiveness WHERE control_id > 0` (**KHÔNG `JOIN risks`**, lộ 1.316 orphan nếu bị truy vấn). Tuy nhiên kiểm tra toàn repo chỉ có **`0` lệnh `SELECT`** PHP đọc view này (chỉ `ce_control_normalization.php:58` gọi `table_exists('risk_control_instances')`).
- **View `ce_audit_view` (`includes/upgrade.php:2308-2424`):** Chỉ truy vấn `ce_change_log`, `ce_change_requests`, `ce_change_reasons`, `ce_snapshot` — **KHÔNG truy vấn `risk_control_effectiveness`**. Được gọi tại `includes/ce_governance.php:900` (`WHERE risk_id = :risk_id`).

### 2.2 Bảng chi tiết 9 file/hàm Production đọc `risk_control_effectiveness` KHÔNG `JOIN risks` (CÓ THỂ ĐỌC ORPHAN — ƯU TIÊN CAO)

| File | Function | Query / Table | Join `risks`? | Có thể đọc orphan? | Module | Migration Impact |
| :--- | :--- | :--- | :---: | :---: | :--- | :--- |
| `includes/api.php:6293-6295` | `updateControlResponse` | `SELECT COUNT(DISTINCT risk_id) FROM rce WHERE control_id = :cid` | **Không** | **CÓ (Aggregate scan)** | API / Governance | **HIGH:** Thổi phồng `reuse_count`, kích hoạt giả cổng xác nhận `>= 10` (`400 requires_confirmation`) khi cập nhật DE. |
| `includes/ce_p5_api.php:319-327` | `api_v2_control_definition_reuse_count` | `SELECT COUNT(DISTINCT risk_id) FROM rce WHERE control_id = :cid` | **Không** | **CÓ (Aggregate scan)** | API (`GET /api/v2/control-definitions/{id}/reuse-count`) | **HIGH:** Trả về số Risk tái sử dụng sai lệch do cộng cả 1.316 orphan. |
| `includes/ce_control_normalization.php:568-585` | `ce_p3_analytics_control_reuse` | `SELECT COUNT(DISTINCT risk_id), AVG(oce_l/i) FROM rce WHERE status='current' GROUP BY control_id` | **Không** | **CÓ (Aggregate scan)** | Control Management / Analytics | **HIGH:** Làm lệch `risk_count` và `avg_oce_l`/`avg_oce_i`, gây sai khác số liệu so với báo cáo CM. |
| `includes/ce_control_suggestion_engine.php:137-151` | `ce_suggest_load_historical_ce` | `SELECT AVG/STDDEV/COUNT FROM rce WHERE control_id=:cid AND status='current'` | **Không** | **CÓ (Aggregate scan)** | CE Pipeline / Suggestion | **MEDIUM:** Làm nhiễu điểm gợi ý CE lịch sử bằng dữ liệu từ Risk đã xóa. |
| `includes/ce_control_enhancement.php:77-81` | `ce_enhancement_affected_risk_ids` | `SELECT DISTINCT risk_id FROM rce WHERE control_id=:cid AND status='current'` | **Không** | **CÓ (Aggregate scan)** | Control Management | **HIGH:** Global enhancement preview/fan-out quét cả `risk_id` đã bị xóa! |
| `includes/ce_control_helper.php:1053-1058, 1118` | `ce_synthetic_target_audit_load_catalog`, `..._distinct_linked_ids` | Full-table `SELECT` trên `rce` | **Không** | **CÓ (Full scan)** | Target CE / Audit | **MEDIUM:** Kiểm toán synthetic target đọc cả orphan RCE. |
| `includes/ce_target_li_migration.php:346-357` | `ce_target_li_standardize_all_prefixes` | `SELECT control_id, GROUP_CONCAT(DISTINCT status) FROM rce` | **Không** | **CÓ (Aggregate scan)** | Target CE / One-off Migration | **LOW:** Script migration cũ; orphan xung đột `status` có thể làm bỏ qua control sống. |
| `includes/ce_phase5_cleanup.php:43-374` | `ce_phase5_cleanup_orphan_rce_rows`, `ce_phase5_validate` | Full-table `SELECT`/`UPDATE`/`DELETE` trên `rce` | **Không** | **CÓ (Full scan)** | Control Mgmt / Maintenance | **LOW:** Chỉ kiểm tra orphan theo `framework_controls`, không lọc `risks`. |
| `includes/risk_treatment_audit.php:176-182` | `risk_treatment_count_invalid_states` | `SELECT COUNT(DISTINCT m.risk_id) FROM mitigations m INNER JOIN rce ... status='planned'` | **Không** (join `mitigations`) | **CÓ** (nếu tồn tại `mitigations` orphan) | Audit / History | **LOW:** Có thể làm lệch bộ đếm invalid state nếu có orphan `mitigations`. |

### 2.3 Bảng phân loại 44 file `includes/` còn lại & 11 `scripts/` (Risk-Scoped, Join `risks`, hoặc Comment-Only)

| File | Function | Query / Table | Join `risks`? | Có thể đọc orphan? | Module | Migration Impact |
| :--- | :--- | :--- | :---: | :---: | :--- | :--- |
| `includes/ce_risk_scoring.php:983-1015, 2043-2344` | `ce_load_control_effectiveness_compute`, `ce_upsert_control_effectiveness` | `SELECT`/`INSERT`/`UPDATE` trên `rce` theo `$internal_risk_id` | Không (param `$risk_id`) | Chỉ nếu truyền `risk_id` đã xóa | **Risk Scoring / CE Pipeline (CORE)** | **CRITICAL:** SSOT đọc/ghi CE; CM Adapter phải ghi đồng bộ chuẩn vào `rce` qua `framework_control_id`. |
| `includes/risk_strategy_guard.php:435-451, 621-654` | `strategy_guard_clear_planned_controls`, `strategy_guard_install_db_triggers` | `SELECT`/`DELETE` `status='planned'`; cài DB triggers `BEFORE INSERT/UPDATE` | Không (param `$risk_id`) | Chỉ nếu truyền `risk_id` đã xóa | **Target CE / DB Guard** | **CRITICAL:** Triggers sẽ kích hoạt khi CM Adapter ghi `rce` — Adapter phải bắt lỗi `accept`/`transfer` fail-closed. |
| `includes/ce_autofill.php`, `ce_import_helper.php`, `ce_lifecycle_control.php`, `ce_risk_scoring_ui.php`, `control_lifecycle.php`, `control_proposal_engine.php`, `project_assessment.php`, `risk_duplicate.php` (8 files) | Các hàm `ce_autofill_*`, `ce_import_*`, `ce_lifecycle_set_risk_state`, `ce_ui_ensure/prune`, `control_lifecycle_update_oce`, `ce_proposal_*`, `project_assessment_assign_control`, `risk_duplicate_copy_controls` | `INSERT`/`UPDATE`/`DELETE` trực tiếp trên `rce` theo `$risk_id` | Không (param `$risk_id` sống) | Không (với Risk sống) | CE Pipeline / Control Mgmt / Target CE / Import / Projects | **HIGH (Write-path coordination):** Khi CM bật Live Sync (M5), các đường ghi trực tiếp `rce` cũ này phải được điều phối hoặc khóa cho các Risk đã chuyển sang CM để tránh ghi đè ngược kết quả CM Adapter. |
| `includes/ce_change_control.php`, `ce_control_coverage.php`, `ce_control_promotion_engine.php`, `ce_governance.php`, `ce_guard_snapshot.php`, `ce_incremental.php`, `ce_li_to_ce_migration.php`, `ce_ownership_validation.php`, `ce_risk_data_batch.php`, `ce_risk_scoring_v2.php`, `reporting.php:12161`, `risk_target_treatment.php`, `risk_version_scoring.php`, `risk_version_scoring_hash.php` (14 files) | Các hàm đọc theo `$risk_id` (`get_control_connectivity_for_risk`, `v2_load_controls`, `ce_risk_batch_preload_control_effectiveness`, v.v.) | `SELECT` trên `rce` lọc theo `$risk_id` | Không (param `$risk_id` sống) | Chỉ nếu truyền `risk_id` đã xóa | CE Pipeline / Risk Scoring / Audit / Reporting | **LOW:** Hoạt động an toàn với live Risks được CM Adapter đồng bộ. |
| `includes/ce_pseudo_decompose.php:580`, `project_risk.php:336-337`, `security_gate.php:587,614`, `security_reporting.php:538,545,817-820` (4 files) | `ce_decompose_fetch_risks`, `project_risk_list`, `security_gate_eval_criterion`, `security_report_project_posture/controls_ce` | `SELECT` có `INNER JOIN risks` / `LEFT JOIN` từ `risks` | **CÓ** | **KHÔNG** | Export / Report / Projects / Security Gate | **SAFE:** Miễn nhiễm hoàn toàn với 1.316 dòng orphan. |
| `includes/ce_control_lifecycle.php`, `ce_design_operating.php`, `ce_incremental_compute.php`, `ce_lifecycle_sync.php`, `ce_likelihood_impact.php`, `ce_mitigation_controls_ui.php`, `ce_risk_control_snapshot.php`, `ce_target_planning_controls.php`, `finding_reconciliation.php`, `functions.php`, `functions_control_maturity.php`, `import/ImportService.php`, `risk_delete_integrity.php`, `risk_treatment_strategy.php`, `security_monitoring.php` (15 files) | Comment / `field_exists_in_table` / `table_exists` / policy array | Không chạy SQL đọc/ghi dữ liệu `rce` | N/A | **KHÔNG** | Mixed | **NONE.** |
| `includes/upgrade.php:773-4206` (1 file) | `upgrade_from_*` | DDL `CREATE/ALTER TABLE rce`, `CREATE VIEW risk_control_instances` | N/A | DDL lịch sử | Schema / DDL | **NONE** (không chạy lại). |
| `scripts/migrate_target_baseline.php:40`, `ownership_migration_health.php:49`, `run_ce_control_level_migration.php:12-38`, `standardize_control_prefixes.php:6` (4 scripts) | CLI scripts | `SELECT`/`DELETE` không `JOIN risks` | **Không** | **CÓ** | Background / CLI Migration | **LOW:** Chỉ chạy thủ công; không dùng trong vận hành tự động. |
| `scripts/audit_ce_import.php`, `ce_profiler_bottleneck_protocol.php`, `cleanup_risk_orphans.php`, `audit_target_risk.php`, `backfill_ce_import_rce.php`, `debug_5155.php`, `run_ce_migration_only.php` (7 scripts) | CLI scripts | Có `JOIN risks`, comment, hoặc debug/DDL | Có / N/A | **KHÔNG** | Background / CLI Audit | **NONE.** |

---

## 3. Phân loại Dependency & Tiêu chí đóng `DISC-08`

| Loại phụ thuộc | Kết luận đã xác minh từ 7.291 file PHP |
| :--- | :--- |
| **Direct dependency (`risk_controls`)** | 5 file PHP production (`admin/delete_iso_controls.php`, `ce_control_library_db.php`, `ce_control_helper.php`, `risk_duplicate.php`, `risk_delete_integrity.php`). |
| **Direct dependency (`rce`)** | 53 file `includes/` + 11 `scripts/` + 1 restore script. |
| **Indirect dependency** | `management/duplicate_risk.php` → `risk_duplicate.php`; `api/v2/index.php` (`/control-definitions/{id}/reuse-count`) → `ce_p5_api.php`; `ce_control_normalization.php` & `ce_control_enhancement.php` đọc `rce` trực tiếp cho analytics/preview. |
| **Legacy read dependency (đọc được orphan)** | **2 deletion guards** trên `risk_controls` + **5 hàm production runtime** và **4 hàm audit/cleanup** trên `rce` thiếu `INNER JOIN risks`. |
| **Live processing dependency** | `ce_risk_scoring.php` (core SSOT), `risk_strategy_guard.php` (3 DB triggers), và **8 đường ghi trực tiếp `rce`** cần điều phối khi bật CM Adapter ở M5. |
| **Reporting / Export dependency** | `project_risk.php`, `security_gate.php`, `security_reporting.php` đều **`INNER JOIN risks`** (an toàn); `reporting.php:12161` lọc theo `$risk_id` sống; `reports/` có `0` truy vấn trực tiếp. |
| **AI dependency** | **`0` AI service** trong `includes/ce_ai/` truy vấn `risk_controls` hay `rce` trực tiếp (dùng `ce_control_library` và kết quả scoring). |

### Tiêu chí chính thức để đóng `DISC-08` (trước Gate D / M5)
1. **Giữ nguyên `BLK-01` & `BLK-04A` Option A (Preserve nguyên trạng trong M0–M5)** — tuyệt đối không xóa orphan khi chưa có phê duyệt riêng.
2. **Đưa vào backlog kỹ thuật Gate D / M5 (sau Gate E):**
   - Bổ sung `INNER JOIN risks` cho **5 hàm production runtime** đọc `rce` (`api.php:6295`, `ce_p5_api.php:327`, `ce_control_normalization.php:585`, `ce_control_suggestion_engine.php:149`, `ce_control_enhancement.php:79`) và **2 deletion guards** đọc `risk_controls` (`admin/delete_iso_controls.php:50`, `ce_control_library_db.php:1885`) — hoặc xác nhận bằng văn bản rủi ro sai lệch bộ đếm trước khi archive ở M6.
   - Thiết kế cơ chế khóa/điều phối **8 đường ghi trực tiếp `rce`** đối với các Risk đã quản lý bằng Control Management trong M5.
