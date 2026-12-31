# CM-IMPORT-V2-04 — LEGACY CONTROL RECONCILIATION (1,803 vs 1,815)

**Audit ID:** `CM-IMPORT-V2-INTEGRATION-AUDIT-01`  
**Project Owner:** `bacpn5 — CTO`  
**Database Audited:** `mbriskdata` (Read-only SQL; zero source records altered)  
**Audit Date:** 2026-12-25

---

## 1. Exact Reconciliation Breakdown (`VERIFIED`)

Total rows in `framework_controls`: **3,068**
- Soft-deleted (`deleted <> 0`): **1,249** (`1,050 RETIRED/UNKNOWN` + `199 RETIRED/TECHNICAL` in `cm_legacy_control_registry`)
- Active (`deleted = 0`) bridge rows (`control_origin IN ('cm_bridge', 'synthetic_target')`): **4**
- Active (`deleted = 0`) **Non-Bridge** rows: **`1,815`**

Breakdown of the **`1,815`** active non-bridge `framework_controls` joined with `cm_legacy_control_registry`:

| Group | `classification` | `lifecycle_status` | `governance_status` | `mapping_eligible` | `source_type` | Count | Import Eligible? | Policy Basis |
|---|---|---|---|---:|---|---:|---|---|
| **Historical Baseline (A)** | `PLACEHOLDER` | `ARCHIVED` | `NOT_READY` | `0` | `SYNTHETIC` | **1,793** | **NO** (visible for reference only) | `DEC-ARCH-02 Option B` |
| **Historical Baseline (B)** | `PLACEHOLDER` | `ACTIVE` | `NOT_READY` | `0` | `SYNTHETIC` | **9** | **NO** (fail-closed) | `DEC-ARCH-02B` |
| **Historical Baseline (C)** | `BUSINESS` | `REVIEW_REQUIRED` | `APPROVED` | `1` | `MANUAL` | **1** (`#10475`) | **NO** (fail-closed until review completed) | `DEC-ARCH-02C` |
| **Subtotal — Historical Baseline** | | | | | | **1,803** | **0 eligible** | Verified baseline |
| **NEW 12-Record Delta** | `BUSINESS` | `ACTIVE` | `APPROVED` | `1` | `MANUAL` | **12** (`#10493`..`#10504`) | **YES (12 eligible; already bound 1:1 in `cm_measure_source_map`)** | `CmMeasureSourceService::syncMissingLegacyRegistry()` |
| **Total Active Non-Bridge** | | | | | | **1,815** | **12 eligible / 1,803 ineligible** | `1,803 + 12 = 1,815` |

---

## 2. Exact Forensic Inventory of the 12-Record Difference (`VERIFIED`)

**Finding:** All 12 records are **newly created manual `framework_controls` rows** (NOT `cm_bridge` records and NOT reclassified baseline records), created on **`2026-12-25` between `12:31:58` and `12:36:44`** while `settings.gov_legacy_readonly_enabled = '0'`. They were automatically registered in `cm_legacy_control_registry` by `CmMeasureSourceService::syncMissingLegacyRegistry()` (`includes/cm/CmMeasureSourceService.php:58-107`) as `BUSINESS / ACTIVE / APPROVED / mapping_eligible = 1`, and **all 12 have already been bound 1:1 in `cm_measure_source_map`** as `LEG-MSR-10493`..`LEG-MSR-10504`:

| `fc.id` | `submission_date` | `control_number` | `definition_source` | `control_origin` | `short_name` | Bound `measure_id` / `measure_code` |
|---:|---|---|---|---|---|---|
| `10493` | `2026-12-25 12:31:58` | *(empty)* | `manual` | `NULL` | Xác định và tài liệu hóa các loại tài khoản được phép và bị cấm | `51` / `LEG-MSR-10493` |
| `10494` | `2026-12-25 12:32:41` | *(empty)* | `manual` | `NULL` | Chỉ định người quản lý tài khoản (Account Manager) | `53` / `LEG-MSR-10494` |
| `10495` | `2026-12-25 12:32:59` | *(empty)* | `manual` | `NULL` | Yêu cầu điều kiện tiên quyết cho group/role membership | `49` / `LEG-MSR-10495` |
| `10496` | `2026-12-25 12:33:20` | *(empty)* | `manual` | `NULL` | Xác định người dùng, vai trò, quyền và thuộc tính cho mỗi tài khoản | `52` / `LEG-MSR-10496` |
| `10497` | `2026-12-25 12:33:39` | *(empty)* | `manual` | `NULL` | Yêu cầu phê duyệt khi tạo tài khoản | `50` / `LEG-MSR-10497` |
| `10498` | `2026-12-25 12:35:20` | *(empty)* | `manual` | `NULL` | Quản lý vòng đời tài khoản theo chính sách | `48` / `LEG-MSR-10498` |
| `10499` | `2026-12-25 12:35:34` | *(empty)* | `manual` | `NULL` | Giám sát việc sử dụng tài khoản | `47` / `LEG-MSR-10499` |
| `10500` | `2026-12-25 12:35:48` | *(empty)* | `manual` | `NULL` | Thông báo khi tài khoản không còn cần thiết | `46` / `LEG-MSR-10500` |
| `10501` | `2026-12-25 12:36:02` | *(empty)* | `manual` | `NULL` | Ủy quyền truy cập dựa trên xác thực hợp lệ và mục đích sử dụng | `45` / `LEG-MSR-10501` |
| `10502` | `2026-12-25 12:36:15` | *(empty)* | `manual` | `NULL` | Rà soát tài khoản định kỳ | `44` / `LEG-MSR-10502` |
| `10503` | `2026-12-25 12:36:31` | *(empty)* | `manual` | `NULL` | Thay đổi xác thực cho tài khoản dùng chung/nhómThay đổi xác thực cho tài khoản dùng chung/nhóm *(duplicated text defect)* | `43` / `LEG-MSR-10503` |
| `10504` | `2026-12-25 12:36:44` | *(empty)* | `manual` | `NULL` | Đồng bộ quản lý tài khoản với quy trình nhân sự | `42` / `LEG-MSR-10504` |

---

## 3. Critical Governance Findings from Reconciliation (`VERIFIED`)

1. **Root Cause of New Legacy Growth**: `settings.gov_legacy_readonly_enabled = '0'` allows new controls to still be created directly in legacy `framework_controls` (including via `/governance/import_controls.php`), and `syncMissingLegacyRegistry()` then auto-approves them as `BUSINESS / ACTIVE / APPROVED / mapping_eligible = 1` without a Maker-Checker review!
2. **Duplicate Protection Already Works on Re-Import**: Because all 12 rows are bound 1:1 in `cm_measure_source_map` (`uq_msm_fc`), associating them with new V2 Security Controls (`{TEAM_PREFIX}-SC-001`) via `CmCatalogService::importMeasuresToControl()` will **reuse** `measure_id = 42..53` (`LEG-MSR-10493`..`10504`) and will **never** create duplicate `cm_measure_catalog` rows!
3. **Data Quality Note (Unaltered)**: `#10503` has duplicated title text in `framework_controls.short_name` and `cm_measure_catalog.measure_name`. Reported for Owner awareness; not altered during read-only audit.
4. **Recommendation (`DEC-IMP-04`)**: Enable `settings.gov_legacy_readonly_enabled = '1'` once `/governance/import_controls.php` is upgraded to V2 Control Management Import, so legacy `framework_controls` is permanently frozen as a read-only provenance source.
