# PHASE 4 — RETENTION AND ORPHAN POLICY REPORT

**Program:** MBITRisk Sequential Remediation and Independent Verification  
**Phase:** 4 — Existing Operational Orphans and Historical Retention (V-04)  
**Date:** 2026-12-13  
**Status:** **PASS**  
**Next phase authorized:** NO — explicit user authorization required.

---

# 1. Executive Summary

Phase 4 is complete.

The V-04 retention/orphan issue is resolved through a completed policy, two retention safeguards, and an explicit decision to retain existing orphan rows:

- Every base table with a `risk_id` column is now classified by the retention policy: **70/70**, with **0 unclassified** tables.
- Eight previously unclassified tables were classified:
  - Delete: `ai_classification_risk_links`, `jira_issues`
  - Retain: `ce_change_requests`, `ce_control_evidence`, `ce_decision_log`, `ce_snapshot`, `finding_risk_reconciliations`, `project_findings`
- A retention defect was corrected: `risk_scoring_history` and `residual_risk_scoring_history` are active historical/reporting tables. They were previously deleted by `delete_risk_core()` and classified as delete. They are now classified as **retain**, and the DELETE statements were removed.
- Migration 139 adds `risk_review_snapshot_archive` plus a `BEFORE DELETE` trigger on `risks`, so review snapshots are preserved before the existing FK cascade removes them.
- The transactional Risk deletion path fails closed if the archive table/trigger is not ready.
- Read-only orphan audit and guarded dry-run cleanup tools were added.
- The user explicitly chose to **retain existing orphan rows**. No `--apply` cleanup was executed.

Final policy state:

```text
delete       16,137 orphan rows
retain      639,962 orphan rows
cascade           0 orphan rows
unclassified       0 orphan rows
TOTAL        656,099 orphan rows across 70 tables
```

The shared business database is unchanged: 598 Risks, 57 Teams, 16 Centers, 410 role_scopes, 624 user_to_team, Team 31 unchanged, 157 review snapshots, 0 archived, 0 Team audit rows.

---

# 2. Scope and Findings Addressed

| Finding | Severity | Phase 4 result |
|---|---|---|
| V-04 — Existing operational orphans and retention inconsistency | High / Partially verified | **PASS — policy completed; existing orphans retained by decision** |
| `risk_review_snapshots` lost on Risk delete | High | **FIXED — archive-before-cascade trigger** |
| Active scoring history deleted on Risk delete | High | **FIXED — retained** |
| Unclassified `risk_id` tables block deletion | Medium | **FIXED — all 70 classified** |
| Existing live/derived orphans | Medium | **RETAINED by explicit user decision** |

Out of scope for Phase 4:

- V-05 — RBAC scope changes after deletion lock.
- V-06 — Production-scale performance.
- V-10 — Full browser UAT.
- Destructive cleanup of existing orphan rows.

---

# 3. Initial Audit

## 3.1 Orphan inventory

Read-only audit across all base tables with a `risk_id` column:

```text
70 tables scanned
41 tables contain orphan rows
656,099 orphan rows total
```

Largest historical/audit classes:

| Table | Orphans | Total |
|---|---:|---:|
| `audit_log` | 265,314 | 277,595 |
| `approval_rule_logs` | 157,020 | 184,110 |
| `target_risk_audit_log` | 89,893 | 97,516 |
| `permission_log` | 28,317 | 28,895 |
| `risk_li_audit_log` | 20,301 | 22,690 |
| `approval_logs` | 18,904 | 20,516 |
| `approval_instances` | 17,168 | 18,389 |
| `risk_approvals` | 11,762 | 12,278 |

Live/derived classes:

| Class | Table | Orphans |
|---|---|---:|
| derived | `risk_ce_state_cache` | 12,666 |
| derived | `risk_implicit_control_map` | 1,720 |
| live | `risk_control_effectiveness` | 1,316 |
| live | `risk_controls` | 200 |
| derived | `risk_synthetic_target_map` | 198 |
| live | `mitigation_accept_users` | 13 |
| live | `control_risk_coverage` | 10 |
| live | `control_proposal_risk_map` | 5 |
| live | `ce_risk_controls` | 2 |
| live | `control_actions` | 2 |
| live | `project_risks` | 2 |
| live | `review_cycle_risks` | 2 |
| live | `review_cycle_risk_approvals` | 1 |

## 3.2 Policy audit

`risk_delete_dependency_policy()` initially classified 63 of the 70 `risk_id` tables. Eight remained unclassified and would block Risk deletion if they contained rows:

- `ai_classification_risk_links`
- `ce_change_requests`
- `ce_control_evidence`
- `ce_decision_log`
- `ce_snapshot`
- `finding_risk_reconciliations`
- `jira_issues`
- `project_findings`

All eight currently have 0 rows, so no existing deletion was blocked, but the policy was incomplete.

## 3.3 Snapshot retention

`risk_review_snapshots` had:

```text
157 rows
0 risk orphans
0 review-cycle orphans
```

The table has `ON DELETE CASCADE` for `risk_id`. A Risk deletion therefore removes historical review evidence unless it is copied first.

## 3.4 Scoring history contradiction

`risk_scoring_history` and `residual_risk_scoring_history` are actively written by `add_risk_scoring_history()` / `add_residual_risk_scoring_history()` and used by reporting. They were nonetheless in the deletion policy and were explicitly deleted by `delete_risk_core()`.

This contradicted the approved retention principle: “retain historical/approval/version/scoring-history/audit records.”

---

# 4. Root Cause / Evidence Analysis

## 4.1 Why the orphans exist

- Historical/audit tables intentionally retain rows after a Risk is deleted. Their “orphan” counts are expected evidence, not a defect.
- Live/derived tables were not consistently cleaned when earlier Risks were deleted.
- The policy only classified 63 of 70 `risk_id` tables, so future deletions could be blocked by unclassified tables.
- `risk_review_snapshots` was marked cascade-owned and had no archive path.
- Scoring history was incorrectly classified as live/deletable even though it is historical reporting data.

## 4.2 Why this phase must not mass-delete

Deleting historical/audit rows would destroy the retention evidence required by the remediation and audit trail. Deleting live/derived orphans is also a data-changing operation that requires an approved backup and explicit decision. The user chose retention.

---

# 5. Retention Decision

**Decision:** Retain all existing orphan rows.  
**Decision date:** 2026-12-13.  
**Cleanup executed:** **NO.**

Rationale:

- Historical/audit rows must be retained.
- Existing live/derived orphans are now visible and classified; they can be cleaned later with the guarded tool after an approved backup.
- No destructive cleanup was performed during Phase 4.
- Future Risk deletions are now consistent and preserve historical evidence.

The guarded cleanup tool remains available but was not run with `--apply`.

---

# 6. Design

## 6.1 Complete retention policy

Every `risk_id` table is classified as one of:

- **delete** — live operational relationships removed with the Risk.
- **retain** — historical/audit/approval/version/scoring/CE/AI history.
- **cascade** — rows owned by a Risk FK that are handled by the database cascade.

The eight missing tables are now classified, and active scoring history moved from delete to retain.

## 6.2 Snapshot archive

Migration 139 adds:

- `risk_review_snapshot_archive` — full snapshot data, `original_snapshot_id`, `original_risk_id`, `archived_at`, `archived_by`, `operation_id`.
- `trg_risks_archive_review_snapshots` — `BEFORE DELETE ON risks` copies the Risk’s snapshots into the archive before the FK cascade removes the originals.

The archive table:

- Has no FK to `risks` or `risk_review_cycles`, so history survives.
- Uses `original_risk_id` instead of `risk_id`, so it is not treated as a live dependency by the deletion scanner.
- Has a unique key on `original_snapshot_id` for idempotent archiving.

The transactional deletion path calls `risk_review_archive_assert_ready()` before deleting. If the archive table or trigger is missing, the deletion fails closed and rolls back.

## 6.3 Audit and dry-run tooling

- `scripts/audit_risk_orphans.php` — read-only classification and orphan counts.
- `scripts/cleanup_risk_orphans.php` — dry-run by default; requires `--apply --backup-confirmed`; accepts only policy-delete tables; refuses an empty `risks` table; never touches retain/cascade tables.

---

# 7. Files and Database Objects Changed

## New files

| File | Purpose |
|---|---|
| `database/migrations/139_risk_review_snapshot_archive.sql` | Archive table + BEFORE DELETE trigger |
| `database/migrations/139_risk_review_snapshot_archive_rollback.sql` | Rollback |
| `scripts/apply_migration_139.php` | Idempotent dry-run/apply |
| `includes/risk_review_archive.php` | Readiness/assertion/read helpers |
| `scripts/audit_risk_orphans.php` | Read-only orphan audit |
| `scripts/cleanup_risk_orphans.php` | Guarded dry-run/apply cleanup |
| `tests/phase4_retention_test.php` | Isolated retention/policy test (31 checks) |

## Modified files

| File | Change |
|---|---|
| `includes/risk_delete_integrity.php` | Completed policy classification; archive readiness check; require archive helper |
| `includes/functions.php` | `delete_risk_core()` no longer deletes `risk_scoring_history` / `residual_risk_scoring_history` |

## Database objects

- Created `risk_review_snapshot_archive` in `mbriskdata` and `mbrisk_test123`.
- Created trigger `trg_risks_archive_review_snapshots` on `risks` in both databases.
- No business rows changed.
- No existing orphan rows deleted.
- Existing 157 review snapshots remain in `risk_review_snapshots`; archive is empty until a future Risk deletion.

---

# 8. Migration Details

## 8.1 Migration 139

```text
risk_review_snapshot_archive
  id, original_snapshot_id, review_cycle_id, original_risk_id,
  risk_code ... target_controls_summary,
  snapshot_timestamp, created_at, created_by_user_id,
  archived_at, archived_by, operation_id
  UNIQUE(original_snapshot_id)
  KEY(original_risk_id, archived_at)
  KEY(review_cycle_id, archived_at)

trg_risks_archive_review_snapshots
  BEFORE DELETE ON risks FOR EACH ROW
  INSERT INTO risk_review_snapshot_archive ... SELECT ... FROM risk_review_snapshots
  WHERE risk_id = OLD.id
  ON DUPLICATE KEY UPDATE original_snapshot_id = original_snapshot_id
```

## 8.2 Application

- Applied to `mbrisk_test123` first; Phase 4 tests passed.
- Applied to `mbriskdata` after the tests passed.
- Re-ran `--apply` on both; both reported “already applied.”

## 8.3 Backfill

No backfill. Existing snapshots remain in the original table and will be archived if and when their Risk is deleted. No historical archive rows were fabricated.

---

# 9. Test Environment and Safety Controls

- Mutation/retention tests: `DB_DATABASE=mbrisk_test123`.
- Synthetic fixtures only (IDs in the 900000 range).
- No existing orphan cleanup was executed.
- No Risk was deleted in `mbriskdata`.
- No Team 31 changes.
- No Team CRUD events in the shared DB.
- Shared DB baseline verified after the suite.
- The cleanup tool was run only in dry-run mode.

---

# 10. Test Cases and Results

## 10.1 Phase 4 retention test

Command:

```bash
docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web \
  php /var/www/simplerisk/tests/phase4_retention_test.php
```

Result: **31 checks, 0 failures**

Coverage:

- Archive table and trigger are ready.
- Archive table uses `original_risk_id`, not `risk_id`.
- Every `risk_id` table is classified by the policy.
- Eight newly classified tables have the expected delete/retain class.
- `risk_scoring_history` and `residual_risk_scoring_history` are classified retain and not delete.
- Retained historical rows do not block deletion.
- Transactional deletion completes.
- Risk row is deleted.
- Live `risk_controls` relationship is deleted.
- Retained `ce_snapshot`, `audit_log`, `risk_scoring_history`, and `residual_risk_scoring_history` rows survive.
- Original review snapshot is cascade-deleted.
- Review snapshot is preserved in the archive.
- Archive preserves original snapshot ID, original Risk ID, review cycle, name, and trigger source.
- Archived history does not block future deletions.

## 10.2 Full regression

| Test | Result |
|---|---|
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

## 10.3 Orphan audit and dry-run

Final audit:

```text
delete        16,137
retain       639,962
cascade            0
unclassified       0
TOTAL        656,099 across 70 tables
```

Cleanup dry-run (`--live --derived`): identifies the same 16,137 live/derived rows. No rows deleted.

---

# 11. Database Integrity Verification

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
risk_controls orphans = 200 (unchanged)
```

No existing orphan row was deleted.

## Isolated `mbrisk_test123`

After the suite and reset:

```text
risks=0 team=0 centers=0 risk_deletion_jobs=0 audit_log=0
team_audit_log=0 risk_review_snapshot_archive=0
```

## Schema objects

- `risk_review_snapshot_archive` exists in both DBs.
- `trg_risks_archive_review_snapshots` is active in both DBs.
- Migration 139 is idempotent.

---

# 12. Independent Verification

| Verification | Result |
|---|---|
| All 70 `risk_id` tables classified | PASS |
| Eight previously unclassified tables classified | PASS |
| Scoring history retained | PASS |
| Snapshot archive table/trigger | PASS |
| Archive-before-cascade | PASS |
| Historical rows retained | PASS |
| Live relationships deleted with Risk | PASS |
| Fail-closed archive readiness | PASS |
| Audit tool read-only | PASS |
| Cleanup tool dry-run/guarded | PASS |
| Existing orphans retained by decision | PASS |
| No destructive cleanup executed | PASS |
| No Phase 0–3 regression | PASS |
| Shared DB unchanged | PASS |

**Verification note:** This is an independent re-read of the changed source, separate migration dry-run/apply, isolated automated tests, and direct shared-DB queries. It is not a third-party human audit.

---

# 13. Remaining Limitations

1. **Existing live/derived orphans are retained by decision.** They may continue to affect reporting until an approved cleanup is performed.
2. **Historical/audit orphans are intentionally retained.** Their counts are expected and must not be mass-deleted.
3. **The archive table grows indefinitely.** A future archive-retention/purge policy is required.
4. **Trigger attribution is generic.** The trigger records `archived_by = 0` and `operation_id = 'trigger'`; actor/operation attribution remains in the deletion job and `audit_log`.
5. **Legacy Risk delete paths rely on the trigger.** The transactional path fails closed if the archive is missing; legacy paths depend on migration 139 being applied.
6. **No binlog.** Any future destructive cleanup requires an approved backup.
7. **Phase 5 was not started.**

---

# 14. Acceptance Criteria Matrix

| Criterion | Status | Evidence |
|---|---|---|
| Every `risk_id` table classified | **PASS** | 70/70; 0 unclassified |
| No unclassified table blocks deletion | **PASS** | Policy completeness test |
| Active scoring history retained | **PASS** | Reclassified retain; DELETE removed; retention test |
| Review snapshots archived before cascade | **PASS** | Trigger + archive test |
| Archive table has no live FK and uses `original_risk_id` | **PASS** | Schema + policy test |
| Historical/audit rows retained | **PASS** | `ce_snapshot`, `audit_log`, scoring history tests |
| Live relationships deleted with Risk | **PASS** | `risk_controls` test |
| Fail-closed archive readiness | **PASS** | `risk_review_archive_assert_ready()` |
| Existing orphan decision documented | **PASS** | Retain decision, 2026-12-13 |
| No existing orphan deletion executed | **PASS** | Dry-run only; shared counts unchanged |
| Audit and dry-run tools | **PASS** | `scripts/audit_risk_orphans.php`, `scripts/cleanup_risk_orphans.php` |
| No Phase 0–3 regression | **PASS** | Full suite |
| Shared DB unchanged | **PASS** | 598/57/16/410/624; Team 31 unchanged; 0 archive rows |

---

# 15. Final GO/NO-GO Decision

## Phase 4 decision: **GO — PASS**

V-04 is resolved by a complete retention policy, retained scoring history, an archive-before-cascade safeguard for review snapshots, fail-closed archive readiness, and an explicit decision to retain existing orphan rows.

Phase 5 has **not** been started.

Await explicit user authorization before beginning the next phase.
