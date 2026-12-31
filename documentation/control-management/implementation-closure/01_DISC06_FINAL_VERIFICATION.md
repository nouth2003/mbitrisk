# 01 — DISC-06: FINAL ROLE #12 VERIFICATION REPORT

**Ngày cập nhật:** 2026-12-17  
**Trạng thái cuối cùng:**
- **Schema bảng `roles` & cột `is_active`:** **`VERIFIED (Schema & Migration Evidence)`**
- **Danh tính chính xác Role #12 trên live `mbriskdata`:** **`NOT VERIFIED LIVE`** *(không có quyền kết nối tới container `mbrisk-db` trong sandbox; tuyệt đối không suy diễn Role #12 là `NEW_BAC`)*.

---

## 1. Kết quả kiểm tra khả năng kết nối môi trường

- Kiểm tra `docker` socket từ sandbox trả về `permission denied while trying to connect to the docker API at unix:///var/run/docker.sock`; host không cài CLI `mysql`/`mariadb`.
- Do đó, truy vấn read-only `SELECT id, slug, name, is_active FROM roles ORDER BY id;` **chưa thể thực thi trực tiếp** trong phiên này.

---

## 2. Đối chiếu đầy đủ 4 nguồn bằng chứng tĩnh (Schema, Migrations, Dumps, Docs)

| Nguồn bằng chứng | Đường dẫn & Dòng | Số Roles | Chi tiết xác minh |
| :--- | :--- | :---: | :--- |
| **Schema Dump (`roles.is_active`)** | `code-mbrisk/scripts/output/rbac_backup_before_113.sql:26-43`, `recovery_schema_mbrisk_test123.sql:5122-5139` | 12 cột | Xác nhận cột `is_active tinyint(1) NOT NULL DEFAULT 1` tồn tại (thêm tại `migrations/unified_rbac/109_team_lead_center_director_roles.sql:6`; kiểm tra runtime tại `includes/rbac_unified_store.php:1917-1945`). |
| **G3 Live Dump (`2026-12-14`)** | `code-mbrisk/docs/go-live-closure/G3/evidence/g3_role_scope_inventory.txt:7-17` | **`11` active** | `44 GLOBAL_ADMIN`, `45 RISK_MANAGER`, `47 AUDITOR`, `48 USER`, `49 TEAM_LEAD`, `50 CENTER_DIRECTOR`, `51 ASSET_OWNER`, `52 RISK_TEAM`, `54 RISK_OWNER`, `56 risk_reviewer_l1`, `57 risk_approver_l2`. |
| **DB Export (`2026-05-25`)** | `code-mbrisk/rbac_backup/rbac_export_2026-05-25_113605/roles.sql:2-13` | **`12` rows** | 11 canonical roles ở trên + `id=55, slug='NEW_BAC', name='new bac', legacy_business_role_value=27, is_active=1` (custom role; `RBAC_DB_AUDIT.md:57`). |
| **Migrations `006`, `009`, `109`, `110`** | `migrations/unified_rbac/006:52-78`, `009:4-5`, `109:37-44`, `110:22-53` | Legacy slugs | Ghi nhận các slug cũ/tạm từng tồn tại: `RISK_SUPERVISOR`, `RISK_COORDINATOR`, `RISK_MGMT_VIEWER`, `RISK_ANALYST`, `ADMIN`, `SYSTEM_ADMIN`, `DEPARTMENT_HEAD`, `BR_RISK_TEAM`. |
| **RBAC Doc (`2026-12-17`)** | `technical-design/11_RBAC_AUDIT_AND_DESIGN.md:5` & `01_DATABASE_AUDIT.md:42` | **`12` báo cáo / `11` liệt kê** | Báo cáo `12` roles trên `mbriskdata` ngày `2026-12-17`, nhưng chỉ liệt kê 11 canonical slugs — thiếu 1 dòng chưa rõ danh tính. |

- **Lý do không được suy diễn Role #12 = `NEW_BAC`:** `includes/functions.php:20304` và `includes/rbac_unified_store.php:217` cho phép tạo động bản ghi `roles` từ UI quản trị; đồng thời bản backup trước M113 (`rbac_backup_before_113.sql`) và G3 (`2026-12-14`) đều không còn `id=55`. Do đó Role #12 ngày `2026-12-17` có thể là một role mới tạo sau `2026-12-14`, một role `is_active = 0`, hoặc một role khôi phục — chỉ có truy vấn live mới khẳng định được.

---

## 3. Hướng dẫn cho Quản trị viên chạy xác minh Read-Only & Đề xuất cập nhật `CC-05`

```bash
docker exec mbrisk-db mariadb -u root -p mbriskdata -e "
SELECT id, slug, name, type, is_system_admin, is_active, is_assignable
FROM roles
ORDER BY id;

SELECT COUNT(*) AS active_role_count
FROM roles
WHERE is_active = 1;
"
```

- **Đề xuất cập nhật `CC-05` & `11_RBAC_AUDIT_AND_DESIGN.md` (chỉ sau khi có kết quả truy vấn live):**
  1. Bổ sung đúng 1 dòng cho Role #12 vào bảng Role Matrix (`08_RBAC_SECURITY_DESIGN.md` & `CC-05`).
  2. Áp dụng chính sách **Fail-Closed mặc định**: không gán bất kỳ quyền ghi `cm.*` nào cho Role #12 (nếu `is_active = 0` hoặc custom/legacy role → `0` quyền `cm.*`; nếu là role nghiệp vụ đang dùng → chỉ cấp quyền tối thiểu khi RBAC Owner + Security Reviewer ký duyệt).
  3. Không tự tạo, không tự xóa, không tự sửa bảng `roles`.


---

## 4. KẾT QUẢ XÁC MINH LIVE TRÊN `mbriskdata` (`2026-12-17 10:20:28 UTC` / `17:20:28 +07:00`) — **`DISC-06 CLOSED`**

Thực thi truy vấn read-only trực tiếp trên container `mbrisk-db` (`10.11.16-MariaDB-ubu2204`, DB `mbriskdata`):
- **`roles_total = 11`**, **`roles_active = 11`** (`100%` active).
- **Danh sách đầy đủ 11 dòng thực tế:** `44 GLOBAL_ADMIN`, `45 RISK_MANAGER`, `47 AUDITOR`, `48 USER`, `49 TEAM_LEAD`, `50 CENTER_DIRECTOR`, `51 ASSET_OWNER`, `52 RISK_TEAM`, `54 RISK_OWNER`, `56 risk_reviewer_l1`, `57 risk_approver_l2`.
- **Kết luận chính thức:** **KHÔNG tồn tại Role #12** trong live `mbriskdata.roles`. Con số `12` trong `01_DATABASE_AUDIT.md:42` và `11_RBAC_AUDIT_AND_DESIGN.md:5` là sai số ước lượng `information_schema` cũ; danh sách 11 canonical slugs trong `11_RBAC_AUDIT_AND_DESIGN.md:5` khớp **100% (`11/11`)** với live DB. **`DISC-06 = CLOSED (VERIFIED LIVE)`**.
