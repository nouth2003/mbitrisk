# 03 — DISC-06: VERIFICATION OF `roles` SCHEMA & ROLE #12

**Ngày kiểm chứng:** 2026-12-17  
**Trạng thái DISC-06:**
- **Cấu trúc bảng `roles` & sự tồn tại của cột `is_active`:** **`VERIFIED (Schema & Migrations)`**
- **Danh tính chính xác Role #12 trên live `mbriskdata` ngày `2026-12-17`:** **`NOT VERIFIED LIVE`** *(sandbox không có quyền truy cập `unix:///var/run/docker.sock` tới container `mbrisk-db`)*.

---

## 1. Xác minh cấu trúc bảng `roles` & cột `is_active`

Đối chiếu đồng nhất từ 2 bản schema dump thực tế trong repo:
- `code-mbrisk/scripts/output/rbac_backup_before_113.sql` (`L26-L43`)
- `code-mbrisk/docs/go-live-closure/G4-R/Package-1/evidence/runtime-validation/recovery_schema_mbrisk_test123.sql` (`L5122-L5139`)

| Cột | Kiểu dữ liệu | Null | Default | Nguồn Migration |
| :--- | :--- | :---: | :--- | :--- |
| `id` | `int(11)` | NO | `AUTO_INCREMENT` | Base schema (PK) |
| `name` | `varchar(100)` | NO | — | `UNIQUE KEY uk_roles_name` |
| `slug` | `varchar(64)` | YES | `NULL` | `migrations/unified_rbac/001_unified_rbac_schema.sql:8,14` (`UNIQUE KEY uk_roles_slug`) |
| `type` | `varchar(32)` | NO | `'business_role'` | `migrations/unified_rbac/109_team_lead_center_director_roles.sql:5` |
| `description` | `varchar(255)` | YES | `NULL` | Base schema |
| `is_system_admin` | `tinyint(1)` | NO | `0` | `001_unified_rbac_schema.sql:9` |
| `is_default` | `tinyint(1)` | YES | `NULL` | `001_unified_rbac_schema.sql:10` |
| `legacy_business_role_value` | `int(11)` | YES | `NULL` | `001_unified_rbac_schema.sql:11` |
| **`is_active`** | **`tinyint(1)`** | **NO** | **`1`** | **`109_team_lead_center_director_roles.sql:6` — ĐÃ XÁC MINH TỒN TẠI** |
| `is_assignable` | `tinyint(1)` | NO | `1` | `109_team_lead_center_director_roles.sql:7` |
| `created_at` | `timestamp` | YES | `current_timestamp()` | Base schema |
| `updated_at` | `timestamp` | YES | `current_timestamp() ON UPDATE ...` | Base schema |

- **Xác minh runtime code:** `code-mbrisk/includes/rbac_unified_store.php:1917-1945` kiểm tra trực tiếp 3 cột metadata `is_assignable`, `is_active`, `type`.
- **Xác minh Migrations `114` & `115`:** `114_rbac_role_template_normalization.sql` chỉ đọc `roles.id` cho 6 slug để cập nhật `role_permissions`; `115_rbac_continuous_governance.sql` tạo 4 bảng governance (`rbac_audit_runs`, `rbac_access_review_cycles`, `rbac_access_reviews`, `rbac_exceptions`), không sửa bảng `roles`.
- **Kết luận về câu lệnh SQL kiểm tra:** Câu lệnh `SELECT COUNT(*) AS active_role_count FROM roles WHERE is_active = 1;` **hoàn toàn hợp lệ** về mặt schema (cột `is_active` chắc chắn tồn tại).

---

## 2. Phân biệt rõ Role Active đã xác minh (G3) vs Role Candidates cho Role #12

### 2.1 11 Canonical Active Roles đã xác minh từ G3 Live Dump (`2026-12-14`)
Nguồn: `code-mbrisk/docs/go-live-closure/G3/evidence/g3_role_scope_inventory.txt` (`L1-L18`) — trùng khớp 100% với 11 slugs trong `technical-design/11_RBAC_AUDIT_AND_DESIGN.md:5` và `rbac_backup_before_113.sql:52-63`:

| `id` | `slug` | `type` | `is_system_admin` | `is_active` | Trạng thái |
| :-: | :--- | :--- | :---: | :---: | :--- |
| `44` | `GLOBAL_ADMIN` | `business_role` | `1` | `1` | **Verified Active (G3 2026-12-14)** |
| `45` | `RISK_MANAGER` | `business_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |
| `47` | `AUDITOR` | `business_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |
| `48` | `USER` | `system_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |
| `49` | `TEAM_LEAD` | `business_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |
| `50` | `CENTER_DIRECTOR` | `business_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |
| `51` | `ASSET_OWNER` | `business_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |
| `52` | `RISK_TEAM` | `system_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |
| `54` | `RISK_OWNER` | `business_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |
| `56` | `risk_reviewer_l1` | `business_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |
| `57` | `risk_approver_l2` | `business_role` | `0` | `1` | **Verified Active (G3 2026-12-14)** |

### 2.2 Nguyên nhân chênh lệch `12` roles (`2026-12-17`) vs `11` roles (`2026-12-14`) & Danh sách Role Candidates

- **Bằng chứng lịch sử mạnh nhất (`id = 55`, `NEW_BAC`):** Trong bản export DB ngày `2026-05-25` (`code-mbrisk/rbac_backup/rbac_export_2026-05-25_113605/roles.sql:6`), bảng `roles` có đúng **12 dòng**: 11 canonical roles ở trên **+ `id=55, slug='NEW_BAC', name='new bac', legacy_business_role_value=27, is_active=1`** (cũng được ghi nhận trong `code-mbrisk/docs/RBAC_DB_AUDIT.md:57` là custom/orphan business role).
- **Cơ chế tạo động từ UI:** `includes/functions.php:20304` và `includes/rbac_unified_store.php:217` thực thi `INSERT INTO roles` động mỗi khi quản trị viên tạo business role mới trên giao diện. Do đó dòng thứ 12 trong snapshot `2026-12-17` (`01_DATABASE_AUDIT.md:42`, `11_RBAC_AUDIT_AND_DESIGN.md:5`) có thể là:
  1. **Candidate #1 (khả năng cao nhất):** Custom/business role tạo động hoặc khôi phục (tương tự `NEW_BAC` `id=55`).
  2. **Candidate #2:** Một dòng có `is_active = 0` bị lọc khỏi kết quả G3.
  3. **Candidate #3 (Legacy/Pre-100 migration slugs):** `RISK_SUPERVISOR`, `RISK_COORDINATOR`, `RISK_MGMT_VIEWER`, `RISK_ANALYST`, `ADMIN`, `SYSTEM_ADMIN`, `DEPARTMENT_HEAD`, `BR_RISK_TEAM` (từ `migrations/unified_rbac/002`, `006`, `009`, `099`, `109`, `110`).

---

## 3. Câu lệnh Read-Only cho người có quyền chạy trên Live `mbriskdata`

```bash
docker exec mbrisk-db mariadb -u root -p mbriskdata -e "
SELECT id, slug, name, type, is_system_admin, is_active, is_assignable
FROM roles
ORDER BY id;

SELECT COUNT(*) AS total_roles,
       SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_role_count
FROM roles;
"
```

**Chính sách Fail-Closed cho Role #12 trước Gate D:** Sau khi chạy truy vấn trên và xác định chính xác Role #12, bắt buộc cập nhật vào ma trận `CC-05` (`08_RBAC_SECURITY_DESIGN.md`) với nguyên tắc mặc định **không cấp bất kỳ quyền ghi `cm.*` nào** cho tới khi Security/RBAC Owner phê duyệt rõ.
