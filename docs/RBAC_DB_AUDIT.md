# RBAC Database Audit

**Generated:** 2026-05-25  
**Database:** `mbriskdata`  
**Canonical model:** `roles` + `permissions` + `role_permissions` + `role_scopes` (unified RBAC). Legacy `user_roles` (1 row) is superseded by `role_scopes` (7 rows).

---

## 1. Schema summary

| Table | Purpose | Row count (sample) |
|-------|---------|-------------------|
| `permissions` | Permission catalog (`id`, `key`, `name`) | **120** |
| `roles` | RBAC roles (`slug`, `is_system_admin`, `legacy_business_role_value`) | **10** |
| `role_permissions` | Role → permission mapping | Populated per role |
| `role_scopes` | User → role → scope (`GLOBAL` / `CENTER` / `TEAM`) | **7** |
| `user_business_roles` | Legacy UI role dropdown (`value`, `name`, `admin`, `default`) | Linked via `legacy_business_role_value` |
| `rbac_business_role_map` | `business_role_value` → `primary_role_slug` | **7** mappings |
| `user_roles` | Legacy (deprecated) | **1** |

**Note:** Effective access is computed from `role_scopes` → `roles` → `role_permissions` → `permissions.key` (`rbac_unified_permission_set()`). Direct `permission_to_user` is disabled when `RBAC_UNIFIED_STRICT=true`.

---

## 2. Permissions catalog

- **Total:** 120 rows  
- **Duplicate `key` values:** none  
- **Naming styles in catalog:**
  - Legacy module keys: `governance`, `riskmanagement`, `submit_risks`, …
  - Dotted module keys: `governance.view`, `admin.users`, `vrm.assessment.view`, …
  - Alias row: `view_all_risk` (id **170**) — duplicate semantic of `view_all_risks` (id **49**)

### Unused in `role_permissions` (orphan catalog rows)

| id | key | name |
|----|-----|------|
| 170 | `view_all_risk` | View All Risk (alias) |

All other 119 permissions are assigned to at least one role.

---

## 3. Roles and permission counts

| roles.id | slug | legacy_business_role_value | permission_count | Notes |
|----------|------|---------------------------|------------------|-------|
| 44 | GLOBAL_ADMIN | 1 | 117 | `is_system_admin=1` — implicit full catalog |
| 45 | RISK_MANAGER | — | 14 | |
| 47 | AUDITOR | 22 | 10 | |
| 48 | USER | 25 | 5 | Standard user template |
| 49 | TEAM_LEAD | — | 11 | |
| 50 | CENTER_DIRECTOR | 23 | 35 | |
| 51 | ASSET_OWNER | 24 | 8 | |
| 52 | RISK_TEAM | 21 | 51 | |
| 54 | RISK_OWNER | 20 | 27 | |
| 55 | NEW_BAC | 27 | **0** | **No permissions — UI save blocked / empty template** |

---

## 4. Business role map (`rbac_business_role_map`)

| business_role_value | primary_role_slug |
|--------------------|-------------------|
| 1 | GLOBAL_ADMIN |
| 20 | RISK_OWNER |
| 21 | RISK_TEAM |
| 22 | AUDITOR |
| 23 | CENTER_DIRECTOR |
| 24 | ASSET_OWNER |
| 25 | USER |

**Gap:** `user_business_roles.value = 27` (`new bac`) exists but **no map row** until fixed by `rbac_fix.sql` (slug `NEW_BAC`).

---

## 5. Users without `role_scopes`

| user_id | username | business `role_id` | Issue |
|---------|----------|-------------------|--------|
| 102 | demo1 | 20 (RISK_OWNER) | **No `role_scopes`** — strict RBAC denies module access |

Other enabled users in sample have ≥1 scope row.

---

## 6. Inconsistencies detected

1. **Dual “view all risks” keys** — `view_all_risks` (used) vs `view_all_risk` (unused alias). Code resolves via `RBAC_UNIFIED_PERMISSION_ALIASES` in `rbac_unified.php`.
2. **Orphan role template** — `NEW_BAC` / business role 27 has zero `role_permissions`.
3. **Scope drift** — Users created before unified migration may lack `role_scopes` while `user.role_id` is set.
4. **`user_roles` vs `role_scopes`** — Legacy table still present; application reads **only** `role_scopes`.

---

## 7. Recommended DB actions

See `rbac_fix.sql`:

- Insert `rbac_business_role_map` for value 27 → `NEW_BAC`
- Seed `NEW_BAC` `role_permissions` from `USER` template
- Provision `role_scopes` for users with `role_id` but no scopes
- Optional: retire permission id 170 after mapping roles to `view_all_risks`

---

## 8. Verification commands

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_full_audit.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_reconcile_user_scopes.php --dry-run
```
