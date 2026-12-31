# RBAC Production Readiness

**Generated:** 2026-05-25T11:36:58+07:00

**Status:** PRODUCTION_READY

## Step 1–2 — Service accounts & naming

| user_id | Old | New username | Lockout | Display name |
|--------:|-----|--------------|---------|--------------|
| 102 | `demo1` | `svc.risk_reviewer_l1` | 1 | Svc L1 Risk Reviewer (no login) |
| 105 | `import` | `svc.risk_approver_l2` | 1 | Svc L2 Risk Approver (no login) |

Roles: `risk_reviewer_l1`, `risk_approver_l2` — present

## Step 3 — Audit logging

- `RBAC_AUDIT_LOG`: true
- Log format: `[RBAC_ACCESS] result=ALLOW|DENY uid= permission= resource_id= context= elevated=`

## Step 4 — Deny tests

| user_id | permission | expected | got |
|--------:|------------|----------|-----|
| 105 | `system_admin` | deny | deny |
| 101 | `approve_level2` | deny | deny |

## Step 5 — Drift

- Critical catalog keys missing: **0**
- Unmapped mutating APIs: **0**
- Code-only permission refs (aliases): 36 — expected

## Step 6 — Backup

Latest export: `code-mbrisk/rbac_backup/rbac_export_2026-05-25_113605/`

