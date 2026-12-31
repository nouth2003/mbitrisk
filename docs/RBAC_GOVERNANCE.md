# RBAC Enterprise Governance

**Status:** AUDIT_READY  
**Last updated:** 2026-05-25  
**Platform:** mbrisk (SimpleRisk unified RBAC)

This document defines how RBAC is operated, audited, and changed in production.

---

## 1. Permission model freeze (Step 1)

### Policy

| Rule | Requirement |
|------|-------------|
| **Catalog** | The `permissions` table is **frozen** — no ad-hoc SQL INSERT/UPDATE/DELETE |
| **Role bindings** | Changes to `role_permissions` and `role_scopes` via **Admin UI** (Roles, User assignments) |
| **Emergency / bulk** | Only approved **migration scripts** with `--governance-migration` or `RBAC_GOVERNANCE_MIGRATION=1` |
| **CLI scripts** | When `RBAC_MODEL_FROZEN=true`, mutating scripts exit unless migration context is set |

### Environment

```env
RBAC_MODEL_FROZEN=true
RBAC_UNIFIED_ENABLED=true
RBAC_UNIFIED_STRICT=true
RBAC_COMPAT_MODE=false
```

### Approved migration scripts

- `scripts/rbac_sod_remediate.php --apply --governance-migration`
- `scripts/rbac_migrate_human_approvers.php --apply --governance-migration`
- `scripts/rbac_ensure_workflow_actors.php --apply --governance-migration`
- New migrations must document change ticket and be peer-reviewed

---

## 2. Audit retention (Step 2)

### Log streams

| Stream | Storage | Content |
|--------|---------|---------|
| `[RBAC_ACCESS]` | Container / PHP `error_log` | ALLOW/DENY, `elevated=1` for system_admin |
| `[RBAC_DENIED]` | Same | API denials |
| `permission_log` | MariaDB | `can_approve_level_*`, risk checks, JSON `details` |
| `rbac_menu_access_log` | MariaDB | Menu visibility denials (if enabled) |

### Retention

- **Minimum retention:** 90 days (`RBAC_AUDIT_RETENTION_DAYS=90`)
- **Modification:** Audit tables are **append-only** (DB triggers block UPDATE/DELETE except purge job)
- **Purge:** Scheduled job only:

```bash
docker exec -w /var/www/simplerisk mbrisk-web php scripts/rbac_audit_retention.php --apply
```

### One-time install (triggers)

```bash
docker exec -w /var/www/simplerisk mbrisk-web php scripts/rbac_governance_install.php --apply
```

---

## 3. RBAC model reference (Step 3)

### Architecture

```
permissions (catalog, frozen)
    ↑
role_permissions
    ↑
roles (slug, is_system_admin)
    ↑
role_scopes (user_id, scope_type, center_id, team_id)
    ↑
rbac_can() / rbac_authorize()
```

### Role definitions (production)

| Slug | Purpose | Notes |
|------|---------|-------|
| `GLOBAL_ADMIN` | Break-glass | `system_admin`, SoD exempt |
| `CENTER_DIRECTOR` | Center operations | **Submit** risks; no L1/L2 approve on same user |
| `RISK_MANAGER` | Risk operations | Submit, modify; no approval levels on submitter |
| `risk_reviewer_l1` | **L1 approval only** | `approve_level1` — dedicated human approver |
| `risk_approver_l2` | **L2 approval only** | `approve_level2` — dedicated human approver |
| `USER` | Default | Minimal; not used for workflow approvers |

### Workflow A → B → C

| Step | Actor (prod) | user_id | Permission |
|------|----------------|--------:|------------|
| **A — Submit** | phạm ngọc bắc (`bacpn5`) | 101 | `submit_risks` |
| **B — Approve L1** | Nguyễn Thị Hương (`nguyen.thi.huong`) | 106 | `approve_level1` |
| **C — Approve L2** | Trần Văn Đức (`tran.van.duc`) | 107 | `approve_level2` |

**Controls:**

- Submitter **cannot** self-approve (L1/L2 denied on own submission)
- L1/L2 users **must not** have `submit_risks`
- Retired service accounts `svc.risk_reviewer_l1` / `svc.risk_approver_l2` — disabled, no `role_scopes`

### SoD rules

Enforced in `scripts/rbac_sod_check.php` and role save (`save_role_responsibilities`):

| Rule key | Conflict |
|----------|----------|
| `submit_vs_approve` | `submit_risks` + (`approve_level1` or `approve_level2`) on same non-admin user/role |
| `users_vs_audit` | `manage_users` + `compliance` |
| `vrm_edit_vs_audit` | `vrm.vendor.catalog_edit` + `vrm.vendor.audit` |

`GLOBAL_ADMIN` / `system_admin` users are **exempt** from submit_vs_approve (break-glass only).

### Permission catalog

- **120** keys in `permissions` table (export: `rbac_backup/rbac_export_*/permissions.json`)
- Critical workflow keys: `submit_risks`, `approve_level1`, `approve_level2`, `system_admin`, `riskmanagement`
- Synthetic key `access` is resolved in `rbac_unified.php` (not a catalog row)

Regenerate drift report:

```bash
docker exec -w /var/www/simplerisk mbrisk-web php scripts/rbac_permission_drift.php --md
```

---

## 4. Quarterly access review (Step 4)

**Frequency:** Every calendar quarter (Jan, Apr, Jul, Oct)

**Owner:** Security / Risk owner + IT admin

### Checklist

1. Run `php scripts/rbac_quarterly_access_review.php --md > RBAC_ACCESS_REVIEW.md`
2. **Inactive users** (no login ≥ 90 days) → disable account, remove `role_scopes`
3. **Orphan users** (no `role_scopes`) → assign role or disable
4. **Approvers** → confirm human accounts (not `svc.*`), no `submit_risks` on L1/L2
5. **SoD** → `php scripts/rbac_sod_check.php` must exit 0
6. **Break-glass** → document who holds `GLOBAL_ADMIN`; limit to ≤ 2 active admins
7. Sign-off stored with `RBAC_ACCESS_REVIEW.md` in change management system

---

## 5. Backup policy (Step 5)

### Weekly export

```bash
./code-mbrisk/scripts/cron/rbac_weekly_export.sh
```

Exports to `code-mbrisk/rbac_backup/rbac_export_<timestamp>/`:

- `permissions`, `roles`, `role_permissions`, `role_scopes`
- `manifest.json` + SQL inserts

### Offsite storage

1. Copy `code-mbrisk/rbac_backup/` to encrypted object storage (S3, Azure Blob, etc.)
2. Retain ≥ **52 weekly** copies (1 year)
3. Test restore quarterly on non-prod DB

### Suggested cron (host)

```cron
# Sunday 02:00 — RBAC export
0 2 * * 0 /path/to/mbrisk/code-mbrisk/scripts/cron/rbac_weekly_export.sh >> /var/log/mbrisk-rbac-backup.log 2>&1

# Daily 03:00 — audit retention purge (rows older than 90 days)
0 3 * * * docker exec -w /var/www/simplerisk mbrisk-web php scripts/rbac_audit_retention.php --apply >> /var/log/mbrisk-rbac-audit.log 2>&1
```

---

## 6. Operational validation

Run before releases and monthly:

```bash
docker exec -w /var/www/simplerisk mbrisk-web php scripts/rbac_governance_checklist.php
docker exec -w /var/www/simplerisk mbrisk-web php scripts/rbac_production_readiness.php
docker exec -w /var/www/simplerisk mbrisk-web php scripts/rbac_final_hardening.php
```

Expected: **AUDIT_READY** / **PRODUCTION_READY** / **READY**

---

## Related artifacts

| File | Purpose |
|------|---------|
| `RBAC_GOVERNANCE_CHECKLIST.md` | Generated pass/fail checklist |
| `RBAC_PRODUCTION_READINESS.md` | Production gate |
| `RBAC_HUMAN_APPROVERS.md` | Human approver migration |
| `RBAC_SOD_REPORT.md` | SoD scan output |
| `RBAC_PERMISSION_DRIFT.md` | Catalog vs code drift |
| `.github/workflows/rbac-audit.yml` | CI RBAC gates on PR |
