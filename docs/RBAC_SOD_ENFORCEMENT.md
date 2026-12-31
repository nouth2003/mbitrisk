# RBAC Segregation of Duties (SoD)

## Policy matrix (disallowed pairs)

| Role A | Role B | Rationale |
|--------|--------|-----------|
| RISK_COORDINATOR | TEAM_LEAD | Submit vs approve L1 |
| RISK_COORDINATOR | CENTER_DIRECTOR | Operational vs L2 approve |
| RISK_MANAGER | RISK_SUPERVISOR | Execute vs read-only oversight |
| RISK_MANAGER | TEAM_LEAD | Manager vs team approver |
| RISK_SUPERVISOR | TEAM_LEAD | Oversight vs approval (optional via env) |

**Exempt from conflicts:** `AUDITOR`, `RISK_MGMT_VIEWER`, `ASSET_OWNER`  
**Bypass (log only):** users with `GLOBAL_ADMIN` / `SYSTEM_ADMIN` / `ADMIN`

## Environment

```env
# OFF | SOFT | HARD | GRADUAL (default: SOFT)
RBAC_SOD_MODE=SOFT

# Legacy (maps to HARD when true, SOFT when false/unset)
# RBAC_SOD_ENFORCE=true

RBAC_SOD_SUPERVISOR_TEAM_LEAD=true   # include supervisor/team lead pair
```

| Mode | Behavior |
|------|----------|
| `OFF` | No SoD checks |
| `SOFT` | Allow assignment; log + warn (default) |
| `GRADUAL` | Allow only if **every** post-assignment conflict pair is in `rbac_sod_baseline`; **block** if any pair is new |
| `HARD` | Block any introduced conflict |

## Safe rollout plan

### Phase 1 — Monitor (SOFT)

```env
RBAC_SOD_MODE=SOFT
```

- Review `admin/sod_violations_report.php` and `scripts/rbac_sod_audit.php`
- Watch `rbac_sod_violations_log` for assignment attempts

### Phase 2 — Baseline snapshot

```bash
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata \
  < migrations/unified_rbac/011_rbac_sod_baseline.sql

docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_sod_baseline.php
# Optional: --dry-run to preview, --truncate to replace baseline
```

Stores each current user conflict in `rbac_sod_baseline` (`user_id`, `role_1`, `role_2`, `snapshot_time`).

### Phase 3 — Gradual enforcement

```env
RBAC_SOD_MODE=GRADUAL
```

- Each conflict pair after assignment is checked against **baseline**
- Pairs in baseline: allowed (LOW severity)
- Any pair **not** in baseline: **blocked** (HIGH severity)
- Users with baseline conflicts **cannot** add further conflicting roles (e.g. baseline A+B, then add C creating B+C → blocked)

### Phase 4 — Remediate

- Resolve baseline / new violations via role changes (manual; no auto-delete)
- Re-run audit until only acceptable grandfathered rows remain

### Phase 5 — Full hard enforcement

```env
RBAC_SOD_MODE=HARD
```

Blocks any assignment that would introduce a SoD conflict.

## Migrations

```bash
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata \
  < migrations/unified_rbac/010_rbac_sod_enforcement.sql

docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata \
  < migrations/unified_rbac/011_rbac_sod_baseline.sql
```

Tables: `rbac_sod_rules`, `rbac_sod_violations_log`, `rbac_sod_baseline`, `rbac_sod_remediation`

## Remediation workflow

HIGH (non-baseline) violations auto-create rows in `rbac_sod_remediation` with status `OPEN`.

Statuses: `OPEN`, `ACCEPTED_RISK`, `IN_PROGRESS`, `RESOLVED` (manual only — never auto-resolved).

```bash
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata \
  < migrations/unified_rbac/012_rbac_sod_remediation.sql
```

- `POST /api/update_sod_remediation.php` — update status, owner, due date, note
- `GET /api/get_sod_remediation_stats.php` — dashboard counts + `escalations` notification hook payload
- `admin/sod_violations_report.php` — remediation UI + widget

### SLA & escalation

```env
RBAC_SOD_SLA_DAYS_HIGH=7
RBAC_SOD_SLA_DAYS_LOW=30
```

- New remediation rows get `due_date` automatically from severity SLA when NULL
- Overdue: active status and `due_date` &lt; today
- Escalation (days past due): +3 → manager (1), +7 → director (2), +14 → admin (3)
- `rbac_sod_remediation_get_escalations()` — list for future email/notification integration

### Escalation owner mapping

| Level | Role | Fallback |
|-------|------|----------|
| 1 | TEAM_LEAD (same team) | CENTER_DIRECTOR → GLOBAL_ADMIN |
| 2 | CENTER_DIRECTOR (same center) | GLOBAL_ADMIN |
| 3 | GLOBAL_ADMIN | — |

`rbac_get_escalation_owner($user_id, $level)` resolves scope from the violating user's assignments.
When `escalation_level` increases, `owner_user_id` is reassigned (not when RESOLVED; manual owner kept until next level bump).

Audit: `rbac_sod_escalation_log` (remediation_id, old/new owner, level, timestamp).

```bash
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata \
  < migrations/unified_rbac/014_rbac_sod_escalation_log.sql
```

```bash
docker exec -i mbrisk-db mariadb -u mbriskuser -p mbriskdata \
  < migrations/unified_rbac/013_rbac_sod_remediation_sla.sql
```

## API

- `GET /api/get_sod_violations.php?user_id=9` — detect existing conflicts
- `GET ...&proposed_role=TEAM_LEAD` — simulate new assignment

Response fields per conflict: `is_baseline`, `severity` (`LOW` = baseline, `HIGH` = new), `classification` (`baseline` | `new`).  
Top-level: `sod_mode`, `baseline_captured`.

Assignment APIs return `sod_warning` / `sod_violations` / `error_code=SOD_VIOLATION` when blocked.

## Admin UI

- `admin/sod_violations_report.php` — audit table with baseline vs new badges
- `admin/user_scope_management.php` — banner + per-user warning

## CLI

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_sod_audit.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_sod_audit.php --user-id=35
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_sod_baseline.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/rbac_sod_baseline.php --dry-run
```

## Validation scenarios

| Case | Mode | Expected |
|------|------|----------|
| Baseline A+B; assign C creating new B+C conflict | GRADUAL | Blocked |
| Baseline A+B; reassign scope for role A | GRADUAL | Allowed (only baseline pairs remain) |
| Clean user, new conflicting role | GRADUAL | Blocked |
| Any introduced conflict | HARD | Blocked |
| Introduced conflict | SOFT | Allowed + warning |
