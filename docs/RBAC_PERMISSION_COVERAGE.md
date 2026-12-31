# RBAC Permission Coverage

**Generated:** 2026-05-25T04:10:55+00:00  
**Scanner:** `code-mbrisk/scripts/rbac_permission_coverage.php`

## Summary

| Metric | Count |
|--------|------:|
| Total endpoints | 457 |
| Compliant | 457 |
| Fallback | 0 |
| Unprotected mutating | 0 |
| Unprotected all | 0 |
| Weak | 0 |
| Info readonly | 0 |

**Legend:** *Compliant* = terminating gate (`api_rbac_require`, `api_guard_*`, `api_v2_check_permission`, …). *Fallback* = uses `rbac_can_or_legacy_admin` / `is_admin` / session admin. *Unprotected* = mutating handler with no terminating gate detected.

## Unprotected APIs (mutating)

POST/PUT/DELETE (or equivalent) handlers with **no terminating** RBAC gate detected.

_None detected._

### Weak protection (non-terminating gate on mutating routes)

Uses `api_rbac_can()` / `check_permission()` only — should migrate to `api_rbac_require()` or `api_guard_*`.

_Listed above if any; otherwise none._

### Read-only routes without RBAC gate (informational)

_None._

## APIs using fallback

Terminating gate present but **also** legacy fallback (`rbac_can_or_legacy_admin`, `is_admin`, …), or fallback without terminating gate.

_None detected._

## Fully compliant APIs

Sample (first 40). Run `php scripts/rbac_permission_coverage.php --json` for full list.

| Endpoint | Method | Handler | Mutating | Gates | Fallback | Suggested permission |
|----------|--------|---------|----------|-------|----------|----------------------|
| `ADMIN POST admin/active_assessments.php` | POST | `active_assessments.php` | yes | require_admin, require_admin.php | — | `vrm.assessment.* (by action)` |
| `ADMIN POST admin/add_remove_values.php` | POST | `add_remove_values.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/advanced_search.php` | POST | `advanced_search.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/api.php` | POST | `api.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/artificial_intelligence.php` | POST | `artificial_intelligence.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/assessments.php` | POST | `assessments.php` | yes | require_admin, require_admin.php | — | `vrm.assessment.* (by action)` |
| `ADMIN POST admin/assetvaluation.php` | POST | `assetvaluation.php` | yes | require_admin, require_admin.php | — | `asset` |
| `ADMIN POST admin/audit_trail.php` | POST | `audit_trail.php` | yes | rbac_can, add_session_check, require_admin, require_admin.php | — | `compliance` |
| `ADMIN POST admin/authentication.php` | POST | `authentication.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/business_role_management.php` | POST | `business_role_management.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/complianceforge.php` | POST | `complianceforge.php` | yes | require_admin, require_admin.php | — | `compliance` |
| `ADMIN POST admin/configure_risk_formula.php` | POST | `configure_risk_formula.php` | yes | require_admin, require_admin.php | — | `riskmanagement + scope (viewrisks/updaterisks)` |
| `ADMIN POST admin/custom_names.php` | POST | `custom_names.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/customization.php` | POST | `customization.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/delete_risks.php` | POST | `delete_risks.php` | yes | require_admin, require_admin.php | — | `riskmanagement + scope (viewrisks/updaterisks)` |
| `ADMIN POST admin/encryption.php` | POST | `encryption.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/importexport.php` | POST | `importexport.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/incidentmanagement.php` | POST | `incidentmanagement.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/index.php` | POST | `index.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/jira.php` | POST | `jira.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/notification.php` | POST | `notification.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/organizational_hierarchy.php` | POST | `organizational_hierarchy.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/register.php` | POST | `register.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/review_settings.php` | POST | `review_settings.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/separation.php` | POST | `separation.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/ucf.php` | POST | `ucf.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/upgrade.php` | POST | `upgrade.php` | yes | upgrade_session_is_system_admin, upgrade_user_is_system_admin, rbac_can | — | `system_admin (review manually)` |
| `ADMIN POST admin/user_management.php` | POST | `user_management.php` | yes | rbac_can, require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/view_user_details.php` | POST | `view_user_details.php` | yes | rbac_can, require_admin, require_admin.php | — | `system_admin (review manually)` |
| `ADMIN POST admin/vulnmgmt.php` | POST | `vulnmgmt.php` | yes | require_admin, require_admin.php | — | `system_admin (review manually)` |
| `SCRIPT /api/anomaly.php` | SCRIPT | `anomaly.php` | no | api_secure_full, api_secure_init | — | `system_admin (review manually)` |
| `SCRIPT /api/audit_logs.php` | SCRIPT | `audit_logs.php` | no | api_secure_full, api_secure_init | — | `compliance` |
| `SCRIPT /api/delete_center.php` | POST | `delete_center.php` | yes | _require_admin_api | — | `system_admin` |
| `SCRIPT /api/get_assignable_roles.php` | SCRIPT | `get_assignable_roles.php` | no | _require_admin_api | — | `system_admin (review manually)` |
| `SCRIPT /api/get_assignment.php` | SCRIPT | `get_assignment.php` | no | _require_admin_api | — | `admin.users` |
| `SCRIPT /api/get_center.php` | SCRIPT | `get_center.php` | no | _require_admin_api | — | `system_admin` |
| `SCRIPT /api/get_organization_tree.php` | SCRIPT | `get_organization_tree.php` | no | _require_admin_api | — | `system_admin (review manually)` |
| `SCRIPT /api/get_organization_tree_debug.php` | SCRIPT | `get_organization_tree_debug.php` | no | api_guard_* | — | `system_admin (review manually)` |
| `SCRIPT /api/get_sod_remediation_stats.php` | SCRIPT | `get_sod_remediation_stats.php` | no | rbac_api_require_*, rbac_api_require_manage, api_secure_full, api_secure_init | — | `admin.permissions` |
| `SCRIPT /api/get_sod_violations.php` | SCRIPT | `get_sod_violations.php` | no | rbac_api_require_*, rbac_api_require_manage, api_secure_full, api_secure_init | — | `admin.permissions` |

_… and 417 more compliant endpoints._

## Notes

- Routed handlers resolved via `function` index across `includes/`, `api/v2/includes/`, etc.
- `api_rbac_can()` alone on **POST/DELETE** routes is classified as **weak** (non-terminating).
- `whoami` and read-only GET routes may appear as *info* if only session-authenticated.
- Re-run after changes: `php scripts/rbac_permission_coverage.php --md > ../RBAC_PERMISSION_COVERAGE.md`
