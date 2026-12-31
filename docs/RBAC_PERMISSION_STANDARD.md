# RBAC Permission Naming Standard

**Effective:** 2026-05-25  
**Single source of truth:** `permissions.key` in MySQL, resolved at runtime by `rbac_unified_resolve_permission()`.

---

## 1. Canonical format

```
<module>_<action>          # legacy SimpleRisk modules (stable)
<module>.<resource>.<action>   # new dotted keys (preferred for new work)
vrm.<domain>.<action>      # VRM namespace
```

### Examples

| Standard key | Meaning |
|--------------|---------|
| `risk_view` | *Avoid for new code* — use `viewrisks` or `risk.view` per alias map |
| `view_all_risks` | View risks outside narrow scope |
| `submit_risks` | Create/submit risks |
| `admin.users` | User administration |
| `admin.roles` | Role / business role management |
| `system_admin` | Full platform admin (replaces legacy `admin` bit) |
| `vrm.assessment.approve_l1` | VRM L1 approval |

---

## 2. Runtime API (backend)

| Function | Use |
|----------|-----|
| `rbac_can($user_id, $permission)` | **Primary** non-terminating check |
| `rbac_has_permission($user_id, $permission)` | **Alias** of `rbac_can` (audit/refactor contract) |
| `check_permission($permission)` | Current session user → delegates to `rbac_can` |
| `api_rbac_require($permission)` | JSON API — terminates 401/403 |
| `rbac_authorize($user_id, $permission, $resource, $json)` | Page/API with optional scope |

**Do not** use `$_SESSION['admin']` or raw `user.admin` when `RBAC_UNIFIED_STRICT=true`.

**`is_admin($id)`** — **Deprecated.** Use `rbac_can_or_legacy_admin($id, '<permission>', '<context>')` during migration (see `RBAC_IS_ADMIN_MIGRATION.md`). Fallback to `is_admin()` only inside the bridge and logs `[RBAC_LEGACY_FALLBACK]`.

**Bridge helpers** (`includes/rbac_legacy_bridge.php`):

| Function | Use |
|----------|-----|
| `rbac_can_or_legacy_admin($user_id, $permission, $context)` | User-id checks with transitional fallback |
| `rbac_session_can_or_legacy_admin($permission, $context)` | Current session user |
| `rbac_session_is_system_admin($context)` | Replaces `$_SESSION['admin']` in UI |
| `rbac_vrm_is_platform_admin($user_id, $context)` | VRM admin (`system_admin` + `vrm.template.admin`) |

---

## 3. Alias layer (backward compatibility)

Defined in `code-mbrisk/includes/rbac_unified.php` → `RBAC_UNIFIED_PERMISSION_ALIASES`.

Examples:

| Request key | Catalog key |
|-------------|-------------|
| `admin` | `system_admin` |
| `view_all_risk` | `view_all_risks` |
| `risk.view_all` | `view_all_risks` |
| `third_party_risk.view` | `vrm.assessment.view` |
| `review_cycle.create` | `review_cycle_create` |

New permissions should be added to **`permissions`** with the **canonical** key; add aliases only when migrating old callers.

---

## 4. Role slugs

Canonical slugs in `roles.slug`:

- `GLOBAL_ADMIN`, `RISK_MANAGER`, `RISK_TEAM`, `RISK_OWNER`, `CENTER_DIRECTOR`, `TEAM_LEAD`, `AUDITOR`, `ASSET_OWNER`, `USER`

Legacy aliases (API/UI): `DEPARTMENT_HEAD` → `TEAM_LEAD`, `MANAGEMENT` → `CENTER_DIRECTOR`, etc. (`RBAC_UNIFIED_ROLE_SLUG_ALIASES`).

---

## 5. Admin vs module permissions

| Capability | Permission key |
|------------|----------------|
| Full admin | `system_admin` or role `is_system_admin=1` |
| Configure / user mgmt UI | `admin.users`, `admin.roles`, `admin_manage` |
| Role template editor | `admin.roles` + system admin gate on admin pages |

Admin pages use `require_admin.php` → `check_admin` session flag → `rbac_sidebar_is_system_admin()`.

---

## 6. Migration rules for renames

1. `INSERT` new `permissions.key` if missing.  
2. `INSERT IGNORE` `role_permissions` for new id.  
3. Add alias in `RBAC_UNIFIED_PERMISSION_ALIASES` for one release.  
4. Update PHP/JS callers to canonical key.  
5. Remove old catalog row only when no `role_permissions` reference remains.

---

## 7. Frontend rule

UI must **not** hardcode permission lists. Use:

- Server-rendered `get_grouped_permissions()` on role editor  
- `GET /api/role_responsibilities/get_responsibilities?role_id=` for template sync  
- Session/module flags from backend for menu visibility (`sidebar_visibility.php`)
