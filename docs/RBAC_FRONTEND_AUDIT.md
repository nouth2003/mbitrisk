# RBAC Frontend (UI / JS) Audit

**Generated:** 2026-05-25  
**Primary surfaces:** `admin/business_role_management.php`, `admin/user_management.php`, `js/simplerisk/permissions-widget.js`

---

## 1. Role permission editor flow

```mermaid
sequenceDiagram
    participant UI as business_role_management.php
    participant Widget as permissions-widget.js
    participant API as GET role_responsibilities/get_responsibilities
    participant Store as rbac_store_save_role_permissions

    UI->>UI: Server render get_grouped_permissions()
    UI->>Widget: ROLE_PERMISSIONS_BY_VALUE (PHP JSON)
    UI->>API: role_id on dropdown change
    API-->>UI: responsibilities[], admin, default, policy, sod
    Widget->>Widget: sync_permission_checkboxes(ids)
    UI->>Store: POST save_role_responsibilities permissions[]
```

---

## 2. API endpoints (actual routes)

| UI function | HTTP | Route | Parameters |
|-------------|------|-------|------------|
| `get_responsibilities()` | GET | `/api/role_responsibilities/get_responsibilities` | `role_id` (int, business role **value**) |
| *(none for add/remove)* | — | — | Permissions saved via **form POST**, not separate add/remove APIs |

**Note:** The task listed `get_permissions`, `add_role_permission`, `remove_role_permission` — these names are **not** used in this fork. Assignment is bulk replace through `save_role_responsibilities` → `rbac_store_save_role_permissions()`.

---

## 3. Parameter validation

| Check | Status |
|-------|--------|
| `role_id` sent as query param | Yes (`data: { role_id: role_id }`) |
| Permission IDs in form | `permissions[]` checkbox values = `permissions.id` |
| `data-permission-id` on checkboxes | Yes (preferred by widget) |
| Admin flag | `#admin` checkbox → grants all IDs server-side |

---

## 4. Response handling

**Success shape** (`json_response`):

```json
{
  "status": 200,
  "data": {
    "value": "20",
    "name": "RISK_OWNER",
    "responsibilities": [1, 17, 70, ...],
    "admin": 0,
    "default": 0,
    "permission_policy": { "invalid": {}, "allowed_categories": [] },
    "permission_sod": { "by_permission": {}, "conflicts": [] }
  }
}
```

**Frontend handling** (`business_role_management.php`):

- Validates `data.status == 200` and `data.data` present  
- Updates `ROLE_PERMISSIONS_BY_VALUE[roleId]` cache  
- Calls `applyRolePermissionTemplate`, `applyPermissionPolicy`, `applyPermissionSod`  
- On error: falls back to embedded `ROLE_PERMISSIONS_BY_VALUE` (avoids empty wipe — see widget guard)

---

## 5. Empty permission list — root causes

| Cause | Symptom | Mitigation |
|-------|---------|------------|
| Role has 0 `role_permissions` (e.g. NEW_BAC) | API returns `responsibilities: []` | `rbac_fix.sql` seed template |
| API 403 (non-admin) | AJAX error handler; partial template | Requires `system_admin` or admin permission |
| Policy marks all checkboxes invalid | Visible but disabled | Expected for GLOBAL_ADMIN-only perms on non-admin roles |
| SoD conflicts | Orange outline, blocked pairs | `rbac_permission_sod` |
| Widget init race | `[permissions-widget] Permission wipe detected` | `runPermissionsWidgetInit` + `assertNoPermissionWipe` |

---

## 6. Hardcoded permissions in UI?

| Location | Hardcoded? |
|----------|------------|
| Permission checkboxes | **No** — from `get_grouped_permissions()` |
| `ROLE_PERMISSIONS_BY_VALUE` | Server-built snapshot per role |
| Policy/SOD hints | Server-driven metadata |
| Admin “grant all” | Uses all catalog IDs server-side when `admin=1` |

---

## 7. permissions-widget.js

- **MODE 1 (init):** leaf → parent aggregation only  
- **MODE 2 (user change):** parent propagates to children  
- `isFlagOn()` fixes PHP `"0"`/`"1"` string booleans  
- `find_permission_checkbox()` uses `data-permission-id` then `value`

---

## 8. Recommendations implemented

1. Keep `ROLE_PERMISSIONS_BY_VALUE` as cache; API remains source of truth on role change.  
2. After save, prefer server-rendered state when `INITIAL_EDIT_ROLE_ID` matches (already implemented).  
3. Document that bulk save replaces full set — no per-permission REST endpoints needed.

---

## 9. Related admin pages

| Page | Same API? |
|------|-----------|
| `admin/user_management.php` | Yes — `get_responsibilities` |
| `admin/view_user_details.php` | Yes |

Both use `BASE_URL + "/api/role_responsibilities/get_responsibilities"`.
