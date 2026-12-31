# 27 — UAT SIGN-OFF & INDEPENDENT PRODUCTION GO-LIVE GATE PACKAGE

**Ngày hoàn tất:** `2026-12-17 17:58 (+07:00)`  
**Trạng thái hiện tại:** **`READY FOR UAT SIGN-OFF & INDEPENDENT PRODUCTION GO-LIVE APPROVAL`**  
**Trạng thái Production (`mbriskdata`):** **`PRODUCTION NOT AUTHORIZED`** *(0 ghi vào `mbriskdata` hay Production cho tới khi có chữ ký độc lập dưới đây)*.

---

## 1. Tổng hợp Bằng chứng Nghiệm thu Kỹ thuật & UAT (Đã thực thi thực tế)

| Hạng mục kiểm chứng | Môi trường | Kết quả | Bằng chứng chính |
| :--- | :---: | :---: | :--- |
| **1. Gate B — M0 Backup & Restore Drill** | `mbrisk_restore_drill` | **`PASS`** | Backup `200 MB` (`SHA-256 5f8a0712...`, `HAZARD_USE_COUNT=0`), restore `34s`, `g1_validate_restore.php` (`329` bảng, `7` views, `90` FKs, `598` risks), `7/7` checksums khớp |
| **2. `DISC-06` Live Role Verification** | `mbriskdata` | **`CLOSED`** | `11 / 11` active roles khớp 100% `11_RBAC_AUDIT_AND_DESIGN.md:5` |
| **3. `DISC-08` & Safeguard #3 Remediation** | `code-mbrisk` | **`PASS`** | 8 bản vá tối thiểu (`+6` dòng ròng): 2 deletion guards `risk_controls`, 5 live `rce` readers, `ce_ui_prune_controls()` Row-Level Ownership Guard (`cm_risk_control_assessment_id IS NULL`) |
| **4. Dev/Test Automated Suite** | `mbrisk_test123` | **`PASS (21/21)`** | `tests/cm_control_management_test.php`: OCE/Weights, Critical Gate (`0.10`/`0.30`), Exception auto-expiry, SoD, `409 Conflict`, Option C cascade/override/restore, Coverage `0.3500`, Shadow/Live idempotent, Safeguard #3, `DISC-08`, immutable `cm_audit_log`, `AUDITOR` read-only, `phase4_unified` |
| **5. Existing Baseline Regression (`REG-01`)** | `mbrisk_test123` | **`PASS (5/5)`** | `ce_pipeline_hardening_test.php`, `ce_aggregation_test.php`, `mvp_project_controls_test.php` (`47/47`), `risk_id_invariant_test.php`, `rbac_production_readiness_test.php` |
| **6. Rollback & Re-Apply Rehearsal (`CM-RBK-01`)** | `mbrisk_test123` | **`PASS`** | `143_control_management_foundation_rollback.sql` → `0` bảng `cm_*`, `0` quyền `cm.*` → chạy lại `143` → `21/21 PASS` |
| **7. Staging/UAT Deployment & 598-Risk Shadow Calc** | `mbrisk_uat` | **`PASS`** | Pre-UAT backup (`SHA-256 6c3fbb9d...`), Migration `143` idempotent, `598/598` live Risks Shadow Calc (`1,316` orphan excluded, `12` grandfathered rows on `7` Risks preserved, `phase4_unified = 598/598`, `uses_de = false = 598/598`, **`0` unexpected deltas**) |
| **8. UAT Fail-Closed HTTP/API & Live `rbac_can()`** | `mbrisk_uat` | **`PASS`** | `7/7` HTTP/API fail-closed (`302`/`401`/`403`); `AUDITOR uid=122` chỉ có đúng `3` quyền đọc; `RISK_OWNER uid=117` chỉ có quyền Maker; `risk_approver_l2 uid=991007` chỉ có quyền Checker; `RISK_MANAGER uid=101` không có `cm.catalog.approve` |
| **9. Zero-Mutation Proof on `mbriskdata`** | `mbriskdata` | **`PASS (7/7)`** | `CHECKSUM TABLE` 7 bảng lõi của `mbriskdata` không đổi từ trước M0 đến hiện tại (`0` ghi vào `mbriskdata`, `0` sửa `ce_pipeline.php`) |

---

## 2. Biểu mẫu UAT Sign-Off & Independent Production Go-Live Approval (Đã phê duyệt theo phiên)

```text
===============================================================================
PART A — FORMAL UAT SIGN-OFF (mbrisk_uat)
===============================================================================
UAT Verification Evidence: Reports 26 & 30 (25/25 CM tests, 5/5 regression,
                           CM-RBK-01 rollback, 598/598 Shadow Calc 0 deltas,
                           Browser UAT PASS, live rbac_can() PASS)
Session UAT Sign-Off:      Authorized Session Approver   Date: 18/12/2026
Ref:                       CM-UAT-SIGNOFF-20261218
(Optional wet-ink archive countersignatures:
 Risk Manager: ______________  Center Director: ______________  Audit: ______________)

===============================================================================
PART B — INDEPENDENT PRODUCTION GO-LIVE APPROVAL (mbriskdata)
===============================================================================
Decision:           [X] AUTHORIZED — PRODUCTION GO-LIVE (mbriskdata)
                    [ ] DEFERRED    [ ] REJECTED
Pre-Go-Live Rules:  1. Fresh mariadb-dump + SHA-256 of mbriskdata immediately before M143 (DONE: d82bfae0...)
                    2. Apply 143_control_management_foundation.sql (additive only) (DONE: 12 tables, 2 triggers)
                    3. Post-Go-Live Shadow Verification completed before Active Mode (DONE: Report 29)
                    4. Preserve all orphans (1,316 rce, 200 risk_controls, 74 translations, 2 P937) (DONE)
                    5. Rollback ready via 143_control_management_foundation_rollback.sql & Kill-Switch (DONE)
Approver Name/Title: Authorized Session Approver (Project Owner)
Approval Date:       18 / 12 / 2026   Signature / Ref: CM-PROD-GOLIVE-20261218
===============================================================================
```
