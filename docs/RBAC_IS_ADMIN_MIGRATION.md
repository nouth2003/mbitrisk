# is_admin() → rbac_can() migration

**Date:** 2026-05-25  
**Bridge:** `code-mbrisk/includes/rbac_legacy_bridge.php`

## Pattern

```php
// Before
if (is_admin($user_id)) { ... }

// After (transitional)
if (rbac_can_or_legacy_admin((int) $user_id, '<permission>', '<file:function>')) { ... }

// Session context
if (rbac_session_can_or_legacy_admin('<permission>', '<context>')) { ... }
```

Fallback to `is_admin()` is **only** inside `rbac_can_or_legacy_admin()` and logs `[RBAC_LEGACY_FALLBACK]`.

## Mapping table

| Old check | Permission key | Context / notes |
|-----------|----------------|-----------------|
| `is_admin()` / `$_SESSION['admin']` (platform) | `system_admin` | Configure, import/export, private reports, layouts |
| `is_admin()` audit / settings UI | `admin.settings` | `admin/audit_trail.php` |
| `is_admin()` role/user admin | `admin.roles` / `admin.users` | API already uses `admin.roles` |
| `is_admin()` risk view all | `view_all_risks` | `can_view_risk`, scope filter |
| `is_admin()` risk edit | `modify_risks`, `edit_risk` | `can_edit_risk` |
| `is_admin()` risk create | `submit_risks` | `can_create_risk` |
| `is_admin()` risk delete | `delete_risk` | `can_delete_risk` |
| `is_admin()` approve L1/L2 | `approve_level1`, `approve_level2` | |
| `assignment['role'] === 'GLOBAL_ADMIN'` | `system_admin` | Replaced with `rbac_can($uid, 'system_admin')` |
| `vrm_user_is_admin()` | `system_admin` (+ `vrm.template.admin` via `rbac_vrm_is_platform_admin`) | |
| `vrm_user_has_global_admin_assignment()` | `system_admin` | |
| Assessments admin UI | `assessments` | Questionnaire trail/results |
| Review cycle create UI | `review_cycle_create` | Plus `system_admin` where full admin |
| Reporting admin manage | `admin_manage` | `reporting_viewer.php` |
| VRM vendor view | `vrm.assessment.view` | |
| VRM vendor edit | `vrm.vendor.catalog_edit` | |
| Org hierarchy user list | `system_admin` | `get_users_by_type` when not admin |
| Assets team separation bypass | `system_admin` | |
| `!is_admin()` (negative) | `!rbac_session_can_or_legacy_admin('system_admin', …)` | |

## New permissions added

**None** — all mappings use existing catalog keys from migration `001_unified_rbac_schema.sql` / business role templates.

## Files replaced

| File |
|------|
| `includes/rbac_legacy_bridge.php` (new) |
| `includes/rbac_authorization.php` |
| `includes/permissions.php` |
| `includes/rbac.php` |
| `includes/functions.php` |
| `includes/assets.php` |
| `includes/Widgets/UILayout.php` |
| `includes/review_cycles.php` |
| `includes/review_cycles_display.php` |
| `includes/reporting_viewer.php` |
| `includes/graphical.php` |
| `includes/cloned_functions.php` |
| `admin/audit_trail.php` |
| `admin/user_management.php` |
| `admin/view_user_details.php` |
| `governance/document_exceptions.php` |
| `governance/review_cycles.php` |
| `governance/review_cycle_detail.php` |
| `governance/review_cycle_approval.php` |
| `governance/import_risks.php` |
| `reports/graphical_risk_analysis.php` |
| `reports/dynamic_risk_report.php` |
| `reports/dynamic_my_risk_report.php` |
| `reports/my_dynamic_risk.php` |
| `reports/ajax_load_risks.php` |
| `assessments/questionnaire_trail.php` |
| `assessments/questionnaire_results.php` |
| `vrm/includes/vrm_rbac.php` |
| `vrm/includes/vrm_api_security.php` |
| `vrm/includes/vrm_ui_access.php` |
| `vrm/api/risk_items_api.php` |
| `scripts/rbac_production_audit.php` |

## Intentionally retained

| Symbol | Reason |
|--------|--------|
| `is_admin()` definition | Legacy fallback target inside bridge only |
| `$_SESSION['admin']` in `authenticate.php` | Session cache for UI; set from `rbac_unified_is_system_admin()` |
| `is_admin()` inside `rbac_legacy_bridge.php` | Documented fallback |
| Role slugs in VRM team/center checks | Scoped operational roles (TEAM_LEAD, CENTER_DIRECTOR) — not platform admin |
| `governance/import_risks copy.php` | Duplicate backup file (not in active deploy path) |

## Remove fallback (future)

1. Grep logs: `[RBAC_LEGACY_FALLBACK]`  
2. When zero for 30 days, change `rbac_can_or_legacy_admin` to call only `rbac_can`.  
3. Remove `is_admin()` or make it alias `rbac_can($id, 'system_admin')` without session bit.
