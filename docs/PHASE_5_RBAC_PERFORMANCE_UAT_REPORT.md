# PHASE 5 — RBAC REVALIDATION, PAGINATION PERFORMANCE, AND BROWSER UAT REPORT

**Program:** MBITRisk Sequential Remediation and Independent Verification  
**Phase:** 5 — V-05, V-06, V-10  
**Date:** 2026-12-14  
**Status:** **PASS** (local verification)  
**Production-scale performance:** **NOT VERIFIED** — staging condition  
**Next phase authorized:** NO — explicit user authorization required.

---

# 1. Executive Summary

Phase 5 is complete.

## V-05 — RBAC scope changes after the deletion lock

The deletion path now:

- Requires an authenticated actor.
- Locks the actor’s `role_scopes` rows at the start of the deletion transaction.
- Clears the process-local RBAC scope/permission caches.
- Builds the organization/RBAC filter from the locked scope.
- Locks the candidate Risk rows.
- Revalidates every locked Risk against the current RBAC scope before any job or deletion.
- Rejects with `REJECTED_SCOPE` if any Risk is no longer authorized.

A two-connection concurrency test proves that a concurrent scope revocation blocks on the `role_scopes` lock. A revoked scope is rejected and the Risk remains undeleted. A missing actor fails closed.

## V-06 — Division/deep pagination performance

The Delete Risks pagination now has a bounded page depth:

- Default maximum: **50 pages / 5,000 filtered Risks**.
- `DELETE_RISKS_MAX_PAGE` can override the cap in tests.
- Requests beyond the cap are clamped to the last allowed page.
- A clear warning explains the limit.
- No pagination link is generated beyond the cap.

Local `EXPLAIN`/timing evidence:

| Query | Plan | Time |
|---|---|---:|
| Division 12 count | `idx_risks_team_id_id`, rows=569 | 1.86 ms |
| Division 12 page 1 | `PRIMARY`, rows=100 | 1.14 ms |
| Center 2 count | `idx_risks_team_id_id`, rows=569 | 0.72 ms |
| Center 2 page 1 | `PRIMARY`, rows=100 | 3.30 ms |
| Division 12 deep page 6 (offset 500) | `PRIMARY`, rows=569 | 1.03 ms |

The current 598-Risk data set is small. The cap prevents unbounded deep offsets at production scale; a representative production-scale load test remains a staging condition.

## V-10 — Authenticated browser UAT

Authenticated browser UAT passed for:

- Delete Risks: Division 12 all, Center 2 + Department 41, page 2, Back/Forward.
- Team Management and Team Audit Trail.
- Deletion Recovery Jobs.
- No JavaScript console errors.
- No horizontal overflow at the tested viewport.
- No Risk deletion was executed.

---

# 2. Scope and Findings Addressed

| Finding | Severity | Phase 5 result |
|---|---|---|
| V-05 — RBAC scope changes after deletion lock | Medium | **FIXED** |
| V-06 — Division/deep pagination performance | Medium | **FIXED locally; production-scale NOT VERIFIED** |
| V-10 — Browser UAT not verified | Informational | **PASS for admin workflows** |

Out of scope for Phase 5:

- Production-scale load testing with representative data.
- Non-admin UI gate UAT (V-05 is covered by service-level concurrency tests).
- Multi-device responsive layout verification.
- Phase 6+ work.

---

# 3. Initial Audit

## 3.1 V-05 source state

`risk_delete_lock_authorized_ids()` applied the RBAC filter and locked `risks` rows, but did not lock or revalidate `role_scopes`.

A concurrent role-scope revocation after the filter was computed could allow a deletion to proceed even though the actor was no longer authorized. The page is system-admin-only today, which limits exposure, but the service now fails closed for future non-admin gates.

## 3.2 V-06 query state

The Delete Risks table uses server-side pagination:

- `COUNT(*)` for the filtered set.
- `LIMIT 100 OFFSET N` for the page.
- `ORDER BY r.id DESC`.

The count uses the covering `idx_risks_team_id_id` index. The page query uses `PRIMARY` at deep offsets. The `EXISTS` subquery on `risk_to_team` uses `risk2team_team_id`.

At 598 Risks, deep pages are cheap. At production scale, unbounded `OFFSET` values can become expensive.

## 3.3 V-10 state

Prior phases verified the Delete Risks loading regression and hierarchy filtering in the browser. Phase 5 re-ran UAT after the V-05/V-06 changes and covered the Team audit and deletion-recovery pages.

---

# 4. Root Cause / Evidence Analysis

## 4.1 V-05

- The RBAC filter was built inside the transaction, but `role_scopes` was not part of the lock set.
- A concurrent assignment deletion/update could commit after the filter was computed.
- The deletion would then proceed using stale authorization.

## 4.2 V-06

- Deep `OFFSET` pagination requires scanning/discarding rows.
- The current query can use the team index for counts but uses `PRIMARY` for deep page reads.
- Unbounded page numbers allow arbitrary offsets on large filtered sets.

## 4.3 V-10

- Browser behavior cannot be proven by CLI rendering alone.
- Cascading JS, Back/Forward, pagination, and layout need an authenticated browser session.

---

# 5. Design

## 5.1 V-05 scope lock and revalidation

1. `risk_delete_lock_user_scope(PDO $db, int $userId)`:
   - `SELECT id FROM role_scopes WHERE user_id = :uid ORDER BY id ASC FOR UPDATE`
   - Clears `__rbac_unified_scope_cache` and `__rbac_unified_perm_cache` for the user.
2. `risk_delete_revalidate_rbac_scope(PDO $db, int $userId, array $riskIds)`:
   - Builds the current scope condition with `get_risk_scope_query_fragment()`.
   - Confirms every locked Risk is still in scope.
   - Returns the out-of-scope IDs.
3. `delete_risks_transactional_result()`:
   - Rejects `actorUserId <= 0`.
   - Calls the scope lock before building the filter.
   - Calls revalidation after locking the Risks.
   - Rolls back and returns `REJECTED_SCOPE` on failure.

Lock order: `role_scopes` first, then `risks`. Concurrent scope changes wait; concurrent Risk deletions use the same order.

## 5.2 V-06 bounded pagination

- `DELETE_RISKS_MAX_PAGE` default 50; test override allowed.
- `$page_limit = min($total_pages, $max_page)`.
- Requested pages beyond the limit are clamped.
- A warning is shown when the cap is the limiting factor.
- Pagination links and the next link stop at the cap.

This is the “bounded page depth” remediation. It does not remove the count/EXISTS cost; it bounds the worst-case page offset.

## 5.3 V-10 UAT

- Manual authenticated login by the user in the visible browser.
- No credentials were seen or stored by the agent.
- UAT performed without deleting Risks or changing shared data.

---

# 6. Files Changed

| File | Change |
|---|---|
| `includes/risk_delete_integrity.php` | Added `risk_delete_lock_user_scope()`, `risk_delete_revalidate_rbac_scope()`, actor requirement, and deletion-path integration. |
| `includes/functions.php` | Bounded page depth in `get_delete_risk_table()`, cap warning, pagination limit. |
| `tests/phase5_rbac_scope_test.php` | New isolated V-05 test (8 checks). |
| `tests/phase5_pagination_test.php` | New isolated V-06 test (6 checks). |
| `PHASE_5_RBAC_PERFORMANCE_UAT_REPORT.md` | This report. |
| `docs/README.md` | Phase 5 remediation entry and operational references. |

No database migration was required for Phase 5. No schema or business data changed.

---

# 7. Migration Details

Phase 5 is code-only:

- No new table, column, index, trigger, or constraint.
- No backfill.
- No data repair.
- No change to Team 31, RBAC assignments, Risks, Teams, Centers, snapshots, or audit rows.

---

# 8. Test Environment and Safety Controls

- Isolated mutation tests: `DB_DATABASE=mbrisk_test123`.
- Synthetic user 900500 with a TEAM scope for V-05.
- Synthetic Team with 250 Risks for V-06.
- No Risk deletion in `mbriskdata`.
- Browser UAT used the user’s manually authenticated admin session; no credentials were stored by the agent.
- No shared data was changed by UAT.
- Test DB reset after each suite.
- Shared DB baseline checked after the run.

---

# 9. Test Cases and Results

## 9.1 V-05 — `phase5_rbac_scope_test.php`

Result: **8 checks, 0 failures**

| Check | Result |
|---|---|
| Role-scope lock blocks a concurrent scope revocation | PASS |
| Scoped Risk revalidates as authorized | PASS |
| Revoked scope fails revalidation | PASS |
| Revoked scope reports the affected Risk | PASS |
| Revoked scope is rejected by the deletion path | PASS |
| Revoked-scope Risk is not deleted | PASS |
| Deletion without an authenticated actor is rejected | PASS |
| Authorized scope completes the deletion | PASS |

## 9.2 V-06 — `phase5_pagination_test.php`

Result: **6 checks, 0 failures**

| Check | Result |
|---|---|
| Requested page beyond the cap is clamped | PASS |
| Bounded page renders the allowed page size | PASS |
| Bounded page shows a deep-pagination warning | PASS |
| Bounded pagination does not link beyond the cap | PASS |
| First page remains available | PASS |
| First page has no cap warning | PASS |

## 9.3 Full regression

| Test | Result |
|---|---|
| `phase5_rbac_scope_test.php` | 8 checks, 0 failures |
| `phase5_pagination_test.php` | 6 checks, 0 failures |
| `phase4_retention_test.php` | 31 checks, 0 failures |
| `team_audit_test.php` | 30 checks, 0 failures |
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
| `team31_acceptance_test.php` | 17 checks, 0 failures |
| `org_scope_test.php` | 110 checks, 0 failures |
| `delete_risks_filter_test.php` | 23 checks, 0 failures |
| `org_scope_dom_escape_test.js` | PASS |

## 9.4 PHP lint

All changed PHP files pass `php -l`:

- `includes/risk_delete_integrity.php`
- `includes/functions.php`
- `tests/phase5_rbac_scope_test.php`
- `tests/phase5_pagination_test.php`

---

# 10. Browser UAT Results

| Case | Result |
|---|---|
| Division 12 all | 100 rows, `Showing 1-100 of 568`; no `Loading...`; no console errors; no horizontal overflow |
| Center 2 + Department 41 | 16 rows, `Showing 1-16 of 16`; no errors |
| Division 12 page 2 | 100 rows, `Showing 101-200 of 568`; pagination `« 1 2 3 4 »` |
| Back to Division 12 all | 100 rows restored; no errors |
| Forward to Center 2 + Dept 41 | 16 rows restored; no errors |
| Team Management | Page renders; “Team Audit Trail” link present |
| Team Audit Trail | Page renders; “No Team audit events recorded yet.” |
| Deletion Recovery Jobs | Page renders; “No pending deletion recovery jobs.” |
| Risk deletion executed | **No** |

The cap warning was not triggered by the current 6-page data set; it is covered by the isolated V-06 test with a 2-page cap and 250 Risks.

---

# 11. Performance Evidence

Local `EXPLAIN` and timing (shared `mbriskdata`, 598 Risks):

```text
Division 12 all — COUNT
  r: idx_risks_team_id_id, rows=569, Using where; Using index
  rtt_filter: risk2team_team_id range, rows=570, Using where; Using index
  time=1.86 ms

Division 12 all — PAGE offset 0
  r: PRIMARY, rows=100, Using where
  rtt_filter: risk2team_team_id range, rows=570
  time=1.14 ms

Center 2 — COUNT
  r: idx_risks_team_id_id, rows=569
  rtt_filter: risk2team_team_id range, rows=68
  time=0.72 ms

Center 2 — PAGE offset 0
  r: PRIMARY, rows=100
  rtt_filter: risk2team_team_id range, rows=68
  time=3.30 ms

Division 12 — PAGE offset 500
  r: PRIMARY, rows=569
  rtt_filter: risk2team_team_id range, rows=570
  time=1.03 ms
```

Interpretation:

- Counts use the covering team index.
- Page reads use the primary-key order.
- The `EXISTS` subquery uses the `risk2team_team_id` index.
- The cap bounds worst-case offsets to 5,000 Risks.
- A representative production-scale load test is still required for staging.

---

# 12. Database Integrity Verification

## Shared `mbriskdata`

```text
risks = 598
teams = 57
centers = 16
role_scopes = 410
user_to_team = 624
Team 31 = Phòng CNTT miền Trung | center 3
risk_review_snapshots = 157
risk_review_snapshot_archive = 0
team_audit_log = 0
risk_controls orphans = 200 (retained by Phase 4 decision)
```

No Risk, Team, Center, RBAC, snapshot, audit, or orphan row was changed by Phase 5.

## Isolated `mbrisk_test123`

After the suite and reset:

```text
risks=0 team=0 centers=0 risk_deletion_jobs=0 audit_log=0
team_audit_log=0 risk_review_snapshot_archive=0
```

---

# 13. Independent Verification

| Verification | Result |
|---|---|
| RBAC scope rows locked before filter construction | PASS |
| RBAC caches cleared before revalidation | PASS |
| All locked Risks revalidated against current scope | PASS |
| Concurrent scope revocation blocked by the lock | PASS |
| Revoked scope rejected; Risk remains | PASS |
| Missing actor fails closed | PASS |
| Bounded page depth clamps deep requests | PASS |
| Cap warning and no beyond-cap links | PASS |
| Local EXPLAIN/timing captured | PASS |
| Admin browser UAT | PASS |
| No console errors / Back-Forward | PASS |
| No shared data changes | PASS |
| Phase 0–4 regression | PASS |

**Verification note:** This is independent source review, isolated tests, direct `EXPLAIN`/timing, and an authenticated browser UAT. It is not a third-party human audit.

---

# 14. Remaining Limitations

1. **Production-scale performance is NOT VERIFIED.** The local data set is 598 Risks; the cap test uses 250 synthetic Risks. A representative staging load test is required.
2. **Bounded depth is a UX limit.** Users cannot page beyond 5,000 filtered Risks; they must narrow the filter. The warning explains this.
3. **Non-admin browser UAT was not performed.** V-05 is covered by service-level concurrency tests; a future non-admin page gate should receive UI UAT.
4. **Responsive layout was checked at one viewport only.** Multi-device testing remains a UAT condition.
5. **The user’s manual login session remains under their control.** The agent did not store or log credentials.
6. **Phase 6 was not started.**

---

# 15. Acceptance Criteria Matrix and Final Decision

| Criterion | Status | Evidence |
|---|---|---|
| Role-scope lock before filter | **PASS** | V-05 test |
| Scope revalidation before deletion | **PASS** | V-05 test |
| Concurrent scope revocation blocked | **PASS** | Two-connection test |
| Revoked scope rejected, Risk retained | **PASS** | V-05 test |
| Missing actor fails closed | **PASS** | V-05 test |
| Bounded deep pagination | **PASS** | V-06 test |
| Cap warning and no beyond-cap links | **PASS** | V-06 test |
| Local query plan/timing | **PASS** | EXPLAIN evidence |
| Production-scale load test | **NOT VERIFIED** | Staging condition |
| Authenticated admin UAT | **PASS** | Browser evidence |
| No console errors / Back-Forward | **PASS** | Browser evidence |
| Phase 0–4 regression | **PASS** | Full suite |
| Shared DB unchanged | **PASS** | 598/57/16/410/624; Team 31 unchanged |

## Phase 5 decision: **PASS (local verification)**

V-05 is fixed and independently tested. V-06 is mitigated with bounded pagination and locally verified query plans; production-scale validation remains a staging gate. V-10 admin UAT passes.

Phase 6 has **not** been started.

Await explicit user authorization before beginning the next phase.
