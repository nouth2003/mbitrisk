# PHASE 1 TEAM/RISK CONCURRENCY AND DATA INTEGRITY VERIFICATION REPORT

**Program:** MBITRisk Sequential Remediation and Independent Verification  
**Phase:** 1 — Team/Risk Concurrency and Data Integrity  
**Date:** 2026-12-12  
**Status:** **PASS**  
**Next phase authorized:** NO — explicit user authorization required.

---

# 1. Executive Summary

Phase 1 is complete. The High-severity V-03 race between Team/Center writes and Risk creation is closed with a shared Team-row lock and in-transaction revalidation.

Key results:

- Added `SELECT ... FOR UPDATE` Team locking to Team update, Team delete, Center Team changes, and Risk creation.
- Moved Risk-count validation inside the same transaction that performs the write.
- Risk creation now reads `team.center_id` under the Team lock and inserts `risks.team_id` / `risks.center_id` from that locked value.
- Risk creation participates in an existing caller transaction (duplicate-risk) instead of committing internally.
- Preserved the pre-existing PDOException contract so duplicate-risk deadlock retry still works.
- Added independent-connection concurrency tests for Team move, Team delete, Center Team changes, multi-Team locking, caller transactions, teamless Risks, and Risk creation under a held Team lock.
- All Phase 0 isolation tests still pass; shared business data remains unchanged.
- No schema migration, RBAC change, or business-record mutation was performed.

Phase 1 **PASSES** all mandatory V-03 acceptance criteria.

---

# 2. Scope and Findings Addressed

| Finding | Severity | Phase 1 status |
|---|---|---|
| V-03 — Team/Center move/delete races with Risk creation | High | **PASS** |
| Section 5.1 — Risk creation concurrent with Team move | High | **PASS** |
| Section 5.2 — Team deletion concurrent with Risk creation | High | **PASS** |
| Section 5.3 — Center Team changes concurrent with Risk creation | High | **PASS** |

Out of scope for Phase 1:

- V-01 — Team 31 exact restoration evidence.
- V-02 — Audit idempotency and concurrent retry (Phase 2).
- V-04 — Existing operational orphans and retention policy.
- V-05 — RBAC scope changes after deletion lock.
- V-06 — Production-scale performance.
- V-07/V-08 — Already addressed in Phase 0 for the audited tests.
- V-09 — Team CRUD audit trail.
- V-10 — Authenticated browser UAT.

---

# 3. Initial Audit

## 3.1 Source paths inspected

- `includes/functions.php` — `submit_risk()` Risk creation path.
- `includes/team_integrity.php` — Team move/delete and Center Team-change service.
- `api/save_center.php` — Center update API.
- `api/save_center_simple.php` — Simplified Center update API.
- `api/save_team.php` — Team update API.
- `api/delete_team.php` — Team delete API.
- `governance/manage_leaders.php` — Team edit/delete UI path.
- `includes/risk_duplicate.php` — Caller-owned transaction and deadlock retry.

## 3.2 Confirmed defects

1. `team_integrity_validate_move()` counted Risks before `team_integrity_update_team()` started its transaction.
2. `team_integrity_delete_team()` counted Risks before its transaction and did not lock the Team row.
3. `team_integrity_validate_center_team_changes()` counted Risks before the Center save transaction began.
4. `submit_risk()` read `team.center_id` and inserted the Risk with no transaction and no Team lock.
5. A concurrent Risk insert could create `risks.center_id != team.center_id`.
6. A concurrent Risk insert could create an orphan `risks.team_id` after Team deletion.
7. Center Team changes could move a Team whose Risk count changed after pre-validation.
8. No independent-connection concurrency test covered these paths.

---

# 4. Root Cause Analysis

- Validation and write were separated by transaction boundaries.
- The Team row was not used as the serialization point.
- Risk creation did not participate in the Team write lifecycle.
- The denormalized `risks.center_id` was copied from an unlocked Team read.
- Existing tests covered sequential behavior only; they could not detect interleaving.

The correct serialization point is the `team` row: every path that changes Team ownership or creates a Risk tied to a Team must lock that Team row and revalidate inside the same transaction.

---

# 5. Proposed Design

1. **Shared Team lock helper:** `team_integrity_lock_team(PDO $db, int $teamId)` performs `SELECT value, name, center_id ... FOR UPDATE`.
2. **Transaction-scoped Risk count:** `team_integrity_risk_count_db(PDO $db, int $teamId)` counts Risks on the caller's connection.
3. **Transaction-scoped Center validation:** `team_integrity_center_exists_db(PDO $db, int $centerId)` validates the target Center on the caller's connection.
4. **Team update:** open transaction, validate Center, lock Team, re-count Risks if the Center changes, then update.
5. **Team delete:** open transaction, lock Team, re-count Risks, then delete junctions/scopes/Team.
6. **Center Team changes:** open transaction, validate Center, lock all affected Teams in ascending ID order, re-count Risks, then update mappings.
7. **Risk creation:** open (or join) a transaction, lock the primary Team, read `center_id` under the lock, validate the Center, insert the Risk, then commit only if the function owns the transaction.
8. **Preserve caller semantics:** if a caller already owns a transaction, do not commit; rethrow PDOExceptions so duplicate-risk deadlock retry still works.

Lock ordering is deterministic (ascending Team ID) for multi-Team operations, preventing deadlocks between concurrent Center saves.

---

# 6. Files and Database Objects Changed

## Application source

| File | Change |
|---|---|
| `includes/team_integrity.php` | Added `team_integrity_lock_team()`, `team_integrity_risk_count_db()`, `team_integrity_center_exists_db()`, and `team_integrity_apply_center_team_changes()`. Reworked `team_integrity_update_team()` and `team_integrity_delete_team()` to lock and revalidate inside the transaction. |
| `includes/functions.php` | `submit_risk()` now locks the primary Team row, reads `center_id` under the lock, validates the Center, inserts inside a transaction, commits only when it owns the transaction, and preserves PDOException propagation. |
| `api/save_center.php` | Calls `team_integrity_apply_center_team_changes()` inside the existing transaction before updating the Center and Team mappings. |
| `api/save_center_simple.php` | Same authoritative in-transaction Team validation. |

## Tests

| File | Change |
|---|---|
| `tests/phase1_concurrency_test.php` | New independent-connection concurrency test suite (21 checks). |

## Database objects

- No schema migration.
- No new tables, columns, indexes, or constraints.
- No business Risk/Team/Center/RBAC data changed.
- Shared DB counts unchanged: 598 Risks, 57 Teams, 16 Centers.

---

# 7. Migration Details

No application migration was created or executed in Phase 1.

The Phase 1 fix is code-only and uses existing indexes:
- `team.value` primary key for the row lock.
- `risks.team_id` index for the Risk count.

No backfill is required. Existing `risks.center_id` values are not rewritten; the fix prevents new divergence and blocks unsafe Team moves while Risks exist.

---

# 8. Test Environment and Safety Controls

- Isolated test database: `mbrisk_test123` (Phase 0 schema-only clone).
- Shared business database: `mbriskdata`.
- Mutation tests require `DB_DATABASE=mbrisk_test123`.
- `tests/test_db_bootstrap.php` resets the isolated DB and seeds only synthetic roles/user.
- All concurrency fixtures use synthetic IDs in the 900000–969999 range.
- No real Team 41, Team 30/31/32, real Center 2, or real review cycle 64 is used.
- Shared DB verification after the run: 0 deletion jobs, 0 operation-keyed audit events, 598 Risks, 57 Teams, 16 Centers, 0 `PHASE0`/`PHASE1` artifacts.

Guard verification:

```text
TEST SAFETY FAILURE: mutation test attempted against 'mbriskdata'. Set DB_DATABASE=mbrisk_test123 and use the isolated test database.
exit=1
```

---

# 9. Test Cases and Results

## 9.1 Phase 1 concurrency suite

Command:

```bash
docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
  php /var/www/simplerisk/tests/phase1_concurrency_test.php
```

Result: **21 checks, 0 failures**.

| Scenario | Check | Result |
|---|---|---|
| A | Parent connection locks Team A | PASS |
| A | Concurrent Team move waits and fails safely | PASS |
| A | Team move succeeds after lock release | PASS |
| B | Risk creation after Team move succeeds | PASS |
| B | Risk `center_id` follows moved Team center | PASS |
| C | Concurrent Team delete waits and fails safely | PASS |
| D | Risk-free Team delete succeeds after lock release | PASS |
| D | Risk creation against deleted Team fails | PASS |
| E | Center Team change waits and fails safely while Team is locked | PASS |
| E | Center Team change succeeds after lock release | PASS |
| E | Center Team change rejects a nonexistent Center | PASS |
| F | Multi-Team operation waits without deadlock | PASS |
| F | Multi-Team operation succeeds after release | PASS |
| G | Risk creation inside caller transaction succeeds | PASS |
| G | Caller rollback removes the Risk (no internal commit) | PASS |
| H | Risk creation without a Team succeeds | PASS |
| H | Teamless Risk keeps `team_id=0` and `center_id=0` | PASS |
| I | Risk creation waits on a held Team lock | PASS |
| I | Risk creation succeeds after Team lock release | PASS |
| Final | No Risk/Team Center mismatch in isolated DB | PASS |
| Final | No orphan Risk Team in isolated DB | PASS |

## 9.2 Regression tests — isolated DB

| Test | Result |
|---|---|
| `delete_risk_core_transaction_test.php` | PASS |
| `team_integrity_test.php` | 16 checks, 0 failures |
| `team_delete_synthetic_test.php` | 7 checks, 0 failures |
| `risk_delete_integrity_test.php` | 13 checks, 0 failures |
| `delete_risks_transactional_result_test.php` | 12 checks, 0 failures |
| `risk_delete_retry_test.php` | 7 checks, 0 failures |
| `risk_delete_toctou_test.php` | 4 checks, 0 failures |

## 9.3 Read-only tests — shared DB

| Test | Result |
|---|---|
| `org_scope_test.php` | 110 checks, 0 failures |
| `delete_risks_filter_test.php` | 23 checks, 0 failures |
| `org_scope_dom_escape_test.js` | PASS |

## 9.4 Lint

All changed files pass `php -l`:

- `includes/functions.php`
- `includes/team_integrity.php`
- `api/save_center.php`
- `api/save_center_simple.php`
- `tests/phase1_concurrency_test.php`

---

# 10. Database Integrity Verification

## Shared `mbriskdata`

```text
jobs = 0
operation_audits = 0
risks = 598
teams = 57
centers = 16
phase_artifacts_risks = 0
phase_artifacts_teams = 0
```

## Isolated `mbrisk_test123` after reset

```text
risks=0 team=0 centers=0 risk_deletion_jobs=0 audit_log=0 roles=6 user=1
```

No Phase 1 test data remains in the shared DB or the isolated DB.

---

# 11. Regression Results

- Phase 0 isolated mutation tests: PASS.
- Phase 0 read-only resolver/filter/DOM tests: PASS.
- Existing Team move/delete sequential behavior: PASS.
- Existing risk deletion transactional/rollback/TOCTOU tests: PASS.
- No application behavior changed for callers that already own a transaction; PDOExceptions still propagate.
- No schema, RBAC, or business-record changes.
- Shared business counts unchanged.

---

# 12. Independent Verification

| Verification | Result |
|---|---|
| Team move locks the Team row and revalidates Risks in-transaction | PASS |
| Team delete locks the Team row and revalidates Risks in-transaction | PASS |
| Center Team changes lock affected Teams and revalidate in-transaction | PASS |
| Risk creation locks the primary Team and reads `center_id` under lock | PASS |
| Risk creation joins a caller-owned transaction without committing | PASS |
| Caller rollback removes a Risk created through `submit_risk()` | PASS |
| PDOException propagation preserved for duplicate-risk deadlock retry | PASS (source review + `PDOException` rethrow path) |
| Multi-Team lock order is deterministic (ascending ID) | PASS (source review + scenario F) |
| Nonexistent target Center is rejected inside the transaction | PASS (scenario E) |
| No Risk/Team Center mismatch after concurrent scenarios | PASS |
| No orphan Risk Team after concurrent scenarios | PASS |
| Shared DB unchanged and artifact-free | PASS |
| Guard blocks shared-DB mutation tests | PASS (`exit=1`) |

**Verification note:** This is an independent re-read of the changed source and an isolated test execution. It is not a third-party human audit.

---

# 13. Remaining Limitations

1. **Center deletion concurrency is not fully locked.** `api/delete_center.php` checks child Centers, Teams, Risks, and review cycles before deleting, but does not open a transaction or lock the Center/Team rows. A concurrent Risk creation or Team move into the Center could still race with Center deletion. This is adjacent to V-03 but was not part of its explicit remediation list.
2. **RBAC scope changes after the Risk-deletion lock (V-05) remain.** `risk_delete_lock_authorized_ids()` locks Risk rows only; `role_scopes` is not locked or revalidated immediately before delete.
3. **Risk deletion concurrent with Team/Center changes is not separately tested.** The shared Team lock now serializes the critical paths, but the deletion test suite still focuses on deletion-specific behavior.
4. **Legacy shared-DB mutation tests were not executed.** `risk_duplicate_test.php`, `project_risk_integration_test.php`, and the Phase 6–9 project/security/reporting tests still target `mbriskdata` and use real IDs. They need Phase 0-style isolation in a follow-up.
5. **`clone_risk_project()` bypasses `submit_risk()`.** It performs a direct `INSERT INTO risks` without Team/Center assignment. It creates a teamless Risk and does not participate in the Team lock. This is a legacy consistency gap, not a V-03 Team-move race.
6. **Browser UAT (V-10) was not performed.** The API/service paths were verified by source review and isolated tests, not by an authenticated browser session.
7. **Team 31 evidence (V-01) remains out of scope.**
8. **Production-scale performance (V-06) was not tested.**

---

# 14. Acceptance Criteria Matrix

| Criterion | Status | Evidence |
|---|---|---|
| Team move locks the Team row and revalidates Risk count inside the transaction | **PASS** | `team_integrity_update_team()` + scenarios A/B |
| Team delete locks the Team row and revalidates Risk count inside the transaction | **PASS** | `team_integrity_delete_team()` + scenarios C/D |
| Center Team changes lock affected Teams and revalidate inside the transaction | **PASS** | `team_integrity_apply_center_team_changes()` + scenarios E/F |
| Risk creation locks the primary Team and copies `center_id` under lock | **PASS** | `submit_risk()` + scenarios B/I |
| Risk creation does not create `risks.center_id != team.center_id` under concurrency | **PASS** | Scenario B + final integrity check |
| Risk creation does not create an orphan `risks.team_id` after Team deletion | **PASS** | Scenario D + final integrity check |
| Risk creation participates in caller-owned transactions | **PASS** | Scenario G |
| PDOException/deadlock propagation preserved | **PASS** | Source review + `PDOException` rethrow |
| Independent-connection concurrency tests exist and pass | **PASS** | `phase1_concurrency_test.php` 21/21 |
| Phase 0 isolation tests still pass | **PASS** | All 7 mutation tests + read-only tests |
| Shared DB unchanged and free of test artifacts | **PASS** | 598/57/16; jobs=0; operation_audits=0 |
| No schema/RBAC/business-data changes | **PASS** | Code-only change; no migration |

---

# 15. Final GO/NO-GO Decision

## Phase 1 decision: **GO — PASS**

All mandatory Phase 1 (V-03) acceptance criteria pass.

Phase 1 is complete. Do **not** start Phase 2 automatically. Await explicit user authorization to begin Phase 2 — Risk Deletion Outbox and Audit Idempotency.
