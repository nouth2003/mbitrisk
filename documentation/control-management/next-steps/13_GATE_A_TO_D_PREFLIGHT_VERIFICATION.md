# 13 — GATE A–D PRE-FLIGHT VERIFICATION & STATIC DEPENDENCY SCAN

**Ngày lập:** 2026-12-17  
**Phạm vi:** Thực hiện các bước kiểm chứng **100% chỉ đọc (read-only)** khả thi ngay lập tức trong sandbox để đóng các mục `[NOT VERIFIED]` của `DISC-08` và chuẩn bị trọn bộ gói chạy cho **Gate A (Business Review)** và **Gate B (Data Governance)**.  
**Ranh giới an toàn:** **KHÔNG** sửa source code, **KHÔNG** tạo/chạy SQL migration, **KHÔNG** ghi DB, **KHÔNG** tự đánh dấu `APPROVED` cho 14 quyết định nghiệp vụ hay Gate E.

---

## 1. Kết quả Static Code Scan cho `DISC-08` (Đã xác minh trực tiếp trên `code-mbrisk/`)

### 1.1 Quét toàn bộ tham chiếu bảng `risk_controls` (`BLK-04A` — 200 dòng orphan)
- **Báo cáo (`code-mbrisk/reports/`):** **`0` file** tham chiếu `risk_controls`.
- **AI Optimizer (`code-mbrisk/includes/ce_ai/`):** **`0` file** truy vấn bảng SQL `risk_controls` *(chỉ có key mảng PHP `'cross_risk_controls'` trong `AIRiskTreatmentService.php:173` và `RiskTreatmentSimulationService.php:32`)*.
- **Toàn bộ file PHP production có tham chiếu bảng `risk_controls` (chỉ 5 file, tất cả đều bọc `table_exists('risk_controls')`):**
  1. `code-mbrisk/admin/delete_iso_controls.php:47-50` — `SELECT COUNT(*) FROM risk_controls WHERE control_id = :id` (chặn xóa control đang được tham chiếu).
  2. `code-mbrisk/includes/ce_control_library_db.php:1866-1885` — `SELECT COUNT(*) FROM risk_controls WHERE control_id = :id` (chặn xóa control đang được tham chiếu).
  3. `code-mbrisk/includes/ce_control_helper.php:979,1196,1423` — `SELECT 1 FROM risk_controls WHERE risk_id = :rid AND control_id = :cid LIMIT 1` (kiểm tra liên kết chẩn đoán).
  4. `code-mbrisk/includes/risk_delete_integrity.php:46` — danh sách bảng dọn dẹp khi xóa Risk.
  5. `code-mbrisk/includes/risk_duplicate.php:118-122,710-717` — sao chép dòng `risk_controls WHERE risk_id = :rid` khi nhân bản Risk.
- **Scripts & Tests:** `code-mbrisk/scripts/cleanup_risk_orphans.php:52`, `tests/delete_risks_transactional_result_test.php`, `tests/phase4_retention_test.php`.
- **Kết luận cho Gate B / `BLK-04A`:** Xác nhận **không có báo cáo, export hay AI service nào** phụ thuộc bảng `risk_controls`. Phương án khuyến nghị **Option A (Preserve nguyên trạng qua Migration 0–5, đánh dấu read-only sau UAT ở Migration 6)** có rủi ro hồi quy báo cáo bằng **`0`**.

### 1.2 Quét tham chiếu bảng `risk_control_effectiveness` (`BLK-01` — 1.316 dòng orphan)
- **Báo cáo (`code-mbrisk/reports/`):** **`0` file** truy vấn trực tiếp `risk_control_effectiveness`.
- **Các module lõi (`code-mbrisk/includes/`):** **`40+` file** (`ce_risk_scoring.php`, `ce_control_helper.php`, `ce_governance.php`, `ce_guard_snapshot.php`, `ce_control_coverage.php`, `ce_control_lifecycle.php`, `finding_reconciliation.php`, `import/ImportService.php`, `project_assessment.php`, v.v.) đọc/ghi `risk_control_effectiveness`.
- **Kết luận cho Gate B / `BLK-01`:** Việc giữ nguyên trạng `1,316` dòng orphan qua Migration 0–5 (**Option A**) và luôn lọc live Risks bằng `INNER JOIN risks` trong mọi truy vấn Control Management là phương án an toàn nhất, tránh mọi rủi ro gãy ngầm ở 40+ module CE lõi.

---

## 2. Kết quả Static Migration Scan cho `DISC-06` (Xác minh Role thứ 12)

- `technical-design/11_RBAC_AUDIT_AND_DESIGN.md:5` ghi `12 active roles` nhưng chỉ liệt kê 11 slugs:
  `GLOBAL_ADMIN`, `RISK_MANAGER`, `AUDITOR`, `USER`, `TEAM_LEAD`, `CENTER_DIRECTOR`, `ASSET_OWNER`, `RISK_TEAM`, `RISK_OWNER`, `risk_reviewer_l1`, `risk_approver_l2`.
- Rà soát `migrations/unified_rbac/006_rbac_business_roles_normalize.sql` và `009_risk_supervisor_role_sod.sql` cho thấy các role bổ sung có khả năng là role thứ 12 trong `mbriskdata.roles` gồm: `RISK_COORDINATOR`, `RISK_SUPERVISOR`, `RISK_MGMT_VIEWER`, `RISK_ANALYST`, hoặc `ADMIN`.
- **Hành động bắt buộc trên live DB (chỉ đọc) trước Gate D:** Chạy câu lệnh SQL mục 3.1 bên dưới để chốt chính xác role thứ 12 và bổ sung vào ma trận `CC-05` (mặc định fail-closed: không gán quyền ghi `cm.*`).

---

## 3. Gói lệnh Gate B Pre-Flight (Dành cho DBA / Operator chạy Read-Only trên MariaDB)

*(Do sandbox không có kết nối Docker/MariaDB, DBA/Operator chạy các lệnh sau và dán kết quả vào hồ sơ Gate B.)*

### 3.1 Truy vấn SQL chỉ đọc xác minh Baseline & Role thứ 12 (`mbriskdata`)
```sql
-- 1. Baseline row counts (Gate B)
SELECT 'risks' AS tbl, COUNT(*) AS cnt FROM risks
UNION ALL SELECT 'risk_scoring', COUNT(*) FROM risk_scoring
UNION ALL SELECT 'ce_control_library', COUNT(*) FROM ce_control_library
UNION ALL SELECT 'ce_control_library_translations', COUNT(*) FROM ce_control_library_translations
UNION ALL SELECT 'framework_controls_total', COUNT(*) FROM framework_controls
UNION ALL SELECT 'framework_controls_live', COUNT(*) FROM framework_controls WHERE deleted = 0
UNION ALL SELECT 'framework_controls_live_implicit', COUNT(*) FROM framework_controls WHERE deleted = 0 AND is_implicit = 1
UNION ALL SELECT 'rce_total', COUNT(*) FROM risk_control_effectiveness
UNION ALL SELECT 'rce_orphan_risk', COUNT(*) FROM risk_control_effectiveness rce LEFT JOIN risks r ON r.id = rce.risk_id WHERE r.id IS NULL
UNION ALL SELECT 'rce_live', COUNT(*) FROM risk_control_effectiveness rce INNER JOIN risks r ON r.id = rce.risk_id
UNION ALL SELECT 'risk_controls_total', COUNT(*) FROM risk_controls
UNION ALL SELECT 'risk_controls_orphan', COUNT(*) FROM risk_controls rc LEFT JOIN risks r ON r.id = rc.risk_id WHERE r.id IS NULL
UNION ALL SELECT 'project_risks_total', COUNT(*) FROM project_risks
UNION ALL SELECT 'project_risks_dangling', COUNT(*) FROM project_risks pr LEFT JOIN risks r ON r.id = pr.risk_id WHERE r.id IS NULL;

-- 2. Xác minh đủ 12 active roles (DISC-06 / Gate D)
SELECT id, slug, name, is_system_admin FROM roles ORDER BY id;
```

### 3.2 Quy trình Backup & Restore Drill (Gate B — Migration 0)
```bash
# 1. Backup toàn bộ mbriskdata trước Migration 0 (chỉ đọc)
docker exec <mariadb_container> mariadb-dump --single-transaction --routines --triggers -u root -p mbriskdata > backups/mbriskdata_pre_cm_m0_$(date +%Y%m%d_%H%M%S).sql

# 2. Restore drill trên DB cô lập (KHÔNG ghi đè mbriskdata)
docker exec -i <mariadb_container> mariadb -u root -p mbrisk_restore_drill < backups/mbriskdata_pre_cm_m0_<timestamp>.sql
```

---

## 4. Checklist Chốt Gate A & Gate E để mở khóa triển khai

Để có thể bắt đầu viết code / tạo migration trên môi trường **`Dev/Test Only (mbrisk_test123)`**, cần có xác nhận chính thức bằng văn bản (hoặc cập nhật ký duyệt trên `business-approval/08_APPROVAL_WORKSHEET.md`) cho:

1. **Gate A — Phê duyệt 14 quyết định nghiệp vụ** (chọn rõ Option & tham số số học):
   - `BLK-01`: Chọn Option A (Preserve M0–M5) / B / C?
   - `BLK-02`: Chọn Option A + C (Preserve `current ∪ planned` + Shadow Calculation 598 Risks)?
   - `BLK-03A`: Chọn Option 4 (Hard Gate + Exception)? Xác nhận ngưỡng cap chính thức (ví dụ `0.10` cho `NOT_IMPLEMENTED`/`FAILED`, `0.30` cho `NOT_ASSESSED`)?
   - `BLK-03B`: Chọn Option A (Exception có thời hạn)? Xác nhận TTL tối đa (`90` hay `180` ngày), cấp phê duyệt (`RISK_MANAGER`/`CENTER_DIRECTOR`/`CISO`), và cap ngoại lệ (`0.30` hay `0.50`)?
   - `BLK-03C`: Chọn Option A (`Final_OCE × Coverage`), Option B (KPI độc lập), hay Option C (Bậc chuẩn `1.0/0.7/0.4`)?
   - `BLK-03D`: Chọn Option A (`Weight_L`/`Weight_I` độc lập, tự chuẩn hóa `SUM(w)`, versioned + Maker–Checker)?
   - `BLK-04A`, `BLK-04B`, `BLK-04C`: Xác nhận Option A (Preserve nguyên trạng trong phạm vi CM)?
   - `CC-01`..`CC-05`: Xác nhận Option A cho cả 5 quyết định + thời hạn lưu giữ `cm_audit_log` (ví dụ 5 năm)?
2. **Gate B, C, D:** Chạy gói lệnh mục 3 để xác nhận live baseline + role thứ 12 (`DISC-06`) và xác nhận Schema Freeze 12 bảng `cm_*` (`04_DATABASE_DESIGN.md`).
3. **Gate E — Cấp phép triển khai độc lập:** Xác nhận rõ phạm vi môi trường được phép triển khai (ví dụ: **`AUTHORIZED — Dev/Test Only (mbrisk_test123)`**; vẫn **CHƯA** cho phép Staging/UAT hay Production).
