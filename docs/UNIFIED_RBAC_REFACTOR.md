# Unified RBAC Refactor

## Mục tiêu

| Trước | Sau |
|-------|-----|
| `user_business_roles` + `role_responsibilities` | `roles` + `role_permissions` |
| `rbac_assignments` (string role, hardcoded map) | `role_scopes` |
| `check_permission()` + session + `permission_to_user` | `rbac_can()` / `rbac_authorize()` |
| `get_permissions_of_user_rbac()` hardcoded array | Query `role_permissions` |
| `vrm_rbac.php` riêng | Permission keys `vrm.*` |

## Schema

```
roles (id, slug, name, is_system_admin, legacy_business_role_value)
    └── role_permissions (role_id, permission_id) → permissions.key
    └── role_scopes (user_id, role_id, scope_type, center_id, team_id)
```

## Migration

```bash
# Backup first
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata < migrations/unified_rbac/001_unified_rbac_schema.sql
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata < migrations/unified_rbac/002_unified_rbac_migrate_data.sql

# Verify (example counts after cutover on dev)
docker exec mbrisk-db mariadb -u mbriskuser -p mbriskdata -e \
  "SELECT COUNT(*) role_scopes FROM role_scopes;
   SELECT COUNT(*) role_perms FROM role_permissions;
   SELECT user_id, permission_key FROM v_user_effective_permissions WHERE user_id=9 LIMIT 20;"
```

**Dev DB (2026-05-20):** `role_scopes=23`, `role_permissions=471`, admin (`user_id=9`) resolves via `v_user_effective_permissions`.

Env (`.env`):

```env
RBAC_UNIFIED_ENABLED=true
RBAC_UNIFIED_STRICT=false   # phase 2: true — drops user.admin + permission_to_user fallback
RBAC_COMPAT_MODE=false
VRM_COMPAT_MODE=false
```

## API surface (code)

| Function | Mô tả |
|----------|--------|
| `rbac_can($userId, $permission)` | Kiểm tra quyền module (`riskmanagement`, `vrm.assessment.view`, …) |
| `rbac_can_access_scope($userId, $resource)` | Kiểm tra scope (`type`, `center_id`, `team_id`) |
| `rbac_authorize($userId, $permission, $resource, $json)` | 401/403 hoặc OK |
| `rbac_api_authorize($permission, $resource?)` | Session actor + JSON exit |

`check_permission()` → shim gọi `rbac_can()` (deprecated).

`get_permissions_of_user_rbac()` → trả keys từ `rbac_unified_permission_set()` (deprecated).

## Phase 3 (done) — VRM unified

| File | Change |
|------|--------|
| `vrm/includes/vrm_rbac.php` | `VRM_PERM_*` → `vrm.*`; `vrm_has_permission()` / `vrm_authorize()`; no compat/session fallback |
| `vrm/includes/vrm_ui_access.php` | Module gates via `rbac_can` + `role_scopes` |
| `vrm/includes/vrm_api_security.php` | Catalog/audit/SQL visibility — unified only |
| `vrm/includes/vrm_api_bootstrap.php` | `vrm_user_can_access_vrm_module()` gate |
| `vrm/includes/vrm_compat.php` | `vrm_compat_mode_enabled()` always `false` (migration scripts only) |
| `includes/permissions.php` | `PERMISSION_VRM_*` constants → `vrm.*` |
| `migrations/unified_rbac/003_vrm_permission_aliases.sql` | Legacy key → `vrm.*` role_permissions sync |

VRM API usage:

- `vrm_has_permission($uid, VRM_PERM_VIEW)` or `rbac_can($uid, 'vrm.assessment.view')`
- `vrm_api_authorize('vrm.assessment.edit', $resource)` for JSON APIs
- `rbac_can_admin_vrm()` → `vrm.template.admin` + GLOBAL scope roles

## Files đã sửa (phase 1 — core)

| File | Thay đổi |
|------|----------|
| `includes/rbac_unified.php` | **NEW** — engine |
| `includes/permissions.php` | `check_permission`, `get_permissions_of_user_rbac` → unified |
| `includes/api_rbac.php` | `api_rbac_can` → `rbac_can` |
| `includes/sidebar_visibility.php` | module/admin gates → unified |
| `includes/rbac_authorization.php` | load unified |
| `migrations/unified_rbac/001_*.sql` | schema + vrm.* permissions |
| `migrations/unified_rbac/002_*.sql` | data migration |

## Phase 2 (done)

| Area | Change |
|------|--------|
| `includes/rbac_unified_store.php` | **NEW** — `role_scopes` / `role_permissions` writes |
| `api/save_assignment.php`, `rbac_assignment.php`, `get_assignment.php`, `import_assignments.php` | Write/read `role_scopes` only |
| `api/get_organization_tree.php`, `api/search_users.php` | Read unified scopes |
| `includes/rbac_scope.php` | `set_user_assignment` / delete → store |
| `includes/functions.php` | `save_role_responsibilities` → `role_permissions`; `get_role` / `get_responsibilites` read unified |
| `admin/access_control_management.php` | Role dropdown from `roles` table |

Legacy tables `rbac_assignments` / `role_responsibilities` are **read-only** fallbacks when unified tables missing.

## Phase 4 (done)

| Item | Change |
|------|--------|
| `.env` / `docker-compose.yml` | `RBAC_UNIFIED_STRICT=true`, compat flags `false` |
| `includes/config.php` | Unified RBAC defaults strict |
| `includes/authenticate.php` | `$_SESSION['admin']` from `rbac_unified_is_system_admin()` |
| `includes/sidebar_visibility.php` | No `user.admin` when strict |
| `includes/permissions.php` | `enforce_permission` → `rbac_authorize`; scope via `role_scopes` |
| `includes/functions.php` | `is_admin()` → unified; role save fails closed in strict |
| `migrations/unified_rbac/004_archive_legacy_rbac_tables.sql` | Rename `rbac_assignments`, `role_responsibilities` → `_archive_*` |

Rollback archive:
```sql
RENAME TABLE `_archive_rbac_assignments` TO `rbac_assignments`;
RENAME TABLE `_archive_role_responsibilities` TO `role_responsibilities`;
```

## Migration 006 — business role normalization

```bash
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata \
  < migrations/unified_rbac/006_rbac_business_roles_normalize.sql
```

| Thay đổi | Chi tiết |
|----------|----------|
| Slug | `DEPARTMENT_HEAD` → `TEAM_LEAD` (alias `DEPARTMENT_HEAD` trong PHP) |
| Roles mới | `RISK_SUPERVISOR`, `ASSET_OWNER`, `AUDITOR` |
| Permissions | Dotted keys `risk.approve.level*`, `review_cycle.*`, `third_party_risk.*`, `asset.*` |
| Security | Gỡ `system_admin` khỏi mọi role không phải system admin |
| Templates | Trim `TEAM_LEAD`, `RISK_COORDINATOR`, `CENTER_DIRECTOR`; seed supervisor/auditor/asset |

Verify: `SELECT * FROM v_role_permission_audit WHERE slug IN ('TEAM_LEAD','RISK_SUPERVISOR');`

Chi tiết audit: `docs/RBAC_ROLE_PERMISSION_AUDIT.md`.

## Migration 009 — RISK_SUPERVISOR SoD

```bash
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata \
  < migrations/unified_rbac/009_risk_supervisor_role_sod.sql
```

See `docs/RISK_SUPERVISOR_ROLE.md`.

## Post-006 code + demo scopes

| Item | Change |
|------|--------|
| `includes/review_cycles.php` | Ghi `role_scopes` qua `rbac_store_replace_role_holder`; đọc TEAM_LEAD/CENTER_DIRECTOR |
| `includes/rbac_scope.php` | `rbac_scope_is_team_lead_assignment()`, `rbac_scope_is_coordinator_assignment()` |
| `includes/rbac_unified_store.php` | `rbac_store_clear_role_scope_at`, `rbac_store_replace_role_holder` |
| `includes/permissions.php`, `rbac.php`, VRM | Nhận slug `TEAM_LEAD` + alias `DEPARTMENT_HEAD` |
| `007_rbac_demo_role_scopes.sql` | Gán `AUDITOR` GLOBAL cho user 35 (bacpn) |

## Files bị ảnh hưởng (optional cleanup)

### Core / auth (ưu tiên cao)

- `includes/authenticate.php` — session permission hydrate; bỏ `$_SESSION['admin']` reliance
- `includes/middleware.php` — `check_permission` calls
- `includes/functions.php` — `add_user`/`update_user` `permission_to_user`, `role_id`
- `includes/rbac_scope.php` — `get_user_assignments` → read `role_scopes`
- `includes/rbac_api_security.php` — system admin gate
- `includes/page_rbac.php` — page redirects
- `includes/api_rbac_guards.php` — risk scope guards → `rbac_authorize` + resource
- `includes/api.php` — ~hàng trăm endpoint (dùng `api_rbac_*` đã shim)

### Admin UI

- `admin/business_role_management.php` — CRUD `roles` / `role_permissions` thay `user_business_roles`
- `admin/access_control_management.php` — CRUD `role_scopes` thay `rbac_assignments`
- `admin/user_management.php` — gán role_scopes, bỏ `user.admin` checkbox làm cổng chính

### VRM (optional hardening)

- `vrm/api/*.php` — migrate direct checks to `vrm_authorize()` where not already using `vrm_require_*`

### API / JSON

- `api/get_organization_tree.php`, `api/rbac_assignment.php`, `api/*_require_admin_api.php`
- `api/v2/includes/*.php` — `check_permission` trực tiếp (display, governance, risks, assets, compliance, reporting)

### Scripts / config

- `scripts/seed_rbac_test_data.php`
- `scripts/rbac_production_audit.php`
- `includes/config.php` — `RBAC_COMPAT_MODE` (remove after cutover)
- `.env` — `RBAC_COMPAT_MODE`, `VRM_COMPAT_MODE`

### Tests / docs

- `scripts/rbac_sidebar_test.php`
- `docs/rbac_endpoint_matrix.md`

## Deprecation timeline

1. **Now:** Run migrations; unified engine behind shims; compat fallbacks if `RBAC_UNIFIED_STRICT=false`.
2. **Phase 2:** Done — scope/permission admin APIs write `role_scopes` / `role_permissions` only.
3. **Phase 3:** Done — VRM → `vrm.*` only; compat stubbed off.
4. **Phase 4:** Done — `RBAC_UNIFIED_STRICT=true`; legacy tables archived as `_archive_*`. Optional later: drop `user.admin` column, `permission_to_user` table.

## Grep stats (ước lượng)

- `check_permission(` — ~35 call sites (mostly `api/v2`, `display.php`)
- `RBAC_COMPAT_MODE` — permissions.php, authenticate, reporting, review cycle
- `get_user_assignments` / `rbac_assignments` — rbac_scope, VRM, org tree API

## Kiến trúc (target)

```mermaid
flowchart TB
  subgraph data [Database]
    R[roles]
    RP[role_permissions]
    RS[role_scopes]
    P[permissions]
    R --> RP --> P
    R --> RS
  end
  subgraph app [Application]
    A[rbac_authorize]
    C[rbac_can]
    S[rbac_can_access_scope]
    A --> C
    A --> S
  end
  RS --> C
  RP --> C
  RS --> S
```
