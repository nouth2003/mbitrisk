# RBAC organizational rebuild (migration 100)

## Run order

```bash
# 1) Full rebuild (keeps admin, restores permission catalog)
docker exec -i mbrisk-db mariadb -u mbriskuser -pPASS mbriskdata \
  < migrations/unified_rbac/100_rbac_org_rebuild.sql

# 2) Optional: snapshot existing SoD conflicts before GRADUAL enforcement
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_sod_baseline.php

# 3) Validate
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_org_rebuild_validate.php
```

Set `RBAC_SOD_MODE=GRADUAL` in environment (default in config is often SOFT).

## Role catalog (`roles.slug`)

| Spec name | DB slug | Business role (`user_business_roles`) |
|-----------|---------|--------------------------------------|
| ROLE_ADMIN | `GLOBAL_ADMIN` | value `1` (ROLE_ADMIN) |
| ROLE_RISK_MANAGER | `RISK_MANAGER` | RISK_TEAM (`21`) |
| ROLE_RISK_OWNER | `RISK_OWNER` | RISK_OWNER (`20`) |
| ROLE_AUDITOR | `AUDITOR` | AUDITOR (`22`) |
| ROLE_USER | `USER` | STANDARD_USER (`25`, default) |
| ROLE_TEAM_LEAD | `TEAM_LEAD` | RISK_TEAM (`21`) |
| ROLE_CENTER_DIRECTOR | `CENTER_DIRECTOR` | MANAGEMENT (`23`) |
| ROLE_ASSET_OWNER | `ASSET_OWNER` | ASSET_OWNER (`24`) |
| (composite) | `RISK_TEAM` | RISK_TEAM (`21`) |

Reference table: `rbac_business_role_map`.

## Permission mapping (logical → `permissions.key`)

Permissions are **not** recreated; migration maps existing catalog keys:

- **risk_create** → `risk.create`, `submit_risks`
- **risk_approve_level1** → `approve_level1`, `risk.approve.level1`, `risk.approve`
- **risk_approve_level2** → `approve_level2`, `risk.approve.level2`
- **risk_view_all** → `view_all_risks`
- **asset_view / asset_update** → `asset.view`, `asset.update`
- **report_view** → `reporting.view`, `risk_reporting`
- **audit_logs_view** → `governance.audit`

`GLOBAL_ADMIN` receives all rows in `role_permissions`.

## SoD (role-level)

Stored in `rbac_sod_rules` with `severity`:

| Severity | Pairs | GRADUAL behavior |
|----------|-------|------------------|
| HIGH | AUDITOR↔RISK_OWNER, AUDITOR↔RISK_MANAGER, AUDITOR↔TEAM_LEAD | Block **new** assignments |
| MEDIUM | RISK_OWNER↔RISK_MANAGER, ASSET_OWNER↔AUDITOR | Warn / allow unless `RBAC_SOD_MODE=HARD` |
| (inactive) | TEAM_LEAD↔CENTER_DIRECTOR | Optional policy (`is_active=0`) |

Baseline grandfathering: run `scripts/rbac_sod_baseline.php` after users are assigned.

## Two-level approval workflow

Implemented in `includes/permissions.php`:

| Level | Roles | Scope |
|-------|-------|-------|
| 1 | `TEAM_LEAD`, `RISK_MANAGER`, `RISK_TEAM` | `role_scopes.scope_type=TEAM`, risk `team_id` match |
| 2 | `CENTER_DIRECTOR` | `scope_type=CENTER`, risk `center_id` match |

**Self-approval blocked:** `rbac_risk_user_is_submitter()` — approver cannot equal `risks.submitted_by`.

Used by `rbac_can_approve_cycle()` in `review_cycles.php`.

## Assigning users after rebuild

1. Create user in **User Management**.
2. Set business role dropdown → one of `BR_*` / `STANDARD_USER`.
3. Assign **role_scopes** (Admin / unified UI): e.g. RISK_TEAM user may need:
   - `RISK_MANAGER` @ TEAM, and/or
   - `TEAM_LEAD` @ TEAM  
   SoD gate (`rbac_sod_gate_save_scope`) runs on scope save; GRADUAL allows baseline pairs only.

Admin user: auto `GLOBAL_ADMIN` + `GLOBAL` scope.

## Test scenarios (manual)

1. **USER** submits risk → `submitted_by` = user id.
2. **TEAM_LEAD** same team → L1 approve OK; same user as submitter → denied.
3. **CENTER_DIRECTOR** same center → L2 approve OK.
4. **AUDITOR** → read-only keys only; no `modify_risks` / approve keys on template.
5. **ASSET_OWNER** → asset + treatment keys; assign AUDITOR + ASSET_OWNER on same user → SoD MEDIUM/HIGH per mode.

## Files touched

- `migrations/unified_rbac/100_rbac_org_rebuild.sql`
- `includes/rbac_sod.php` — severity-aware GRADUAL
- `includes/permissions.php` — L1/L2 + self-approval
- `includes/config.php` — `RBAC_ROLE_PERMISSION_POLICY` extended
- `scripts/rbac_org_rebuild_validate.php`
