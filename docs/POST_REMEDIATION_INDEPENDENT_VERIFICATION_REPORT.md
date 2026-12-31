# POST_REMEDIATION INDEPENDENT VERIFICATION REPORT

**Project:** SimpleRisk / MBITRisk  
**Repository:** `/Users/code_prj/mbrisk/code-mbrisk`  
**Application:** `mbrisk-web` (PHP 8.3.30)  
**Database:** `mbrisk-db` / MariaDB 10.11.16 / `mbriskdata`  
**Audit date:** 2026-12-12  
**Mode:** Read-only independent verification. No source, schema, migration, configuration, business data, RBAC data or existing test data was modified. Only this report file was created.

---

# 1. Executive Summary

The remediation substantially improves the normal-path organizational filter and deletion safety. The resolver now enforces hierarchy coherence, invalid selections fail closed, Team/Center writes reject Risk-owning Team moves/deletes, deletion revalidation uses row locks, and the deletion outbox is created inside the same transaction as the Risk deletion.

However, the implementation is **not production-ready**. Independent verification found four High-severity residual issues:

1. **Team 31 restoration is only partially verifiable.** The semantic user/role set resembles sibling Teams 30/32 and counts match, but the original `user_to_team` rows and `role_scopes` row identities/timestamps cannot be reconstructed. Binlogs are disabled and no Team-level audit evidence exists.
2. **Audit idempotency is not database-enforced.** `audit_log.operation_id` has a non-unique index; `risk_delete_audit_event()` uses an application-level SELECT-then-INSERT. Two concurrent retries can duplicate audit events.
3. **Concurrent retry has no job claim/lock.** `risk_delete_job_retry()` reads a job and processes it without `FOR UPDATE` or an atomic status claim.
4. **Team/Center move/delete still races with Risk creation.** Team validation and Risk creation do not lock each other; a concurrent Risk insert can create the exact `risks.team_id` / `risks.center_id` inconsistency the remediation intended to prevent.

Additional Medium findings:

- RBAC scope changes after the deletion row lock are not revalidated.
- Existing operational orphans remain unrepaired (`risk_controls=200`, `review_cycle_risks=2`, etc.).
- `risk_review_snapshots` is historical but still deleted by FK cascade, conflicting with the “retain historical” policy.
- Division-wide/deep-pagination performance is not materially improved (`rows=570` for 568 selected Risks).
- Test suite contains destructive-real-record checks (`team_integrity_delete_team(41)`, real Team 41 move attempt) and commits synthetic job/audit artifacts into the shared local DB.

## Readiness

| Stage | Status |
|---|---|
| Local development | **PASS WITH CONDITIONS** |
| UAT | **NOT READY** |
| Staging | **NOT READY** |
| Production | **NOT READY** |

### Finding counts

| Severity | Count |
|---|---:|
| Critical | 0 |
| High | 4 |
| Medium | 5 |
| Low / Informational | 3 |
| Not Verified | Browser UAT, production scale, exact Team 31 history |

---

# 2. Verification Scope and Limitations

## Verified by direct inspection

- Source of `includes/org_scope.php`, `includes/risk_delete_integrity.php`, `includes/team_integrity.php`, `includes/functions.php`, `admin/delete_risks.php`, `admin/deletion_jobs.php`, Center/Team APIs, and governance Team paths.
- Migration 135/136 files and apply/rollback scripts.
- Database schema, indexes, foreign keys, row counts, orphan counts, Team 31 state, and role-scope timestamps.
- Test source and assertions.
- Read-only `EXPLAIN`/`EXPLAIN FORMAT=JSON`.

## Executed independently

Only read-only tests were re-executed:

```text
tests/org_scope_test.php           110 checks, 0 failures
tests/delete_risks_filter_test.php 23 checks, 0 failures
tests/team_integrity_test.php      16 checks, 0 failures
```

Mutation-heavy tests were **not re-executed** during this audit. Their source was inspected.

## Not verified

- Authenticated browser UAT, Back/Forward, responsive layout.
- Production-scale query performance.
- Real database-outage failure injection.
- Concurrent Team-move/Risk-create execution against shared data.
- Exact pre-incident Team 31 membership/role-scope rows (no binlog/backup/audit).
- Production migration/rollback rehearsal.

## Evidence limitations

- MariaDB `log_bin=OFF`. `SHOW BINARY LOGS` is also unavailable to `mbriskuser` (SUPER/BINLOG MONITOR required).
- `backup_team` is an older snapshot and does **not** match the current Team 31 name/center.
- `audit_log` is Risk-scoped (`risk_id`), not Team-scoped; there is no Team CRUD audit evidence.
- The shared local database contains synthetic test artifacts from the remediation (deletion jobs and audit events). These were not removed.

---

# 3. Team 31 Restoration Verification

## Current state

```text
team.value = 31
name = Phòng CNTT miền Trung
center_id = 3
team_leader_user_id = NULL
```

```text
user_to_team rows for Team 31 = 12
role_scopes rows for Team 31 = 7
risk_to_team rows for Team 31 = 0
mitigation_to_team rows for Team 31 = 0
items_to_teams rows for Team 31 = 0
risk_team_relations rows for Team 31 = 0
```

No Team-31 references exist in any other base table containing `team_id`; only `role_scopes` and `user_to_team` reference Team 31.

## What matches

- Team 31 exists with the name/center reported in the remediation report.
- Counts match the remediation report: 12 memberships, 7 role scopes.
- The membership user set and role-scope slug/center set are identical to sibling Teams 30 and 32.
- No Risk or junction relationship was introduced.

## What cannot be verified

1. **Original 12 memberships:** There is no pre-incident backup of `user_to_team`, no binlog, and no Team-level audit. The 12 rows were reconstructed from the Team 30 membership set. Identical counts and sibling pattern do not prove the original Team 31 membership.
2. **Original 7 role scopes:** Current restored `role_scopes` IDs are `2548`–`2554`, while sibling Teams 30/32 scopes have IDs in the `134`–`2499` range. Every restored row has `created_at = 2026-12-12 02:18:06`. The original primary keys and timestamps were destroyed. Semantic role/user/center values match sibling Teams, but exact original row identities are **not** restored.
3. **Team attributes:** Current name/center match the remediation report, but the older `backup_team` row has a different value:
   - `backup_team`: `Phòng CNTT miền Trung - TT VHDVCN`, `center_id=4`
   - current: `Phòng CNTT miền Trung`, `center_id=3`
   There is no independent immutable record proving the pre-incident Team 31 name/center.
4. **No unexpected permissions:** The current restored scope set is identical to Team 30/32, but without original data this is “plausible,” not independently proven.
5. **Audit evidence:** No Team-level audit exists. The restoration was direct SQL; no audit event was written.

## Status

**PARTIALLY VERIFIED / NOT FULLY VERIFIED**

The entity exists, counts are restored, Risk/junction references are clean, and the semantic membership/scope set is plausible. Exact membership/scope row identity, timestamps, and original Team attributes cannot be independently verified.

**Severity:** High (access/membership data integrity and auditability).

**Recommended remediation (separate phase):**

- Add an explicit Team CRUD audit trail (actor, timestamp, before/after).
- Add a synthetic-record safeguard or confirmation boundary around Team delete APIs.
- Preserve `role_scopes.id` / `created_at` in any future restoration procedure.
- Require binlog or pre-operation table snapshots for destructive administrative actions.

---

# 4. Outbox Atomicity and Retry Verification

## 4.1 Transaction boundary

Verified in `includes/risk_delete_integrity.php`:

```text
$db->beginTransaction();                    line 543
risk_delete_lock_authorized_ids()            line ~552
risk_delete_validate_dependencies()          line ~558
risk_delete_job_create($db, ...)             line 569
risk_delete_operational_relationships()      line 572
delete_risk_core($db, ...)                   line 575
$db->commit();                               line 580
risk_delete_job_process(...)                 line 601
```

The `risk_deletion_jobs` row is inserted through the **same `$db` connection inside the same transaction** as the Risk deletion. `risk_deletion_jobs.operation_id` has a **UNIQUE** constraint (`uk_risk_deletion_operation`).

**Status: VERIFIED PASS** — no committed Risk deletion can exist without its outbox row, unless the database commit itself behaves incorrectly.

## 4.2 Failure windows

| Scenario | Behavior | Status |
|---|---|---|
| Job insert fails | Transaction rolls back; Risk not deleted | VERIFIED PASS |
| Operational relationship delete fails | Transaction rolls back | VERIFIED PASS |
| Core Risk delete fails | Transaction rolls back | VERIFIED PASS |
| Crash after commit, before job process | Job remains `PENDING`; admin recovery page lists it | PASS WITH CONDITIONS (source-level; not crash-tested) |
| DB connection drops immediately after commit | Job remains `PENDING`; admin recovery page lists it | PASS WITH CONDITIONS (source-level; not tested) |
| Audit succeeds, job status update fails | Audit exists; job remains pending; sequential retry can recover | PASS WITH CONDITIONS |
| Partial cleanup | `cleanup_after_delete()` is idempotent; job remains pending | PASS WITH CONDITIONS (not failure-injected) |
| Repeated retry of completed job | Early return; no duplicate audit in sequential test | VERIFIED PASS (test evidence) |

## 4.3 Idempotency guarantee

`risk_delete_audit_event()` uses:

```sql
SELECT 1 FROM audit_log
WHERE operation_id = :operation_id AND risk_id = :risk_id
LIMIT 1;
-- then INSERT
```

`audit_log.operation_id` has a **non-unique** index:

```text
Key_name: idx_audit_log_operation_id
Non_unique: 1
```

There is no unique constraint on `(operation_id, risk_id)`.

Therefore idempotency is **application-level only**. Two concurrent retries can both SELECT no row, then both INSERT duplicate audit events.

**Status: FAILED** — not database-enforced.

**Severity:** High (audit evidence duplication).

## 4.4 Concurrent retry

`risk_delete_job_retry()`:

```php
$stmt = $db->prepare('SELECT * FROM risk_deletion_jobs WHERE id = :id LIMIT 1');
...
if ($job['status'] === 'COMPLETED') return ...
return risk_delete_job_process(...);
```

There is no `FOR UPDATE`, no atomic `UPDATE ... WHERE status='PENDING'` claim, and no per-job lock. Two administrators can process the same pending job concurrently. Both can run audit/cleanup and both update status.

`admin/deletion_jobs.php:16` calls this function directly from a POST retry button.

**Status: FAILED** — concurrent retry is not serialized.

**Severity:** High.

**Required remediation:**

- Add a unique constraint/index on `(operation_id, risk_id)` in `audit_log`; use `INSERT ... ON DUPLICATE KEY` or handle duplicate-key as success.
- Add atomic job claim, e.g. `UPDATE risk_deletion_jobs SET status='PROCESSING' WHERE id=? AND status IN ('PENDING','DELETED_AUDIT_PENDING','DELETED_CLEANUP_PENDING')`; only the claimant processes.
- Add `FOR UPDATE` or `GET_LOCK` per job.
- Add a concurrent-retry test using two independent connections against a dedicated test database.

## 4.5 Retry status edge case

`risk_delete_job_retry()` only short-circuits `COMPLETED`. If a row somehow has `FAILED_ROLLED_BACK`, `REJECTED_SCOPE`, or `BLOCKED_DEPENDENCIES`, the retry path would process audit/cleanup and could write audit events for Risks that were never deleted.

Normally those statuses are not persisted with a job row (rollback/no job), but the function has no guard.

**Status: PARTIALLY VERIFIED / LOW severity.**

**Recommended:** explicitly reject retry for terminal failure/scoped-blocked statuses.

---

# 5. Team/Risk/RBAC Concurrency Verification

## 5.1 Risk creation concurrent with Team move (Scenario A)

`team_integrity_validate_move()` calls `team_integrity_risk_count()` before `team_integrity_update_team()` starts its transaction. The validation is **outside** the transaction and does not lock the Team or Risk rows.

`submit_risk()`:

```php
SELECT center_id FROM team WHERE value = :team_id   // includes/functions.php:7251
...
INSERT INTO risks (... team_id, center_id ...)     // includes/functions.php:7333
```

There is no transaction or `FOR UPDATE` covering the Team read and Risk insert.

Race:

```text
Move path: validates Team 41 has 0 Risks.
Risk path: reads Team 41 center_id = 2.
Move path: updates Team 41 center_id = 3.
Risk path: inserts Risk with team_id=41, center_id=2.
Result: risks.center_id != team.center_id.
```

**Status: FAILED** — confirmed source-level race.

**Severity:** High.

## 5.2 Team deletion concurrent with Risk creation

`team_integrity_delete_team()` calls `team_integrity_risk_count()` before its transaction and then deletes the Team. A concurrent Risk insert can create `risks.team_id` referencing the Team being deleted; `risks.team_id` has no FK.

**Status: FAILED** — same source-level race.

**Severity:** High.

## 5.3 Center Team changes concurrent with Risk creation

`team_integrity_validate_center_team_changes()` performs its Risk-count queries before the Center save transaction begins. A concurrent Risk insert can land under a Team whose Center is being moved, creating the same mismatch.

**Status: FAILED** — same source-level race.

**Severity:** High.

## 5.4 Risk deletion concurrent with Team/Center changes

`risk_delete_lock_authorized_ids()` locks Risk rows only:

```sql
SELECT r.id FROM risks r ... FOR UPDATE
```

It does not lock `team`, `centers`, or `role_scopes`. Team/Center move paths do not lock Risk rows.

- Team moves of Risk-owning Teams are blocked sequentially, but the check is outside the transaction (above race).
- Risk rows locked for deletion are not seen by Team move validation under a compatible lock.
- `risks.center_id` is denormalized; a Team move does not update Risks even if the race is lost.

**Status: PASS WITH CONDITIONS for normal sequential operation; FAILED under concurrency.**

## 5.5 Risk deletion concurrent with RBAC scope changes

The deletion lock applies the current RBAC fragment at lock time, but does not lock `role_scopes`.

A concurrent role-scope change after the lock but before delete could invalidate the user’s authorization; the deletion would still proceed.

Current page is system-admin-only, so impact is limited. If page access is broadened, this becomes High.

**Status: PARTIALLY VERIFIED / MEDIUM.**

**Recommended remediation:**

- Lock the relevant `role_scopes`/user scope rows or revalidate RBAC immediately before delete.
- Make Team move/delete and Risk creation use a shared Team row lock (`SELECT ... FOR UPDATE` on `team`) and revalidate Risk counts inside the transaction.
- Update `submit_risk()` to validate/lock the Team row around the center lookup and insert.
- Add concurrency tests with independent connections against a dedicated test DB.

---

# 6. Risk Dependency Inventory

All tables below are base tables with a `risk_id` column unless noted. Only `risk_team_relations` and `risk_review_snapshots` have actual FK constraints to `risks`; the rest are logical references. Policy is implemented centrally by `risk_delete_dependency_policy()` and `risk_delete_operational_relationships()`.

| Table | Policy | FK | Total rows | Existing orphan rows |
|---|---|---:|---:|---:|
| `risk_team_relations` | CASCADE | YES | 0 | 0 |
| `risk_review_snapshots` | CASCADE | YES | 157 | 0 |
| `review_cycle_risks` | DELETE | no | 175 | 2 |
| `review_cycle_risk_approvals` | DELETE | no | 165 | 1 |
| `risk_controls` | DELETE | no | 200 | 200 |
| `risk_control_effectiveness` | DELETE | no | 1,328 | 1,316 |
| `ce_risk_controls` | DELETE | no | 2 | 2 |
| `risk_implicit_control_map` | DELETE | no | 1,726 | 1,720 |
| `risk_synthetic_target_map` | DELETE | no | 198 | 198 |
| `risk_ce_state_cache` | DELETE | no | 13,264 | 12,666 |
| `control_risk_coverage` | DELETE | no | 10 | 10 |
| `control_proposal_risk_map` | DELETE | no | 5 | 5 |
| `project_risks` | DELETE | no | 2 | 2 |
| `mitigation_accept_users` | DELETE | no | 17 | 13 |
| `risk_to_team` | DELETE | no | 598 | 0 |
| `risk_to_additional_stakeholder` | DELETE | no | 4,784 | 0 |
| `risk_to_location` | DELETE | no | 0 | 0 |
| `risk_to_technology` | DELETE | no | 0 | 0 |
| `risks_to_assets` | DELETE | no | 0 | 0 |
| `risks_to_asset_groups` | DELETE | no | 0 | 0 |
| `mitigations` | DELETE/core | no | 597 | 0 |
| `closures` | DELETE/core | no | 7 | 0 |
| `comments` | DELETE/core | no | 0 | 0 |
| `files` | DELETE/core | no | 0 | 0 |
| `mgmt_reviews` | DELETE/core | no | 7 | 0 |
| `risk_scoring_history` | DELETE/core | no | 1,822 | 1,217 |
| `residual_risk_scoring_history` | DELETE/core | no | 1,841 | 1,217 |
| `audit_log` | RETAIN | no | 277,596 | 265,327 |
| `risk_approvals` | RETAIN | no | 12,278 | 11,762 |
| `risk_approval_history` | RETAIN | no | 6,839 | 5,655 |
| `approvals` | RETAIN | no | 2 | 2 |
| `approval_instances` | RETAIN | no | 18,389 | 17,168 |
| `approval_logs` | RETAIN | no | 20,516 | 18,904 |
| `approval_rule_logs` | RETAIN | no | 184,110 | 157,020 |
| `risk_versions` | RETAIN | no | 695 | 91 |
| `risk_reassessments` | RETAIN | no | 19 | 19 |
| `current_risk_scoring_history` | RETAIN | no | 7,208 | 6,556 |
| `target_risk_scoring_history` | RETAIN | no | 7,194 | 6,545 |
| `target_risk_audit_log` | RETAIN | no | 97,516 | 89,893 |
| `risk_control_snapshot` | RETAIN | no | 2 | 0 |
| `risk_li_audit_log` | RETAIN | no | 22,690 | 20,301 |
| `risk_request_log` | RETAIN | no | 1,594 | 1,574 |
| `risk_access_log` | RETAIN | no | 54 | 54 |
| `permission_log` | RETAIN | no | 28,895 | 28,317 |
| `ce_change_log` | RETAIN | no | 2,935 | 2,882 |
| `ce_control_learning` | RETAIN | no | 1,159 | 1,123 |
| `ce_effectiveness_audit_log` | RETAIN | no | 786 | 762 |
| `ce_event_queue` | RETAIN | no | 3,550 | 3,502 |
| `ce_optimizer_decision_log` | RETAIN | no | 1 | 1 |
| `ce_profiler_slow_traces` | RETAIN | no | 58 | 58 |
| `ce_proposals` | RETAIN | no | 20 | 13 |
| `ai_decision_feedback_history` | RETAIN | no | 8 | 8 |
| `backup_risk_to_team` | RETAIN | no | 3 | 3 |
| `backup_risk_controls` | RETAIN | no | 0 | 0 |
| `control_promotion_log` | RETAIN | no | 1 | 1 |
| `control_interactions` | RETAIN | no | 0 | 0 |
| `control_marginal_impact` | RETAIN | no | 0 | 0 |
| `control_usage_history` | RETAIN | no | 0 | 0 |
| `risk_code_audit` | RETAIN | no | 0 | 0 |
| `ai_classification_risk_links` | UNKNOWN | no | 0 | 0 |
| `ce_change_requests` | UNKNOWN | no | 0 | 0 |
| `ce_control_evidence` | UNKNOWN | no | 0 | 0 |
| `ce_decision_log` | UNKNOWN | no | 0 | 0 |
| `ce_snapshot` | UNKNOWN | no | 0 | 0 |
| `finding_risk_reconciliations` | UNKNOWN | no | 0 | 0 |
| `jira_issues` | UNKNOWN | no | 0 | 0 |
| `project_findings` | UNKNOWN | no | 0 | 0 |

**Note:** `risk_control_instances` is a **view** over `risk_control_effectiveness`, not a base table. Deleting the base rows makes the view empty.

## 6.1 Policy implementation

- DELETE tables are removed inside the Risk deletion transaction by `risk_delete_operational_relationships()`.
- RETAIN tables are not deleted.
- CASCADE tables are handled by existing FK behavior.
- UNKNOWN tables with rows block deletion via `risk_delete_validate_dependencies()`.

**Status: PASS WITH CONDITIONS** — classification covers all current base tables with rows; unknown tables with zero current rows will block future deletion until classified.

---

# 7. Existing Orphan Assessment

The remediation policy is implemented for **new** deletions. Existing orphan data was deliberately not repaired.

## Operational orphans still present

| Table | Orphan rows | Assessment |
|---|---:|---|
| `risk_controls` | 200 | Operational; policy DELETE for new deletes; old rows remain. |
| `review_cycle_risks` | 2 | Operational; policy DELETE for new deletes; old rows remain. |
| `review_cycle_risk_approvals` | 1 | Operational; old row remains. |
| `risk_control_effectiveness` | 1,316 | Operational; old rows remain. |
| `risk_implicit_control_map` | 1,720 | Derived/operational; old rows remain. |
| `risk_synthetic_target_map` | 198 | Derived; old rows remain. |
| `risk_ce_state_cache` | 12,666 | Derived cache; old rows remain. |
| `control_risk_coverage` | 10 | Operational; old rows remain. |
| `control_proposal_risk_map` | 5 | Operational; old rows remain. |
| `project_risks` | 2 | Operational; old rows remain. |
| `mitigation_accept_users` | 13 | Operational; old rows remain. |
| `risk_scoring_history` | 1,217 | Core deletion for new; historical orphans remain. |
| `residual_risk_scoring_history` | 1,217 | Core deletion for new; historical orphans remain. |

## Historical/audit orphans retained

| Table | Orphan rows | Assessment |
|---|---:|---|
| `risk_approvals` | 11,762 | Retained by policy; no approved retention/archive policy. |
| `risk_approval_history` | 5,655 | Retained; no archive policy. |
| `risk_versions` | 91 | Retained; no archive policy. |
| `audit_log` | 265,327 | Audit evidence; retention expected. |
| `current_risk_scoring_history` | 6,556 | Historical; retained. |
| `target_risk_scoring_history` | 6,545 | Historical; retained. |
| `target_risk_audit_log` | 89,893 | Historical; retained. |
| `permission_log` | 28,317 | Audit/history; retained. |

## Team membership

`user_to_team` has 12 rows referencing deleted Teams 44, 45, 50, 52. New Team deletion cleans membership transactionally; existing rows remain unclassified/unrepaired.

## Critical retention inconsistency

`risk_review_snapshots` (157 rows) is historical review evidence but has `ON DELETE CASCADE` to `risks`. Deleting a Risk removes its review snapshots, which conflicts with the stated “retain historical/approval/audit records” policy.

**Status: PARTIALLY VERIFIED** — policy is implemented for new operational deletes; existing operational orphans are not repaired; historical retention has an unresolved policy and one confirmed cascade exception.

---

# 8. Performance Verification

## 8.1 Actual SQL patterns

`build_delete_risk_filter_where()` produces:

```sql
WHERE 1=1
AND (
    r.team_id IN (...)
    OR EXISTS (
        SELECT 1 FROM risk_to_team rtt_filter
        WHERE rtt_filter.risk_id = r.id
          AND rtt_filter.team_id IN (...)
    )
)
AND r.regulation = ...
AND ...
AND (<RBAC scope>)
```

`get_delete_risk_table()` runs:

```sql
SELECT COUNT(*) FROM risks r <where>;
SELECT ... FROM risks r
LEFT JOIN risk_scoring rs ...
LEFT JOIN (SELECT rtt.risk_id, GROUP_CONCAT(...) ...) tt ...
LEFT JOIN `user` u ...
<where>
ORDER BY r.id DESC
LIMIT :limit OFFSET :offset;
```

`get_delete_risk_filtered_ids()` still materializes all IDs, but is no longer called by the production delete page; it remains in tests.

## 8.2 Index evidence

Indexes added:

```text
risks(team_id, id)  -> idx_risks_team_id_id
risks(center_id, id) -> idx_risks_center_id_id
```

## 8.3 Plans

Center 2 count:

```text
access_type=range, key=idx_risks_team_id_id, rows=68, using_index=true
```

IT Division count:

```text
access_type=range, key=idx_risks_team_id_id, rows=570
```

Deep IT page (`LIMIT 100 OFFSET 500`):

```text
access_type=index, key=PRIMARY, rows=569
attached_condition = r.team_id IN (44 teams)
```

## 8.4 Assessment

- `rows=570` for 568 selected Risks is **not a meaningful selectivity improvement** for an entire Division; it reflects that the Division spans 95% of the current dataset.
- Center-specific filters do benefit: Center 2 count uses the new index at 68 rows.
- Deep Division pagination still scans ~569 rows and uses PRIMARY, so deep pages remain O(offset).
- Local 598-Risk data cannot establish production performance.

**Status: PASS WITH CONDITIONS / PARTIALLY VERIFIED.**

**Recommended:**

- Use keyset/cursor pagination for deep pages or accept a bounded page depth.
- Evaluate `(team_id, id DESC)` or a covering index in a production-like dataset.
- Test at representative scale before deployment.

---

# 9. Test Quality Assessment

## Read-only tests re-executed during this audit

| Test | Result | Assessment |
|---|---|---|
| `tests/org_scope_test.php` | 110 checks, 0 failures | Read-only; assertions compare actual counts and context behavior. |
| `tests/delete_risks_filter_test.php` | 23 checks, 0 failures | Read-only; sets `$_SESSION` but no business writes. |
| `tests/team_integrity_test.php` | 16 checks, 0 failures | Mostly read-only; attempts invalid move/delete of real Team 41/0 but service rejects. |

## Mutation/heavy tests inspected, not re-executed

| Test | Assessment |
|---|---|
| `tests/delete_risk_core_transaction_test.php` | Synthetic Risk in transaction, rollback; safe design. |
| `tests/risk_delete_integrity_test.php` | Transaction rollback for synthetic Risk; however it creates/drops a real base table `audit_test_unknown_risk_ref`; if interrupted, fixture remains. |
| `tests/delete_risks_transactional_result_test.php` | Creates synthetic Risks and commits a synthetic deletion, job and audit event. It leaves job/audit artifacts; uses real review cycle 64 temporarily; no dedicated test DB. |
| `tests/risk_delete_retry_test.php` | Sequential retries only; commits synthetic job/audit. Does **not** test concurrent retry/race. |
| `tests/risk_delete_toctou_test.php` | Uses two independent PDO connections; good. |
| `tests/team_delete_synthetic_test.php` | Creates synthetic Team; however it calls `team_integrity_delete_team(41)` on the **real** Risk-owning Team expecting rejection. If protection regresses, it would delete a real Team. |
| `tests/org_scope_dom_escape_test.js` | Extracts and tests escaping function; no browser DOM execution. |

## Test safety findings

1. **`tests/team_delete_synthetic_test.php:48`** attempts deletion of real Team 41. The test passes only because protection works. A regression would delete a real Risk-owning Team. This is a test-safety defect.
2. **`tests/team_integrity_test.php`** attempts a real Team 41 move via `team_integrity_update_team(41, ..., 3)`. If validation regresses, it would modify real Team 41.
3. Synthetic deletion/retry tests commit job/audit artifacts into the shared local DB. They are not isolated; 13 COMPLETED jobs remain.
4. No test covers concurrent retry; the idempotency race remains undetected.
5. No test covers Risk creation concurrent with Team move/delete.
6. No test verifies Team 31 restoration exactness.
7. No authenticated browser test.

**Status: PASS WITH CONDITIONS for read-only tests; FAILED for destructive-real-record test design; NOT VERIFIED for concurrency/browser.**

---

# 10. Finding-by-Finding Status

## Original audit findings

| Finding | Post-remediation status | Evidence/condition |
|---|---|---|
| F-01 Cross-Division selection | **VERIFIED PASS** | Context validation tests and page render return zero for cross-Division combinations. |
| F-02 Invalid selection fail-closed | **VERIFIED PASS** | Invalid tokens produce zero Team IDs/results; page matrix confirmed. |
| F-03 Team/Center ownership invariants | **PASS WITH CONDITIONS** | Sequential move/delete protection works; concurrency race remains (V-03). |
| F-04 Migration portability | **PASS WITH CONDITIONS** | Schema-only migration + explicit manifest + preflight; production manifest not approved. |
| F-05 Deletion dependencies/retention | **PARTIALLY VERIFIED** | New operational deletes transactional; existing operational orphans remain; historical retention and snapshot cascade unresolved (V-04). |
| F-06 Durable audit/cleanup recovery | **PARTIALLY VERIFIED** | Job is same-transaction; admin recovery exists; concurrent retry/idempotency not DB-enforced (V-02). |
| F-07 TOCTOU | **PASS WITH CONDITIONS** | Row lock/revalidation verified; RBAC scope changes after lock remain (V-05). |
| F-08 Performance | **PASS WITH CONDITIONS** | Indexes added; Division/deep pagination not materially improved; production not tested (V-06). |
| F-09 DOM safety | **VERIFIED PASS (source/unit)** | Quote escaping tested; browser UAT not verified. |
| F-10 URL state | **VERIFIED PASS (server-side)** | Incomplete hierarchy rejected; BLOCK+Department inferred; browser Back/Forward not verified. |
| F-11 Orphan Team memberships | **PASS WITH CONDITIONS** | New deletes clean; existing 12 orphans unchanged. |

## New independent findings

### V-01 — Team 31 restoration not fully verified

**Severity:** High  
**Status:** PARTIALLY VERIFIED / NOT FULLY VERIFIED  
**Evidence:** Current 12 memberships/7 scopes match sibling Teams 30/32 semantically; restored `role_scopes` IDs are 2548–2554 with all timestamps `2026-12-12 02:18:06`; no binlog (`log_bin=OFF`), no Team audit, older `backup_team` differs in name/center.  
**Impact:** Membership/permission history cannot be proven; audit evidence gap.  
**Remediation:** Add Team CRUD audit, preserve IDs/timestamps in restoration, require snapshots/binlog for destructive admin actions.

### V-02 — Audit idempotency is application-level only; concurrent retry is unsynchronized

**Severity:** High  
**Status:** FAILED  
**Evidence:** `audit_log.operation_id` index is non-unique (`Non_unique=1`); `risk_delete_audit_event()` SELECT-then-INSERT; `risk_delete_job_retry()` has no lock/claim.  
**Impact:** Concurrent retries can duplicate Audit Trail events; job status last-writer-wins.  
**Remediation:** Unique `(operation_id, risk_id)`, atomic job claim, `FOR UPDATE`/lock, concurrent retry test.

### V-03 — Team/Center move/delete races with Risk creation

**Severity:** High  
**Status:** FAILED (source-level; no concurrent test executed)  
**Evidence:** `team_integrity_validate_move()` and `team_integrity_validate_center_team_changes()` count Risks before transaction; `team_integrity_update_team()`/`delete_team()` start transaction later without locking Team/Risk rows; `submit_risk()` reads `team.center_id` at functions.php:7251 and inserts at :7333 without transaction/lock.  
**Impact:** Concurrent Risk creation can produce `risks.center_id != team.center_id` or orphan `risks.team_id`.  
**Remediation:** Lock Team row (`FOR UPDATE`) in move/delete and Risk creation paths; revalidate Risk count inside transaction; add independent-connection concurrency tests.

### V-04 — Existing operational orphans and retention inconsistency

**Severity:** High  
**Status:** PARTIALLY VERIFIED  
**Evidence:** Existing orphans remain: `risk_controls=200`, `review_cycle_risks=2`, `review_cycle_risk_approvals=1`, `risk_control_effectiveness=1,316`, `risk_implicit_control_map=1,720`, `risk_ce_state_cache=12,666`, `project_risks=2`, `mitigation_accept_users=13`, etc. `risk_review_snapshots` (historical) is CASCADE-deleted with Risks.  
**Impact:** Operational joins/reporting can remain inconsistent; historical review evidence can be lost.  
**Remediation:** Approved retention/cleanup policy; decide whether to remove/archive existing operational orphans; change `risk_review_snapshots` retention if required.

### V-05 — RBAC scope changes after deletion lock are not revalidated

**Severity:** Medium  
**Status:** PARTIALLY VERIFIED  
**Evidence:** `risk_delete_lock_authorized_ids()` locks `risks` only; `role_scopes` is not locked; RBAC filter is applied at lock time.  
**Impact:** Under a future non-admin page gate, a concurrent scope change could allow a deletion after authorization is revoked. Current admin-only page limits exposure.  
**Remediation:** Lock/revalidate user scope immediately before delete; concurrency test.

### V-06 — Division/deep pagination performance not materially improved

**Severity:** Medium  
**Status:** PARTIALLY VERIFIED  
**Evidence:** Center 2 count uses range/index 68 rows; IT Division count still range/570 rows; deep page uses PRIMARY/569 rows.  
**Impact:** Large Division pages and deep offsets remain expensive.  
**Remediation:** Keyset pagination or bounded page depth; production-scale plan/load test.

### V-07 — Destructive-real-record test design

**Severity:** Medium  
**Status:** FAILED (test safety)  
**Evidence:** `tests/team_delete_synthetic_test.php:48` calls `team_integrity_delete_team(41)` on real Team 41; `tests/team_integrity_test.php` attempts a real Team 41 move. Protection currently rejects, but a regression would mutate real data.  
**Impact:** A future regression could delete/move real organizational data during tests.  
**Remediation:** Use a synthetic Risk-owning Team for rejection tests; never use real Team IDs for destructive-path assertions.

### V-08 — Synthetic tests commit shared-DB artifacts

**Severity:** Low/Medium  
**Status:** PARTIALLY VERIFIED  
**Evidence:** `delete_risks_transactional_result_test.php` and `risk_delete_retry_test.php` commit synthetic jobs/audit events; 13 COMPLETED jobs remain. `risk_delete_integrity_test.php` creates/drops a real test table.  
**Impact:** Shared DB pollution; test repeatability; misleading job counts.  
**Remediation:** Dedicated test database/schema or transaction-scoped job/audit fixtures.

### V-09 — Team CRUD/restoration has no audit trail

**Severity:** Low  
**Status:** CONFIRMED  
**Evidence:** `team_integrity_delete_team()` has no `write_log`/audit call; `audit_log` is Risk-scoped.  
**Impact:** Administrative Team deletions/restorations cannot be independently audited.  
**Remediation:** Team CRUD audit events.

### V-10 — Browser UAT not verified

**Severity:** Informational / Not Verified  
**Status:** NOT VERIFIED  
**Evidence:** No authenticated browser test was performed; CLI HTML render only.  
**Impact:** Cascading JS, Back/Forward, responsive layout, and browser DOM behavior remain unverified.  
**Remediation:** Authenticated browser UAT.

---

# 11. Remaining Risks and Required Actions

## P0 / before UAT

1. Fix V-02: unique audit constraint + atomic job claim/lock; add concurrent retry test on a dedicated DB.
2. Fix V-03: Team row locking/revalidation in Team move/delete and Risk creation; add independent-connection concurrency tests.
3. Resolve V-01: either accept that Team 31 restoration is semantic-only with documented loss of original IDs/timestamps, or recover exact records from an approved backup; add Team CRUD audit.
4. Fix V-07: remove real Team 41 from destructive test assertions; use synthetic Risk-owning Teams.
5. Complete authenticated browser UAT (V-10).

## P1 / before staging

1. Approve historical/operational retention policy (V-04), including `risk_review_snapshots`.
2. Decide how to treat existing operational orphans; do not repair without approval.
3. Validate production mapping manifest and Center 23 decision.
4. Validate performance at representative scale (V-06).
5. Isolate synthetic job/audit tests from shared DB (V-08).

## P2 / before production

1. Rehearse migration 135/136 and rollback with backups.
2. Verify production `EXPLAIN` and deep-pagination behavior.
3. Add monitoring/alerting for pending deletion jobs.
4. Confirm Team/RBAC audit evidence and restoration runbook.

---

# 12. Updated UAT and Production Readiness Recommendation

| Stage | Recommendation | Conditions |
|---|---|---|
| Local development | **PASS WITH CONDITIONS** | Normal read-only/sequential flows work; do not use concurrency/destructive tests against shared data; Team 31 exact history unresolved. |
| UAT | **NOT READY** | V-01, V-02, V-03, V-07, V-10 must be addressed or explicitly accepted; browser UAT required. |
| Staging | **NOT READY** | UAT must pass; production mapping, retention policy, performance and test isolation required. |
| Production | **NOT READY** | All P0/P1 issues, production mapping approval, retention policy, backup/rollback rehearsal and UAT sign-off required. |

**Final independent assessment:** The remediation fixed the original normal-path resolver and sequential deletion defects, but it introduced/left unresolved concurrency and audit-idempotency weaknesses that are material for a destructive Risk deletion workflow. It should not be promoted beyond local development until the High findings are fixed and independently retested.
