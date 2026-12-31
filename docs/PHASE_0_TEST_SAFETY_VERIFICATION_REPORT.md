# PHASE 0 TEST SAFETY VERIFICATION REPORT

**Program:** MBITRisk Sequential Remediation and Independent Verification  
**Phase:** 0 — Test Safety and Isolation Foundation  
**Date:** 2026-12-12  
**Status:** **PASS**  
**Next phase authorized:** NO — explicit user authorization required.

---

# 1. Executive Summary

Phase 0 is complete. Mutation-heavy tests are now isolated from the shared business database and use synthetic fixtures only.

Key results:

- Created a dedicated test database: `mbrisk_test123`.
- Cloned schema only; no business rows copied.
- Added a hard runtime guard that refuses to run mutation tests against `mbriskdata`.
- Replaced real Team 41 / real cycle / real Center dependencies in mutation tests with synthetic fixtures.
- Added deterministic test reset and synthetic reference seeding.
- All mutation-heavy tests pass against `mbrisk_test123`.
- Existing read-only tests pass against the shared DB.
- Shared DB now contains **0 deletion jobs** and **0 test operation audit events**.
- No application code, production schema, business Risk/Team/Center ownership, or RBAC data was changed.

Phase 0 **PASSES** all mandatory acceptance criteria.

---

# 2. Scope and Findings Addressed

| Finding | Addressed in Phase 0 |
|---|---|
| V-07 — Destructive tests use real Team 41 | YES |
| V-08 — Synthetic tests pollute shared DB | YES |
| Test infrastructure isolation | YES |
| Test artifact cleanup | YES |
| Guard against shared DB mutation | YES |

Out of scope for Phase 0:

- V-01 Team 31 restoration evidence.
- V-02 audit idempotency/concurrent retry.
- V-03 Team/Risk concurrency.
- V-04 retention/orphans.
- V-05 RBAC concurrency.
- V-06 performance.
- V-09 Team CRUD audit.
- V-10 browser UAT.

---

# 3. Initial Audit

## 3.1 Tests inspected

- `tests/team_delete_synthetic_test.php`
- `tests/team_integrity_test.php`
- `tests/delete_risks_transactional_result_test.php`
- `tests/risk_delete_retry_test.php`
- `tests/risk_delete_integrity_test.php`
- `tests/risk_delete_toctou_test.php`
- `tests/delete_risk_core_transaction_test.php`
- `tests/org_scope_test.php`
- `tests/delete_risks_filter_test.php`
- `tests/org_scope_dom_escape_test.js`

## 3.2 Problems found

1. Mutation tests used the app default `mbriskdata` connection.
2. `team_delete_synthetic_test.php:48` called `team_integrity_delete_team(41)` on the **real** Team 41.
3. `team_integrity_test.php` attempted a real Team 41 move and used real Teams 30/31/32.
4. `delete_risks_transactional_result_test.php` used real Center 2, Team 41, and review cycle 64.
5. `risk_delete_integrity_test.php` used real cycle 64 and real Team/Center IDs.
6. `risk_delete_toctou_test.php` used real Team 41/Center 2.
7. `delete_risk_core_transaction_test.php` used real Team 41/Center 2.
8. Mutation tests committed synthetic deletion jobs and Audit Trail events to `mbriskdata`.
9. No test DB guard existed.
10. The shared DB contained 13 synthetic deletion jobs and 13 corresponding test audit events from prior remediation runs.

---

# 4. Root Cause Analysis

- Test files relied on `db_open()`, which always uses `DB_DATABASE` from the application config.
- No dedicated test database was configured.
- No guard prevented destructive tests from running against the shared DB.
- Fixtures reused existing Team/Center/Risk IDs instead of creating isolated records.
- Tests that intentionally committed deletion/job/audit state had no deterministic cleanup.
- The test environment conflated read-only baseline tests with mutation-heavy tests.

---

# 5. Proposed Design

1. **Dedicated test DB:** `mbrisk_test123`, schema-only clone of `mbriskdata`.
2. **Hard guard:** mutation tests require `DB_DATABASE=mbrisk_test123`; otherwise exit 1 before any mutation.
3. **Synthetic reference seed:** minimal roles and one synthetic test user.
4. **Synthetic fixtures:** high-ID Blocks, Centers, Teams, Risks and Review Cycles.
5. **Deterministic reset:** truncate test DB tables and reseed reference data before each mutation test; reset again at test end.
6. **Refactor tests:** no real Team IDs; no shared DB commits.
7. **Shared artifact cleanup:** back up and remove only the 13 known synthetic deletion jobs and their operation-keyed audit events.

---

# 6. Files and Database Objects Changed

## New test infrastructure

| File | Purpose |
|---|---|
| `tests/test_db_bootstrap.php` | Test DB guard, reset, synthetic roles/user, fixture helpers. |

## Refactored tests

| File | Change |
|---|---|
| `tests/team_integrity_test.php` | Synthetic Block/Center/Team/Risk fixtures; test DB guard/reset. |
| `tests/team_delete_synthetic_test.php` | Synthetic Risk-owning and Risk-free Teams; no real Team 41. |
| `tests/delete_risk_core_transaction_test.php` | Synthetic Team/Center; test DB guard/reset. |
| `tests/risk_delete_integrity_test.php` | Synthetic Block/Center/Team/Risk/Cycle; no real cycle 64. |
| `tests/delete_risks_transactional_result_test.php` | Synthetic hierarchy and cycle; no real IDs. |
| `tests/risk_delete_retry_test.php` | Test DB guard/reset; synthetic job/audit. |
| `tests/risk_delete_toctou_test.php` | Synthetic hierarchy and two independent test-DB connections. |

## Database objects

- Created `mbrisk_test123` schema clone (328 schema objects; no business rows).
- Seeded only synthetic roles and one synthetic user in the test DB.
- Removed 13 known synthetic deletion jobs and their 13 operation-keyed audit events from shared `mbriskdata` after backup.

No application source, production schema, migration, RBAC, or business ownership data was changed.

---

# 7. Migration Details

No application migration was created or executed in Phase 0.

The test DB schema was cloned from the current `mbriskdata` schema using:

```bash
docker exec -e MYSQL_PWD=*** mbrisk-db mariadb-dump -umbriskuser \
  --no-data --routines --triggers --skip-comments --single-transaction \
  mbriskdata > /tmp/mbrisk_schema_only.sql

docker exec -e MYSQL_PWD=*** -i mbrisk-db mariadb -umbriskuser \
  mbrisk_test123 < /tmp/mbrisk_schema_only.sql
```

Result: 328 schema objects, 321 base tables, zero business rows.

The test DB must be refreshed schema-only after future migrations.

---

# 8. Test Environment and Safety Controls

## Test DB

- Database: `mbrisk_test123`
- Connection: application config with `DB_DATABASE=mbrisk_test123`
- Shared DB: `mbriskdata` — never targeted by mutation tests

## Guard

`tests/test_db_bootstrap.php`:

```php
if (DB_DATABASE !== 'mbrisk_test123') {
    fwrite(STDERR, "TEST SAFETY FAILURE: mutation test attempted against ...");
    exit(1);
}
```

Guard verification:

```bash
docker exec mbrisk-web php /var/www/simplerisk/tests/team_delete_synthetic_test.php
# TEST SAFETY FAILURE: mutation test attempted against 'mbriskdata'
# exit=1
```

## Reset

`test_db_reset()`:

- Guard checks DB name.
- Disables FK checks.
- Truncates all base tables in the test DB.
- Re-enables FK checks.
- Seeds only synthetic roles and synthetic user 9.

Test DB after reset:

```text
centers=0 team=0 risks=0 risk_deletion_jobs=0 audit_log=0 roles=6 user=1
```

## Shared DB protection

Phase 0 mutation tests never ran without `DB_DATABASE=mbrisk_test123`.

Shared DB after Phase 0:

```text
shared_jobs=0
shared_operation_audits=0
shared_risks=598
shared_teams=57
shared_centers=16
audit_test_risks=0
audit_test_teams=0
```

## Shared test-artifact cleanup

Backups:

```text
/tmp/phase0_risk_deletion_jobs_backup.sql
/tmp/phase0_audit_test_events_backup.sql
/tmp/phase0_test_jobs_before_cleanup.txt
```

Removed only the 13 known synthetic deletion jobs and the audit rows whose `operation_id` matched those jobs. No business Risk/Team/Center/RBAC data was touched.

---

# 9. Test Cases and Results

## Mutation tests — isolated DB

All commands used:

```bash
docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web php /var/www/simplerisk/tests/<test>.php
```

| Test | Result |
|---|---|
| `test_db_bootstrap.php` reset | PASS |
| `delete_risk_core_transaction_test.php` | PASS |
| `team_integrity_test.php` | 16 checks, 0 failures |
| `team_delete_synthetic_test.php` | 7 checks, 0 failures |
| `risk_delete_integrity_test.php` | 13 checks, 0 failures |
| `delete_risks_transactional_result_test.php` | 12 checks, 0 failures |
| `risk_delete_retry_test.php` | 7 checks, 0 failures |
| `risk_delete_toctou_test.php` | 4 checks, 0 failures |

Note: `risk_delete_retry_test.php` intentionally logs an audit insert failure (`operation_id` > 64 chars) to prove the failure path returns false and writes no partial audit event. This is expected test output, not a failure.

## Read-only tests — shared DB

| Test | Result |
|---|---|
| `org_scope_test.php` | 110 checks, 0 failures |
| `delete_risks_filter_test.php` | 23 checks, 0 failures |
| `org_scope_dom_escape_test.js` | PASS |

## Guard test — shared DB

```text
TEST SAFETY FAILURE: mutation test attempted against 'mbriskdata'
exit=1
```

PASS.

## Real-record reference search

No destructive test file contains Team 41 or another real Team ID:

```text
grep for \b41\b / Team 41 in mutation tests -> no matches
```

PASS.

---

# 10. Database Integrity Verification

## Shared `mbriskdata`

```text
jobs = 0
operation_audits = 0
risks = 598
teams = 57
centers = 16
synthetic risks = 0
synthetic teams = 0
```

## Test `mbrisk_test123` after reset

```text
centers=0 team=0 risks=0 risk_deletion_jobs=0 audit_log=0 roles=6 user=1
```

No test artifacts remain in the shared DB. The test DB is intentionally empty after each test run, with only synthetic reference data.

---

# 11. Regression Results

- Existing read-only resolver/filter tests: PASS.
- Existing mutation tests refactored and passing against test DB.
- No app source files changed.
- No migration files changed.
- No production schema/RBAC/ownership changes.
- Shared DB business counts unchanged: 598 Risks, 57 Teams, 16 Centers.

---

# 12. Independent Verification

| Verification | Result |
|---|---|
| Guard rejects shared DB | PASS (`exit=1`) |
| Test DB schema-only, no business rows | PASS |
| Test DB reset repeatable | PASS |
| Mutation tests use synthetic IDs | PASS |
| No real Team 41 in destructive tests | PASS |
| No new shared jobs/audit artifacts | PASS |
| Shared test artifacts cleaned after backup | PASS |
| Read-only tests still pass | PASS |
| PHP lint on all Phase 0 test files | PASS |

**Known out-of-scope observation:** `risk_delete_lock_authorized_ids()` currently consumes a precomputed `resolved_team_id` set. A Team move after page render can leave that set stale. This is a Phase 1 concurrency/TOCTOU input, not a Phase 0 test-safety defect. It was not fixed in Phase 0.

---

# 13. Remaining Limitations

1. The test DB is a schema clone; it must be refreshed after future migrations.
2. `test_db_reset()` truncates the isolated test DB only; it must never be pointed at `mbriskdata`.
3. Browser UAT remains out of scope for Phase 0.
4. Phase 1 concurrency defects (including stale `resolved_team_id` after Team moves) remain.
5. Phase 2 audit idempotency/concurrent retry defects remain.
6. Phase 3 Team 31 evidence limitations remain.
7. Phase 4 retention/orphan decisions remain.
8. Phase 5 RBAC/performance/browser work remains.
9. The 13 shared test jobs/audit events were removed; backups are in `/tmp` and may not survive host cleanup.

---

# 14. Acceptance Criteria Matrix

| Criterion | Status | Evidence |
|---|---|---|
| No destructive test uses Team 41 or another real Team | **PASS** | Mutation tests use synthetic 900xxx IDs; grep found no real Team references. |
| Mutation-heavy tests use isolated synthetic fixtures | **PASS** | All require `test_db_bootstrap.php`; run with `DB_DATABASE=mbrisk_test123`. |
| Shared business DB protected by explicit guard | **PASS** | Guard exits 1 against `mbriskdata`. |
| No test artifacts created in shared DB | **PASS** | Shared jobs/operation audits = 0 after Phase 0. |
| Existing read-only test suites pass | **PASS** | `org_scope_test` 110/0; `delete_risks_filter_test` 23/0. |
| Independent verification confirms isolation | **PASS** | Guard, counts, reset and test runs verified. |
| No application/schema/business changes | **PASS** | No app source/migrations changed; only test DB and synthetic artifact cleanup. |

---

# 15. Final GO/NO-GO Decision

## Phase 0 decision: **GO — PASS**

All mandatory Phase 0 acceptance criteria pass.

Phase 0 is complete. Do **not** start Phase 1 automatically. Await explicit user authorization to begin Phase 1 — Team/Risk Concurrency and Data Integrity.
