# RISK_SUPERVISOR Role (SoD / ISO 27001)

## Purpose

**Risk Supervisor** provides read-only oversight across risks, dashboards, and review cycles — without execution or approval authority.

| Capability | RISK_SUPERVISOR | RISK_MANAGER (after 009) |
|------------|-----------------|---------------------------|
| View risks / reports | Yes (GLOBAL/CENTER) | Yes (operational scope) |
| Create / edit / delete risks | No | Yes |
| Approve L1/L2 / review cycles | No | No (stripped in 009) |
| Review cycle admin (create/delete) | No | No |
| `system_admin` | No | No |

## Permission template (role_permissions)

**ALLOW:** `risk.view`, `risk.list`, `risk.dashboard`, `view_all_risks`, `review_cycle.view`, `review_cycle.monitor`, `reporting.view`, `risk_reporting`, `riskmanagement`, `governance.view`, `compliance`, `vrm.assessment.view`

**DENY (not granted):** `risk.create|update|delete`, `modify_risks`, `submit_risks`, `approve_level*`, `review_cycle_approve`, `review_cycle_create|delete`, `system_admin`

Legacy aliases in `rbac_unified.php` map dotted keys → catalog keys.

## Scope

- `GLOBAL` — org-wide oversight
- `CENTER` — center-scoped oversight

Assign via **User Scope Management** → role **Risk Supervisor**.

## Code helpers

| Function | Location |
|----------|----------|
| `rbac_user_is_risk_supervisor($user_id)` | `includes/rbac_scope.php` |
| `is_risk_supervisor_role($user_id)` | `includes/functions.php` |
| `rbac_user_is_risk_read_only_observer($user_id)` | supervisor + viewer + auditor |
| `rbac_user_can_access_reporting_dashboard($user_id)` | reporting / overview gates |
| `rbac_user_can_monitor_review_cycles($user_id)` | review cycle list (no admin CRUD) |

## Migration

```bash
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata \
  < migrations/unified_rbac/009_risk_supervisor_role_sod.sql
```

## Future (optional)

Split **RISK_MANAGER** into:

- **RISK_ANALYST** — assess, plan mitigations, review
- **RISK_OPERATOR** — submit/modify within team scope

Keeps supervisor and approver roles separate from day-to-day execution.
