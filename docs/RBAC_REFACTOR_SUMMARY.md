# RBAC Audit & Refactor Summary

**Date:** 2026-05-25

---

## Deliverables

| # | Artifact | Path |
|---|----------|------|
| 1 | Database audit | `RBAC_DB_AUDIT.md` |
| 2 | Backend audit | `RBAC_BACKEND_AUDIT.md` |
| 3 | Frontend audit | `RBAC_FRONTEND_AUDIT.md` |
| 4 | Permission standard | `RBAC_PERMISSION_STANDARD.md` |
| 5 | SQL fixes | `rbac_fix.sql` |
| 6 | This summary | `RBAC_REFACTOR_SUMMARY.md` |

---

## What was wrong

1. **Split brain** — Docs referenced `rbac_has_permission`; runtime only exposed `rbac_can()`.
2. **Scope gaps** — User `demo1` had `role_id=20` but no `role_scopes` → strict RBAC denied all modules.
3. **Empty role template** — `NEW_BAC` / business role 27 had zero `role_permissions` → role editor showed no assignable template.
4. **Catalog alias** — `view_all_risk` (id 170) unused in DB while code aliases to `view_all_risks`.
5. **Frontend API naming** — No `add_role_permission` / `remove_role_permission`; bulk save via POST is correct but was undocumented.

---

## Fixes applied

### Database (`rbac_fix.sql`)

- Map business role 27 → `NEW_BAC` in `rbac_business_role_map`
- Copy `USER` permissions into `NEW_BAC` when empty
- Mirror `view_all_risk` grants to `view_all_risks`
- Insert missing `role_scopes` for enabled users with `role_id` but no scopes

### PHP

| File | Change |
|------|--------|
| `includes/rbac_unified.php` | `RBAC_DEBUG`, `rbac_debug_log()`, `rbac_has_permission()` alias, debug in `rbac_can()`, **`viewrisks` → `riskmanagement` alias** |
| `includes/api_rbac.php` | Align `viewrisks` / `view` aliases to `riskmanagement` |
| `includes/api.php` | `getResponsibilitiesByRoleIdForm` requires `admin.roles` (not opaque `admin`) for non–system-admin callers |
| `scripts/rbac_full_audit.php` | **New** — DB + code inventory |
| `scripts/rbac_reconcile_user_scopes.php` | **New** — CLI scope provisioning |
| `scripts/rbac_access_test.php` | **New** — admin / normal / no-scope scenarios |
| `.env` | `RBAC_DEBUG=false` documented toggle |

### Not changed (intentional)

- Mass removal of `is_admin()` — already delegates to `rbac_unified_is_system_admin()` under strict mode; ~40 call sites left for phased migration.
- VRM parallel checks — remain in `vrm_rbac.php` with `vrm.*` keys.
- Permission rename migration — aliases preserved; no breaking key renames in catalog.

---

## Single source of truth

```
permissions.key
  ↑ role_permissions (per roles.id)
  ↑ roles.slug / legacy_business_role_value
  ↑ role_scopes (per user)
  → rbac_unified_permission_set()
  → rbac_can() / rbac_has_permission() / check_permission()
```

Legacy `user_business_roles` remains the **UI label** for role templates; writes go to `role_permissions` via `rbac_store_save_role_permissions()`.

---

## Verification

```bash
docker exec -i mbrisk-db mysql -umbriskuser -p*** mbriskdata < rbac_fix.sql
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_reconcile_user_scopes.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_access_test.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_full_audit.php
```

Enable trace logging: set `RBAC_DEBUG=true` in `.env` and reload PHP (denials already log via `log_rbac_access_denied`).

---

## Files modified (this pass)

- `code-mbrisk/includes/rbac_unified.php`
- `code-mbrisk/includes/api.php`
- `code-mbrisk/scripts/rbac_full_audit.php` (new)
- `code-mbrisk/scripts/rbac_reconcile_user_scopes.php` (new)
- `code-mbrisk/scripts/rbac_access_test.php` (new)
- `.env`
- `rbac_fix.sql` (new)
- `RBAC_*.md` (new)

---

## Follow-up (optional)

1. Uncomment step 5 in `rbac_fix.sql` to drop `view_all_risk` after validation.
2. Replace remaining `is_admin()` in `includes/api.php` with `rbac_has_permission($id, 'system_admin')` per endpoint.
3. Add `admin.roles` to role templates that should manage users without full GLOBAL_ADMIN.
4. Remove deprecated `user_roles` table after confirming zero readers.
