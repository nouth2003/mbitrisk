# RBAC Backend (PHP) Audit

**Generated:** 2026-05-25  
**Application root:** `code-mbrisk/`

---

## 1. Architecture

```
permissions.key (DB)
    ↑ role_permissions ← roles ← role_scopes ← user
    │
rbac_unified_permission_set($user_id)
    │
rbac_can() / rbac_has_permission()  ← check_permission(), api_rbac_can()
    │
api_rbac_require() / rbac_authorize() / enforce_permission()
```

**Core files:**

| File | Role |
|------|------|
| `includes/rbac_unified.php` | Permission set, aliases, `rbac_can`, scope checks |
| `includes/rbac_unified_store.php` | Writes `role_permissions`, `role_scopes` |
| `includes/api_rbac.php` | JSON 401/403, `api_rbac_require`, denial logging |
| `includes/permissions.php` | `check_permission` → RBAC-only (no session bit fallback) |
| `includes/sidebar_visibility.php` | Menu/module visibility |
| `includes/rbac_permission_policy.php` | Role template category rules |
| `includes/rbac_authorization.php` | Page/API wrappers |

---

## 2. Permission check inventory

There is **no** `rbac_has_permission()` in the codebase before this refactor; the contract name maps to **`rbac_can()`** (alias added).

### Terminating gates (sample counts from ripgrep)

| Pattern | Approx. files | Notes |
|---------|---------------|-------|
| `api_rbac_require(` | `includes/api.php` (~81), v2 APIs | Primary JSON protection |
| `check_permission(` | display, compliance, assets, management partials | HTML/widgets |
| `enforce_permission(` | permissions.php | Redirect login |
| `rbac_authorize(` | rbac_unified, api_rbac | Unified exit helper |

### Non-terminating

| Pattern | Usage |
|---------|-------|
| `api_rbac_can(` | Branching in APIs, compliance, assets |
| `rbac_can(` | VRM, sidebar, scope helpers |
| `has_permission(` | Wrapper → `check_permission` |

### Legacy / parallel (still present)

| Pattern | Count | Recommendation |
|---------|-------|----------------|
| `is_admin(` | ~40 call sites in `code-mbrisk/` | Strict mode already uses `rbac_unified_is_system_admin`; migrate hot paths to `rbac_can($id, 'system_admin')` over time |
| `vrm_user_is_admin(` | VRM APIs | Maps to VRM global admin + `rbac_can_admin_vrm` |
| `rbac_api_require_system_admin(` | `_require_admin_api.php` | Correct for admin-only JSON |
| `$_SESSION['admin']` | backups only in active tree | Do not reintroduce |

---

## 3. Permissions referenced in code (scan)

Automated scan (`scripts/rbac_full_audit.php`) found **42** distinct string literals in permission-check calls.

**High-traffic module keys:** `riskmanagement`, `governance`, `compliance`, `submit_risks`, `modify_risks`, `viewrisks`, `assessments`, `asset`, `admin`, `system_admin`, `review_cycle_create`, `approve_level1`, `approve_level2`, `vrm.assessment.*`

**False positives in “missing in DB” scan** (not real permissions): `access`, `message`, `error`, `name`, `#submit_test_result` — from non-RBAC `api_rbac_require` arguments or regex noise.

**Real alias-only callers:** `viewrisks` — resolved to catalog key via `api_rbac.php` aliases and `RBAC_UNIFIED_PERMISSION_ALIASES`.

---

## 4. Compared to database

| Category | Items |
|----------|-------|
| In DB, not seen in scan | ~78 keys (assigned via roles but only used indirectly / menu map) |
| In scan, missing in DB | None after alias resolution for module keys |
| In DB, unused in `role_permissions` | `view_all_risk` (id 170) |

---

## 5. API protection notes

### `getResponsibilitiesByRoleIdForm` (`includes/api.php`)

- Requires session + `api_rbac_is_system_admin()` **or** `api_rbac_require('admin')`  
- `'admin'` resolves to `system_admin` via unified aliases — **correct** but opaque; prefer explicit `system_admin` or `admin.roles` in future edits.

### Business role save

- `save_role_responsibilities()` → `rbac_store_save_role_permissions()` only (legacy `role_responsibilities` writes blocked).

### Risk / governance APIs

- Majority migrated to `api_rbac_require` / `api_v2_check_permission` per `docs/rbac_endpoint_matrix.md`.

---

## 6. Mismatched / risky permissions

| Issue | Impact | Fix |
|-------|--------|-----|
| User 102 no `role_scopes` | No effective permissions | `rbac_fix.sql` + `rbac_reconcile_user_scopes.php` |
| Role `NEW_BAC` 0 permissions | Empty role editor / assign fails policy | Seed from `USER` in `rbac_fix.sql` |
| `view_all_risk` duplicate | Confusion in catalog | Map roles to `view_all_risks`; deprecate id 170 |
| `api_rbac_require('admin')` | Works via alias | Document; optional rename to `system_admin` |

---

## 7. Standardization actions taken

1. Added `rbac_has_permission()` as alias for `rbac_can()`.  
2. Added `RBAC_DEBUG` logging in `rbac_can()` and existing `log_rbac_access_denied()`.  
3. CLI: `scripts/rbac_full_audit.php`, `scripts/rbac_reconcile_user_scopes.php`, `scripts/rbac_access_test.php`.

---

## 8. Files to prioritize for `is_admin` → `rbac_can`

| File | Reason |
|------|--------|
| `includes/api.php` | Remaining admin branches in large API surface |
| `vrm/includes/vrm_api_security.php` | Parallel VRM admin checks |
| `admin/audit_trail.php` | Admin-only pages |
| `includes/assets.php` | Team separation logic |

Do **not** mass-replace without per-endpoint review — VRM uses team scope in addition to admin.
