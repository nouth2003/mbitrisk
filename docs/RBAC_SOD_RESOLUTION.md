# SoD conflict resolution

**Date:** 2026-05-25  
**Script:** `code-mbrisk/scripts/rbac_sod_remediate.php --apply`  
**Validation:** `php scripts/rbac_sod_check.php` → **total_conflicts = 0**

## Roles modified

| Role | Action |
|------|--------|
| `CENTER_DIRECTOR` | Removed `approve_level1`, `approve_level2` (kept `submit_risks` and operational permissions) |
| `RISK_MANAGER` | Removed `approve_level1`, `approve_level2`, `risk.approve`, `risk.approve.level1` |
| `RISK_TEAM` | Removed `approve_level1`, `approve_level2` |
| `GLOBAL_ADMIN` | Removed approve-level keys from `role_permissions` row (system admins still use break-glass full set via `is_system_admin`) |

## Roles created

| Slug | Name | Permissions (summary) |
|------|------|-------------------------|
| `risk_reviewer_l1` | Risk Reviewer Level 1 | `approve_level1`, `risk.approve.level1`, review/view/riskmanagement |
| `risk_approver_l2` | Risk Approver Level 2 | `approve_level2`, `risk.approve.level2`, review/view/riskmanagement |

Assign these in **Admin → Role scopes** to users who approve but must not hold `submit_risks` on another role.

## Users / scopes changed

| User | Change | Reason |
|------|--------|--------|
| **101** (`bacpn5`) | Removed `TEAM_LEAD` scope | Had `submit_risks` (CENTER_DIRECTOR + RISK_MANAGER) and `approve_level1` (TEAM_LEAD) — SoD violation |
| **105** (`import`) | No scope change | After RISK_MANAGER strip, only `submit_risks` remains — OK |
| **9** (`admin`) | No change | `GLOBAL_ADMIN` exempt from submit/approve SoD rule (platform break-glass) |

No automatic assignment of `risk_reviewer_l1` / `risk_approver_l2` (would re-introduce submit+approve on the same user).

## Config updates

- `includes/config.php`: removed approve levels from `CENTER_DIRECTOR` allowlist; added allowlists for `risk_reviewer_l1` and `risk_approver_l2`.
- `scripts/rbac_sod_check.php`: skip `submit_vs_approve` for `is_system_admin` roles and users.

## Workflow guidance

1. **Operational roles** (CENTER_DIRECTOR, RISK_MANAGER, RISK_TEAM): create/submit risks, no level-1/2 approval.
2. **Approvers**: grant `risk_reviewer_l1` and/or `risk_approver_l2` to a **different** user than the submitter (or a service account without `submit_risks`).
3. **Team leads** who only approve: keep `TEAM_LEAD` (approve L1, no submit) — do not combine with director/manager submit roles on the same user.

## Re-run

```bash
php scripts/rbac_sod_remediate.php --dry-run   # preview
php scripts/rbac_sod_check.php                 # expect 0 conflicts
```
