# 09 — CONSOLIDATED TEST & ACCEPTANCE MATRIX

**Ngày lập:** 2026-12-17  
**Môi trường thực thi dự kiến (sau Gate E):** `mbrisk_test123` (Dev/Test) → `mbrisk_uat` (UAT).  
**Trạng thái hiện tại:** **`0` test `cm_*` đã thực thi (`Test Executed = 0`, `Test Passed = 0`)**. Các test có sẵn trong repo (`mvp_project_controls_test.php`, `ce_*.php`, `rbac_*.php`) đang ở trạng thái `Test Ready` (chưa thực thi lại trong phiên sandbox không có CLI `php`/`mysql`).

---

## 1. Ma trận Kiểm thử & Tiêu chí Nghiệm thu theo Migration (M0–M6)

| Migration | Mã Test / Nhóm kịch bản | Phạm vi xác minh chính | Tiêu chí Pass (Acceptance Criteria) | Trạng thái hiện tại |
| :-: | :--- | :--- | :--- | :---: |
| **M0** | `GATE-B-SQL`, `CM-RBK-01` | Live baseline 15 bảng, phân rã 8 chiều `rce`, dòng vs cặp `translations`, `mariadb-dump` + restore drill `mbrisk_restore_drill` + `g1_validate_restore.php` | `0` lệnh `USE mbriskdata` trong dump; restore exit `0`; `CHECKSUM TABLE` nguồn không đổi; `0` orphan bị xóa | `Test Designed` |
| **M1** | `CM-CAT-01..02`, `CM-SOD-01`, `REUSE-01`, `CM-SEC-01`, `CM-AUD-01` | Catalog CRUD + Versioning; Maker–Checker (`approved_by <> created_by`); 10 quyền `cm.*` + Role #12 (`DISC-06`); `AUDITOR` chỉ đọc; trigger chặn `UPDATE`/`DELETE` `cm_audit_log` | `37` controls cũ nguyên vẹn; `0` dùng `permission_to_user`; self-approval bị chặn App + DB; trigger trả `SQLSTATE '45000'` | `Test Designed` |
| **M2** | `REUSE-03`, `CM-TEAM-01`, `CM-SCOPE-01` | Option C Team Inheritance (`INHERITED`/`OVERRIDDEN`, cascade atomic, `restoreInheritance`); Primary/Supporting `UNIQUE`; 5 `scope_type`; `framework_control_id` bridge | Đổi Primary chỉ cập nhật `INHERITED`; `0` team overlap; `0` mutation trên `1,801` implicit `framework_controls`; `0` chạm Project 937 | `Test Designed` *(MVP: `Test Ready`)* |
| **M3** | `REUSE-02`, `RCM-01..03`, `CT-03`, `CONC-01`, `CM-EV-01` | Mapping đa Risk Current/Target; `not_applicable` loại sạch; `coverage < 1.0` bắt buộc lý do; Evidence proxy `cm.evidence.view` + SHA-256 + IDOR; `row_version` trả `409 Conflict` | Không sửa được bản ghi đã `approved`; kỳ Q3 bất biến khi duyệt Q4; Evidence ngoài webroot không tải được nếu vượt scope | `Test Designed` |
| **M4** | `OCE-01..04`, `GATE-01..05` | Weighted Average 2 trục (`w_I=0`, `Σw=0` chặn duyệt, `NOT_IMPLEMENTED` giữ mẫu số `0.0`); Critical Gate đa trạng thái (`cm_gate_policy_rules`); Exception TTL & auto-revert (`GATE-04`) | 100% khớp bảng tính tay 4 số thập phân; `gate_triggered_measure_ids_json` & `weights_snapshot_json` đầy đủ | `Test Designed` *(Blocked by `BLK-03A..D`)* |
| **M5** | `CM-SHD-01`, `CM-ADP-01`, `CT-01..02`, `CM-MULTI-01`, `CM-LEG-01`, `DISC-08-FIX`, `REG-01` | Shadow Calc 598 Risks (kể cả 7 Risks grandfathered `CC-02`); Current/Target isolation; `sync_hash` idempotency; 5 hàm đọc `rce` & 2 deletion guards đã vá `INNER JOIN risks`; 8 đường ghi `rce` cũ được điều phối; Regression suites | `0` delta ngoài dự kiến trên 598 Risks; `0` sửa đổi `ce_pipeline.php` & 3 DB triggers; `ce_pipeline_hardening_test.php`, `ce_aggregation_test.php`, `mvp_project_controls_test.php` pass 100% *(tách biệt `DISC-07` `ce_pipeline_phase4_test.php`)* | `Test Designed` |
| **M6** | `UAT-E2E-01..10`, `GATE-04 (UAT)` | Luồng E2E từ Catalog → Measure → Impl → Evidence → OCE → Mapping → CE Sync → Cross-Center Reporting & Audit; Rollback rehearsal | Biên bản UAT Sign-off + Go-Live Approval độc lập | `Test Designed` |
