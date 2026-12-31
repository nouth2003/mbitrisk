# 08 — IMPLEMENTATION BACKLOG & MIGRATION EXECUTION PLAN (M0–M6)

**Ngày lập:** 2026-12-17  
**Tính chất tài liệu:** **CHỈ LÀ KẾ HOẠCH DỰ KIẾN — KHÔNG THỰC THI MIGRATION.** Chỉ được phép kích hoạt từng pha sau khi đạt đầy đủ **Gate A–D** và có chữ ký độc lập tại **Gate E** (riêng từng môi trường: `Dev/Test Only` → `Staging/UAT` → `Production Go-Live Approval`).

---

## 1. Kế hoạch chi tiết theo 7 giai đoạn Migration (M0–M6)

### M0 — Baseline, Backup & Migration Preconditions
- **Preconditions:** Đạt Gate A (`BLK-01`, `BLK-04A..C`), Gate B (live baseline verified + đĩa trống `>= 5 GiB`), Gate E (`Dev/Test Only`).
- **Schema changes dự kiến:** **`0`** (chỉ đọc).
- **Data handling:** Bảo toàn 100% dữ liệu hiện hữu (`598` risks, `37` controls, `1,316` `rce` orphan, `12` live `draft` `rce`, `200` `risk_controls`, `148` translations, `2` dangling `project_risks`, `1,801` implicit `framework_controls`). Không xóa/sửa bất kỳ bản ghi nào.
- **Backward compatibility:** 100% (không thay đổi hệ thống).
- **Security checks:** Dùng tài khoản chỉ đọc cho baseline SQL và tài khoản cô lập `mbrisk_restore@%` cho restore drill; xác nhận `grep` `0` lệnh `USE mbriskdata` trong file dump.
- **Acceptance criteria:** Live baseline khớp & được đóng băng; restore drill trên `mbrisk_restore_drill` exit `0`, `g1_validate_restore.php` pass, `CHECKSUM TABLE` của `mbriskdata` trước/sau không đổi.
- **Test cases:** `CM-RBK-01` (Backup/Restore drill), SQL baseline verification (`04_GATE_B_BASELINE_VERIFICATION.md`).
- **Rollback plan:** Không cần (chưa ghi dữ liệu); giữ file dump `.sql` + `.sha256` làm điểm khôi phục gốc.
- **Evidence required:** Log SQL baseline, file `.sha256`, output `g1_validate_restore.php`, log `CHECKSUM TABLE`, kết quả xác minh Role #12 (`DISC-06`).
- **Approval dependency:** Gate A, Gate B, Gate E.

### M1 — Shared Control Catalog, Measure Catalog, RBAC & Immutable Audit
- **Preconditions:** M0 hoàn tất; Gate C (Schema Freeze); Gate D (`CC-05` + Role #12 đã chốt).
- **Schema changes dự kiến:** Additive `ALTER TABLE ce_control_library` (thêm cột quản trị phiên bản/phê duyệt); `CREATE TABLE cm_measure_catalog`, `cm_control_measure_map`, `cm_gate_policy_rules`, `cm_audit_log` (+ 2 triggers `BEFORE UPDATE/DELETE`); `INSERT` 10 quyền `cm.*` vào `permissions` & `role_permissions` (không dùng `permission_to_user`).
- **Data handling:** Giữ nguyên `37` ID/bản ghi `ce_control_library` (mặc định `approval_status = 'approved'`); hoãn FK trên `ce_control_library_translations` (`BLK-04B`); seed `cm_gate_policy_rules` theo đúng tham số đã duyệt tại `BLK-03A/B`.
- **Backward compatibility:** 100% tương thích với UI Control Library cũ và `projects/mvp/`.
- **Security checks:** Unified RBAC `RBAC_UNIFIED_STRICT = true`; hard SoD `approved_by <> created_by`; `AUDITOR` chỉ đọc; `cm_audit_log` chặn `UPDATE`/`DELETE` tại tầng DB; CSRF + Prepared Statements.
- **Acceptance criteria:** `37` controls cũ nguyên vẹn; tạo/duyệt Measure & Weight có versioning + Maker–Checker; trigger `cm_audit_log` chặn sửa/xóa; `0` dùng `permission_to_user`.
- **Test cases:** `CM-CAT-01`, `CM-CAT-02`, `CM-SOD-01`, `REUSE-01`, `CM-SEC-01`, `CM-AUD-01`.
- **Rollback plan:** `DROP` 4 bảng mới M1 + gỡ 10 quyền `cm.*` + giữ nguyên `37` bản ghi `ce_control_library`.
- **Evidence required:** Kết quả automated tests trên `mbrisk_test123`, ảnh chụp trigger block `UPDATE`/`DELETE`, diff bảng `permissions`/`role_permissions`.
- **Approval dependency:** `CC-03`, `CC-05`, `BLK-03A/B/D`, `BLK-04B`, Gate C, D, E.

### M2 — Control Implementation, Scope Taxonomy & Team Assignment (Option C)
- **Preconditions:** M1 hoàn tất & pass test trên `mbrisk_test123`.
- **Schema changes dự kiến:** `CREATE TABLE cm_control_implementations`, `cm_implementation_teams`, `cm_implementation_measures`.
- **Data handling:** Validate `scope_id` đối chiếu master tables (`centers`, `team`, `assets`, `projects`) — không tạo dữ liệu `assets`/`projects` giả; khởi tạo cầu nối 1:1 `framework_control_id` (`CC-01`) không đụng `1,801` dòng `is_implicit = 1`; giữ nguyên cô lập `projects/mvp/` và không sửa 2 dangling `project_risks` (Project 937).
- **Backward compatibility:** Không ảnh hưởng `framework_controls`, `projects/mvp/`, `team`, `centers`.
- **Security checks:** Kiểm tra `role_scopes` chống IDOR; `UNIQUE (implementation_id, team_id)` ngăn trùng Primary/Supporting; transaction nguyên tử + `row_version` chống TOCTOU.
- **Acceptance criteria:** Đổi Primary Team chỉ cập nhật Measure `INHERITED`, giữ nguyên `OVERRIDDEN` & Supporting Teams, ghi `cm_audit_log` theo cùng `operation_id`; `0` team ID không hợp lệ.
- **Test cases:** `REUSE-03`, `CM-TEAM-01`, `CM-SCOPE-01`, `CONC-01` (team/status updates).
- **Rollback plan:** `DROP` 3 bảng M2 (không ảnh hưởng bảng lõi).
- **Evidence required:** Log test `REUSE-03`, log `cm_audit_log` cascade, kiểm chứng `0` mutation trên `framework_controls` cũ.
- **Approval dependency:** `CC-01`, `CC-04`, `BLK-04C`, Gate C, E.

### M3 — Measure & Control Assessment, Evidence & Risk–Control Mapping
- **Preconditions:** M2 hoàn tất & pass test.
- **Schema changes dự kiến:** `CREATE TABLE cm_measure_assessments`, `cm_evidence_attachments`, `cm_control_assessments`, `cm_risk_control_mappings`, `cm_risk_control_assessments`; additive `ALTER TABLE risk_control_effectiveness` thêm 2 cột nullable (`cm_risk_control_assessment_id`, `sync_hash`).
- **Data handling:** Append-only sau `approved`; tách bạch `IMPLEMENTED` vs `VALIDATED` vs `OCE`; chỉ cho phép map live Risks (`INNER JOIN risks`); không thêm FK cứng lên `rce.risk_id` (`BLK-01`).
- **Backward compatibility:** `1,316` `rce` orphan và `12` live `draft` `rce` không bị sửa/xóa.
- **Security checks:** Evidence lưu ngoài webroot + SHA-256 + proxy kiểm tra `cm.evidence.view` + scope; chặn `OCE > 0.70` thiếu Evidence; hard SoD `approver_id <> assessor_id`; `row_version` trả `409 Conflict`.
- **Acceptance criteria:** Tạo/duyệt Mapping Current & Target riêng biệt; chặn `coverage = 0` khi `applicable`; chặn `coverage < 1.0` thiếu `justification`; lịch sử kỳ cũ bất biến khi duyệt kỳ mới.
- **Test cases:** `REUSE-02`, `RCM-01..03`, `CT-03`, `CONC-01`, Evidence IDOR/MIME/checksum tests.
- **Rollback plan:** `DROP` 5 bảng M3 + bỏ 2 cột nullable trên `rce` (nếu cần).
- **Evidence required:** Log test M3, kết quả pentest cơ bản cho Evidence proxy & IDOR.
- **Approval dependency:** `BLK-01`, `BLK-03C`, `CC-05`, Gate C, D, E.

### M4 — OCE Engine, Critical Measure Gate, Coverage & Approved Exception
- **Preconditions:** M3 hoàn tất; toàn bộ tham số `BLK-03A/B/C/D` đã được chốt chính thức tại Gate A.
- **Schema changes dự kiến:** Không thêm bảng mới (chạy trên `cm_gate_policy_rules`, `cm_control_assessments`, `cm_risk_control_assessments`).
- **Data handling:** Tính `Weighted_OCE_L/I` độc lập (`uses_de = false`), áp `Gate_L/I` động từ `cm_gate_policy_rules`, đóng băng `weights_snapshot_json` & `gate_triggered_measure_ids_json`; cài job tự động hết hạn Exception (`exception_expires_at < TODAY` → hoàn nguyên + ghi `cm_audit_log`).
- **Backward compatibility:** 100% cô lập trong tầng CM; chưa ghi vào `rce` hay `risk_scoring`.
- **Security checks:** Không cho phép self-approval Exception; chặn duyệt khi `SUM(w) = 0` (`INCOMPLETE_ASSESSMENT`); không hardcode ngưỡng Gate.
- **Acceptance criteria:** 100% pass toàn bộ ma trận công thức OCE, Gate đa trục, Coverage và Exception auto-expiry.
- **Test cases:** `OCE-01..04`, `GATE-01..05` (`GATE-04` auto + UAT), `REUSE-01`, `REUSE-02`.
- **Rollback plan:** Tắt tính năng tính OCE/Exception qua feature flag; dữ liệu draft không ảnh hưởng CE Pipeline.
- **Evidence required:** Bảng đối chiếu công thức tính tay vs output engine cho tất cả test case `OCE-01..04` và `GATE-01..05`.
- **Approval dependency:** `BLK-03A`, `BLK-03B`, `BLK-03C`, `BLK-03D`, Gate A, D, E.

### M5 — Approved CE Adapter, `DISC-08` Hardening & Shadow Calculation (598 Risks)
- **Preconditions:** M1–M4 đạt 100% trên `mbrisk_test123`; `BLK-02`, `CC-01`, `CC-02` đã duyệt.
- **Schema changes dự kiến:** **`0`** (chỉ chạy code Adapter & Shadow Reconciliation).
- **Data handling:**
  - Chạy **Shadow Calculation** trên toàn bộ **598 Risks** (`CM_CE_SHADOW_MODE = true`, `CM_CE_LIVE_SYNC_ENABLED = false`).
  - Bảo toàn grandfathering `12` dòng live `rce` (`7` Risks) theo `CC-02` — không auto-approve `draft`.
  - **Xử lý phát hiện `DISC-08`:** Bổ sung `INNER JOIN risks` cho **5 hàm production đọc `rce`** (`api.php:6295`, `ce_p5_api.php:327`, `ce_control_normalization.php:585`, `ce_control_suggestion_engine.php:149`, `ce_control_enhancement.php:79`) và **2 deletion guards đọc `risk_controls`** (`admin/delete_iso_controls.php:50`, `ce_control_library_db.php:1885`); thiết lập điều phối cho **8 đường ghi trực tiếp `rce`** đối với các Risk đã quản lý bằng CM.
- **Backward compatibility:** **0 dòng sửa đổi** trong `includes/ce_pipeline.php`, `ce_aggregation_safeguards.php`, hay 3 MariaDB treatment triggers (`rce_treatment_guard_planned_*`, `risk_scoring_treatment_guard_update`).
- **Security checks:** Chỉ sync bản ghi `workflow_status = 'approved'` còn hạn `valid_until`; idempotent qua `sync_hash`; bắt lỗi DB trigger `accept`/`transfer` fail-closed; ghi song song `cm_audit_log` + `ce_change_log`.
- **Acceptance criteria:** `0` delta ngoài dự kiến trên toàn bộ **598 Risks** trong Shadow Mode; retry sync trả no-op; 100% regression CE Pipeline pass (`REG-01`).
- **Test cases:** `CM-SHD-01`, `CM-ADP-01`, `CT-01`, `CT-02`, `CM-MULTI-01`, `CM-LEG-01`, `REG-01`, `CONC-01`.
- **Rollback plan:** Giữ/tắt feature flag `CM_CE_LIVE_SYNC_ENABLED = false` (`rce` giữ nguyên trạng thái ổn định gần nhất).
- **Evidence required:** Báo cáo Shadow Reconciliation 598 Risks có chữ ký Risk Manager + log `REG-01`.
- **Approval dependency:** `BLK-02`, `CC-01`, `CC-02`, Gate D, Gate E + Shadow Sign-off.

### M6 — Formal UAT, Reconciliation, Legacy Read-Only & Cutover Readiness
- **Preconditions:** M5 hoàn tất trên Staging/UAT; toàn bộ UAT scripts pass; biên bản Shadow Reconciliation được ký.
- **Schema changes dự kiến:** Không xóa bảng/dòng lịch sử; chỉ áp dụng chính sách read-only/deprecation cho `risk_controls` & `ce_risk_controls` (và phương án archive riêng nếu Data Owner có quyết định tách biệt cho `BLK-01`/`BLK-04A`).
- **Data handling:** Bảo toàn vĩnh viễn `audit_log`, `ce_change_log`, `ce_effectiveness_audit_log`, `risk_scoring_history`, `target_risk_scoring_history`, `cm_audit_log`.
- **Backward compatibility:** Báo cáo liên Trung tâm (`cm.reports.cross_center`) và `AUDITOR` read-only hoạt động đầy đủ; Project MVP vẫn vận hành ổn định.
- **Security checks:** Soát xét lại quyền `cm.*` cho đủ 12 roles, xác nhận `AUDITOR` chỉ đọc, xác nhận `0` lỗ hổng IDOR/CSRF/SQLi.
- **Acceptance criteria:** Biên bản UAT ký duyệt bởi Risk Manager + Center Director + Internal Audit; **Go-Live Approval** độc lập cho Production.
- **Test cases:** Full UAT Suite (kể cả `GATE-04`, Maker–Checker E2E, Cross-Center Reporting, Rollback rehearsal).
- **Rollback plan:** Tắt `CM_CE_LIVE_SYNC_ENABLED = false` + giữ nguyên dữ liệu `cm_*` read-only; khôi phục từ backup trước cutover nếu cần.
- **Evidence required:** Biên bản UAT Sign-off, Go-Live Approval Certificate, Pre-Cutover Backup SHA-256.
- **Approval dependency:** **Gate E (`Staging/UAT`) + Independent Production Go-Live Approval**.
