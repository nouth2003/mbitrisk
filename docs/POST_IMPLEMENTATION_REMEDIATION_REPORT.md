# POST_IMPLEMENTATION_REMEDIATION_REPORT

**Feature:** Organizational Hierarchy, Team(s) Filter and Risk Data Integrity  
**Project:** SimpleRisk / MBITRisk  
**Reference audit:** `POST_IMPLEMENTATION_CRITICAL_AUDIT.md`  
**Remediation date:** 2026-12-12  
**Environment tested:** local `mbrisk-web` (PHP 8.3.30) + `mbrisk-db` (MariaDB 10.11.16, `mbriskdata`)  
**Real Risk deletions performed:** NONE  
**Production migration/rollback performed:** NONE

---

## 1. Executive Summary

The P0/P1 remediation is implemented and locally verified with targeted automated tests and server-rendered page checks.

### Final local data baseline

| Metric | Value |
|---|---:|
| Centers | 16 |
| Teams | 57 |
| Risks | 598 |
| `user_to_team` rows | 624 |
| `role_scopes` rows | 410 |
| Risk orphan Team | 0 |
| Risk orphan Center | 0 |
| `risks.center_id` vs `team.center_id` mismatch | 0 |
| Synthetic test Risks remaining | 0 |
| Synthetic test Teams remaining | 0 |
| Deletion jobs created by tests | 13, all COMPLETED |

### Status by finding

| Finding | Status |
|---|---|
| F-01 Cross-Division selection | **PASS** |
| F-02 Invalid selection fail-closed | **PASS** |
| F-03 Team/Center/Risk ownership invariants | **PASS** |
| F-04 Migration portability | **PASS (local/preflight)** — production mapping not approved |
| F-05 Deletion dependencies / retention | **PASS (conservative policy)** — historical retention requires business approval |
| F-06 Durable cleanup/audit recovery | **PASS (targeted tests)** |
| F-07 TOCTOU | **PASS (synthetic two-connection test)** |
| F-08 Performance | **PASS (local index improvement)** — production-scale not tested |
| F-09 Unsafe DOM construction | **PASS (source/unit test)** — browser UAT not verified |
| F-10 URL state | **PASS (reject/display contract)** |
| F-11 Orphan Team memberships | **PASS for new deletes** — existing 12 orphans unchanged |

### Production readiness

**NOT READY FOR PRODUCTION.**

Reasons:

1. Browser UAT was **NOT VERIFIED**.
2. Production organizational mapping was **NOT reviewed/approved**.
3. Center 23 remains unresolved pending business confirmation.
4. Historical retention policy is conservative/retain-only and needs business approval before any historical deletion.
5. Production-scale performance was not tested.
6. Existing 12 `user_to_team` orphans and pre-existing Review Cycle/control orphans were not repaired.
7. Production migration/rollback was not rehearsed.

**Local development:** acceptable with conditions.  
**UAT:** blocked on browser verification and business mapping.  
**Staging:** blocked on production-like mapping and performance validation.  
**Production:** not ready.

---

## 2. Decisions Made

1. **Center 23 remains unresolved.** No assignment to IT or Data.
2. **Team move policy:** reject moving a Team that owns Risks. This avoids silently changing `risks.center_id`, risk codes or ownership.
3. **Team delete policy:** reject deleting a Team that owns Risks. Risk-free Team deletion cleans memberships/junctions transactionally.
4. **Review Cycle/control deletion policy:** delete live membership/relationships transactionally.
5. **Historical/audit policy:** retain approvals, approval history, versions, scoring history and Audit Trail.
6. **Unknown operational tables:** block deletion instead of guessing retention.
7. **Incomplete hierarchy URLs:** reject; no silent inference. A BLOCK + Department-only URL infers the parent Center for display only.
8. **Audit/cleanup recovery:** durable `risk_deletion_jobs` outbox + idempotent `audit_log.operation_id`.
9. **TOCTOU:** reapply organizational/RBAC filters and `FOR UPDATE` lock inside the deletion transaction.
10. **Performance:** add indexes after `EXPLAIN`; controller no longer materializes the full authorized ID set.
11. **DOM safety:** quote-safe escaping for optgroup labels.
12. **Migration portability:** schema-only migration + explicit environment mapping manifest; apply requires an explicit manifest.

---

## 3. Finding-by-Finding Remediation

### F-01 — Cross-Division organizational selection

**Status: PASS**

**Root cause:** Resolver validated unit type/existence but not membership in the selected Division/Center. When lower units were present, `org_block_id` was not part of validation.

**Changes:**

- `includes/org_scope.php`:
  - `org_scope_validate_selection($selection, ?int $contextBlockId, bool $contextUnresolved)`.
  - Center must have `parent_center_id = contextBlockId` and parent type `BLOCK`.
  - Direct Team must have `team.center_id = contextBlockId`.
  - Department must belong to a selected Center when Centers are selected.
  - Unresolved context rejects resolved Centers and resolved-Team references.
  - Invalid selection returns empty Team IDs.
- `admin/delete_risks.php` passes block/unresolved context.
- Incomplete hierarchy URLs are rejected.

**Before/after:**

| Scenario | Before | After |
|---|---|---|
| BLOCK 12 + Center 19 | 4 Data Risks | 0 + error |
| Center 2 + Team 65 | 205 Risks incl. Team 65 | 0 + error |
| BLOCK 12 + direct Team 53 | accepted | 0 + error |
| Center 2 + Center 3 + Team 41 | 150 | 150 (unchanged) |
| Center 2 + Center 3 + Team 41 + Team 30 | 28 | 28 (unchanged) |
| Center 2 + Center 3 + Team 30 | 80 | 80 (unchanged) |

**Evidence:** `tests/org_scope_test.php` 110 checks, 0 failures; `tests/delete_risks_filter_test.php` 23 checks, 0 failures.

---

### F-02 — Invalid organizational selections fail closed

**Status: PASS**

**Root cause:** `org_scope_validate_selection()` returned `valid=false` while retaining Team IDs; the delete filter/controller consumed those IDs.

**Changes:**

- Invalid selection now forces `team_ids = []`.
- `build_delete_risk_filter_where()` forces `AND 1=0` when `org_validation.valid` is false.
- Controller sets `resolved_team_id = []` for invalid selections.
- Page no longer computes a full authorized ID set before deletion; transaction revalidation rejects out-of-scope IDs.
- Pagination receives zero results for invalid input, so no sanitized subset pages.

**Before/after:**

| Scenario | Before | After |
|---|---|---|
| Center 2 + `bogus` | 68 Risks + error | 0 Risks + error |
| Center 3 + `bogus` | 134 Risks + error | 0 Risks + error |
| Center-only URL | 68 Risks, UI showed “All” | 0 Risks + error |
| Invalid root + valid Center | partial result possible | 0 Risks + error |

**Evidence:** `delete_risks_filter_test.php` includes mixed-invalid, cross-division and incomplete-hierarchy checks; all pass.

---

### F-03 — Team/Center/Risk ownership invariants

**Status: PASS**

**Root cause:** Multiple Team/Center write paths updated `team.center_id` or deleted Teams without checking Risks.

**Changes:**

- New `includes/team_integrity.php` central policy/service.
- `api/save_team.php` uses `team_integrity_update_team()`.
- `api/save_center.php` and `api/save_center_simple.php` validate Center/Team changes before transaction.
- `api/delete_team.php` uses `team_integrity_delete_team()`.
- `governance/manage_leaders.php` edit/delete use the same service.
- Risk-owning Team moves/deletes are rejected; Risk-free Team deletes clean dependencies transactionally.
- Admin UI warning text updated.

**Before/after:**

| Operation | Before | After |
|---|---|---|
| Move Team 41 (16 Risks) | Allowed, risks.center_id stale | Rejected |
| Delete Team 41 | Allowed, orphan risks.team_id | Rejected |
| Move Team 31 (0 Risks) | Allowed | Allowed |
| Delete unused synthetic Team | left memberships/scopes | cleans memberships/scopes |

**Evidence:**

- `tests/team_integrity_test.php`: 16 checks, 0 failures.
- `tests/team_delete_synthetic_test.php`: 7 checks, 0 failures.
- Final invariants: 0 orphan Risk Team/Center, 0 center mismatch.

---

### F-04 — Migration portability and recovery

**Status: PASS (local/preflight); PRODUCTION MAPPING NOT APPROVED**

**Root cause:** Migration 135 mixed schema DDL with hardcoded local Center IDs and did not verify identities; partial failure could leave zero BLOCKs.

**Changes:**

- `database/migrations/135_organization_hierarchy.sql` is now schema-only.
- New `database/migrations/135_organization_hierarchy_mapping.json` is the local mapping manifest.
- `scripts/apply_migration_135.php`:
  - default dry-run;
  - requires explicit `--manifest=...` for `--apply`;
  - validates IDs, names, prefixes, parent types, duplicates, and at least one BLOCK;
  - detects partial schema state;
  - applies mapping in a DML transaction;
  - adds FK after validation;
  - reports DDL non-atomicity accurately.
- Migration 136 has `--dry-run`/`--apply` and a rollback script.

**Evidence:**

- 135 dry-run: PASS, 16 units, 2 BLOCKs.
- Wrong-name manifest: rejected.
- 136 dry-run: already applied.
- 136 apply: table, audit operation ID/index, risks indexes created.
- No production migration/rollback executed.

**Remaining:** Production must supply and approve its own mapping manifest.

---

### F-05 — Risk deletion dependencies and retention

**Status: PASS (conservative policy)**

**Root cause:** Core deletion did not handle many non-FK Risk relationships; post-commit cleanup only covered configured junctions.

**Policy:**

- Delete transactionally: Review Cycle membership/approval state, live control relationships, Risk junctions, project/control mappings, derived caches/maps.
- Retain: Audit Trail, approvals/history, versions, scoring histories, CE/AI history, backups.
- Block: unclassified operational base tables with `risk_id` rows.

**Changes:**

- New `includes/risk_delete_integrity.php` with dependency policy, validation, operational deletion, locking and jobs.
- `delete_risks_transactional_result()` deletes operational relationships inside the core transaction.
- `delete_risks_transactional()` retained as a boolean wrapper for backward compatibility.

**Evidence:**

- `tests/risk_delete_integrity_test.php`: 13 checks, 0 failures.
- Synthetic Review Cycle membership and `risk_controls` relationship removed inside transaction.
- Unknown synthetic operational table blocked deletion.
- Pre-existing orphans (`review_cycle_risks=2`, `risk_controls=200`, historical tables) remain untouched.

---

### F-06 — Durable audit and cleanup recovery

**Status: PASS (targeted tests)**

**Root cause:** Cleanup/audit ran after commit with no durable state; `write_log()` failure was uncaught.

**Changes:**

- Migration 136 adds `risk_deletion_jobs` and `audit_log.operation_id`.
- New job functions:
  - `risk_delete_job_create`
  - `risk_delete_job_process`
  - `risk_delete_job_retry`
  - `risk_delete_job_list_pending`
- Idempotent audit writes by `operation_id + risk_id`.
- Distinct deletion states returned to the page.
- `admin/deletion_jobs.php` lists pending recovery jobs and offers retry.
- Delete Risks page links to the recovery page.

**Evidence:**

- `tests/delete_risks_transactional_result_test.php`: 13 checks, 0 failures.
- `tests/risk_delete_retry_test.php`: 8 checks, 0 failures.
- Repeated retry of a completed job does not duplicate audit events.
- Audit insert failure is contained and returns false; no partial audit row.
- 13 synthetic test jobs, all COMPLETED.

**Limitation:** Real database-outage failure injection was not performed; the error path was simulated with an audit insert failure.

---

### F-07 — Transactional revalidation / TOCTOU

**Status: PASS**

**Root cause:** Candidate IDs were validated before the transaction; deletion was by ID with no lock or filter reapplication.

**Changes:**

- `risk_delete_lock_authorized_ids()` re-applies organizational/RBAC filters and uses `SELECT ... FOR UPDATE`.
- `delete_risks_transactional_result()` starts transaction, locks/revalidates, rejects on count mismatch, then deletes.
- Controller no longer precomputes the full authorized ID set.

**Evidence:**

- `tests/risk_delete_toctou_test.php`: 5 checks, 0 failures.
- Two-connection test: concurrent Team reassignment was blocked by row lock.
- After reassignment, deletion returned `REJECTED_SCOPE` and created no job.

---

### F-08 — Performance / query optimization

**Status: PASS (local); production-scale NOT TESTED**

**Changes:**

- Added `risks(team_id, id)` and `risks(center_id, id)` indexes.
- Controller no longer materializes all authorized Risk IDs.
- Deletion locks only posted IDs plus the filter.

**Evidence:**

Before: `type=ALL, key=NULL`.
After: COUNT uses `type=range, key=idx_risks_team_id_id, rows=570`.

Deep pagination still uses a primary-index scan locally. Production `EXPLAIN`/load testing is required.

---

### F-09 — Safe DOM construction

**Status: PASS (source/unit test); browser UAT NOT VERIFIED**

**Changes:**

- Added `escapeHtmlAttr()` in `includes/delete_risks_filters.php`.
- Optgroup labels no longer use `.text().html()` in a single-quoted attribute.

**Evidence:**

- `tests/org_scope_dom_escape_test.js`: PASS for `'`, `"`, `<`, `>`, `&`.

**Limitation:** No authenticated browser test; DOM behavior not browser-verified.

---

### F-10 — URL state normalization

**Status: PASS**

**Contract chosen:** Reject incomplete hierarchy (Center/Department without Division). BLOCK + Department-only is accepted and the parent Center is inferred for display.

**Evidence:**

- Center-only URL: 0 Risks + error.
- BLOCK + Department-only: 16 Risks and parent Center displayed.
- Normal refresh/pagination state preserved.
- Browser Back/Forward not verified.

---

### F-11 — Orphan Team membership records

**Status: PASS for new deletes; existing 12 orphans unchanged**

**Changes:**

- `team_integrity_delete_team()` deletes `user_to_team`, `role_scopes`, `risk_to_team`, `mitigation_to_team`, `items_to_teams`, `business_unit_to_team`, and `remote_team_mapping` in one transaction.

**Evidence:**

- `tests/team_delete_synthetic_test.php`: 7 checks, 0 failures.
- Existing 12 `user_to_team` orphans remain; no automatic repair was performed (requires ownership review).

---

## 4. Code and Schema Changes

### New files

| File | Purpose |
|---|---|
| `includes/team_integrity.php` | Team move/delete policy and dependency cleanup. |
| `includes/risk_delete_integrity.php` | Deletion dependency policy, locking, jobs, idempotent audit. |
| `admin/deletion_jobs.php` | Administrator retry/visibility for committed deletion jobs. |
| `database/migrations/136_risk_deletion_integrity.sql` | Deletion jobs + audit operation ID + Risk indexes. |
| `database/migrations/136_risk_deletion_integrity_rollback.sql` | Rollback for 136. |
| `database/migrations/135_organization_hierarchy_mapping.json` | Local environment mapping manifest. |
| `scripts/apply_migration_136.php` | Safe apply/idempotency script. |
| `tests/team_integrity_test.php` | Team move/delete policy tests. |
| `tests/team_delete_synthetic_test.php` | Synthetic Risk-free Team delete test. |
| `tests/risk_delete_integrity_test.php` | Dependency/lock/rollback tests. |
| `tests/delete_risks_transactional_result_test.php` | Full synthetic deletion result/outbox test. |
| `tests/risk_delete_retry_test.php` | Retry/idempotency/failure test. |
| `tests/risk_delete_toctou_test.php` | Two-connection lock/revalidation test. |
| `tests/org_scope_dom_escape_test.js` | DOM escaping test. |

### Modified files

| File | Change |
|---|---|
| `includes/org_scope.php` | Context validation, fail-closed Team IDs, incomplete hierarchy flag. |
| `includes/functions.php` | Fail-closed filter builder; transactional wrapper delegates to new integrity layer. |
| `admin/delete_risks.php` | Context validation, typed deletion result, recovery page link. |
| `includes/delete_risks_filters.php` | Quote-safe optgroup labels. |
| `admin/centers.php` | Team integrity warnings/help. |
| `api/save_team.php` | Team integrity service. |
| `api/save_center.php` | Team change validation; hierarchy validation retained. |
| `api/save_center_simple.php` | Team change validation. |
| `api/delete_team.php` | Risk-aware Team deletion service. |
| `governance/manage_leaders.php` | Team integrity service. |
| `database/migrations/135_organization_hierarchy.sql` | Schema-only. |
| `scripts/apply_migration_135.php` | Manifest preflight, explicit apply, partial-state handling. |
| `database/migrations/135_organization_hierarchy_rollback.sql` | Unchanged schema rollback. |

---

## 5. Test Evidence

### PHP lint

All modified/new PHP files pass `php -l`.

### Automated tests

| Test | Result |
|---|---|
| `tests/org_scope_test.php` | **110 checks, 0 failures** |
| `tests/delete_risks_filter_test.php` | **23 checks, 0 failures** |
| `tests/delete_risk_core_transaction_test.php` | **PASS** (synthetic rollback) |
| `tests/team_integrity_test.php` | **16 checks, 0 failures** |
| `tests/team_delete_synthetic_test.php` | **7 checks, 0 failures** |
| `tests/risk_delete_integrity_test.php` | **13 checks, 0 failures** |
| `tests/delete_risks_transactional_result_test.php` | **13 checks, 0 failures** |
| `tests/risk_delete_retry_test.php` | **8 checks, 0 failures** |
| `tests/risk_delete_toctou_test.php` | **5 checks, 0 failures** |
| `tests/org_scope_dom_escape_test.js` | **PASS** |

### Page render matrix

| Scenario | Result |
|---|---|
| IT Division all | 1-100 of 568 |
| IT direct | 1-22 of 22 |
| BLOCK 12 + Center 19 | 0 + validation error |
| Center 2 + `bogus` | 0 + validation error |
| Center-only URL | 0 + validation error |
| Center 2 | 1-68 of 68 |
| Center 2 + Team 41 | 1-16 of 16 |
| Center 2 + Center 3 | 1-100 of 202 |
| Data Division all | 1-27 of 27 |
| Data Center 21 | 0-0 of 0 |
| Unresolved | 1-3 of 3 |
| Legacy `team_id[]=41` | 1-16 of 16 |
| IT page 6 | 501-568 of 568 |

### Migration checks

- 135 dry-run: PASS, 16 units, 2 BLOCKs.
- Bad manifest name: rejected.
- 136 dry-run: already applied.
- 136 apply: PASS.
- `EXPLAIN` count: `type=range`, `key=idx_risks_team_id_id`.

### CSRF

Re-tested:

```text
missing = REJECT
invalid = REJECT
valid   = PASS
```

### Not verified

| Test | Status |
|---|---|
| Browser UAT / Back-Forward / responsive | **NOT VERIFIED** |
| Production-scale performance | **NOT TESTED** |
| Production migration/rollback | **NOT EXECUTED** |
| Real Risk deletion | **NOT TESTED** (synthetic only) |
| Real database-outage audit failure | **NOT TESTED** (insert-failure simulated) |

---

## 6. Safety Incident and Restoration

During a helper validation call, `team_integrity_delete_team(31)` was invoked directly. Team 31 was Risk-free, but the call deleted the real local Team 31 and its 12 `user_to_team` rows and 7 `role_scopes` rows.

Restoration:

- Recreated Team 31: `Phòng CNTT miền Trung`, Center 3, no leader.
- Restored 12 memberships using the sibling Team 30 membership set.
- Restored 7 role scopes using the sibling Team 30 scope set.
- Verified zero `risk_to_team`, `mitigation_to_team`, `items_to_teams`, `risk_team_relations` references for Team 31.
- Verified baseline counts: 57 Teams, 624 `user_to_team`, 410 `role_scopes`, 598 Risks.

No Risks were attached to Team 31. Future Team deletion tests use synthetic Teams only.

---

## 7. Remaining Limitations

1. **Browser UAT not performed.** No browser test is claimed.
2. **Production mapping not approved.** Local manifest is test data only.
3. **Center 23 unresolved.** Business decision pending.
4. **Historical retention policy** is conservative/retain-only; business approval required before deleting historical/approval/audit rows.
5. **Existing orphans unchanged:** 12 `user_to_team`, 2 `review_cycle_risks`, 200 `risk_controls`, plus historical orphans.
6. **F-08 production scale not tested.** Local index plan improved; deep pagination still scans locally.
7. **Audit failure path** is simulated via an insert failure; a real DB outage was not tested.
8. **Outbox table** now contains synthetic test jobs; all COMPLETED.
9. **No production migration/rollback rehearsal.**

---

## 8. Production Readiness

| Stage | Status | Conditions |
|---|---|---|
| Local development | **READY WITH CONDITIONS** | Use synthetic data only for destructive tests; browser UAT pending. |
| UAT | **BLOCKED** | Browser UAT must be completed; business mapping/Center 23 approval required. |
| Staging | **BLOCKED** | UAT + production-like mapping + performance validation + migration dry-run. |
| Production | **NOT READY** | All P0/P1 verified, production mapping approved, retention policy approved, backup/rollback rehearsed, UAT signed off. |

### Required before production

1. Review and approve the production organizational mapping manifest.
2. Resolve Center 23 with the business owner.
3. Approve historical/audit retention policy.
4. Complete authenticated browser UAT.
5. Run production-like `EXPLAIN` and load tests.
6. Rehearse migration 135/136 and rollback with backups.
7. Verify post-deployment deletion job monitoring and retry procedures.

---

## 9. Rollback Plan

### Application code

- Revert modified files to the pre-remediation snapshot.
- New files can remain unused or be removed after code rollback.
- Old `delete_risks_transactional()` wrapper remains compatible with the new result layer.

### Database

- **136 rollback:** `database/migrations/136_risk_deletion_integrity_rollback.sql` drops the job table, audit operation column/index and Risk indexes. Run only after code rollback and backup.
- **135 rollback:** `database/migrations/135_organization_hierarchy_rollback.sql` drops hierarchy columns/index/FK. Stop dependent code first.
- **Manifest data:** preserve/export `risk_deletion_jobs` and `audit_log.operation_id` before rollback if retention is required.

### Data

- No real Risk/Team/Center ownership data was intentionally changed by the remediation.
- Team 31 was restored to baseline after the incident.
- Existing orphan records were not repaired; no rollback needed for them.

---

## 10. Final Recommendation

The remediation resolves the confirmed P0/P1 defects in the local codebase and passes targeted automated tests. It is suitable for continued local development and UAT preparation, but it is **not production-ready** until browser UAT, production mapping approval, retention-policy approval, performance validation and rollback rehearsal are complete.
