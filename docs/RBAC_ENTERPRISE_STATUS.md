# RBAC Enterprise Status (final hardening)

**Date:** 2026-05-25

## Summary

| Control | Status |
|---------|--------|
| Unified RBAC (`permissions` → `role_permissions` → `roles` → `role_scopes` → `rbac_can`) | **Active** |
| Mutating API coverage | **457/457 compliant**, `unprotected_mutating = 0`, `weak = 0` |
| Legacy fallback (`rbac_can_or_legacy_admin`, `$_SESSION['admin']` on upgrade) | **0** |
| Read-only API gaps | **0** (47 endpoints secured) |
| `RBAC_STRICT_MODE` / `RBAC_UNIFIED_STRICT` | **true** (deny-by-default, no legacy fallbacks) |
| SoD detection + role-save block | **Script + `save_role_responsibilities()` guard** |
| Permission drift report | **`RBAC_PERMISSION_DRIFT.md`** |
| CI enforcement | **`.github/workflows/rbac-audit.yml`** |

## Phase results

### Phase 1 — `admin/upgrade.php`

- Replaced `$_SESSION['admin']` with `upgrade_session_is_system_admin()` → `rbac_can($uid, 'system_admin')`.
- API key path binds session to first enabled system_admin and validates RBAC.
- Coverage: **fallback = 0**.

### Phase 2 — Read-only RBAC (47 endpoints)

Terminating gates added on handlers in `includes/api.php`, `api/v2/includes/api.php`, `api/v2/includes/simplerisk.php`, `api/get_organization_tree_debug.php`:

| Domain | Guard pattern | Handlers (sample) |
|--------|---------------|-------------------|
| Risk / reporting | `api_guard_my_risk_views()`, `api_guard_risk_view($id)` | `dynamicrisk`, report datatables, risk HTML forms |
| Admin | `api_guard_system_admin()`, `api_rbac_require('compliance')` | `show_admin`, `getCenterAPI`, `show_audit_log` |
| Projects | `api_rbac_require('manage_projects')` | `detail_project_api` |
| Governance | `api_rbac_require('governance')` | `get_mitigation_control_info` |
| Assets | `api_rbac_require('asset')` | `get_asset_group_options_noauth` (non-questionnaire path) |
| Session / PII | `api_rbac_require('access')` | `whoami` |
| v2 debug | `api_v2_check_admin()` | `api_v2_admin_write_debug_log` |

### Phase 3 — Strict mode

- `RBAC_STRICT_MODE` defined in `includes/rbac_unified.php` (env: `RBAC_STRICT_MODE` or `RBAC_UNIFIED_STRICT`).
- `RBAC_UNIFIED_STRICT` aliases to `RBAC_STRICT_MODE`.
- `rbac_access_test.php`: **passed** (admin, normal user, no orphan scopes).

### Phase 4 — SoD

- **`scripts/rbac_sod_check.php`** — rules: submit vs approve, manage_users vs compliance, VRM edit vs audit.
- **`RBAC_SOD_REPORT.md`** — current DB has **7** conflicts (mostly submit + approve on operational roles). Remediate in role editor.
- **Role save:** `save_role_responsibilities()` rejects new permission sets that violate SoD (non-admin roles).

### Phase 5 — Drift

- **`scripts/rbac_permission_drift.php`** → **`RBAC_PERMISSION_DRIFT.md`** (unused DB keys, code-only keys, dead role assignments, unmapped APIs).

### Phase 6 — CI

- **`.github/workflows/rbac-audit.yml`**: coverage (fail if mutating/weak > 0), access test, full audit, SoD, drift; uploads the three markdown artifacts.

### Phase 7 — Validation (Docker)

```
unprotected_mutating = 0
weak = 0
fallback = 0
unprotected_all = 0
rbac_access_test: All scenarios passed
SoD conflicts = 7 (documented; remediate roles)
```

## Files modified (this effort)

- `code-mbrisk/admin/upgrade.php`
- `code-mbrisk/includes/api.php` (read-only + form guards)
- `code-mbrisk/api/v2/includes/api.php`, `simplerisk.php`
- `code-mbrisk/api/get_organization_tree_debug.php`
- `code-mbrisk/includes/rbac_unified.php`
- `code-mbrisk/includes/functions.php` (SoD on role save)
- `code-mbrisk/scripts/rbac_permission_coverage.php` (commented routes, upgrade terminators)
- `code-mbrisk/scripts/rbac_sod_check.php` (new)
- `code-mbrisk/scripts/rbac_permission_drift.php` (new)
- `.github/workflows/rbac-audit.yml` (new)

## Reports

- [RBAC_PERMISSION_COVERAGE.md](RBAC_PERMISSION_COVERAGE.md)
- [RBAC_SOD_REPORT.md](RBAC_SOD_REPORT.md)
- [RBAC_PERMISSION_DRIFT.md](RBAC_PERMISSION_DRIFT.md)

## Post-SoD final hardening (2026-05-25)

- Script: `scripts/rbac_final_hardening.php` — approval coverage, user profiles, workflow simulation, break-glass, audit probe.
- Script: `scripts/rbac_ensure_workflow_actors.php` — dedicated approvers without submit:
  - **102** (`demo1`) → `risk_reviewer_l1` only (removed `RISK_OWNER`)
  - **105** (`import`) → `risk_approver_l2` only (removed `USER`, `RISK_MANAGER`)
  - **101** (`bacpn5`) → submit only (operational)
- Audit: `rbac_access_audit_log()` + `[RBAC_ACCESS]` lines (`RBAC_AUDIT_LOG=true` logs ALLOW).
- Report: [RBAC_FINAL_READINESS.md](RBAC_FINAL_READINESS.md)

## Remaining audit actions

1. **Drift:** Review permissions in DB but unused in code; add catalog rows for code-only keys if intentional.
2. **CI:** Ensure GitHub workflow has DB schema/seed for `rbac_access_test` on empty MariaDB service (may need init SQL in workflow).
3. **Production:** Confirm `demo1` / `import` workflow-only accounts match business owners (or create dedicated service accounts).
