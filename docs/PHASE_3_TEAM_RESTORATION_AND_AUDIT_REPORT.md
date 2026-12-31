# PHASE 3 — TEAM RESTORATION AND TEAM CRUD AUDIT REPORT

**Program:** MBITRisk Sequential Remediation and Independent Verification  
**Phase:** 3 — Team 31 Restoration Evidence and Team CRUD Audit  
**Date:** 2026-12-13  
**Status:** **PASS**  
**Next phase authorized:** NO — explicit user authorization required.

---

# 1. Executive Summary

Phase 3 is complete.

## V-01 — Team 31 restoration

Exact recovery was evaluated against every available source and is **not possible**:

- `backups` table: 0 rows
- No `backup_user_to_team` table
- `backup_role_scopes` and `backup_role_scopes_100`: 0 rows for Team 31
- MySQL binlog: `OFF`
- No historical Team-level audit
- `backup_team` contains only an older snapshot with a different name/center

The user explicitly accepted a **semantic-only restoration** with documented loss of the original `role_scopes` IDs/timestamps and unprovable membership history. The acceptance is recorded in `TEAM_31_RESTORATION_ACCEPTANCE.md`. No historical Team audit event was fabricated.

## V-09 — Team CRUD audit

A dedicated Team CRUD audit trail was added:

- New `team_audit_log` table (migration 138)
- Actor, timestamp, operation ID, IP/user agent, and before/after snapshots
- Team row plus memberships and role scopes in each snapshot
- No foreign key to `team`, so DELETE events survive Team deletion
- Transactional writes: if the audit write fails, the Team change rolls back
- Coverage: create, update, move, center change, delete
- Read-only admin page: `governance/team_audit.php`
- Link from Team Management: `governance/manage_leaders.php`

All automated tests pass, the shared business database is unchanged, Team 31 is unchanged, and no historical audit was backfilled.

---

# 2. Scope and Findings Addressed

| Finding | Severity | Phase 3 result |
|---|---|---|
| V-01 — Team 31 restoration not fully verified | High | **ACCEPTED — semantic-only with documented loss** |
| V-09 — Team CRUD/restoration has no audit trail | Low | **FIXED** |

Out of scope for Phase 3:

- V-04 — Existing operational orphans and retention policy.
- V-05 — RBAC scope changes after deletion lock.
- V-06 — Production-scale performance.
- V-10 — Full authenticated browser UAT of all workflows.
- General RBAC management audit outside the Team CRUD paths.

---

# 3. Initial Audit

## 3.1 Team 31 current state

```text
team.value = 31
name = Phòng CNTT miền Trung
center_id = 3
team_leader_user_id = NULL
```

```text
user_to_team rows = 12
role_scopes rows = 7
risks.team_id = 31 = 0
risk_to_team = 0
mitigation_to_team = 0
items_to_teams = 0
risk_team_relations = 0
```

The restored `role_scopes` rows have IDs `2548`–`2554` and `created_at = 2026-12-12 02:18:06`. These are restoration-time identities.

## 3.2 Recovery-source audit

| Source | Result |
|---|---|
| `backups` table | 0 rows |
| `backup_user_to_team` | Table does not exist |
| `backup_role_scopes` Team 31 | 0 rows |
| `backup_role_scopes_100` Team 31 | 0 rows |
| `rbac_backup/.../role_scopes.sql` (both exports) | 6 rows each; 0 TEAM-scoped rows; 0 Team 31 rows |
| MySQL `log_bin` | `OFF` |
| Team-level audit | Did not exist before Phase 3 |
| `backup_team` Team 31 | Older snapshot: `Phòng CNTT miền Trung - TT VHDVCN`, `center_id = 4` |

## 3.3 Team write paths audited

- `includes/team_integrity.php` — Team create/update/move/delete service.
- `api/save_team.php` — create/update API (service).
- `api/delete_team.php` — delete API (service).
- `governance/manage_leaders.php` — Team Management create/edit/delete.
- `api/save_center.php` — direct Center Team mapping updates.
- `api/save_center_simple.php` — simplified Center Team mapping updates.

`audit_log` is Risk-scoped (`risk_id` is NOT NULL) and has no Team CRUD semantics. It could not serve as the Team audit trail.

---

# 4. Root Cause / Evidence Analysis

## 4.1 Why Team 31 cannot be exactly restored

- The original Team deletion removed `user_to_team` and `role_scopes` rows.
- The restoration recreated Team 31 from direct SQL and copied the sibling Team 30 membership/scope pattern.
- The original `role_scopes` primary keys and `created_at` timestamps were destroyed.
- No pre-incident snapshot, binlog, or Team audit exists.
- The older `backup_team` snapshot does not match the current name/center, so it cannot prove the pre-incident Team attributes either.

Therefore, exact restoration is impossible. Only semantic acceptance is honest and auditable.

## 4.2 Why the audit gap existed

- Team writes were not instrumented with any audit event.
- `audit_log` is Risk-centric and is not suitable for Team lifecycle events.
- Team deletion has no durable record of the deleted memberships/scopes, so a future restoration cannot know what to restore.
- There was no admin view of Team lifecycle changes.

---

# 5. Team 31 Restoration Decision

**Decision:** Accept semantic-only restoration.  
**Accepted by:** User, 2026-12-13.  
**Exact recovery:** Not possible.

The following is accepted:

- Team 31 exists as `Phòng CNTT miền Trung`, Center 3.
- 12 memberships and 7 role scopes are the current accepted authorization baseline.
- No Risk or junction relationship exists.
- The restored role-scope identities/timestamps are restoration-time values, not original values.

The following remains unprovable:

- Original 12 membership rows and their exact identities.
- Original 7 `role_scopes` primary keys and timestamps.
- Original Team name/center before the incident.
- Exact permission history before the restoration.

No historical Team 31 audit event was inserted. The acceptance is documented in `TEAM_31_RESTORATION_ACCEPTANCE.md` and verified by `tests/team31_acceptance_test.php`.

---

# 6. Design

## 6.1 Dedicated audit table

`team_audit_log` stores:

- `team_id`
- `actor_user_id`
- `action` (`CREATE`, `UPDATE`, `MOVE`, `DELETE`, `CENTER_CHANGE`, `LEADER_CHANGE`, `RESTORE`)
- `before_json`, `after_json`
- `details`
- `ip_address`, `user_agent`
- `operation_id`
- `created_at`

No foreign key to `team` ensures DELETE events survive the Team row.

## 6.2 Snapshot policy

Each snapshot includes:

- Team attributes: `value`, `name`, `center_id`, `team_leader_user_id`
- `user_to_team` user IDs
- Full `role_scopes` rows: ID, user, role, scope type, center, team, timestamps, created_by
- Counts for quick review

This is the minimum needed to reconstruct a Team’s membership and permission state after a future deletion.

## 6.3 Transactional integration

- `team_integrity_update_team()` writes CREATE/UPDATE/MOVE inside the same transaction.
- `team_integrity_delete_team()` captures the full before snapshot, deletes dependencies and Team, writes DELETE, then commits.
- `api/save_center.php` and `api/save_center_simple.php` capture before snapshots for all locked Teams, apply the center changes, then write CENTER_CHANGE events before commit.
- If `team_audit_log` is missing or an audit write fails, the Team change rolls back. Audit is fail-closed.
- Rejected operations (Risk-owning Team move/delete, invalid Center) return before the audit write and leave no event.

## 6.4 Admin visibility

`governance/team_audit.php` shows the latest 200 events with actor, Team name, action, operation ID, details, and pretty-printed before/after JSON. It is linked from the Team Management page.

---

# 7. Files and Database Objects Changed

## New files

| File | Purpose |
|---|---|
| `database/migrations/138_team_audit_log.sql` | Creates `team_audit_log` |
| `database/migrations/138_team_audit_log_rollback.sql` | Rollback |
| `scripts/apply_migration_138.php` | Idempotent dry-run/apply script |
| `includes/team_audit.php` | Snapshot/write/list helpers |
| `governance/team_audit.php` | Read-only Team audit page |
| `tests/team_audit_test.php` | Isolated Team CRUD audit tests (30 checks) |
| `tests/team31_acceptance_test.php` | Read-only Team 31 acceptance check (17 checks) |
| `TEAM_31_RESTORATION_ACCEPTANCE.md` | Formal semantic-only acceptance record |

## Modified files

| File | Change |
|---|---|
| `includes/team_integrity.php` | Audit integration for create/update/move/delete |
| `api/save_center.php` | CENTER_CHANGE audit for Center Team mappings |
| `api/save_center_simple.php` | CENTER_CHANGE audit for Center Team mappings |
| `governance/manage_leaders.php` | Team create now uses the integrity service; Team Audit Trail link added |

## Database objects

- Created `team_audit_log` in `mbriskdata` and `mbrisk_test123`.
- No business rows changed.
- No historical Team audit rows fabricated.
- No Team 31 changes.

---

# 8. Migration Details

## 8.1 Migration 138

```sql
CREATE TABLE team_audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    team_id INT NOT NULL,
    actor_user_id INT NOT NULL DEFAULT 0,
    action ENUM('CREATE','UPDATE','MOVE','DELETE','CENTER_CHANGE','LEADER_CHANGE','RESTORE') NOT NULL,
    before_json LONGTEXT NULL,
    after_json LONGTEXT NULL,
    details LONGTEXT NULL,
    ip_address VARCHAR(45) NULL,
    user_agent TEXT NULL,
    operation_id VARCHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_team_audit_team (team_id, created_at),
    KEY idx_team_audit_actor (actor_user_id, created_at),
    KEY idx_team_audit_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

## 8.2 Application

- Applied to `mbrisk_test123` first.
- Ran all Phase 3 tests against the isolated DB.
- Applied to `mbriskdata` after the tests passed.
- Re-ran `--apply` on both: “already applied” (idempotent).

## 8.3 Backfill

No historical backfill. The inability to prove historical Team events is explicitly accepted. Auditing starts from migration 138.

---

# 9. Test Environment and Safety Controls

- Mutation tests: `DB_DATABASE=mbrisk_test123`.
- Synthetic fixtures: IDs in the 900000 range.
- Team 31 acceptance test: read-only against `mbriskdata`, with an explicit DB-name guard.
- No Team 31 modification.
- No destructive Team operation against the shared DB.
- No Risk deletion during Phase 3.
- Browser smoke test of the audit page used the authenticated admin UI; no Team CRUD was performed in the shared DB. The session was logged out and no admin session remained.

Shared DB baseline:

```text
risks = 598
teams = 57
centers = 16
role_scopes = 410
user_to_team = 624
team_audit_log = 0
```

---

# 10. Test Cases and Results

## 10.1 Team audit test

Command:

```bash
docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
  php /var/www/simplerisk/tests/team_audit_test.php
```

Result: **30 checks, 0 failures**

Coverage:

- CREATE writes one event, actor 9, no before, after snapshot with name/center, operation ID.
- Rename writes UPDATE with before/after name change and membership/scope counts.
- Move writes MOVE with before/after center change.
- Risk-owning Team move is rejected and writes no audit event.
- CENTER_CHANGE writes before/after center change through the save_center-style path.
- Risk-owning Team delete is rejected and writes no audit event.
- Risk-free Team delete writes DELETE, removes the Team row, and the audit row survives.
- Delete before snapshot preserves Team name/center.
- Rolled-back audit write leaves no row.
- `team_audit_log` table is available.

## 10.2 Team 31 acceptance test

Result: **17 checks, 0 failures**

Coverage:

- Team 31 exists with the accepted name and Center.
- 12 memberships, 7 role scopes.
- 0 Risks and 0 junction rows.
- `team_audit_log` exists.
- No fabricated Team 31 DELETE/RESTORE events.
- Acceptance record exists and states semantic-only/impossible exact recovery/Team CRUD controls.

## 10.3 Full regression

| Test | Result |
|---|---|
| `team_audit_test.php` | 30 checks, 0 failures |
| `team31_acceptance_test.php` | 17 checks, 0 failures |
| `delete_risks_hierarchy_regression_test.php` | 28 checks, 0 failures |
| `delete_risk_core_transaction_test.php` | PASS |
| `team_integrity_test.php` | 16 checks, 0 failures |
| `team_delete_synthetic_test.php` | 7 checks, 0 failures |
| `risk_delete_integrity_test.php` | 13 checks, 0 failures |
| `delete_risks_transactional_result_test.php` | 12 checks, 0 failures |
| `risk_delete_retry_test.php` | 7 checks, 0 failures |
| `risk_delete_toctou_test.php` | 4 checks, 0 failures |
| `phase1_concurrency_test.php` | 21 checks, 0 failures |
| `phase2_audit_idempotency_test.php` | 32 checks, 0 failures |
| `org_scope_test.php` | 110 checks, 0 failures |
| `delete_risks_filter_test.php` | 23 checks, 0 failures |
| `org_scope_dom_escape_test.js` | PASS |

## 10.4 PHP lint

All changed PHP files pass `php -l`:

- `includes/team_audit.php`
- `includes/team_integrity.php`
- `api/save_center.php`
- `api/save_center_simple.php`
- `governance/manage_leaders.php`
- `governance/team_audit.php`
- `scripts/apply_migration_138.php`
- `tests/team_audit_test.php`
- `tests/team31_acceptance_test.php`

## 10.5 Browser smoke test

- `governance/team_audit.php` rendered with the authenticated admin UI.
- Empty state displayed: “No Team audit events recorded yet.”
- “Back to Team Management” link present.
- `governance/manage_leaders.php` displayed the “Team Audit Trail” link with `href="team_audit.php"`.
- No console errors.
- Logged out afterwards; no admin session remained.

Live Team CRUD events were not created in the shared DB; that behavior is covered by the isolated 30-check suite.

---

# 11. Database Integrity Verification

## Shared `mbriskdata`

```text
risks = 598
teams = 57
centers = 16
role_scopes = 410
user_to_team = 624
risk_deletion_jobs = 0
operation_id audit rows = 0
team_audit_log = 0
```

## Team 31

```text
value = 31
name = Phòng CNTT miền Trung
center_id = 3
memberships = 12
role_scopes = 7
risks = 0
risk_to_team = 0
mitigation_to_team = 0
items_to_teams = 0
risk_team_relations = 0
```

## Isolated `mbrisk_test123`

After the tests and reset:

```text
risks=0 team=0 centers=0 risk_deletion_jobs=0 audit_log=0 team_audit_log=0 roles=6 user=1
```

No fabricated historical Team 31 audit events exist.

---

# 12. Independent Verification

| Verification | Result |
|---|---|
| Recovery-source audit completed | PASS — no exact source exists |
| Semantic-only acceptance documented | PASS |
| Team 31 unchanged | PASS |
| Team audit table created in both DBs | PASS |
| Create audit event | PASS |
| Update/rename audit event | PASS |
| Move audit event | PASS |
| Center-change audit event | PASS |
| Delete audit event survives Team deletion | PASS |
| Rejected move/delete writes no audit | PASS |
| Audit write rolls back with the transaction | PASS |
| Before/after snapshots include memberships/scopes | PASS |
| Audit page renders and link exists | PASS |
| No historical Team 31 audit fabrication | PASS |
| Phase 0–2.1 regression | PASS |
| Shared DB unchanged | PASS |

**Verification note:** This is an independent re-read of the changed source, separate migration dry-run/apply, isolated automated tests, read-only shared-DB checks, and a browser smoke test. It is not a third-party human audit.

---

# 13. Remaining Limitations

1. **Historical Team 31 membership/role-scope identity remains unprovable.** The semantic-only acceptance is now the authoritative decision.
2. **Team audit starts at migration 138.** No historical Team events are backfilled.
3. **Membership/role-scope changes made through User Scope Management are not written to `team_audit_log`.** Those are RBAC assignment changes outside the Team CRUD service. A future RBAC audit phase should cover them.
4. **No current write path updates `team_leader_user_id`.** The `LEADER_CHANGE` action exists for future use; any future leader-change path must call the audit helper.
5. **No binlog.** Future destructive administrative actions still require an approved backup or enabled binlog with retention.
6. **The audit page shows the latest 200 events without pagination/filtering.** This is sufficient for initial visibility; a reporting phase can add filters and export.
7. **Browser smoke test used the empty shared audit table.** Live Team CRUD events were verified in the isolated DB, not by mutating the shared DB.
8. **Phase 4 was not started.**

---

# 14. Acceptance Criteria Matrix

| Criterion | Status | Evidence |
|---|---|---|
| V-01 recovery sources exhaustively checked | **PASS** | 0 backups, no `backup_user_to_team`, 0 Team 31 backup scopes, binlog OFF, no Team audit |
| V-01 decision documented and accepted | **PASS** | `TEAM_31_RESTORATION_ACCEPTANCE.md` |
| Team 31 state unchanged | **PASS** | Name/Center/12/7/0 verified |
| No fabricated historical Team 31 audit | **PASS** | `team_audit_log` has 0 Team 31 DELETE/RESTORE events |
| V-09 Team CRUD audit table | **PASS** | Migration 138 applied to both DBs |
| Create/update/move/center-change/delete audited | **PASS** | 30-check isolated suite |
| Actor/timestamp/operation ID/before-after captured | **PASS** | Snapshot assertions |
| Membership/role scopes captured | **PASS** | Rename/delete snapshot assertions |
| DELETE audit survives Team deletion | **PASS** | Delete test |
| Rejected operations write no audit | **PASS** | Rejected move/delete tests |
| Audit is transactional/fail-closed | **PASS** | Rollback test + missing-table guard |
| Admin audit page and link | **PASS** | Browser smoke test |
| Phase 0–2.1 regression | **PASS** | All suites |
| Shared DB unchanged | **PASS** | 598/57/16/410/624; 0 Team audit rows |
| Independent verification | **PASS** | Source re-read, migration checks, tests, DB queries, browser smoke |

---

# 15. Final GO/NO-GO Decision

## Phase 3 decision: **GO — PASS**

V-01 is resolved by an explicitly accepted semantic-only restoration record. V-09 is fixed with a transactional, database-backed Team CRUD audit trail and an admin view.

Phase 4 has **not** been started.

Await explicit user authorization before beginning the next phase.
