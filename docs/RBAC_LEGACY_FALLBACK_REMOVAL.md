# RBAC legacy fallback removal

**Date:** 2026-05-25

## Changes

1. **`includes/rbac_legacy_bridge.php`** — Removed `is_admin()` fallback and `[RBAC_LEGACY_FALLBACK]` logging. Deprecated helpers now delegate to `rbac_can()` only.
2. **31 PHP files** — Replaced `rbac_can_or_legacy_admin`, `rbac_session_can_or_legacy_admin`, `rbac_session_is_system_admin`, and `rbac_vrm_is_platform_admin` call sites with direct `rbac_can()` (or inline VRM platform check).
3. **`includes/functions.php`** — `is_admin()` now uses only `rbac_unified_is_system_admin()` (no `$_SESSION['admin']` bit).
4. **`includes/cloned_functions.php`** — `get_my_risks_for_user_api_cloned` uses `api_guard_my_risk_views()` + `rbac_can(..., 'system_admin')` for IDOR.
5. **`scripts/rbac_permission_coverage.php`** — Fallback detection no longer flags legacy bridge names; only `is_admin()`, `$_SESSION['admin']`, etc.

## Endpoints / surfaces updated (formerly using legacy fallback)

| Surface | File / handler | Permission used |
|---------|----------------|-----------------|
| Admin audit trail export | `admin/audit_trail.php` | `admin.settings`, `system_admin` |
| Admin user management | `admin/user_management.php` | `system_admin` (self-edit guard) |
| Admin user details | `admin/view_user_details.php` | `system_admin` |
| Assessments | `questionnaire_results.php`, `questionnaire_trail.php` | `assessments` |
| Governance | `import_risks.php`, `document_exceptions.php`, `review_cycles.php`, `review_cycle_*.php` | `system_admin`, `review_cycle_create` |
| Reports | `ajax_load_risks.php`, `dynamic_*_risk*.php`, `graphical_risk_analysis.php`, `my_dynamic_risk.php` | `system_admin` (private selections) |
| Risk permissions core | `includes/permissions.php` | `view_all_risks`, `modify_risks`, `edit_risk`, `submit_risks`, `delete_risk`, approve levels |
| Risk scope legacy | `includes/rbac.php` | `view_all_risks`, `approve_level1/2` |
| Functions / layout | `includes/functions.php` | `system_admin`, hierarchy |
| Graphical selections | `includes/graphical.php` | `system_admin` |
| Review cycles | `includes/review_cycles.php`, `review_cycles_display.php` | `system_admin` |
| Reporting viewer | `includes/reporting_viewer.php` | `admin_manage` |
| UI layout widget | `includes/Widgets/UILayout.php` | `system_admin` |
| Assets team separation | `includes/assets.php` | `system_admin` |
| My risks API | `get_my_risks_for_user_api_cloned` | `api_guard_my_risk_views` + `system_admin` |
| VRM | `vrm_rbac.php`, `vrm_api_security.php`, `vrm_ui_access.php`, `risk_items_api.php` | `system_admin`, `vrm.template.admin`, VRM perms |

## Validation

| Check | Result |
|-------|--------|
| `php scripts/rbac_access_test.php` | **All scenarios passed** |
| `docker logs mbrisk-web \| grep RBAC_LEGACY_FALLBACK` | **0 lines** (no new fallback grants) |
| `rbac_permission_coverage.php` — `unprotected_mutating` | **0** |
| `rbac_permission_coverage.php` — `weak` | **0** |
| Legacy bridge call sites in app code | **0** (only deprecated stubs in `rbac_legacy_bridge.php`) |

### Coverage scanner “fallback” count

**1** remaining: `ADMIN POST admin/upgrade.php` uses `$_SESSION['admin']` (not `rbac_can_or_legacy_admin`). Separate from this migration.
