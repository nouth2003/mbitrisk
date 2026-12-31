# Team and RBAC Restoration Runbook

**Program:** MBITRisk Sequential Remediation  
**Phase:** 6 — staging/production readiness  
**Audience:** System administrators and database operators  
**Status:** Approved procedure for reviewed restorations only

---

## 1. Purpose

This runbook defines how to restore a Team or RBAC role-scope assignment after an
approved incident or administrative change. It preserves audit evidence and avoids the
irreversible identity/timestamp loss that occurred during the Team 31 incident.

Use this runbook only with an approved backup and an explicit change/incident reference.

---

## 2. Required evidence and prerequisites

| Evidence | Purpose |
|---|---|
| `team_audit_log` | Team create/update/move/center-change/delete before/after snapshots, memberships, role scopes |
| `rbac_scope_audit` | RBAC GRANT/UPDATE/REVOKE before/after snapshots |
| `audit_log` (`log_type='user'`) | Legacy user/RBAC event history |
| `risk_review_snapshot_archive` | Historical review evidence preserved before Risk deletion |
| `risk_deletion_jobs` | Deletion recovery/audit status |
| Approved database backup / binlog | Immutable source for exact row restoration |

Before any restore:

1. Open an incident/change record.
2. Take an approved database **backup** or confirm binlog coverage for the restore window.
3. Export the exact current rows and the audit snapshots.
4. Use exact IDs. Never use broad `LIKE` cleanup against identity tables.
5. Perform DML inside a transaction and verify counts before commit.

---

## 3. Team restoration procedure

### 3.1 Identify the last known state

```sql
SELECT id, team_id, action, actor_user_id, operation_id, created_at,
       before_json, after_json, details
FROM team_audit_log
WHERE team_id = :team_id
ORDER BY id DESC
LIMIT 20;
```

For a deleted Team, use the latest `DELETE` event's `before_json`. It contains:

- Team attributes (`value`, `name`, `center_id`, `team_leader_user_id`)
- `user_to_team` memberships
- Full `role_scopes` rows (ID, user, role, scope, center, team, timestamps, created_by)

### 3.2 Restore the Team row

```sql
START TRANSACTION;

INSERT INTO team (value, name, center_id, team_leader_user_id)
VALUES (:team_id, :name, :center_id, :team_leader_user_id);

-- Restore memberships from the before snapshot.
INSERT INTO user_to_team (user_id, team_id)
VALUES (:user_id, :team_id);

-- Restore role scopes. Preserve the original id/created_at when available.
INSERT INTO role_scopes
    (id, user_id, role_id, scope_type, center_id, team_id, created_at, updated_at, created_by)
VALUES
    (:role_scope_id, :user_id, :role_id, 'TEAM', :center_id, :team_id,
     :created_at, :updated_at, :created_by);

-- Record the restoration in the Team audit trail.
INSERT INTO team_audit_log
    (team_id, actor_user_id, action, before_json, after_json, details, operation_id)
VALUES
    (:team_id, :actor_user_id, 'RESTORE', NULL, :after_json,
     'Team restored from approved snapshot', :operation_id);

COMMIT;
```

If the original `role_scopes.id` or `created_at` is unavailable, **stop** and document the
loss. Do not silently claim exact restoration. The Team 31 incident is the precedent: the
semantic state was restored, but the original role-scope IDs/timestamps were lost.

### 3.3 Verify

```sql
SELECT * FROM team WHERE value = :team_id;
SELECT COUNT(*) FROM user_to_team WHERE team_id = :team_id;
SELECT id, user_id, role_id, scope_type, center_id, team_id, created_at
FROM role_scopes WHERE team_id = :team_id ORDER BY id;
SELECT COUNT(*) FROM risks WHERE team_id = :team_id;
```

Expected: the restored counts match the approved snapshot, and no Risk/junction references
were introduced for a Team that should be Risk-free.

---

## 4. RBAC scope restoration procedure

### 4.1 Identify the assignment

```sql
SELECT id, assignment_id, target_user_id, actor_user_id, action,
       role_slug, scope_type, center_id, team_id, created_at,
       before_json, after_json, operation_id
FROM rbac_scope_audit
WHERE target_user_id = :user_id
ORDER BY id DESC
LIMIT 50;
```

Use the latest `REVOKE` event's `before_json` to restore the removed assignment.

### 4.2 Restore and audit

```sql
START TRANSACTION;

INSERT INTO role_scopes
    (id, user_id, role_id, scope_type, center_id, team_id, created_at, updated_at, created_by)
VALUES
    (:assignment_id, :user_id, :role_id, :scope_type, :center_id, :team_id,
     :created_at, :updated_at, :actor_user_id);

INSERT INTO rbac_scope_audit
    (assignment_id, target_user_id, actor_user_id, action, role_id, role_slug,
     scope_type, center_id, team_id, before_json, after_json, details, operation_id)
VALUES
    (:assignment_id, :user_id, :actor_user_id, 'GRANT', :role_id, :role_slug,
     :scope_type, :center_id, :team_id, NULL, :after_json,
     'RBAC assignment restored from approved snapshot', :operation_id);

COMMIT;
```

Run the SoD check and `get_user_assignments()` verification after the restore.

---

## 5. Center 23 decision

Center 23 remains **unresolved**:

- `unit_type = CENTER`
- `parent_center_id` is `NULL`/`0`
- It is not assigned to Division 11 (Data) or Division 12 (IT)
- Current Risk count is recorded in `tests/phase6_manifest_center23_test.php`

Do not assign Center 23 to a parent as part of a restoration or migration. A business
decision and a reviewed mapping manifest are required first.

---

## 6. Migration rehearsal and rollback

Rehearse migrations 135–140 only on the isolated test database:

```bash
docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
  php /var/www/simplerisk/scripts/rehearse_migrations.php
```

The rehearsal verifies rollback/apply for:

- 135 organization hierarchy columns/FK
- 136 deletion jobs/audit operation ID/indexes
- 137 audit idempotency/atomic claim
- 138 Team CRUD audit
- 139 review snapshot archive trigger/table
- 140 RBAC scope audit

Never run the rehearsal against `mbriskdata`.

---

## 7. Monitoring

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/monitor_deletion_jobs.php --json
docker exec mbrisk-web php /var/www/simplerisk/scripts/monitor_deletion_jobs.php --alert
```

Exit codes: `0` healthy, `1` warning, `2` critical, `3` unknown. The same health check is
shown on the SimpleRisk Health Check page.

---

## 8. Team 31 precedent

Team 31 (`Phòng CNTT miền Trung`, Center 3) is accepted as a **semantic-only** restoration:

- 12 memberships and 7 role scopes are the current accepted baseline.
- Original `role_scopes` IDs/timestamps and membership history are unprovable.
- No historical Team audit event was fabricated.
- See `TEAM_31_RESTORATION_ACCEPTANCE.md`.

Any future restoration must preserve IDs/timestamps or explicitly record the loss.

---

## 9. Prohibited actions

- Restoring from an unapproved backup.
- Broad `DELETE ... LIKE` against identity tables.
- Restoring a Team without checking its Risk/junction references.
- Assigning Center 23 to a parent without a reviewed business decision.
- Running destructive migration rehearsals against `mbriskdata`.
- Claiming exact restoration when original IDs/timestamps are unavailable.
