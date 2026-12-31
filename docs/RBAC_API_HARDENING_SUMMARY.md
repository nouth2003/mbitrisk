# RBAC API hardening summary

**Date:** 2026-05-25  
**Source:** `RBAC_PERMISSION_COVERAGE.md` → section *Unprotected APIs (mutating)*  
**Scanner result:** `unprotected_mutating: 0` (was 52)

## Pattern

Each mutating handler now calls a **terminating** guard at the **top** of the function body:

- `api_rbac_require('<permission>')` — session user, 403 JSON on deny
- `api_guard_*()` — wrappers in `includes/api_rbac_guards.php`
- `api_v2_check_admin()` / `api_v2_check_permission()` — v2 routes, `exit` after 403

Non-terminating `api_rbac_is_system_admin()` / `rbac_can()` branches were removed where a guard was added.

## Updated endpoints (handler → guard)

| Route(s) | Handler | Permission / guard |
|----------|---------|-------------------|
| `POST /management/risk/reopen` | `reopenForm` | `api_guard_risk_modify($id)` |
| `POST /set_custom_display` | `setCustomDisplay` | `api_guard_system_admin()` |
| `POST /set_custom_audits_column` | `setCustomAuditsColumn` | `api_rbac_require('compliance')` |
| `POST /management/impportexport/deleteMapping` | `deleteMapping` | `api_guard_system_admin()` |
| `POST /assessment/update` | `updateAssessment` | `api_rbac_require('assessments')` |
| `POST /governance/update_framework_status` | `updateFrameworkStatusResponse` | `api_rbac_require('modify_frameworks')` |
| `POST /governance/add_control` | `addControlResponse` | `api_rbac_require('add_new_controls')` |
| `POST /governance/update_control` | `updateControlResponse` | `api_rbac_require('modify_controls')` |
| `POST /admin/fields/add`, `POST /admin/fields/delete` | `customization_addCustomField`, `customization_deleteCustomField` | `api_guard_system_admin()` |
| `POST /likelihood_impact_chart/tooltip` | `get_tooltip_api` | `api_rbac_require('riskmanagement')` |
| `POST /reports/save-dynamic-selections` | `saveDynamicSelectionsForm` | `api_guard_my_risk_views()` |
| `POST /reports/delete-dynamic-selection` | `deleteDynamicSelectionForm` | `api_guard_my_risk_views()` + `api_rbac_require('system_admin')` for other users’ rows |
| `POST /reports/delete-graphical-selection` | `deleteGraphicalSelectionForm` | `api_guard_my_risk_views()` + `api_rbac_require('system_admin')` for other users’ rows |
| `POST /reports/high_risk`, `medium_risk`, `my_closed_risk`, `recent_commented_risk` | `*_report_datatable` / `*_datatable` | `api_guard_my_risk_views()` |
| `POST /reports/my_risks_dynamic` | `myRisksDynamicForm` | `api_guard_my_risk_views()` (`cloned_functions.php`) |
| `POST /reports/my_risks_dynamic_unique_column_data` | `myRisksDynamicUniqueColumnDataAPI` | `api_guard_my_risk_views()` |
| `POST /management/project/*` | `add_project_api`, `edit_project_api`, `delete_project_api`, `update_project_*` | `api_rbac_require('add_projects' \| 'manage_projects' \| 'delete_projects')` |
| `POST /riskformula/*` | `add_impact_api`, `add_likelihood_api`, `delete_impact_api`, `delete_likelihood_api`, `update_impact_or_likelihood_name_api`, `update_custom_score_api` | `api_guard_system_admin()` |
| `POST /get/datatable` | `getDatatableAPI` | `api_guard_system_admin()` |
| `POST /admin/incidentmanagement` (v2) | `incidentManagementAPI` | `api_guard_system_admin()` |
| `POST /admin/column_settings/save_column_settings` (v2) | `saveColumnSelectionSettingsAPI` | `api_v2_check_admin()` |
| `DELETE /admin/tag`, `DELETE /admin/tag/all` (v2) | `api_v2_admin_tag_delete`, `api_v2_admin_tag_delete_all` | `api_v2_check_admin()` (already present; scanner now counts it) |
| `POST /admin/upgrade/db` (v2) | `api_v2_admin_upgrade_db` | `api_v2_check_admin()` (already present) |

v1 and v2 share the same PHP handlers where routes are duplicated.

## Files touched

| File | Changes |
|------|---------|
| `code-mbrisk/includes/api.php` | Terminating guards on ~30 handlers; removed orphan `api_rbac_is_system_admin()` else branches on riskformula and graphical selection delete |
| `code-mbrisk/includes/cloned_functions.php` | `myRisksDynamicForm`, `myRisksDynamicUniqueColumnDataAPI` → `api_guard_my_risk_views()` |
| `code-mbrisk/api/v2/includes/api.php` | `saveColumnSelectionSettingsAPI` → `api_v2_check_admin()` |
| `code-mbrisk/scripts/rbac_permission_coverage.php` | Treat `api_v2_check_admin(` as terminating |
| `RBAC_PERMISSION_COVERAGE.md` | Regenerated (0 unprotected mutating) |

## Diff summary

- **Primary:** `includes/api.php` — bulk RBAC gates at handler entry; riskformula and saved-selection deletes no longer rely on non-terminating `api_rbac_is_system_admin()` conditionals.
- **Reports clone:** `cloned_functions.php` — session-only login checks replaced with `api_guard_my_risk_views()` (requires `api_rbac_guards.php`, loaded via `includes/api.php` on API bootstrap).
- **v2 admin UI:** `api/v2/includes/api.php` — column settings save requires admin.
- **Scanner:** recognizes `api_v2_check_admin()` so v2 tag/upgrade routes classify as compliant.

## Verification

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_permission_coverage.php
# unprotected_mutating: 0

docker exec mbrisk-web php -l /var/www/simplerisk/includes/api.php
# No syntax errors
```

## Remaining (informational, not mutating)

47 read-only route handlers still have no terminating gate in static analysis (HTML form loaders, GET datatables). Parent page permissions should gate access; see `RBAC_PERMISSION_COVERAGE.md` § Read-only routes.

6 **fallback** mutating routes still use legacy `rbac_can_or_legacy_admin` / session admin alongside terminating gates (admin PHP pages, one VRM script) — separate migration track.
