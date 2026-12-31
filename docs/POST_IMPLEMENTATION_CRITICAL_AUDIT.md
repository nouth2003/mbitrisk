# POST_IMPLEMENTATION_CRITICAL_AUDIT

**Feature:** Organizational Hierarchy and Team(s) Filter — SimpleRisk / MBITRisk  
**Target:** `admin/delete_risks.php`, resolver, delete path, Center administration, migration 135  
**Audit date:** 2026-12-12  
**Mode:** Read-only audit. No application source, schema, migration, configuration, RBAC, ownership, or business records were modified. The only file created is this report.

---

# A. Executive Summary

## Overall assessment

The normal-path implementation is functional and the primary local baseline is reproducible:

- IT Division = 568 Risks
- IT Division direct = 22
- Data Division = 27
- Data Division direct = 7
- IT Center 2 = 68
- Team 41 = 16
- Center 2 + Center 3 = 202
- Data Center 21 = 0 Risks and remains visible
- Unresolved / Other = 3 Risks

However, the implementation is **not ready for production** and has confirmed correctness, fail-closed, data-integrity, and production-portability defects.

## Production readiness

**NOT READY**

The feature may be used for **local development and read-only testing with conditions**, but must not be used for destructive Risk deletion in UAT, staging, or production until the P0 findings are fixed.

## Finding counts

| Severity | Count |
|---|---:|
| Critical | 0 |
| High | 5 |
| Medium | 3 |
| Low | 3 |

## Most important blockers

1. **F-01 — Cross-Division organizational combinations are accepted.** A selected IT Division can be combined with a Data Center or an unresolved-Center Department; the resulting deletion filter includes Risks outside the selected Division.
2. **F-02 — Invalid organizational inputs do not fully fail closed.** A malformed token mixed with valid tokens produces an error message but still resolves and permits deletion of the valid subset.
3. **F-03 — Team/Center administration can break Risk ownership/center invariants.** Team moves do not update `risks.center_id` or risk codes; Team deletion does not block Risks, leaving orphan `risks.team_id` values.
4. **F-04 — Migration 135 embeds local Center IDs in the migration and does not verify identities before mapping.** Running it against different production IDs can misclassify unrelated Centers.
5. **F-05 — Risk deletion leaves records in non-FK operational tables.** `review_cycle_risks`, `risk_controls`, `risk_versions`, approvals/history and other tables are not cleaned; the local database already contains orphans.

---

# B. Implementation Verification

## Claims verified

| Implementation report claim | Verification |
|---|---|
| `centers.unit_type` and `parent_center_id` added | Verified by `SHOW CREATE TABLE centers`. |
| Local mapping: Blocks 11/12; IT Centers 1,2,3,4,6,7,8,9,10; Data Centers 19–22; Center 23 unresolved | Verified by read-only SQL. |
| Resolver baseline counts | Verified by `tests/org_scope_test.php` (92 checks, 0 failures). |
| Three-level server-rendered selector | Verified by authenticated CLI HTML render. |
| Server pagination replaces `LIMIT 500` | Verified in `get_delete_risk_table()`; page 6 returns `501-568 of 568`. |
| Legacy `team_id[]` remains functional | Verified; `team_id[]=41` returns 16 Risks with hidden legacy fields preserved. |
| RBAC scope intersection | Verified with restricted TEAM-scoped users; selected IT Division did not grant all 568 Risks. |
| CSRF protection | Verified: missing token rejected, invalid token rejected, valid token accepted. |
| Center type/parent fields added to administration | Verified in `admin/centers.php` and Center APIs. |
| No Team/Center/Risk IDs changed by this feature | Verified by counts and data inspection. |

## Claims partially verified

| Claim | Limitation |
|---|---|
| Transactional deletion | Core Risk rows are transactional. Post-commit cleanup, customization and audit logging are not. Valid real deletion was deliberately not executed. |
| Center administration preserves behavior | Type/parent validation is present, but Team move/delete paths do not synchronize Risks or block dependent Risk deletion. |
| Migration is idempotent | Safe when fully applied. Partial DDL/mapping failure is not reliably repaired on rerun. |
| Resolution rejects invalid combinations | Type/namespace validation exists, but cross-Division and cross-Center coherence is not enforced. |

## Claims not verified

| Claim | Status |
|---|---|
| Production mapping is safe | NOT VERIFIED — local IDs must not be assumed to match production. |
| Browser interactions, Back/Forward, responsive layout | NOT VERIFIED — no authenticated browser test was performed. |
| Actual deletion of real Risks | NOT TESTED — prohibited in this audit. |
| Center save/delete end-to-end | NOT TESTED — would modify business data. |

## Differences between the implementation report and actual source

1. The report says invalid selections fail closed. In practice, **mixed invalid + valid tokens partially apply** (F-02).
2. The mandatory decision table says a Department from a different Division must be rejected. It is **accepted** (F-01).
3. The report does not disclose that Team/Center reassignment paths can break `risks.center_id` consistency and that Team deletion can orphan `risks.team_id` (F-03).
4. The report says cleanup failures are logged; there is **no persistent retry/status** and `write_log()` failures are not caught (F-06).
5. The report does not disclose pre-existing operational orphans in `review_cycle_risks` and `risk_controls` (F-05).
6. The report says migration is idempotent, but a partial failure after DDL can leave columns present without the mapping, and the script will not reapply mapping (F-04).

---

# C. Findings

## F-01 — Cross-Division and cross-Center organizational combinations are accepted

**Severity:** High  
**Status:** CONFIRMED  
**Affected files:** `includes/org_scope.php`, `admin/delete_risks.php`  
**Relevant functions:** `org_scope_selection_from_request()`, `org_scope_validate_selection()`, `org_scope_team_ids_for_block()`, `org_scope_team_ids_for_center()`  
**Line references:** `includes/org_scope.php:485-555`, `includes/org_scope.php:562-590`, `includes/org_scope.php:658-688`, `admin/delete_risks.php:36-59`

### Observed behavior

The resolver validates that a Center is a `CENTER`, that a Team exists, and that a direct Team is attached to some BLOCK. It does **not** validate that the selected Center, direct Team, or Department belongs to the selected `org_block_id`.

When lower-level units are present, `org_scope_selection_from_request()` does not include a `block:<id>` token at all. The selected Division becomes a UI/request label, not a validated constraint.

Confirmed examples:

```text
org_block_id=12&org_units[]=center:19
valid=1, teams=61,62,63,64, filtered Risks=4
```

Center 19 is a Data Division Center, yet it is accepted under IT Division 12.

```text
org_block_id=12&org_units[]=center:2&org_units[]=center:3&org_department_ids[]=65
valid=1, teams=41,42,43,30,31,32,33,34,35,36,65, filtered Risks=205
```

Team 65 belongs to unresolved Center 23, not to Center 2 or Center 3, yet it is unioned into the selection.

### Expected behavior

- A Center selected under a Division must have `parent_center_id = org_block_id`.
- A direct Team must have `center_id = org_block_id`.
- A Department must belong to one of the selected Centers.
- A Department from a different Division/Center must cause the whole selection to be rejected.
- The UI’s selected Division must be an enforced server-side constraint.

### Reproduction scenario

1. Open an authenticated admin session.
2. Request:

   ```text
   /admin/delete_risks.php?org_block_id=12&org_units%5B%5D=center%3A19
   ```

3. Observe **4 Risks** from Data Center 19 under the IT Division selection, with no validation error.
4. Craft `org_units[]=center:2&org_units[]=center:3&org_department_ids[]=65`; observe 205 Risks including Team 65.

### Evidence

- `org_scope_selection_from_request()` line 675–688 chooses center/direct/department tokens and does not retain/validate the block when lower units exist.
- `org_scope_validate_selection()` line 485–555 validates only the unit’s own type/existence.
- Actual CLI output shown above.

### Impact

- A destructive deletion filter can include Risks outside the selected Division.
- Counts and selected-scope summaries become misleading.
- The mandatory business rule “Department from a different Division → reject” is not met.
- The current admin-only gate limits authorization impact, but not accidental deletion scope or filter integrity.

### Recommended remediation

1. Add explicit coherence validation to `org_scope_validate_selection()`:
   - For `center:<id>`, require `centers.parent_center_id = selected block`.
   - For `direct:<teamId>`, require `team.center_id = selected block` and `centers.unit_type = BLOCK`.
   - For `team:<id>`, require `team.center_id` to be one of the selected Centers, unless a documented exact-Department-only selection is being made.
2. Make `org_block_id` part of the validated selection, not just a UI label.
3. Reject the entire selection if any selected unit is outside the selected Division/Center context.
4. Add resolver tests for all cross-Division and cross-Center combinations.

### Required regression test

- IT Division + Data Center 19 → reject, zero results.
- IT Center 2 + Data Center 19 → reject.
- Center 2 + Team 65 → reject.
- Center 2 + Center 3 + Team 41 → allow, 150 Risks.
- Center 2 + Center 3 + Team 41 + Team 30 → allow, 28 Risks.
- Center 2 + Center 3 + Team 30 → allow, 80 Risks.

---

## F-02 — Invalid organizational selections partially apply and still permit deletion

**Severity:** High  
**Status:** CONFIRMED  
**Affected files:** `admin/delete_risks.php`, `includes/functions.php`, `includes/org_scope.php`  
**Relevant functions:** `org_scope_validate_selection()`, `build_delete_risk_filter_where()`, `get_delete_risk_filtered_ids()`  
**Line references:** `admin/delete_risks.php:28-34`, `admin/delete_risks.php:54-55`, `admin/delete_risks.php:84`, `includes/functions.php:13952-13961`, `includes/functions.php:14021-14039`, `includes/org_scope.php:439-444`

### Observed behavior

When a request mixes a valid token with an invalid token, `org_scope_validate_selection()` returns `valid = false` but still returns the Team IDs resolved from the valid tokens. The controller passes those IDs into `resolved_team_id`, and the filter builder does not check `org_validation['valid']`.

Confirmed reproduction:

```text
org_block_id=12&org_units[]=center:2&org_units[]=bogus
validation valid=0
validation team_ids=3
filtered IDs=68
error=Invalid organizational selection: bogus
```

The page displays the error **and** 68 matching Risks. Page 2 links omit the invalid token:

```text
Showing 1-100 of 134 matching Risks
error=1
page 2 sample = org_block_id=12&org_units[0]=center:3&page=2
```

### Expected behavior

If an organizational filter is active and **any** part is invalid, the entire selection must fail closed:

- zero candidate Risks;
- deletion rejected;
- no pagination into a “sanitized” subset;
- explicit error retained in the URL/state until corrected.

### Reproduction scenario

1. Request `?org_block_id=12&org_units[]=center:2&org_units[]=bogus`.
2. Observe the validation error and a 68-Risk result table.
3. `get_delete_risk_filtered_ids()` returns 68 IDs for that invalid request. By source inspection, a posted ID from that set would pass the controller’s `outside_filter` check; the valid-deletion request itself was **not executed** in this audit.
4. On a larger valid subset (`center:3`) with `bogus`, page 2 links silently drop `bogus` and continue with 134 Risks.

### Evidence

- `org_scope_validate_selection()` adds an error but continues and still returns `team_ids` line 439–444 and 592.
- `admin/delete_risks.php:54-55` stores `resolved_team_id` regardless of validity.
- `build_delete_risk_filter_where()` line 13958 checks only “active and empty”, not “active and invalid”.
- CLI outputs above.

### Impact

- Violates mandatory rule: invalid organizational selections must never silently fall back to a broader/filtered result.
- The UI contradicts itself (error + deletable rows).
- Pagination mutates the filter and hides the error.
- Dangerous on a destructive delete page.

### Recommended remediation

1. In `build_delete_risk_filter_where()`, if `org_filter_active` is true and `org_validation['valid']` is false, force `AND 1=0`.
2. In `admin/delete_risks.php`, set `resolved_team_id` to `[]` whenever validation is invalid.
3. Do not allow deletion when the active organizational validation is invalid.
4. Preserve invalid tokens in pagination or, preferably, block pagination/table rendering until corrected.
5. Add regression tests for mixed valid/invalid tokens.

### Required regression test

- `center:2 + bogus` → 0 results, deletion rejected.
- `center:3 + bogus` → 0 results, no page links into a sanitized subset.
- Invalid root + valid center → 0 results.
- Invalid direct unit + valid center → 0 results.

---

## F-03 — Team/Center reassignment and Team deletion can break Risk ownership invariants

**Severity:** High  
**Status:** CONFIRMED (source-level; destructive runtime test not executed)  
**Affected files:** `api/save_team.php`, `api/save_center_simple.php`, `api/save_center.php`, `api/delete_team.php`, `governance/manage_leaders.php`, `admin/centers.php`  
**Relevant functions:** Team/Center CRUD paths and Team modal/save handlers  
**Line references:** `api/save_team.php:34`, `api/save_center_simple.php:98-104`, `api/save_center.php:145-156`, `api/delete_team.php:33-37`, `governance/manage_leaders.php:63,76`, `admin/centers.php:323-327,897-904`

### Observed behavior

Several write paths move a Team to a different `centers` row, or delete a Team, without checking or updating the Risks owned by that Team:

- `api/save_team.php:34` updates `team.center_id` only.
- `api/save_center_simple.php:98-104` moves selected Teams to a Center and unassigns others.
- `api/save_center.php:145-156` performs the same update.
- `governance/manage_leaders.php:63` moves a Team.
- `api/delete_team.php:33-37` deletes role scopes and the Team, with no check for `risks.team_id`.
- `governance/manage_leaders.php:76` deletes the Team directly.

The current local invariant is clean:

```text
risk_center_team_mismatch = 0
risk_orphan_team = 0
```

But the code permits it to become invalid.

### Expected behavior

- Moving a Team must either:
  - update `risks.center_id` (and risk-code/prefix state as required) in the same transaction, or
  - be blocked when the Team has Risks and requires an explicit migration.
- Deleting a Team with Risks must be blocked or require an explicit reassignment workflow.
- `risks.center_id` must remain derived from `team.center_id`.
- RBAC CENTER scopes must not silently disagree with the resolver’s Team→Center mapping.

### Reproduction scenario (safe design, not executed)

1. In a transaction, select a Team with Risks, for example Team 41.
2. Update `team.center_id` to a different Center.
3. Observe `risks.center_id` for Team 41 still points to the old Center.
4. Observe the resolver now treats the Risks as belonging to the new Center, while RBAC CENTER scope and risk codes still use the old Center.
5. Roll back; do not execute on real data.

### Evidence

- Source code paths above.
- Current `risks.center_id` and `team.center_id` are consistent only because no such move occurred after the migration.
- The new resolver uses `team.center_id`; RBAC uses `risks.center_id`; these can diverge.

### Impact

- Organizational filtering and RBAC can disagree.
- A new Center Director may not see Risks that the resolver says belong to their Center; the old Center may still see them.
- Risk codes/prefixes become stale.
- Deleting a Team can orphan `risks.team_id`; the resolver no longer displays those Risks under any Team/Department.
- This is a destructive data-integrity hazard and a security-scope inconsistency.

### Recommended remediation

1. Create a single transactional Team/Center move service.
2. On a Team move, update `risks.center_id` and affected risk-code/prefix data, or block the move if Risks exist.
3. On Team delete, block if `risks.team_id` references the Team, or require an explicit reassignment.
4. Update all write paths (`api/save_team`, `api/save_center`, `api/save_center_simple`, `manage_leaders`, `admin/centers`) to use the service.
5. Add invariant checks and tests.

### Required regression test

- Move a Team with Risks in a test transaction → `risks.center_id` must update or move must fail.
- Delete a Team with Risks → must fail with a clear message.
- Delete an unused Team → succeeds.
- Move a Team with no Risks → succeeds.
- `risks.center_id = team.center_id` invariant after every path.

---

## F-04 — Migration 135 mixes schema migration with environment-specific ID mapping and is not production-portable

**Severity:** High  
**Status:** CONFIRMED (source-level; migration not re-run in this audit)  
**Affected files:** `database/migrations/135_organization_hierarchy.sql`, `scripts/apply_migration_135.php`  
**Relevant functions:** Apply script migration/backfill/validation  
**Line references:** SQL lines 9-26; script lines 58-91, 93-159

### Observed behavior

- The schema change and local data mapping are in one migration.
- Mapping uses hardcoded Center IDs:

  ```sql
  UPDATE centers SET unit_type = 'BLOCK' WHERE id IN (11, 12);
  UPDATE centers SET parent_center_id = 12 WHERE id IN (1,2,3,4,6,7,8,9,10);
  UPDATE centers SET parent_center_id = 11 WHERE id IN (19,20,21,22);
  ```

- The apply script does not verify that IDs 11/12 are actually IT/Data before updating.
- On rerun, if columns exist, it reports “mapping left unchanged” and does not reapply mapping.
- If the initial DDL succeeds but the mapping updates fail, a rerun can leave all Centers as `CENTER` with no BLOCKs; the script still reports completion (`blocks=0`).

### Expected behavior

- Schema migration must be separate from environment-specific data mapping.
- Mapping must be reviewed and validated against names/prefixes or an explicit mapping manifest.
- The script must fail if expected records are missing, duplicated or changed.
- A partial migration must be detectable and recoverable.
- Production IDs must never be assumed from local IDs.

### Reproduction scenario (do not execute on production)

1. Use a database where Center IDs 11/12 are unrelated units.
2. Run the migration/apply script.
3. IDs 11/12 become BLOCKs and unrelated Centers become their children.
4. The script reports success because the SQL executed.

### Evidence

- SQL lines 16-26.
- Script lines 58-91: existence check only; no identity verification.
- Script lines 147-159: reports `blocks` but does not fail when `blocks = 0`.
- Implementation report itself states local IDs must not be assumed to match production.

### Impact

- Misclassification of production organizational data.
- Wrong hierarchy, wrong filtering, wrong RBAC alignment, wrong risk-code relationships.
- High deployment risk.

### Recommended remediation

1. Split schema migration from data mapping.
2. Create a reviewed mapping manifest with expected `id`, `name`, `prefix`, `unit_type`, `parent`.
3. Add preflight validation:
   - expected ID exists;
   - name/prefix matches;
   - expected parent exists and is BLOCK;
   - no duplicates;
   - at least one BLOCK.
4. Fail closed on mismatch; support `--dry-run`.
5. Make partial DDL recovery explicit.

### Required regression test

- Dry-run against a production-like fixture with different IDs → must fail safely.
- Missing expected Center → fail.
- Duplicate/renamed Center → fail.
- Correct mapping → apply and validate.
- Rerun after full apply → no changes.
- Rerun after partial mapping failure → detect and repair or fail clearly.

---

## F-05 — Risk deletion leaves operational related records in non-FK tables

**Severity:** High  
**Status:** CONFIRMED (source and schema; no real deletion executed)  
**Affected files:** `includes/functions.php`, `includes/functions.php` `$junction_config`  
**Relevant functions:** `delete_risk_core()`, `cleanup_after_delete()`, `delete_risks_transactional()`  
**Line references:** `includes/functions.php:102-133` (`$junction_config`), `17313-17367` (`delete_risk_core`), `17440-17446` (post-commit cleanup), `24302-24335` (`cleanup_after_delete`)

### Observed behavior

`delete_risk_core()` deletes:

- closures
- comments
- files
- management reviews
- mitigations
- risk_scoring
- risks
- risk_scoring_history
- residual_risk_scoring_history

FK cascades delete:

- `risk_team_relations`
- `risk_review_snapshots`

Post-commit cleanup handles only configured junctions:

- `risk_to_additional_stakeholder`
- `risk_to_location`
- `risk_to_team`
- `risk_to_technology`
- `risks_to_asset_groups`
- `risks_to_assets`
- tags
- `mitigation_to_controls`
- `mitigation_to_team`

Many operational risk-related tables have `risk_id` columns but no FK and are not cleaned:

- `review_cycle_risks`
- `review_cycle_risk_approvals`
- `risk_controls`
- `risk_versions`
- `approvals`
- `risk_approvals`
- `risk_approval_history`
- `current_risk_scoring_history`
- `target_risk_scoring_history`
- various CE tables

### Evidence — existing local orphans

Read-only SQL found:

| Table | Orphan rows |
|---|---:|
| `review_cycle_risks` | 2 |
| `risk_controls` | 200 |
| `risk_versions` | 91 |
| `risk_approvals` | 11,762 |
| `risk_approval_history` | 5,655 |

Some tables may be intentionally historical, but `review_cycle_risks` and `risk_controls` are operational relationships. The deletion path creates/continues these orphans.

### Expected behavior

- Every operational relationship must be deleted, archived, or protected by FK/retention policy.
- Deletion must be blocked if a Risk is part of a Review Cycle, or the cycle membership must be explicitly removed with audit.
- Historical tables must have an explicit retention policy and never be confused with live relationships.

### Reproduction scenario

1. Insert a synthetic Risk with a `review_cycle_risks` row and a `risk_controls` row in a dedicated test transaction.
2. Call `delete_risk_core()`.
3. Observe the Risk is gone but the relationship rows remain.
4. Roll back; do not execute on real data.

### Impact

- Broken Review Cycle views and counts.
- Broken control-coverage/reporting joins.
- Orphan records accumulate after every deletion.
- Data-integrity and reporting drift.

### Recommended remediation

1. Define a deletion dependency map and retention policy.
2. For operational relationships, add FK cascades or explicit deletes inside the same transaction.
3. For historical/audit tables, retain intentionally and document that `risk_id` is historical, not a live FK.
4. Add validation queries/reporting for orphans.
5. Do not rely on post-commit global orphan cleanup for operational relationships.

### Required regression test

- Synthetic Risk + review cycle membership → membership removed or deletion blocked.
- Synthetic Risk + control relationship → relationship removed.
- Historical tables → retention behavior explicitly asserted.
- No new orphans after delete.

---

## F-06 — Post-commit cleanup and audit logging are not transactional and have no persistent recovery

**Severity:** Medium  
**Status:** CONFIRMED (source-level; no failure injection)  
**Affected files:** `includes/functions.php`  
**Relevant functions:** `delete_risks_transactional()`, `cleanup_after_delete()`, `write_log()`  
**Line references:** `includes/functions.php:17412-17465`, `includes/functions.php:16170-16203`, `includes/functions.php:24302-24335`

### Observed behavior

- Core Risk deletion commits first.
- `cleanup_after_delete()` runs on a separate connection after commit.
- Cleanup failure is caught and only written to `error_log`.
- Customization cleanup failure is caught and only logged.
- `write_log()` is called after commit and is **not** caught.
- `write_log()` opens a separate connection and executes an INSERT.
- There is no persistent cleanup status, retry job, per-Risk failure tracking, or administrative “incomplete cleanup” view.

### Expected behavior

- A committed deletion must have a durable cleanup/audit state.
- Audit failure must be visible to administrators and retryable.
- A deletion must not be reported as failed after the core rows are permanently gone unless the UI clearly distinguishes “deleted but audit/cleanup incomplete.”
- Cleanup should be idempotent and tracked per Risk.

### Reproduction scenario (safe design)

1. Simulate an audit insert failure after core commit (for example, a temporary DB permission/connection failure).
2. Observe the Risk is deleted but the request errors and no audit record exists.
3. Retry the request; the Risk is no longer in the allowed set, so it cannot be retried normally.

### Evidence

- `delete_risks_transactional()` lines 17440-17463.
- `cleanup_after_delete()` opens its own connection line 24310.
- `write_log()` has no try/catch and no return status lines 16170-16203.

### Impact

- Deletion can be committed without an audit trail.
- Junction/customization cleanup can be incomplete with only a log line.
- User may see an error after irreversible deletion.
- No administrative recovery path.

### Recommended remediation

1. Add a durable `risk_delete_jobs`/audit-outbox state with status per Risk.
2. Run cleanup/audit idempotently under a retry worker.
3. Catch audit failures and return a distinct “deletion committed, audit pending” result.
4. Expose an admin report for incomplete cleanup.
5. Add failure-injection tests.

### Required regression test

- Core commit + audit failure → Risk deleted, pending audit visible, retry succeeds.
- Cleanup failure → pending cleanup visible, retry idempotent.
- No duplicate audit entries on retry.

---

## F-07 — TOCTOU between authorization/filter validation and deletion

**Severity:** Medium  
**Status:** CONFIRMED (source-level; race not executed)  
**Affected files:** `admin/delete_risks.php`, `includes/functions.php`  
**Relevant functions:** `get_delete_risk_filtered_ids()`, `delete_risks_transactional()`, `delete_risk_core()`  
**Line references:** `admin/delete_risks.php:77-93`, `includes/functions.php:14021-14039`, `includes/functions.php:17313-17355`, `includes/functions.php:17412-17427`

### Observed behavior

1. `get_delete_risk_filtered_ids()` runs before the deletion transaction.
2. The controller compares posted IDs with that precomputed set.
3. `delete_risks_transactional()` starts a transaction later.
4. `delete_risk_core()` deletes by `id` only.
5. No rows are locked, and no filter/RBAC condition is reapplied inside the transaction.

### Expected behavior

- Revalidate or lock the Risk rows inside the same transaction.
- Reapply the organizational filter and RBAC scope to the DELETE/conditional SELECT.
- Fail/retry if the current scope no longer matches.

### Reproduction scenario (do not execute concurrently on real data)

```text
Request A: validates Risk 100 under Team 41.
Request B: reassigns Risk 100 to Team 99.
Request A: deletes Risk 100 using the previously validated ID.
```

Risk 100 is deleted even though its current Team no longer matches Request A’s filter.

### Evidence

Source paths above. The deletion has no `WHERE team_id IN (...)` or `WHERE center_id IN (...)` condition; it is `DELETE FROM risks WHERE id=:id`.

### Impact

- A concurrent Team reassignment or RBAC change can cause deletion outside the current selected scope.
- Current admin-only page limits authorization severity; if page access is broadened, severity becomes High.
- Also affects correctness of destructive batch operations.

### Recommended remediation

1. Start transaction first.
2. Lock candidate rows with `SELECT ... FOR UPDATE` using the full filtered/RBAC condition.
3. Or use a conditional delete/join that reapplies the filter and verifies affected rows.
4. Reject on row-count mismatch.
5. Add concurrency tests.

### Required regression test

- Two-transaction race: validate, reassign, delete → deletion must not proceed if current scope no longer matches.
- Concurrent RBAC scope change → deletion must revalidate.
- Batch with one changed ID → entire batch rejected/rolled back.

---

## F-08 — Risk filter queries lack supporting indexes and materialize the full authorized ID set

**Severity:** Medium  
**Status:** CONFIRMED (local EXPLAIN; production scale not tested)  
**Affected files:** `includes/functions.php`, database indexes  
**Relevant functions:** `build_delete_risk_filter_where()`, `get_delete_risk_filtered_ids()`, `get_delete_risk_table()`  
**Line references:** `includes/functions.php:13952-14013`, `14021-14039`, `14083-14130`

### Observed behavior

`EXPLAIN` on local data:

```text
center2 count: type=ALL, key=NULL, rows=611
IT_all count:  type=ALL, key=NULL, rows=611
center2 page:  type=index, key=PRIMARY, rows=100
IT_all page:   type=index, key=PRIMARY, rows=100
```

No indexes were found on `risks.team_id` or `risks.center_id`.

`get_delete_risk_filtered_ids()` fetches every authorized matching ID into PHP before deletion. This is 598 locally but unbounded in production.

### Expected behavior

- Filter predicates should use indexes.
- Count and deletion-authorization queries should not necessarily materialize all IDs.
- Large organizational selections should remain responsive.

### Impact

- Slow count/filter on large Risk tables.
- Admin page timeout or memory pressure.
- Larger attack surface for accidental heavy queries.
- Local 598-row data is not evidence of production performance.

### Recommended remediation

1. Run production-like `EXPLAIN` before adding indexes.
2. Consider composite indexes such as `(team_id, id)` and `(center_id, id)` based on plans.
3. Avoid fetching all IDs when a conditional delete/membership query can be used.
4. Add query timeout/guardrails.
5. Test with synthetic large datasets.

### Required regression test

- `EXPLAIN` shows index use for team/center filters.
- Large selection count/page query meets agreed SLA.
- No full-table scan for the primary filter.

---

## F-09 — Potential HTML-attribute injection in JavaScript-built optgroup label

**Severity:** Low  
**Status:** PARTIALLY CONFIRMED / NEEDS BROWSER TEST  
**Affected file:** `includes/delete_risks_filters.php`  
**Relevant function:** JavaScript `buildDepartmentOptions()`  
**Line reference:** `includes/delete_risks_filters.php:340`

### Observed behavior

The JavaScript builds:

```javascript
html += "<optgroup label='" + $('<div>').text(center.name).html() + "'>";
```

`text().html()` HTML-escapes `&`, `<`, `>` but does not reliably escape a single quote for a single-quoted attribute. A Center name containing `'` can break the attribute; a crafted name could inject markup. Current data has no such Center name, and only administrators manage Centers, so exploitability is low.

### Expected behavior

Build DOM nodes with `.attr('label', center.name)` or use a quote-safe escaper.

### Impact

- Potential DOM XSS if a Center name with a single quote and HTML payload is introduced.
- Low current likelihood due admin-only data control and clean names.

### Recommended remediation

- Replace string-concatenated optgroup construction with DOM creation and `.attr()`.
- Or use an explicit attribute escaper for single-quoted attributes.

### Required regression test

- Browser test with Center names containing `'`, `"`, `<`, `>`, `&`.
- No markup injection; label displays literally.

---

## F-10 — URL round-trip edge: Center/Department parameters without `org_block_id` are filtered but not displayed

**Severity:** Low  
**Status:** CONFIRMED (source-level)  
**Affected files:** `admin/delete_risks.php`, `includes/delete_risks_filters.php`  
**Relevant functions:** `org_scope_selection_from_request()`, `render_delete_risk_filters_hierarchical()`, JavaScript `findRoot()`  
**Line references:** `includes/delete_risks_filters.php:39-45`, `289-291`, `467-478`; `includes/org_scope.php:675-688`

### Observed behavior

The backend accepts `org_center_ids[]` or `org_department_ids[]` without `org_block_id` and filters accordingly. The UI derives `selected_root` only from `org_block_id`/`unresolved`; JavaScript `findRoot('')` returns null, so the selected Center/Department is not displayed and may be lost on the next form submit.

### Expected behavior

- Infer the Division from the selected Center/Department, or reject an incomplete hierarchy selection.
- URL round-trip must preserve displayed state.

### Evidence (observed)

```text
Request: ?org_units[]=center:2
Result: Showing 1-68 of 68 matching Risks
Division <option value=''>All</option> selected = true
center:2 option selected = false
```

### Impact

- Crafted or legacy URLs show “All” while filtering a subset.
- Next form submission may drop the hidden selection.
- Not reachable through the normal UI, which always sends `org_block_id`.

### Recommended remediation

- Validate that lower-level selections include a valid Division, or infer and display the parent Division.
- Add URL round-trip tests.

### Required regression test

- `org_units[]=center:2` without block → inferred/displayed correctly or rejected.
- `org_department_ids[]=41` without block → inferred/displayed correctly or rejected.
- Refresh and resubmit preserves exact filter.

---

## F-11 — `user_to_team` orphan references and Team deletion cleanup gap

**Severity:** Low  
**Status:** CONFIRMED (read-only SQL and source)  
**Affected files:** `api/delete_team.php`, `governance/manage_leaders.php`, database `user_to_team`  
**Line references:** `api/delete_team.php:33-37`, `governance/manage_leaders.php:74-77`

### Observed behavior

`user_to_team` has 12 rows referencing deleted Team IDs 44, 45, 50, 52. Team deletion paths delete role scopes and the Team but do not run `cleanup_after_delete('team')` or explicitly delete `user_to_team`, `risk_to_team`, etc.

The new resolver does not use `user_to_team`, so organizational filtering is not directly affected. Reporting/RBAC membership consumers may still be affected.

### Expected behavior

- Team deletion must clean membership/junction rows or be blocked.
- No orphan membership references.

### Impact

- Stale reporting/membership behavior.
- Data hygiene and future migration risk.
- Not a direct regression of the new resolver.

### Recommended remediation

- Add Team delete dependency checks and cleanup.
- Add a data-cleanup migration after approval.
- Add validation queries.

### Required regression test

- Delete unused Team → all memberships/junctions removed.
- Delete Team with Risks → blocked.
- Orphan count goes to zero.

---

# D. Organization Resolver Findings

## D.1 Namespace and validation checks

| Check | Result |
|---|---|
| BLOCK ID validated against `unit_type='BLOCK'` | PASS |
| CENTER ID validated against `unit_type='CENTER'` | PASS |
| TEAM ID validated against `team` | PASS |
| BLOCK ID rejected as a Center (`center:12`) | PASS |
| Unknown Team rejected | PASS |
| Direct Team must be attached to a BLOCK | PASS |
| Self-parenting rejected by Center admin validator | PASS |
| Center parent must be BLOCK | PASS |
| Center with children cannot become a child Center | PASS |
| Invalid parent reference | PASS (FK/validation) |
| Hardcoded IDs in runtime resolver | NONE |
| Selected Center belongs to selected Division | **FAIL (F-01)** |
| Selected Department belongs to selected Center/Division | **FAIL (F-01)** |
| Invalid token mixed with valid token fails closed | **FAIL (F-02)** |

## D.2 Mandatory multi-Center / Department decision table

Actual resolver output from local IDs:

- Center A = Center 2
- Center B = Center 3
- Department A1 = Team 41
- Department B1 = Team 30
- Data Team = Team 65

| Scenario | Expected | Actual | Result |
|---|---|---|---|
| Center A only | All Teams under A | Teams 41,42,43; 68 Risks | PASS |
| Center A + Center B | Union | 10 Teams; 202 Risks | PASS |
| Center A + Department A1 | Only A1 | Team 41; 16 Risks | PASS |
| Center A + Center B + Department A1 | A1 + all B | 8 Teams; 150 Risks | PASS |
| Center A + Center B + Department A1 + Department B1 | A1 + B1 | Teams 41,30; 28 Risks | PASS |
| Center A + Center B + Department B1 | All A + B1 | Teams 41,42,43,30; 80 Risks | PASS |
| Center A + multiple Departments under A | Only selected Departments | Teams 41,42; 40 Risks | PASS |
| Department without its parent Center | Reject or explicitly normalize | Team 41; accepted | NEEDS CONTRACT CLARIFICATION |
| Department from a different Division | Reject | Team 65 added; 205 Risks | **FAIL (F-01)** |
| Duplicate Center/Department tokens | No duplicates | Deduplicated; 16 Risks | PASS |
| Block 12 + Data Center 19 | Reject | Team 61–64; 4 Risks | **FAIL (F-01)** |
| Valid Center 2 + invalid `bogus` token | Reject/zero | 68 Risks; error shown | **FAIL (F-02)** |

## D.3 Zero-risk and unresolved units

| Check | Result |
|---|---|
| Center 21 appears with 0 Risks and 3 Teams | PASS |
| Zero-Risk Teams appear in tree | PASS |
| Direct units are distinct from child-Center Teams | PASS |
| Unresolved Center 23 appears under Unresolved / Other | PASS |
| Orphan Teams grouped separately | PASS |
| Team appears under only one parent | PASS (single `team.center_id`) |
| Counts use primary `risks.team_id` | PASS |
| Counts use unrelated junctions | NO |

---

# E. Delete Security Findings

## E.1 Authentication and authorization

| Control | Status | Evidence |
|---|---|---|
| `require_admin.php` gate | PASS | `admin/require_admin.php:7-10` |
| `check_admin` RBAC gate | PASS | `includes/authenticate.php:1150-1153` |
| System-admin-only page | PASS | Non-admin CLI include exited before rendering; code `includes/page_rbac.php:22-35` |
| RBAC scope applied to candidate set | PASS | `build_delete_risk_filter_where()` applies `get_risk_scope_query_fragment()`; restricted-user test |
| Every posted ID checked | PASS with F-02 exception | Controller intersection; F-02 invalid-selection partial case |
| Single unauthorized ID rejects batch | PASS | Source and safe test |
| Duplicate/malformed IDs safe | PASS | Cast/unique/positive filtering |
| Empty `risks[]` cannot delete | PASS | Controller error |
| Missing filter broadens | By design for system admin | No active org/legacy filter = all authorized Risks |
| Posted values override server scope | NO | Filter is server-derived; POST `org_*` is not read as filter |
| Per-Risk `can_delete_risk()` check | NOT USED | Only system-admin gate; informational given current gate |

## E.2 RBAC intersection verification

Restricted TEAM-scoped users:

```text
uid 117: IT Division selected = 568; authorized result = 10
uid 121: IT Division selected = 568; authorized result = 22
```

This confirms the selected organizational scope does **not** broaden existing RBAC scope. The current page remains admin-only, so this is defense in depth.

## E.3 Posted-ID validation

- The controller computes the full filtered/authorized ID set.
- Every posted ID must be present.
- A single ID outside the set rejects the entire request.
- A simulated posting of a nonexistent/out-of-filter ID produced the rejection message and left `risks = 598`.
- **Exception:** F-02 means an invalid active organizational filter can still produce a valid subset, so posted IDs from that subset are accepted.

## E.4 CSRF

Verified by code inspection and safe library test:

```text
missing token  -> REJECT
invalid token  -> REJECT
valid token    -> PASS
```

Evidence:

- `include_csrf_magic()` at `includes/functions.php:23169-23227`.
- `csrf_init()` calls `csrf_check()` for POST at `vendor/simplerisk/csrf-magic/csrf-magic.php:422-430`.
- `csrf_check()` returns true for non-POST and validates POST tokens at `vendor/simplerisk/csrf-magic/csrf-magic.php:165-190`.
- `csrf-magic.js` appends the hidden token to POST forms at `vendor/simplerisk/csrf-magic/csrf-magic.js:115-128`.
- No alternate GET deletion path exists in `admin/delete_risks.php`.

**No CSRF defect found.**

## E.5 TOCTOU

Confirmed source-level weakness, see F-07. Validation and deletion are separated; no row locking or condition reapplication.

## E.6 Transaction boundary

- Core Risk rows are inside a transaction (`delete_risks_transactional` lines 17421-17428).
- `review_cycle_risks`, `risk_controls`, etc. are outside the deletion dependency map (F-05).
- Junction/customization/audit are post-commit (F-06).
- A core failure rolls back the core batch.
- A post-commit failure cannot roll back the irreversible deletion.

---

# F. Data Integrity Findings

## F.1 Risk deletion dependency map

| Dependency | Handling | Transaction | Notes |
|---|---|---|---|
| `risks` | Deleted | Inside | Core |
| `closures` | Deleted | Inside | |
| `comments` | Deleted | Inside | |
| `files` | Deleted | Inside | `content` BLOB; no filesystem file |
| `mgmt_reviews` | Deleted | Inside | |
| `mitigations` | Deleted | Inside | |
| `risk_scoring` | Deleted | Inside | |
| `risk_scoring_history` | Deleted | Inside | |
| `residual_risk_scoring_history` | Deleted | Inside | |
| `risk_team_relations` | FK cascade | Inside | |
| `risk_review_snapshots` | FK cascade | Inside | |
| `risk_to_team` | Cleanup after commit | After commit | No FK |
| `risk_to_location` | Cleanup after commit | After commit | No FK |
| `risk_to_technology` | Cleanup after commit | After commit | No FK |
| `risk_to_additional_stakeholder` | Cleanup after commit | After commit | No FK |
| `risks_to_assets` | Cleanup after commit | After commit | No FK |
| `risks_to_asset_groups` | Cleanup after commit | After commit | No FK |
| tags | Cleanup after commit | After commit | |
| `mitigation_to_controls` | Cleanup after commit | After commit | |
| `mitigation_to_team` | Cleanup after commit | After commit | |
| `review_cycle_risks` | **Not handled** | N/A | No FK; 2 local orphans |
| `review_cycle_risk_approvals` | **Not handled** | N/A | No FK |
| `risk_controls` | **Not handled** | N/A | 200 local orphans |
| `risk_versions` | **Not handled** | N/A | 91 local orphans; retention unclear |
| `approvals` / `risk_approvals` / `risk_approval_history` | **Not handled** | N/A | 11,762 / 5,655 local orphans; retention unclear |
| `current_risk_scoring_history` / `target_risk_scoring_history` | **Not handled** | N/A | Historical; retention unclear |
| CE tables | **Not handled** | N/A | Many `risk_id` columns, no FK |
| `audit_log` | Retained intentionally | N/A | 265,314 historical risk IDs; audit retention |
| `user_to_team` | Not part of Risk delete | N/A | 12 orphan memberships from Team deletes |

## F.2 Existing orphan evidence

Read-only SQL:

```text
review_cycle_risks  = 2
risk_controls       = 200
risk_versions       = 91
risk_approvals      = 11762
risk_approval_history = 5655
user_to_team        = 12
```

Not all are necessarily defects; historical/audit tables may intentionally retain `risk_id`. But `review_cycle_risks` and `risk_controls` are operational and should not accumulate silently.

## F.3 Audit Trail

- Successful deletion attempts write one `audit_log` row per Risk after commit.
- `write_log()` has no try/catch and no return status.
- If audit insertion fails after commit, the deletion is committed but the request errors and no audit is written.
- Retry is blocked because the Risk is no longer in the allowed set.
- No persistent audit-pending state.

## F.4 Cleanup reliability

- Cleanup is idempotent in intent but has no durable status or retry.
- Failures go only to `error_log`.
- No admin console for incomplete cleanup.
- `customization_extra()` is disabled locally; when enabled, its cleanup is also post-commit.

---

# G. Migration and Data Findings

## G.1 Local mapping and counts

| Item | Value |
|---|---:|
| `centers` | 16 |
| `BLOCK` | 2 (IDs 11, 12) |
| `CENTER` | 14 |
| Unresolved Centers | 1 (ID 23) |
| `team` | 57 |
| `risks` | 598 |
| `risk_to_team` | 598 |
| `risk_team_relations` | 0 |

Mapping:

- IT Centers 1,2,3,4,6,7,8,9,10 → parent 12.
- Data Centers 19,20,21,22 → parent 11.
- Center 23 → parent NULL, unresolved.
- Team 51 → direct unit under 12.
- Team 53 → direct unit under 11.

Invariant checks passed:

```text
invalid unit_type = 0
BLOCK with parent = 0
self-parent = 0
invalid parent FK = 0
team invalid center FK = 0
risk orphan team = 0
risk orphan center = 0
risk center/team mismatch = 0
```

## G.2 Production portability

**NOT READY.** The migration hardcodes local IDs. Production IDs may differ. The script does not verify names/prefixes before classification. This must be treated as a deployment blocker (F-04).

## G.3 Idempotency and partial failure

- Full rerun is safe by code inspection: columns exist → mapping skipped; FK checked.
- Partial DDL/mapping failure is not safely detected/repaired.
- The script can report success with `blocks=0`.
- The migration was **not re-run during this audit**.

## G.4 Rollback safety

- `135_organization_hierarchy_rollback.sql` drops the FK, index and both columns.
- If new code remains deployed, pages/APIs referencing these columns will fail.
- Rollback must be coordinated with code rollback.
- `backup_centers_before_135.sql` contains `DROP TABLE`/`CREATE TABLE`; restoring it requires downtime/FK handling and is an emergency option.

## G.5 Center 23

Center 23 remains unresolved:

- Name: “Trung tâm Thanh toán và tài trợ thương mại - Khối Vận hành”
- 3 Risks under Team 65
- Visible under Unresolved / Other
- Not assigned to IT or Data

This is correct until the business owner confirms whether it belongs to a new BLOCK or is stand-alone.

## G.6 `user_to_team`

12 orphan rows reference deleted Team IDs 44, 45, 50, 52. The new resolver does not use this table, so organizational filtering is unaffected. Reporting/membership consumers may still be affected. Team deletion paths do not clean the table.

---

# H. UI and Performance Findings

## H.1 Cascading UI

Source-level behavior:

- Division change rebuilds Level 2 and clears lower selections.
- Center selection rebuilds Level 3.
- All Division clears/disables lower levels.
- Unchecking All Division re-enables lower levels.
- Multiple Centers/Departments are supported.
- Zero-risk Centers/Teams are rendered.
- Direct units are at Level 2.
- Unresolved units are under Unresolved / Other.
- Normal URL state restoration works for block + units + departments.
- Legacy `team_id[]` displays a legacy notice and hidden fields.

**Interactive browser behavior is NOT VERIFIED.** No authenticated browser session was available; no browser test is claimed.

## H.2 UI defects

- F-01: crafted cross-Division selections are displayed with no coherence error.
- F-02: invalid token + valid token shows an error but still displays/deletes the valid subset; page 2 drops the invalid token.
- F-09: potential single-quote attribute injection in JS optgroup label.
- F-10: lower-level-only URL filters are not displayed/restored.
- Browser Back/Forward and responsive layout are NOT TESTED.

## H.3 Pagination

Verified via authenticated CLI render:

| Scenario | Result |
|---|---|
| IT Division all | `1-100 of 568`, 100 rows |
| IT page 6 | `501-568 of 568`, 68 rows |
| Center 2 | 68 rows |
| Center 2 + Team 41 | 16 rows |
| Data all | 27 rows |
| Data Center 21 | 0 results, still visible |
| Unresolved | 3 rows |
| Legacy Team 41 | 16 rows |

Ordering is `r.id DESC`; page numbers are clamped to `>=1` and `<= total_pages`; filters are preserved in page links. Count and page query are separate, so concurrent updates can make the total and rows inconsistent briefly (low impact).

## H.4 SQL / performance

EXPLAIN:

```text
center2 count: type=ALL, key=NULL, rows=611
IT_all count:  type=ALL, key=NULL, rows=611
center2 page:  type=index, key=PRIMARY, rows=100
IT_all page:   type=index, key=PRIMARY, rows=100
```

- No indexes on `risks.team_id` or `risks.center_id`.
- `get_delete_risk_filtered_ids()` materializes all matching IDs.
- `count` and page queries are separate.
- `COUNT(*)` is appropriate because the count query has no joins; the page query avoids duplicate Risks with a scalar subquery.
- Large `IN (...)` lists are generated server-side with integer casts and placeholders.

Production performance is not established by 598 local Risks.

---

# I. Test Results

## Environment

- Application: `mbrisk-web`, PHP 8.3.30
- Database: `mbrisk-db`, MariaDB 10.11.16, `mbriskdata`
- Project: `/Users/code_prj/mbrisk/code-mbrisk`

## Executed tests

### PHP syntax — PASS

```bash
docker exec mbrisk-web php -l /var/www/simplerisk/<file>
```

16 modified/new PHP files passed. Result: `LINT: PASS (16 files)`.

### Organization resolver test — PASS

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/org_scope_test.php
```

Result: **92 checks, 0 failures**.

Coverage: BLOCK/CENTER/TEAM namespace, every local BLOCK/Center/Team, duplicate tokens, invalid IDs, empty selection, baseline counts, Center+Department narrowing.

### Delete filter safety test — PASS

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/delete_risks_filter_test.php
```

Result: **13 checks, 0 failures**.

Coverage: IT/Data counts, direct units, Center 2, Center+Department narrowing, legacy `team_id[]`, empty active filter zero, no-filter 598, cross-filter rejection, in-filter acceptance, RBAC subset.

### Transactional delete-core test — PASS

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/delete_risk_core_transaction_test.php
```

Result: **PASS**.

- Synthetic Risk inserted inside a transaction.
- `delete_risk_core()` removed it inside the transaction.
- Rollback persisted no synthetic Risk.
- No real Risk was deleted.
- Side effect: `risks` AUTO_INCREMENT gap; no business row.

### CSRF library test — PASS

```bash
docker exec mbrisk-web php -r '...csrf_check(false)...'
```

Result:

```text
missing=REJECT
invalid=REJECT
valid=PASS
```

### Database integrity checks — PASS/observations

```text
centers=16, teams=57, risks=598, risk_to_team=598
BLOCK=2, CENTER=14
invalid_unit_type=0
block_with_parent=0
self_parent=0
invalid_parent_fk=0
team_invalid_center_fk=0
team_null_center=0
risk_orphan_team=0
risk_orphan_center=0
risk_center_team_mismatch=0
user_to_team_orphan=12
review_cycle_risks_orphan=2
risk_controls_orphan=200
risk_versions_orphan=91
risk_approvals_orphan=11762
risk_approval_history_orphan=5655
```

### Query plans — PASS as measurements, findings as F-08

```text
center2 count: type=ALL, key=NULL, rows=611
IT_all count:  type=ALL, key=NULL, rows=611
```

### Authenticated CLI page render — PASS for server-side behavior

Synthetic admin session used; no real deletion performed.

| Scenario | Result |
|---|---|
| IT all | `1-100 of 568`, 100 rows |
| IT direct | `1-22 of 22` |
| Center 2 | `1-68 of 68` |
| Center 2 + Dept 41 | `1-16 of 16` |
| Data all | `1-27 of 27` |
| Data Center 21 | `0-0 of 0`, unit visible |
| Unresolved | `1-3 of 3` |
| Legacy Team 41 | `1-16 of 16` |
| Invalid root | `0-0 of 0` |
| IT page 6 | `501-568 of 568`, 68 rows |
| Invalid token + Center 2 | error shown **and** 68 rows (F-02) |
| IT block + Data Center 19 | 4 rows, no error (F-01) |

### Non-admin page gate — PASS

A CLI include with a non-admin session exited before rendering. The system-admin gate remains in place.

## Not executed / not verified

| Test | Status | Reason |
|---|---|---|
| Migration 135 / rollback | NOT RUN | Prohibited in this audit. |
| Valid deletion of real Risks | NOT RUN | Destructive; prohibited. |
| Concurrent TOCTOU race | NOT RUN | Destructive/concurrent business-data mutation. |
| Center save/delete end-to-end | NOT RUN | Would modify organizational data. |
| Interactive browser UI, Back/Forward, responsive | NOT VERIFIED | No authenticated browser session; CLI HTML render only. |
| Full project test suite | NOT RUN | Only targeted tests were executed. |
| Production-scale performance | NOT TESTED | Local 598-Risk dataset only. |
| Failure-injection for audit/cleanup | NOT TESTED | No safe failure harness in this audit. |

---

# J. Prioritized Remediation Plan

## P0 — Security and data-integrity blockers

### P0-1 — Enforce organizational coherence and fail-closed validation

**Findings:** F-01, F-02  
**Files:** `includes/org_scope.php`, `includes/functions.php`, `admin/delete_risks.php`  
**Expected behavior:** Any selected Center/Direct Unit/Department must belong to the selected Division/Center; any invalid token makes the entire active filter return zero and blocks deletion.  
**Acceptance criteria:**
- IT block + Data Center → rejected/zero.
- Center 2 + Team 65 → rejected/zero.
- Center 2 + bogus → zero, no deletion, no pagination into sanitized subset.
- Valid multi-Center/Department scenarios still pass.
**Regression tests:** Cross-division matrix, mixed invalid/valid, pagination state.

### P0-2 — Protect Risk ownership invariants on Team/Center writes and Team deletes

**Findings:** F-03, F-11  
**Files:** `api/save_team.php`, `api/save_center.php`, `api/save_center_simple.php`, `api/delete_team.php`, `governance/manage_leaders.php`, `admin/centers.php`  
**Expected behavior:** Move/delete operations either update affected `risks.center_id`/risk-code state in one transaction or are blocked when Risks exist; Team delete cleans memberships/junctions.  
**Acceptance criteria:**
- No move of a Team with Risks without updating Risks or blocking.
- No Team delete with Risks.
- `risk_center_team_mismatch = 0` after all tests.
- `user_to_team` orphans not increased.
**Regression tests:** Move with/without Risks, delete with/without Risks, invariant queries.

### P0-3 — Separate migration schema from environment-specific mapping and validate identities

**Finding:** F-04  
**Files:** `database/migrations/135_organization_hierarchy.sql`, `scripts/apply_migration_135.php`  
**Expected behavior:** Schema migration is generic; a reviewed mapping manifest verifies IDs/names/prefixes before update; partial states fail clearly.  
**Acceptance criteria:**
- Dry-run against production-like fixture passes.
- Wrong/missing/renamed Centers fail safely.
- No hardcoded local IDs in generic schema migration.
- Rerun after partial mapping detects/repairs or fails.
**Regression tests:** Fixture matrix and preflight tests.

### P0-4 — Define and implement deletion dependency/retention policy

**Finding:** F-05  
**Files:** `includes/functions.php`, `$junction_config`, migration/cleanup scripts  
**Expected behavior:** Operational relations (`review_cycle_risks`, `risk_controls`, etc.) are deleted/blocked in the same transaction; historical/audit tables have explicit retention.  
**Acceptance criteria:**
- Synthetic Risk with cycle/control relations leaves no operational orphan.
- No new orphans in validation queries.
- Historical retention policy documented.
**Regression tests:** Synthetic relationship deletion inside rollback-safe transaction; orphan queries.

## P1 — Functional correctness and deployment blockers

### P1-1 — Durable cleanup/audit recovery

**Finding:** F-06  
**Files:** `includes/functions.php`, deletion controller, admin monitoring  
**Expected behavior:** Persistent deletion job/outbox, retry worker, admin status, distinct “deleted but audit pending” result.  
**Acceptance criteria:** Failure injection leaves retryable pending state; no duplicate audit; user message truthful.
**Regression tests:** Audit/cleanup failure injection and retry.

### P1-2 — Transactional revalidation and locking

**Finding:** F-07  
**Files:** `admin/delete_risks.php`, `includes/functions.php`  
**Expected behavior:** Lock/revalidate candidate rows inside the transaction; conditional delete with full filter; reject on row-count mismatch.  
**Acceptance criteria:** Concurrent Team reassignment cannot delete outside current scope.
**Regression tests:** Two-transaction race and batch mismatch.

### P1-3 — Browser UAT

**Findings:** F-01/F-02 UI symptoms, F-09/F-10, UI not verified  
**Files:** `admin/delete_risks.php`, `includes/delete_risks_filters.php`  
**Expected behavior:** All 13 UI scenarios in the task pass in an authenticated browser.  
**Acceptance criteria:** Division/Center/Department cascade, All Division, reset, multi-select, reload, page 2, back/forward, zero-risk, empty department, stale URL.  
**Regression tests:** Browser automation or documented UAT checklist with screenshots.

## P2 — Performance and maintainability

### P2-1 — Index and query-plan optimization

**Finding:** F-08  
**Files:** database indexes, `includes/functions.php`  
**Expected behavior:** Index-supported team/center filters; avoid full authorized-ID materialization.  
**Acceptance criteria:** `EXPLAIN` uses indexes; large-scope SLA met; no full scan for primary filter.
**Regression tests:** Plan snapshots and load tests.

### P2-2 — Safer DOM construction

**Finding:** F-09  
**Files:** `includes/delete_risks_filters.php`  
**Expected behavior:** Use `.attr()`/DOM nodes for optgroup labels.  
**Acceptance criteria:** Names with quotes/markup render literally; no injection.
**Regression tests:** Browser test with hostile names.

### P2-3 — URL round-trip normalization

**Finding:** F-10  
**Files:** `includes/delete_risks_filters.php`, `includes/org_scope.php`  
**Expected behavior:** Infer or reject lower-level-only selections; preserve exact state.  
**Acceptance criteria:** Center/Department-only URLs display correctly or fail closed.
**Regression tests:** URL matrix and refresh/resubmit.

---

# K. Final Recommendation

1. **Can this implementation be accepted for local development?**  
   **YES WITH CONDITIONS.** It is suitable for read-only/local experimentation and normal-path UI development. Do **not** use it for destructive deletion or trust crafted organizational selections until F-01, F-02 and F-03 are fixed.

2. **Can it be accepted for UAT?**  
   **NO.** F-01 and F-02 affect the destructive filter, F-03 can corrupt Risk/Center invariants, and browser UAT has not been performed.

3. **Can it be deployed to staging?**  
   **NO.** Staging requires P0 fixes, a production-like mapping preflight for F-04, durable cleanup/audit handling for F-06, and browser UAT.

4. **Can it be deployed to production?**  
   **NO.** Production additionally requires:
   - all P0/P1 fixes;
   - a reviewed production organizational mapping;
   - no hardcoded local IDs;
   - deletion dependency/retention decisions;
   - index/performance validation;
   - verified rollback order;
   - UAT sign-off and a backup/rollback rehearsal.

5. **What must be resolved before each step?**
   - **Local dev:** F-01/F-02 guardrails; do not use destructive flows.
   - **UAT:** F-01, F-02, F-03, browser test coverage.
   - **Staging:** all P0, F-04 production-like mapping, F-06/F-07, UAT.
   - **Production:** all P0/P1, F-05 retention policy, F-08 performance validation, migration preflight, rollback rehearsal, explicit business sign-off for Center 23 and the production mapping.
