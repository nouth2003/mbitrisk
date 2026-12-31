# RBAC Read Access Model

## Module permission ≠ capability permission

SimpleRisk uses two distinct RBAC layers:

| Layer | Example keys | Purpose |
|-------|----------------|---------|
| **Operational module** | `riskmanagement` | Access to Risk Management menu, workflows, submit/edit operations |
| **Object capability** | `risk.view`, `view_risk`, `view_all_risks` | Read a risk record (list/detail/evidence) under scope policy |

These must not be conflated. Granting `riskmanagement` is **not** required to read risk data when the user holds read capabilities (e.g. **AUDITOR**).

## Capability: `risk.view`

Policy expectation (AUDITOR):

- `risk.view` = **GLOBAL**
- `risk.edit` = **NONE**
- `risk.comment` = **ALLOW** (`comment_risk_management`)

Runtime checks:

- **List SQL:** `get_risk_scope_filter()` → `rbac_scope_user_may_view_all()` for whitelisted roles with `view_all_risks`
- **Detail page:** `rbac_require_risk_view($risk_id)` → `RBACMiddleware::authorize(..., 'risk.view', $resource)`
- **Module gate:** `check_riskmanagement` / `rbac_page_require_module('riskmanagement')` — **operational only**, not for read-only detail

## Permission resolution (capability layer)

`rbac_core_can_risk_view()` accepts any of:

- `risk.view`
- `view_risk`
- `viewrisks` (legacy catalog)
- `view_all_risks` (with role whitelist via `rbac_scope_user_may_view_all()`)

It does **not** require `riskmanagement`.

## Operational module: `riskmanagement`

Keep for:

- Risk Management dashboard and workflow pages
- Submit / plan mitigations / perform reviews (when combined with other keys)

Do **not** use for:

- Opening `/management/view.php` in read-only mode
- Auditor review of risk evidence/history

## Page guards

`includes/rbac_page_guards.php`:

```php
rbac_require_risk_view($risk_id, $json = false, $redirect = '../reports/index.php');
```

Use on read-only risk detail instead of `check_riskmanagement`.

## API read guards

`api_guard_risk_view($risk_id)` in `includes/api_rbac_guards.php` gates read-only risk APIs (e.g. `POST /api/risk/simulate_v2`, `GET /api/optimizer/impact`, treatment capabilities). The module pre-check uses `rbac_core_can_risk_view()` — **not** legacy `viewrisks` / `riskmanagement`.

## AUDITOR template note

Canonical AUDITOR permissions include read keys and `comment_risk_management` (migration `116_auditor_comment_permission.sql`). AUDITOR must **not** receive `riskmanagement` or `modify_risks`.

## VRM module access (vendor risk management)

The VRM menu (`vendor risk management`) and its pages (`vrm/vendors.php`, `vrm/approval_workflow.php`, …)
are gated by `vrm_user_can_access_vrm_module()` (`vrm/includes/vrm_ui_access.php`).

- Access is granted by: `tprm_access`, role **RISK_TEAM**, `system_admin` / `vrm.template.admin`,
  global-admin assignment, a `vrm.*` permission, **or** a VRM-capable role scope
  (`RISK_COORDINATOR` / `COORDINATOR`, `TEAM_LEAD`, `CENTER_DIRECTOR`, `GLOBAL_ADMIN` on TEAM/CENTER/GLOBAL).
- A bare RBAC scope (e.g. an **AUDITOR** with GLOBAL or broad TEAM read scopes) does **not** unlock VRM.
- Creating an assessment additionally requires `rbac_can_create_vrm_assessment()` — module access alone is
  **not** sufficient (removed fallback; requires an explicit create capability/role).

Team data visibility ("My Risks by Team", `reports/my_risks_open_by_team.php`) includes the user's
`user_to_team` membership teams in addition to RBAC role-scoped teams (`includes/reporting.php` → `make_full_risks_sql`).
