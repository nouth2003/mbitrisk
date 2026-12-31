# 28 — PRODUCTION GO-LIVE EXECUTION REPORT (`mbriskdata`)

**Ngày & Giờ thực hiện:** `2026-12-18 13:14–13:16 (+07:00)`  
**Môi trường:** **Production (`mbrisk-db` / `mbriskdata` + `mbrisk-web`)**  
**Trạng thái cuối cùng:** **`PRODUCTION_GO_LIVE_COMPLETED (SHADOW MODE ACTIVE)`**

---

## 1. Kết quả triển khai & xác minh Production (`mbriskdata`)

| Hạng mục | Kết quả | Bằng chứng thực tế |
| :--- | :---: | :--- |
| **1. Fresh Pre-Go-Live Backup (`mbriskdata`)** | **`PASS`** | `/Users/code_prj/mbrisk/backups/cm_prod_pre_golive_mbriskdata_20261218.sql` (`200 MB`, `SHA-256: d82bfae0842b38ff051937ab877766eb17044addb1b5dcedf3b963f5432b9429`, `HAZARD_USE_COUNT = 0`) |
| **2. Additive Migration `143` trên `mbriskdata` (chạy 2 lần idempotent)** | **`PASS`** | `341` base tables (`329 + 12` bảng `cm_*`), `7` views, `10` triggers (`8` gốc + `2` triggers bất biến `trg_cm_audit_log_no_update` & `trg_cm_audit_log_no_delete`), `4` `cm_gate_policy_rules` (`0.10`/`0.30`) |
| **3. Unified RBAC `10` quyền `cm.*` trên `11/11` Production Roles** | **`PASS`** | `GLOBAL_ADMIN=10`, `RISK_MANAGER=8` (live `uid=101`: `9`, không có `cm.catalog.approve`), `AUDITOR=3` (`uid=122` chỉ đọc), `TEAM_LEAD=5`, `CENTER_DIRECTOR=5`, `ASSET_OWNER=4`, `RISK_OWNER=4` (`uid=117` Maker-only), `risk_approver_l2=4` (`uid=991007` Checker-only), `RISK_TEAM=3`, `USER=2`, `risk_reviewer_l1=2` (`0` dùng `permission_to_user`) |
| **4. Bảo toàn 100% dữ liệu Legacy & Orphan** | **`PASS`** | `risks = 598`, `risk_scoring = 598`, `ce_control_library = 37`, `rce = 1,328` (`1,316` orphan, `12` live), `risk_controls = 200`, `project_risks = 2`, `translations = 148` |
| **5. Core `CHECKSUM TABLE` Parity (Pre vs Post Go-Live)** | **`PASS (6/6)`** | Khớp 100%: `risks=2162853207`, `risk_scoring=2221838576`, `risk_controls=350101328`, `project_risks=4023494292`, `roles=3937363722`, `ce_control_library_translations=1182269019` |
| **6. Live Apache `mbrisk-web` Fail-Closed HTTP/API Smoke** | **`PASS (4/4)`** | `/control-management/index.php` → `HTTP 302`; `/control-management/api/index.php?resource=catalog` → `HTTP 401`; `/control-management/api/evidence.php?id=1` → `HTTP 401`; `POST /control-management/api/index.php` (thiếu CSRF) → `HTTP 403` |
| **7. CE Pipeline & Shadow Mode Protection** | **`PASS`** | `0` sửa đổi `includes/ce_pipeline.php`, `ce_aggregation_safeguards.php`, hay 3 MariaDB treatment triggers; UI `risk_mappings.php` mặc định chạy **Shadow Mode** (`shadowOnly = true`) |

---

## 2. Quy trình Rollback Production (Khi cần)

1. Khôi phục non-destructive schema/permissions bằng `code-mbrisk/database/migrations/143_control_management_foundation_rollback.sql` (giữ nguyên toàn bộ `ce_control_library`, `risk_control_effectiveness`, và `0` mất dữ liệu lịch sử).
2. Hoặc khôi phục đầy đủ từ `/Users/code_prj/mbrisk/backups/cm_prod_pre_golive_mbriskdata_20261218.sql` (`SHA-256: d82bfae0842b38ff051937ab877766eb17044addb1b5dcedf3b963f5432b9429`).
