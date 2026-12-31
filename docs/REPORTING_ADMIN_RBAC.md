# Reporting Admin — RBAC (`reporting_admin_access`)

## Mục tiêu

Cho phép role **RISK-TEAM** (và các role được gán quyền) truy cập menu **Reporting Admin** và toàn bộ trang báo cáo quản trị, **không** dùng `is_admin()` hay `$_SESSION['admin']`, **không** nhân đôi menu, và vẫn tuân thủ mô hình RBAC thống nhất (AUDIT_READY).

| Trước refactor | Sau refactor |
|--------------|--------------|
| Menu Reporting Admin chỉ hiện với system admin (`rbac_sidebar_is_system_admin`) | Menu hiện khi user có `reporting_admin_access` |
| Trang báo cáo admin dùng `check_admin` | Trang dùng `check_reporting_admin` → `reporting_admin_access` |
| Không cấu hình được qua Role Management | Checkbox trong **Business Role Management** (nhóm Risk Management) |
| RISK-TEAM không vào được Reporting Admin | RISK-TEAM được gán quyền mặc định sau migration |

---

## Permission: `reporting_admin_access`

| Thuộc tính | Giá trị |
|------------|---------|
| **Key** | `reporting_admin_access` |
| **Tên hiển thị** | Allow access to Reporting Admin |
| **Mô tả** | Cho phép truy cập menu Reporting Admin và các trang báo cáo toàn tổ chức |
| **Nhóm UI** | Risk Management (`permission_groups`) |
| **Category RBAC** | `RISK` (trong `rbac_permission_policy.php`) |

### Quyền này kiểm soát

1. **Hiển thị menu** Reporting Admin trên sidebar (`reporting_admin`, `reporting_admin_compliance`, `reporting_admin_governance`)
2. **Truy cập trang** trong `reports/` có `require_reporting_admin.php`
3. **Phạm vi dữ liệu** API báo cáo động (xem toàn bộ risk, không chỉ risk của bản thân)

### Khác với `reporting.view` / My Reporting

| Permission | Phạm vi |
|------------|---------|
| `reporting.view`, `risk_reporting` | **My Reporting** — dashboard cá nhân, overview theo scope user |
| `reporting_admin_access` | **Reporting Admin** — báo cáo toàn tổ chức (Overview, Risk Dashboard, Dynamic Report, Compliance reports, …) |

Hai menu **tách biệt** trên sidebar; không clone hay gộp menu.

---

## Role được gán mặc định

Sau migration `20260708-001` → `20260709-001`:

| Role | `reporting_admin_access` |
|------|--------------------------|
| `GLOBAL_ADMIN` | Có (INSERT `role_permissions`) |
| `RISK_TEAM` | Có |
| `BR_RISK_TEAM` | Có |
| Role khác | Không — chỉ khi admin tick trong Role Management |

**Lưu ý:** User có `GLOBAL_ADMIN` hoặc legacy admin (`user.admin = 1`, khi không bật `RBAC_UNIFIED_STRICT`) vẫn có **toàn bộ** permission catalog — hành vi admin không đổi.

---

## Luồng kiểm tra quyền

```
User đăng nhập
    │
    ├─ Sidebar: can_show_sidebar_menu('reporting_admin')
    │       └─ rbac_user_has_module_permission(uid, 'reporting_admin_access')
    │
    ├─ Trang HTML: reports/require_reporting_admin.php
    │       └─ add_session_check(['check_reporting_admin' => true])
    │               └─ rbac_page_require_module('reporting_admin_access')
    │                       └─ rbac_can() → redirect nếu từ chối + audit log
    │
    └─ API JSON: api_rbac_require('reporting_admin_access')  (khi cần)
            └─ rbac_authorize() → HTTP 403 JSON + log_rbac_access_denied
```

**Không dùng:** `is_admin()`, `$_SESSION['admin']`, `check_admin` cho Reporting Admin.

**Dùng:** `has_permission()`, `rbac_can()`, `api_rbac_require()`, `enforce_permission()`.

---

## File thay đổi chính

| File | Thay đổi |
|------|----------|
| `includes/upgrade.php` | Migration `upgrade_from_20260708001` — thêm permission + gán role |
| `reports/require_reporting_admin.php` | `check_admin` → `check_reporting_admin` |
| `includes/authenticate.php` | Case `check_reporting_admin` |
| `includes/sidebar_visibility.php` | Menu `reporting_admin*` dùng `reporting_admin_access` |
| `includes/page_rbac.php` | Helper `rbac_page_require_reporting_admin()` |
| `includes/api_rbac.php` | `api_rbac_can_access_my_risk_views`, `api_rbac_dynamic_risk_requires_self_scope` |
| `includes/rbac_permission_policy.php` | Phân loại `reporting_admin_access` → RISK |
| `reports/dynamic_risk_report.php` | Saved selection: `system_admin` → `reporting_admin_access` |
| `reports/graphical_risk_analysis.php` | Tương tự |
| `reports/ajax_load_risks.php` | Lọc risk theo `reporting_admin_access` |
| `scripts/rbac_sidebar_test.php` | Map backend `reports/admin_index.php` |
| `admin/business_role_management.php` | *(không sửa code)* — permission tự hiện trong widget sau migration |

### Trang báo cáo dùng `require_reporting_admin.php`

Ví dụ: `admin_index.php`, `dashboard.php`, `dynamic_risk_report.php`, `trend.php`, `risk_appetite.php`, `control_gap_analysis.php`, `audit_timeline.php`, … (24 trang admin).

Trang **My Reporting** (`reports/index.php`, `my_dashboard.php`, …) **không** đổi — vẫn gate theo `my_reporting` / `reporting.view`.

---

## Cấu hình qua giao diện

1. Vào **Configure → Business Role Management** (`/admin/business_role_management.php`)
2. Chọn role cần chỉnh (ví dụ role map tới `RISK_TEAM`)
3. Trong nhóm **Risk Management**, tick:
   - **Allow access to Reporting Admin** (`reporting_admin_access`)
4. **Update** — lưu vào `role_permissions` qua `save_role_responsibilities()` / `rbac_store_save_role_permissions()`

Policy SoD và `RBAC_ROLE_PERMISSION_POLICY` vẫn áp dụng: role chỉ được gán permission thuộc category `RISK` / `USER` tương ứng.

---

## Migration database

```bash
# Chạy upgrade app (khi db_version = 20260708-001)
# Truy cập Admin → Upgrade hoặc upgrade.php

# Hoặc kiểm tra sau upgrade:
docker exec mbrisk-db mysql -uroot -p"$MYSQL_ROOT_PASSWORD" mbriskdata -e "
  SELECT value FROM settings WHERE name='db_version';
  SELECT id, \`key\`, name FROM permissions WHERE \`key\`='reporting_admin_access';
  SELECT r.slug FROM role_permissions rp
    JOIN roles r ON r.id = rp.role_id
    JOIN permissions p ON p.id = rp.permission_id
  WHERE p.\`key\`='reporting_admin_access';
"
```

Kỳ vọng: `db_version` = `20260709-001`, permission id mới, role `GLOBAL_ADMIN` + `RISK_TEAM` (+ `BR_RISK_TEAM` nếu có).

---

## Kịch bản kiểm thử

| # | Persona | Menu Reporting Admin | URL trực tiếp | Configure |
|---|---------|----------------------|---------------|-----------|
| 1 | RISK-TEAM có `reporting_admin_access` | Thấy | Truy cập OK | Không thấy |
| 2 | TEAM_LEAD không có quyền | Không thấy | Redirect / từ chối | Không thấy |
| 3 | GLOBAL_ADMIN / admin | Thấy | Truy cập OK | Thấy |
| 4 | Truy cập trái phép | — | Log `[RBAC_DENIED]` / `[RBAC_ACCESS] result=DENY` | — |

### CLI sidebar test

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_sidebar_test.php \
  --user-id=109 --compare-backend
```

User RISK-TEAM: `reporting_admin` = YES, `configure` = NO.

---

## Submenu Compliance / Governance trong Reporting Admin

| Menu key | Điều kiện |
|----------|-----------|
| `reporting_admin` | `reporting_admin_access` |
| `reporting_admin_compliance` | `reporting_admin_access` **và** `compliance` |
| `reporting_admin_governance` | `reporting_admin_access` **và** `governance` |

RISK-TEAM có Reporting Admin nhưng chỉ thấy mục Compliance/Governance nếu role còn có module permission tương ứng.

---

## Governance & audit

- Từ chối truy cập được ghi qua `rbac_access_audit_log` và `log_rbac_access_denied` (khi `RBAC_AUDIT_LOG=true`)
- Không thêm fallback admin — fail closed theo RBAC
- Catalog permission có thể bị khóa bởi `RBAC_MODEL_FROZEN`; migration upgrade vẫn `INSERT` permission mới theo chuẩn hiện tại

---

## Tóm tắt kiến trúc

```
permissions.key = 'reporting_admin_access'
        │
        ▼
role_permissions (RISK_TEAM, GLOBAL_ADMIN, …)
        │
        ▼
rbac_can(user_id, 'reporting_admin_access')
        │
        ├─ sidebar.php → Reporting Admin menu
        ├─ require_reporting_admin.php → 24 trang admin
        └─ api_rbac → phạm vi dữ liệu báo cáo toàn org
```

**Một menu Reporting Admin duy nhất**, điều khiển hoàn toàn bằng RBAC, RISK-TEAM có thể vận hành báo cáo mà không cần quyền Configure / system admin.
