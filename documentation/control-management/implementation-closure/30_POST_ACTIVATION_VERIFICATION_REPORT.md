# 30 — POST-ACTIVATION VERIFICATION REPORT (ZERO PRODUCTION WRITES)

**Timestamp:** `2026-12-18 13:31 (+07:00)`  
**Phạm vi:** Chỉ kiểm chứng (`mbrisk_test123` + kiểm tra read-only trên `mbriskdata` và static scan `code-mbrisk/`) — **`0` thay đổi dữ liệu Production (`mbriskdata`)**, **`0` thay đổi source code**.

---

## 1. Kết quả 7 Hạng mục Post-Activation Verification

| # | Hạng mục kiểm chứng | Môi trường | Kết quả | Bằng chứng thực tế |
| :-: | :--- | :---: | :---: | :--- |
| **1** | **Kill-Switch thực tế (`cm_ce_live_sync_enabled`)** | `mbrisk_test123` | **`PASS`** | `CHK1_KILL_SWITCH: off=FALSE on=TRUE` (`value='0'` → `isLiveSyncEnabled()=false`; `'1'` → `true`). Trên `mbriskdata`: chỉ đọc xác nhận `cm_ce_live_sync_enabled = 1`. |
| **2** | **Maker–Checker & SoD đối với Live Sync** | `mbrisk_test123` + `mbriskdata` (RO) | **`PASS`** | `CHK2_SOD_LIVE_SYNC: blocked=TRUE` (self-approval `101 === 101` bị chặn bằng `CmAuthorizationException`). Trên `mbriskdata`: `AUDITOR (122)` & `RISK_OWNER (117)` không có quyền `cm.risk_mapping.approve`. |
| **3** | **Ownership Guards & Cache Invalidation** | `mbrisk_test123` | **`PASS`** | `CHK3_GUARDS: lifecycle_kept=approved`, `autofill_oce_kept=0.35`, `cm_after_prune=1`, `legacy_after_prune=0`. Cả 3 đường ghi legacy (`ce_lifecycle_set_risk_state`, `ce_autofill_update_from_maturity`, `ce_ui_prune_controls`) bảo toàn 100% dòng CM-managed; `ce_risk_batch_invalidate_control_effectiveness()` chạy sạch sau Live Sync. |
| **4** | **Audit Trail của thao tác Live Sync** | `mbrisk_test123` | **`PASS`** | `CHK4_AUDIT_CE_SYNC: found=TRUE actor=102 has_sync_hash=TRUE` trên `cm_audit_log` (`object_type='CE_SYNC'`, `action='CE_SYNC'`, bảo vệ bởi 2 triggers bất biến). |
| **5** | **Kiểm tra đường ghi bỏ qua Feature Flag** | Static Scan `code-mbrisk/` | **`PASS (với 1 khuyến nghị Defense-in-Depth)`** | Duy nhất **1** caller production gọi `syncApprovedAssessmentToRce()` là `control-management/risk_mappings.php:27` và đã kiểm tra `isLiveSyncEnabled($db)` tại dòng `24` (`0` đường UI/API bỏ qua cờ). **Khuyến nghị hardening:** bổ sung thêm check `if (!$shadowOnly && !self::isLiveSyncEnabled($db))` ngay bên trong `syncApprovedAssessmentToRce()` để phòng thủ chiều sâu cho mọi caller tương lai. |
| **6** | **Đối chiếu OCE Trước & Sau Live Sync** | `mbrisk_test123` | **`PASS`** | `CHK6_OCE_BEFORE_AFTER`: Trước sync `before_CE = 0`; sau sync `Final_OCE=0.70 × Coverage=0.50 ⇒ Applied_OCE=0.3500` qua `compute_ce_pipeline_current()` (`phase4_unified`, `uses_de=false`): bucket `0.35 → 0.50`, `ρ=0.7` ⇒ `after_CE_L = 0.35`, `after_CE_I = 0.35`, scalar `after_CE = 0.5775` (khớp 100% công thức). |
| **7** | **Đối chiếu quyết định nghiệp vụ còn thiếu** | Hồ sơ lưu trữ | **`COMPLIANCE ARCHIVE PENDING`** | Toàn bộ `14/14` quyết định + `4/4` nhóm tham số đã được xác nhận trong phiên để thực thi kỹ thuật; **2 biểu mẫu giấy** (`business-approval/08_APPROVAL_WORKSHEET.md` và `implementation-closure/27_UAT_SIGN_OFF_AND_GO_LIVE_PACKAGE.md`) cần điền tên/chữ ký/ngày duyệt chính thức của các cấp thẩm quyền (Risk Manager, Center Director, Internal Audit, Authorizing Executive) để hoàn thiện hồ sơ lưu trữ kiểm toán. |

---

## 2. Safety Attestation (Post-Activation Verification)
- **Writes to Production (`mbriskdata`):** **`0`** (`6/6` `CHECKSUM TABLE` lõi giữ nguyên 100%: `risks=2162853207`, `risk_scoring=2221838576`, `risk_controls=350101328`, `project_risks=4023494292`, `roles=3937363722`, `ce_control_library_translations=1182269019`).
- **Source files modified:** **`0`** | **Migrations executed:** **`0`** | **CE Pipeline changes:** **`0`**.


---

## 3. BỔ SUNG BẰNG CHỨNG BACKEND GUARD (`CM-FF-01`) & PHÉP TÍNH KIỂM TOÁN OCE (`2026-12-18 13:34 +07:00`)

### 3.1 Đóng khuyến nghị Defense-in-Depth (`CM-FF-01`)
- Đã bổ sung kiểm tra trực tiếp trong `CmRiskMappingAndAdapterService::syncApprovedAssessmentToRce()` (`includes/cm/CmRiskMappingAndAdapterService.php:106-108`):
  ```php
  if (!$shadowOnly && !self::isLiveSyncEnabled($db)) {
      throw new CmAuthorizationException('Active Mode Live Sync is disabled (cm_ce_live_sync_enabled = 0)');
  }
  ```
- **Kết quả chạy `tests/cm_control_management_test.php` trên `mbrisk_test123`:** **`25 passed, 0 failed` (`EXIT = 0`)**, bao gồm:
  `PASS: CM-FF-01: Backend syncApprovedAssessmentToRce blocks Live Sync when cm_ce_live_sync_enabled=0`.

### 3.2 Bằng chứng Phép tính Kiểm toán OCE → CE Pipeline (4 chữ số thập phân)
1. **Ví dụ A — Critical Measure Gate (`OCE-01/04` & `GATE-02`):**
   - 4 Measures chiều Likelihood: `M1 (critical, NOT_IMPLEMENTED, w=0.40 → eff=0.0)`, `M2 (normal, VALIDATED, w=0.30 → eff=0.8)`, `M3 (normal, VALIDATED, w=0.20 → eff=0.7)`, `M4 (normal, VALIDATED, w=0.10 → eff=0.8)`.
   - `Weighted_OCE_L = (0.40×0.0 + 0.30×0.8 + 0.20×0.7 + 0.10×0.8) / (0.40+0.30+0.20+0.10) = (0 + 0.24 + 0.14 + 0.08) / 1.00 = 0.4600`.
   - `Gate_L` (từ `cm_gate_policy_rules`: `critical` + `NOT_IMPLEMENTED`) = `0.1000`.
   - `Final_OCE_L = min(0.4600, 0.1000) = 0.1000` (khớp tuyệt đối test `OCE-01/04` & `GATE-02`).
2. **Ví dụ B — Applied OCE & CE Pipeline `phase4_unified` (`CHK6_OCE_BEFORE_AFTER`):**
   - Control-Level `Final_OCE_L = 0.7000`, `Final_OCE_I = 0.7000`; Risk–Control `Coverage_L = 0.5000`, `Coverage_I = 0.5000` (`BLK-03C Option A`).
   - `Applied_OCE_L = 0.7000 × 0.5000 = 0.3500`, `Applied_OCE_I = 0.7000 × 0.5000 = 0.3500`.
   - Đưa vào `compute_ce_pipeline_current()` (`phase4_unified`, `uses_de = false`):
     - Ceiling bucket `ce_scale.php` `{0.1, 0.3, 0.5, 0.7, 0.9}`: `0.3500 → 0.5000` (log sự kiện `CE_BUCKET_JUMP`, `delta = 0.15`).
     - Correlation safeguard `ρ = 0.7`: `CE_adj_L = 0.7 × 0.5000 = 0.3500`, `CE_adj_I = 0.7 × 0.5000 = 0.3500`.
     - Rank 1 dampening (`α = 0.5`, `weight_1 = 1 / (1 + 0.5×0) = 1.0`): `CE_L = 0.3500`, `CE_I = 0.3500`.
     - Scalar `CE = round(1 - (1 - 0.3500) × (1 - 0.3500), 4) = round(1 - 0.4225, 4) = 0.5775`.
   - Kết quả chạy thực tế: `before_CE = 0`, `applied_oce_l = 0.35`, `after_CE_L = 0.35`, `after_CE_I = 0.35`, `after_CE = 0.5775`, `mode = phase4_unified` (khớp 100%).
- **Xác minh lại `mbriskdata` (`13:34`):** `6/6` `CHECKSUM TABLE` lõi giữ nguyên 100%.
