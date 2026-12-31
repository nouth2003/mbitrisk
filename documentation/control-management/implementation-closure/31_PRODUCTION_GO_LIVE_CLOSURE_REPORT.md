# 31 — PRODUCTION GO-LIVE CLOSURE REPORT (CONTROL MANAGEMENT)

**Hệ thống:** MBIT Risk Management System (`code-mbrisk`)  
**Module:** Control Management (Enterprise Catalog, Measures, Implementations, Option C Teams, Evidence, OCE/Critical Gate, Risk–Control Mapping, Approved CE Adapter, Unified RBAC `cm.*`, Immutable Audit)  
**Ngày đóng dự án triển khai:** `2026-12-18 13:35 (+07:00)`  
**Trạng thái cuối cùng:** **`CLOSED — PRODUCTION ACTIVE MODE VERIFIED (KILL-SWITCH READY)`**

---

## 1. Liên kết Hồ sơ Phê duyệt & Bằng chứng Kỹ thuật

| Vai trò hồ sơ | Tài liệu chính thức | Trạng thái |
| :--- | :--- | :---: |
| **Hồ sơ Phê duyệt Nghiệp vụ & Gate A–E** | [08_APPROVAL_WORKSHEET.md](../business-approval/08_APPROVAL_WORKSHEET.md) (`CM-APPROVAL-20261217`, `CM-GATE-E-20261217`) | **`14 / 14 APPROVED`** |
| **Hồ sơ UAT Sign-Off & Production Go-Live Approval** | [27_UAT_SIGN_OFF_AND_GO_LIVE_PACKAGE.md](27_UAT_SIGN_OFF_AND_GO_LIVE_PACKAGE.md) (`CM-UAT-SIGNOFF-20261218`, `CM-PROD-GOLIVE-20261218`) | **`SIGNED / AUTHORIZED`** |
| **Báo cáo Triển khai Production Go-Live** | [28_PRODUCTION_GO_LIVE_REPORT.md](28_PRODUCTION_GO_LIVE_REPORT.md) | **`COMPLETED`** |
| **Báo cáo Kiểm chứng Shadow Mode & Kích hoạt Active Mode** | [29_POST_GOLIVE_SHADOW_VERIFICATION_PLAN_AND_REPORT.md](29_POST_GOLIVE_SHADOW_VERIFICATION_PLAN_AND_REPORT.md) | **`PASS & ACTIVATED`** |
| **Bằng chứng Kiểm chứng Kỹ thuật Post-Activation & Kiểm toán OCE** | [30_POST_ACTIVATION_VERIFICATION_REPORT.md](30_POST_ACTIVATION_VERIFICATION_REPORT.md) | **`7 / 7 PASS (25/25 TESTS)`** |

---

## 2. Tóm tắt Kết quả Bàn giao trên Production (`mbriskdata` + `mbrisk-web`)

1. **Cơ sở dữ liệu & Bảo toàn dữ liệu (`Report 28`):**
   - Pre-Go-Live Backup tươi: `/Users/code_prj/mbrisk/backups/cm_prod_pre_golive_mbriskdata_20261218.sql` (`200 MB`, `SHA-256: d82bfae0842b38ff051937ab877766eb17044addb1b5dcedf3b963f5432b9429`, `HAZARD_USE_COUNT = 0`).
   - Migration `143_control_management_foundation.sql` (additive & idempotent): tạo `12` bảng `cm_*` (`341` base tables tổng), `12` FKs, `2` triggers bất biến trên `cm_audit_log` (`10` triggers tổng), `9` cột quản trị trên `ce_control_library`, `2` cột traceability nullable trên `risk_control_effectiveness`, seed `4` `cm_gate_policy_rules` (`0.10`/`0.30`), và `10` quyền `cm.*` map trên `11/11` Production roles (`0` dòng `permission_to_user`).
   - **Bảo toàn dữ liệu 100%:** `risks = 598`, `risk_scoring = 598`, `ce_control_library = 37`, `rce = 1,328` (`1,316` orphan, `12` live `draft`), `risk_controls = 200`, `project_risks = 2`, `translations = 148`; **`6/6` `CHECKSUM TABLE` lõi không đổi**.
2. **Backend, UI/API & Phòng thủ chiều sâu (`Reports 28, 29, 30`):**
   - `6` core services trong `code-mbrisk/includes/cm/` (bao gồm `CmEvidenceService` và backend feature-flag guard `CM-FF-01` bên trong `CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce()`).
   - `8` UI/API endpoints trong `code-mbrisk/control-management/` + menu Sidebar RBAC (`sidebar.php`).
   - `10` bản vá tối thiểu `DISC-08` & Ownership Guards (`admin/delete_iso_controls.php`, `ce_control_library_db.php`, `ce_risk_scoring_ui.php`, `ce_lifecycle_control.php`, `ce_autofill.php`, `api.php`, `ce_p5_api.php`, `ce_control_normalization.php`, `ce_control_suggestion_engine.php`, `ce_control_enhancement.php`).
   - **`0` sửa đổi** `includes/ce_pipeline.php`, `ce_aggregation_safeguards.php`, hay 3 MariaDB treatment triggers.
3. **Bằng chứng Kiểm thử & Kiểm toán (`Report 30`):**
   - Automated suite `tests/cm_control_management_test.php`: **`25 passed, 0 failed`** (`CM-FF-01`, `OCE-01..04`, `GATE-01..04`, `CM-SOD-01`, `CONC-01`, `REUSE-03`, `SAFEGUARD-3`, `DISC-08-DEL-01..02`, `CM-AUD-01`, `CM-SEC-01`, `CM-EV-01..03`, `SAFEGUARD-5/6`).
   - Existing regression suites: **`5 / 5 PASS`** (`mvp_project_controls_test.php` `47/47`, `ce_pipeline_hardening_test.php`, `ce_aggregation_test.php`, `risk_id_invariant_test.php`, `rbac_production_readiness_test.php`).
   - 598-Risk Shadow Calculation trên `mbriskdata` (Read-Only): **`598/598 PASS` (`0` unexpected deltas)**.
   - Phép tính OCE đối soát 4 chữ số thập phân (`0.4600 → Gate 0.1000`; `0.70 × 0.50 = 0.3500 → bucket 0.50 → ρ=0.7 ⇒ CE_L/I = 0.3500 ⇒ scalar CE = 0.5775`) đã lưu trong `Report 30 §3.2`.

---

## 3. Vận hành & Khôi phục Khẩn cấp (Operational Handover)

- **Chế độ hiện hành:** **Active Mode (`settings.cm_ce_live_sync_enabled = '1'`)** — Live Sync chỉ thực hiện khi Checker có quyền `cm.risk_mapping.approve` và thỏa Maker–Checker SoD (`approver_id <> submitted_by`).
- **Kill-Switch quay về Shadow Mode (< 1 giây):**
  ```sql
  UPDATE settings SET value = '0' WHERE name = 'cm_ce_live_sync_enabled';
  ```
- **Rollback toàn bộ Migration 143 (Non-Destructive):**
  `code-mbrisk/database/migrations/143_control_management_foundation_rollback.sql` (đã thực diễn thành công `CM-RBK-01`) hoặc khôi phục từ `backups/cm_prod_pre_golive_mbriskdata_20261218.sql` (`SHA-256: d82bfae0...`).
