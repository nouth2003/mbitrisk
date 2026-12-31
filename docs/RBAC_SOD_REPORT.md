# RBAC Segregation of Duties Report

**Generated:** 2026-05-25T11:19:03+07:00

## Summary

| Metric | Count |
|--------|------:|
| rules | 3 |
| role conflicts | 0 |
| user conflicts | 0 |
| total conflicts | 0 |

## SoD rules

- **Risk submit vs approval** (`submit_vs_approve`): must not combine `submit_risks` + `approve_level1` + `approve_level2`
- **User management vs audit trail** (`users_vs_audit`): must not combine `manage_users` + `compliance`
- **VRM vendor catalog edit vs audit** (`vrm_edit_vs_audit`): must not combine `vrm.vendor.catalog_edit` + `vrm.vendor.audit`

## Role conflicts

_None._

## User conflicts (effective permissions)

_None._

## Remediation

- Remove one permission from each conflicting pair on the role, or split duties across roles.
- Re-run `php scripts/rbac_sod_check.php` after role editor changes.
