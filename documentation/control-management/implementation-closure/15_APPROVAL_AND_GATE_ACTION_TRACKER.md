# 15 — BUSINESS APPROVAL & GATE UNLOCK ACTION TRACKER

**Ngày cập nhật:** `2026-12-17 16:49 (+07:00)`  
**Mục tiêu theo dõi:** Đưa dự án từ **`READY FOR BUSINESS REVIEW`** → **`READY FOR IMPLEMENTATION AUTHORIZATION`** → chuyển ngay sang **Phase 6 (`Dev/Test Only — mbrisk_test123`)** khi đồng thời thỏa mãn **Gate A–D = `PASS`** và **Gate E có chữ ký hợp lệ**.  
**Nguyên tắc tuyệt đối:** Không tự điền `APPROVED`, không tự suy diễn `PASS`, không tự đánh dấu `GATE E: AUTHORIZED`.

---

## A. ACTION TRACKER — BUSINESS OWNER (14 QUYẾT ĐỊNH — GATE A)

### A.1 Theo dõi 14 Quyết định Nghiệp vụ (`0 / 14 APPROVED`)

| ID | Nội dung | Status | Approver (Thẩm quyền) | Approval Evidence | Outstanding Question | Dependencies | Gate bị ảnh hưởng |
| :--- | :--- | :---: | :--- | :---: | :--- | :--- | :---: |
| **`BLK-01`** | `1,316` dòng `rce` orphan | `PENDING APPROVAL` | Data Owner / Business Owner | *(chưa có)* | Chọn Option A (Preserve M0–M5 + vá 5 hàm `DISC-08`) / B / C? | Không | Gate A, B |
| **`BLK-02`** | Target CE `current ∪ planned` + non-degradation | `PENDING APPROVAL` | Risk Committee / Risk Manager | *(chưa có)* | Chọn Option A+C (Bảo toàn + Adapter + Shadow 598 Risks)? | Không | Gate A, D |
| **`BLK-03A`** | **Critical Measure Gate & Caps** *(Nhóm tham số 1)* | `PENDING APPROVAL` | Risk Committee / CISO | *(chưa có)* | Chọn Option 4? Chốt giá trị **Gate Cap L/I** cho `NOT_IMPLEMENTED`, `FAILED`, `NOT_ASSESSED` (tham khảo `0.10`/`0.30`)? | `BLK-03B` | Gate A, C, D |
| **`BLK-03B`** | **Approved Exception TTL & Cap** *(Nhóm tham số 2)* | `PENDING APPROVAL` | Risk Manager / Center Director / CISO | *(chưa có)* | Chọn Option A? Chốt **TTL tối đa** (tham khảo `90`/`180` ngày), **Exception Cap** (tham khảo `0.30`/`0.50`), cấp duyệt SoD? | Độc lập (vào `BLK-03A`) | Gate A, C, D |
| **`BLK-03C`** | **Coverage Model** *(Nhóm tham số 3)* | `PENDING APPROVAL` | Risk Committee / Risk Manager | *(chưa có)* | Chọn **Option A** (`Final_OCE × Coverage`), **Option B** (KPI độc lập), hay **Option C** (bậc `1.0/0.7/0.4`)? Chốt ngưỡng bắt buộc giải trình? | `BLK-02`, `BLK-03A` | Gate A, C, D |
| **`BLK-03D`** | `Weight_L` / `Weight_I` governance | `PENDING APPROVAL` | Risk Manager | *(chưa có)* | Chọn Option A (2 trục `>= 0`, chuẩn hóa `SUM(w)`, versioned + Maker–Checker)? | `CC-03`, `CC-05` | Gate A, C |
| **`BLK-04A`** | `200` dòng `risk_controls` orphan | `PENDING APPROVAL` | Data Owner / Risk Manager | *(chưa có)* | Chọn Option A (Preserve tới M6 + vá 2 deletion guards `DISC-08`)? | `BLK-01` | Gate A, B |
| **`BLK-04B`** | `37` cặp `en` translations orphan (`74` dòng) | `PENDING APPROVAL` | Control Catalog Owner | *(chưa có)* | Chọn Option A (Preserve, hoãn FK ở M1)? | `CC-03` | Gate A, B, C |
| **`BLK-04C`** | `2` dòng `project_risks` dangling (Project `937`) | `PENDING APPROVAL` | Project Owner (`bacpn5`) + SysAdmin | *(chưa có)* | Chọn Option A (Preserve trong CM, xử lý riêng ở luồng Project)? | `CC-04` | Gate A, B |
| **`CC-01`** | Bridge `cm_control_implementations → framework_controls` | `PENDING APPROVAL` | Principal Architect + Risk Manager | *(chưa có)* | Chọn Option A (1:1 `framework_control_id` bridge, không đổi `1,801` implicit rows)? | `BLK-01` | Gate A, C, D |
| **`CC-02`** | Grandfathering `12` live `rce` `draft` (`7` Risks) | `PENDING APPROVAL` | Risk Manager / Risk Owners | *(chưa có)* | Chọn Option A (Read-only grandfathering trong Shadow Mode, không auto-approve)? | `BLK-02`, `CC-01` | Gate A, D |
| **`CC-03`** | Catalog Ownership, Versioning & Maker–Checker | `PENDING APPROVAL` | CISO / Risk Manager / Governance | *(chưa có)* | Chọn Option A (`RISK_MANAGER` tạo, `CENTER_DIRECTOR`/`GLOBAL_ADMIN` duyệt, SoD ≠ creator)? | `CC-05`, `BLK-03D` | Gate A, C |
| **`CC-04`** | Scope Taxonomy (5 cấp) & Team Inheritance Option C | `PENDING APPROVAL` | Enterprise Architect + Risk Manager | *(chưa có)* | Chọn Option A (Đủ 5 `scope_type`, Phase 1 ưu tiên ORG/CENTER/TEAM + Option C)? | Không | Gate A, C |
| **`CC-05`** | **Unified RBAC `cm.*`, SoD & Audit Retention** *(Nhóm tham số 4)* | `PENDING APPROVAL` | CISO / Security / Internal Audit | *(chưa có)* | Chọn Option A (10 quyền `cm.*` + Role #12 + `cm_audit_log` triggers)? Chốt **thời hạn lưu nóng online & lưu lạnh archive** (không mặc định 5 năm)? | `DISC-06` (live Role #12) | Gate A, D |

### A.2 Theo dõi riêng 4 nhóm tham số bắt buộc (`08_APPROVAL_WORKSHEET.md` Phần 2)
1. **Critical Measure Gate Caps (`BLK-03A`):** `NOT_IMPLEMENTED (L/I) = ______`, `FAILED (L/I) = ______`, `NOT_ASSESSED (L/I) = ______` — Status: `PENDING`.
2. **Approved Exception (`BLK-03B`):** `TTL tối đa = ______`, `Exception Cap = ______`, `Approver = ______` — Status: `PENDING`.
3. **Coverage Model (`BLK-03C`):** `Phương án (A/B/C) = ______`, `Ngưỡng giải trình/bằng chứng = ______` — Status: `PENDING`.
4. **Audit Retention (`CC-05`):** `Online retention = ______`, `Archive/total retention = ______` — Status: `PENDING`.

---

## B. ACTION TRACKER — DBA (GÓI SQL & RUNBOOK DUY NHẤT — GATE B & `DISC-06`)

**Trạng thái:** **`NOT EXECUTED`** *(Sandbox không có quyền truy cập `docker.sock` tới `mbrisk-db`; DBA chạy trực tiếp trên host với tài khoản được phép và gửi trả đủ 6 output bằng chứng bên dưới).*

### B.1 Gói lệnh Read-Only (1. Live Baseline 15 nhóm bảng + 2. Role #12 + 3. Schema & Indexes)
```bash
docker exec mbrisk-db mariadb -u root -p mbriskdata <<'SQL'
-- [1] Live Baseline 15 nhóm bảng + phân rã 8 chiều RCE + dòng vs cặp Translations
SELECT NOW() AS verified_at, DATABASE() AS db_name;

SELECT
    COUNT(*) AS rce_total,
    SUM(status='current') AS rce_current,
    SUM(status='planned') AS rce_planned,
    SUM(r.id IS NOT NULL) AS rce_live,
    SUM(r.id IS NULL) AS rce_orphan_risk,
    SUM(fc.id IS NULL OR fc.deleted=1) AS rce_orphan_fc,
    SUM(rce.lifecycle_status='draft') AS rce_draft,
    SUM(rce.lifecycle_status='approved') AS rce_approved
FROM risk_control_effectiveness rce
LEFT JOIN risks r ON r.id = rce.risk_id
LEFT JOIN framework_controls fc ON fc.id = rce.control_id;

SELECT t.language,
       CASE WHEN c.control_id IS NOT NULL THEN 'ACTIVE' ELSE 'ORPHAN' END AS match_status,
       COUNT(*) AS row_count,
       COUNT(DISTINCT t.control_id) AS pair_count
FROM ce_control_library_translations t
LEFT JOIN ce_control_library c ON c.control_id = t.control_id
GROUP BY t.language, match_status;

SELECT 'risks' AS tbl, COUNT(*) AS cnt FROM risks
UNION ALL SELECT 'risk_scoring', COUNT(*) FROM risk_scoring
UNION ALL SELECT 'ce_control_library', COUNT(*) FROM ce_control_library
UNION ALL SELECT 'framework_controls_total', COUNT(*) FROM framework_controls
UNION ALL SELECT 'framework_controls_live', COUNT(*) FROM framework_controls WHERE deleted=0
UNION ALL SELECT 'framework_controls_live_implicit', COUNT(*) FROM framework_controls WHERE deleted=0 AND is_implicit=1
UNION ALL SELECT 'risk_controls_total', COUNT(*) FROM risk_controls
UNION ALL SELECT 'risk_controls_orphan', COUNT(*) FROM risk_controls rc LEFT JOIN risks r ON r.id=rc.risk_id WHERE r.id IS NULL
UNION ALL SELECT 'project_risks_total', COUNT(*) FROM project_risks
UNION ALL SELECT 'project_risks_dangling', COUNT(*) FROM project_risks pr LEFT JOIN risks r ON r.id=pr.risk_id WHERE r.id IS NULL
UNION ALL SELECT 'roles_total', COUNT(*) FROM roles
UNION ALL SELECT 'roles_active', COUNT(*) FROM roles WHERE is_active=1
UNION ALL SELECT 'permissions', COUNT(*) FROM permissions
UNION ALL SELECT 'role_permissions', COUNT(*) FROM role_permissions
UNION ALL SELECT 'role_scopes', COUNT(*) FROM role_scopes
UNION ALL SELECT 'risk_scoring_history', COUNT(*) FROM risk_scoring_history
UNION ALL SELECT 'target_risk_scoring_history', COUNT(*) FROM target_risk_scoring_history
UNION ALL SELECT 'ce_change_log', COUNT(*) FROM ce_change_log
UNION ALL SELECT 'ce_effectiveness_audit_log', COUNT(*) FROM ce_effectiveness_audit_log
UNION ALL SELECT 'target_risk_audit_log', COUNT(*) FROM target_risk_audit_log
UNION ALL SELECT 'audit_log', COUNT(*) FROM audit_log
UNION ALL SELECT 'centers', COUNT(*) FROM centers
UNION ALL SELECT 'team', COUNT(*) FROM team
UNION ALL SELECT 'assets', COUNT(*) FROM assets
UNION ALL SELECT 'projects', COUNT(*) FROM projects;

-- [2] Xác minh Role #12 (DISC-06)
SELECT id, slug, name, type, is_system_admin, is_active, is_assignable
FROM roles ORDER BY id;

-- [3] Kiểm tra Schema, Indexes, Views & Triggers hiện hữu
SELECT table_type, COUNT(*) AS cnt FROM information_schema.tables WHERE table_schema='mbriskdata' GROUP BY table_type;
SELECT trigger_name, event_object_table, action_timing, event_manipulation FROM information_schema.triggers WHERE trigger_schema='mbriskdata' ORDER BY trigger_name;
SHOW INDEX FROM risk_control_effectiveness;
SHOW INDEX FROM ce_control_library;
SQL
```

### B.2 Gói lệnh M0 Backup, Restore Drill vào `mbrisk_restore_drill` & Reconciliation
```bash
# [4] Kiểm tra đĩa trống (hiện đo được 10 GiB / 97%) & M0 Backup (KHÔNG dùng --databases!)
df -h /Users/code_prj/mbrisk
TS=$(date +%Y%m%d_%H%M%S)
BACKUP_FILE="backups/cm_m0_pre_migration_mbriskdata_${TS}.sql"
docker exec mbrisk-db mariadb-dump --single-transaction --routines --triggers --events --hex-blob -u root -p mbriskdata > "${BACKUP_FILE}"
shasum -a 256 "${BACKUP_FILE}" > "${BACKUP_FILE}.sha256"
grep -Eic "^(CREATE DATABASE|USE \`?mbriskdata)" "${BACKUP_FILE}"   # BẮT BUỘC = 0

# [5] Restore vào DB cô lập mbrisk_restore_drill (+ vá F-G1-01 View DEFINER)
docker exec mbrisk-db mariadb -u root -p -e "
DROP DATABASE IF EXISTS mbrisk_restore_drill;
CREATE DATABASE mbrisk_restore_drill CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT SELECT, SHOW VIEW ON mbrisk_restore_drill.* TO 'mbriskuser'@'%';
FLUSH PRIVILEGES;
"
time docker exec -i mbrisk-db mariadb -u root -p mbrisk_restore_drill < "${BACKUP_FILE}"

# [6] Data Reconciliation & Parity sau Restore
docker exec -e DB_DATABASE=mbrisk_restore_drill mbrisk-web php /var/www/simplerisk/docs/go-live-closure/G1/evidence/g1_validate_restore.php
```

**Output bắt buộc DBA cung cấp để đóng Gate B & `DISC-06`:**
1. Output nguyên văn mục `[1]` (baseline 15 nhóm bảng + timestamp + user thực hiện).
2. Output nguyên văn mục `[2]` (đủ 12 dòng `roles` — đóng `DISC-06`).
3. Output nguyên văn mục `[3]` (số bảng, views, triggers, indexes).
4. File `.sha256` + kết quả `grep = 0` + exit code/thời gian import mục `[4]-[5]`.
5. Output `g1_validate_restore.php` + bảng so sánh `CHECKSUM TABLE` nguồn `mbriskdata` trước/sau (xác nhận `0` ghi vào `mbriskdata`).

---

## C. ACTION TRACKER — ARCHITECT / SECURITY / CE OWNER (13 HẠNG MỤC KÝ DUYỆT — GATE C & D)

| # | Hạng mục cần ký duyệt | Tài liệu tham chiếu | Chủ trì ký | Status |
| :-: | :--- | :--- | :--- | :---: |
| 1 | **Schema Freeze 12 bảng `cm_*` (+ 2 mở rộng additive)** | `08_SCHEMA_FREEZE_FINAL.md`, `next-steps/04_DATABASE_DESIGN.md` | Database Architect + Principal Architect | `PENDING` |
| 2 | **`framework_controls` 1:1 Bridge (`CC-01`)** | `next-steps/03_TARGET_ARCHITECTURE.md`, `04_DATABASE_DESIGN.md` | Principal Architect + CE Owner | `PENDING` |
| 3 | **Approved CE Adapter (`CmCeAdapterService` + `sync_hash`)** | `next-steps/07_OCE_CE_INTEGRATION_SPECIFICATION.md` | Principal Architect + CE Owner | `PENDING` |
| 4 | **Target CE Semantics (`current ∪ planned` + non-degradation)** | `03_BLK_02_TARGET_CE_SEMANTICS.md`, `next-steps/07` | CE Owner + Risk Manager | `PENDING` |
| 5 | **RCE Read/Write Ownership (9 đường ghi + 5 hàm đọc + 2 guards)** | `02_DISC08_FINAL_REMEDIATION_PLAN.md`, `03_RCE_READ_WRITE_OWNERSHIP_MATRIX.md` | Principal Architect + CE Owner | `PENDING` |
| 6 | **Row-Level Ownership Guard (`cm_risk_control_assessment_id IS NULL`)** | `03_RCE_READ_WRITE_OWNERSHIP_MATRIX.md §2` | Principal Architect + CE Owner | `PENDING` |
| 7 | **Optimistic Locking (`row_version` + `409 Conflict` + `FOR UPDATE`)** | `next-steps/04_DATABASE_DESIGN.md`, `08_RBAC_SECURITY_DESIGN.md` | Database Architect + Security Reviewer | `PENDING` |
| 8 | **Unified RBAC (`10` quyền `cm.*` + Role #12) & SoD** | `next-steps/08_RBAC_SECURITY_DESIGN.md`, `01_DISC06_FINAL_VERIFICATION.md` | Security & RBAC Reviewer | `PENDING` |
| 9 | **Maker–Checker (App + DB layer, `approved_by <> created_by`, `approver_id <> assessor_id`)** | `next-steps/08_RBAC_SECURITY_DESIGN.md §4` | Security Reviewer | `PENDING` |
| 10 | **Immutable Audit Trail (`cm_audit_log` + `BEFORE UPDATE/DELETE` triggers)** | `next-steps/04_DATABASE_DESIGN.md §3.12`, `08_RBAC_SECURITY_DESIGN.md §6` | Security Reviewer + Internal Audit | `PENDING` |
| 11 | **Migration M0–M6 Roadmap** | `preflight-closure/08_IMPLEMENTATION_BACKLOG.md` | Database Architect + Tech Lead | `PENDING` |
| 12 | **Rollback Strategy (Non-Destructive + Feature Flag)** | `preflight-closure/08_IMPLEMENTATION_BACKLOG.md`, `05_BACKUP_RESTORE_DRILL_RESULT.md` | DBA + Principal Architect | `PENDING` |
| 13 | **Test & Acceptance Criteria (kể cả 8 Critical Technical Safeguards)** | `preflight-closure/09_TEST_AND_ACCEPTANCE_MATRIX.md`, Mục E bên dưới | QA Lead + Security + CE Owner | `PENDING` |

---

## D. ACTION TRACKER — AUTHORIZING EXECUTIVE (GATE E AUTHORIZATION RECORD)

**Trạng thái hiện tại:** **`NOT AUTHORIZED`** *(Chưa đủ điều kiện trình ký vì Gate A–D chưa `PASS`; tuyệt đối không tự đánh dấu `AUTHORIZED`)*

```text
===============================================================================
GATE E — INDEPENDENT IMPLEMENTATION AUTHORIZATION RECORD
===============================================================================
Decision:           [ ] GATE E: AUTHORIZED — Dev/Test Only
                    [ ] DEFERRED
                    [ ] REJECTED
Environment:        mbrisk_test123 (PROHIBITED on mbriskdata / UAT / Production)
Prerequisite Check: [ ] Gate A PASS (14/14)   [ ] Gate B PASS (Live + Drill)
                    [ ] Gate C PASS (Freeze)  [ ] Gate D PASS (Validation)
Allowed Source:     New: includes/cm/*, control-management/*, tests/cm_*_test.php
                    Minimal DISC-08 fixes: 5 rce readers, 2 risk_controls guards,
                    Row-Level Ownership Guard on legacy rce write paths
Allowed DB/Mig:     mbrisk_test123 ONLY — Migrations M0 through M5 (sequential)
Allowed Modules:    Control Catalog, Measures, Implementations, Option C Teams,
                    Evidence, Validation, OCE/Gate/Exception, Risk-Control
                    Mapping, Approved CE Adapter, Shadow Calc, RBAC cm.*, Audit
Out of Scope:       includes/ce_pipeline.php, ce_aggregation_safeguards.php,
                    3 DB treatment triggers, deleting orphans, Project 937 data,
                    mbriskdata, mbrisk_uat, Production
Stop Conditions:    Any migration postcondition failure, CE regression failure,
                    unexplained Shadow Calc delta, or failed Safeguard test
Rollback Authority: Tech Lead / DBA (CM_CE_LIVE_SYNC_ENABLED=false; DROP cm_*)
Approver Name/Title: __________________________________________________________
Approval Date:       ____ / ____ / 2026
Signature / Ref:     __________________________________________________________
===============================================================================
```

---

## E. 8 CRITICAL TECHNICAL SAFEGUARDS (MANDATORY TESTABLE ACCEPTANCE CRITERIA)

Toàn bộ 8 điều kiện dưới đây là **tiêu chí nghiệm thu bắt buộc phải được kiểm thử tự động trên `mbrisk_test123`** trong Phase 6 (không chỉ ghi trên tài liệu):

| # | Critical Technical Safeguard | Kịch bản kiểm thử bắt buộc (Phase 6) | Trạng thái |
| :-: | :--- | :--- | :---: |
| 1 | **Kiểm soát concurrency trên 9/9 đường ghi RCE** | `CONC-01` + concurrency test trên `CmCeAdapterService` (`FOR UPDATE` + `sync_hash` + `row_version` trả `409 Conflict`) | `NOT TESTED` |
| 2 | **Không cho CM Adapter và legacy code ghi/xóa cạnh tranh ngoài ownership policy** | `RCE-OWN-01`: legacy paths (`ce_autofill`, `ce_lifecycle_control`, `control_lifecycle`, `ce_import`) bị chặn/bỏ qua trên dòng `cm_risk_control_assessment_id IS NOT NULL` | `NOT TESTED` |
| 3 | **`ce_ui_prune_controls()` bảo vệ tuyệt đối các dòng RCE do CM quản lý** | `RCE-OWN-02`: gọi `ce_ui_prune_controls()` với keep-list rỗng/khác vẫn bảo toàn `100%` dòng `cm_risk_control_assessment_id IS NOT NULL` | `NOT TESTED` |
| 4 | **Không xóa orphan data** | `CM-LEG-01`: xác nhận sau M0–M5 còn nguyên `1,316` `rce` orphan, `200` `risk_controls`, `37` cặp translation, `2` `project_risks` (Project 937) | `NOT TESTED` |
| 5 | **Không bypass CE Pipeline** | `CM-ADP-01`: xác nhận mọi thay đổi điểm Risk đi qua `compute_ce_pipeline()`, không có CE Engine thứ 2 | `NOT TESTED` |
| 6 | **Không thay đổi `phase4_unified`** | `REG-01`: `git diff` / checksum `includes/ce_pipeline.php`, `ce_aggregation_safeguards.php` = `0` thay đổi; `ce_pipeline_hardening_test.php` pass | `NOT TESTED` |
| 7 | **Không thay đổi Target CE semantics khi chưa được `BLK-02` duyệt** | `CT-01`, `CT-02`: xác nhận `current ∪ planned`, non-degradation, empty-planned mirroring & 3 DB triggers giữ nguyên 100% | `NOT TESTED` |
| 8 | **Shadow Calculation hoàn tất trước Live Sync** | `CM-SHD-01`: chạy Shadow Mode trên đủ `598` Risks (`0` delta ngoài dự kiến) và có biên bản nghiệm thu trước khi bật `CM_CE_LIVE_SYNC_ENABLED = true` | `NOT TESTED` |

---

## F. GATE MANAGEMENT DASHBOARD (EVIDENCE-BASED)

| Gate | Trạng thái | Evidence hiện có | Approver | Outstanding Blockers |
| :---: | :---: | :--- | :--- | :--- |
| **Gate A** | **`BLOCKED`** | `08_APPROVAL_WORKSHEET.md`: `0 / 14 APPROVED` | Risk Committee / CISO / Data Owner | Chưa ký 14 quyết định & 4 nhóm tham số |
| **Gate B** | **`NOT VERIFIED`** | Live `df -h` (`10 GiB`, `97%`); gói SQL & runbook sẵn sàng | DBA + Data Owner | Chưa chạy live SQL 15 nhóm bảng & M0 Restore Drill `mbrisk_restore_drill` |
| **Gate C** | **`BLOCKED`** | `08_SCHEMA_FREEZE_FINAL.md`, `09_FINAL_TECHNICAL_DESIGN_APPROVAL.md` | Principal Architect + DB Architect | Chờ Gate A & ký duyệt Schema Freeze 12 bảng |
| **Gate D** | **`NOT PASSED`** | `02_DISC08_FINAL_REMEDIATION_PLAN.md`, `03_RCE_READ_WRITE_OWNERSHIP_MATRIX.md` | Security + CE Owner + QA Lead | Chờ live Role #12 (`DISC-06`), duyệt `BLK-02`/`CC-05` & ký 13 hạng mục Mục C |
| **Gate E** | **`NOT PASSED`** (`NOT AUTHORIZED`) | `08_APPROVAL_WORKSHEET.md:46` chưa tích/ký | Authorizing Executive | Chờ Gate A–D = `PASS` & ký Gate E (`Dev/Test Only — mbrisk_test123`) |


---

## G. LỊCH SỬ KIỂM TRA (AUDIT CHECKPOINT LOG)

| Timestamp (+07:00) | Business (14) | 4 Params | DBA (5 outputs) | Tech Sign-Off (13) | Gate A–D | Gate E | Transition (`CAN_START_PHASE_6`) | Trạng thái |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: | :---: | :--- |
| `2026-12-17 16:49` | `0 / 14` | `0 / 4` | `0 / 5` | `0 / 13` | `0 / 4 PASS` | `NOT AUTHORIZED` | `FALSE` | `IMPLEMENTATION BLOCKED` |
| `2026-12-17 17:15` | `0 / 14` | `0 / 4` | `0 / 5` | `0 / 13` | `0 / 4 PASS` | `NOT AUTHORIZED` | `FALSE` | `IMPLEMENTATION BLOCKED` *(xác minh thêm `code-mbrisk/.git` đang `No commits yet on main`; tạo báo cáo `16`–`25`)* |
| `2026-12-17 17:22` | `0 / 14` | `0 / 4` | `3 / 5` *(Live Baseline, Role #12 = 11/11 CLOSED, Schema/Triggers VERIFIED; còn M0 Backup + Restore Drill)* | `0 / 13` | `0 / 4 PASS` | `NOT AUTHORIZED` | `FALSE` | `IMPLEMENTATION BLOCKED` *(Baseline regression `5/5 PASS` trên `mbrisk_test123`: `ce_pipeline_hardening`, `ce_aggregation`, `risk_id_invariant`, `mvp_project_controls` 47/47, `rbac_production_readiness`)* |
