# REMEDIATION_PROGRESS

**Feature:** Organizational Hierarchy, Team(s) Filter and Risk Data Integrity  
**Reference audit:** `POST_IMPLEMENTATION_CRITICAL_AUDIT.md`  
**Started:** 2026-12-12  
**Status:** Implementation and targeted verification complete; browser UAT and production deployment remain blocked.

---

## Phase 0 — Pre-Remediation Audit and Safety Baseline

**Status: COMPLETE**

### Baseline

| Metric | Baseline |
|---|---:|
| Centers | 16 |
| BLOCK | 2 |
| CENTER | 14 |
| Unresolved Centers | 1 (Center 23) |
| Teams | 57 |
| Risks | 598 |
| `risk_to_team` rows | 598 |
| `risk_team_relations` rows | 0 |
| IT Division Risks | 568 |
| IT direct Risks | 22 |
| Data Division Risks | 27 |
| Data direct Risks | 7 |
| IT Center 2 Risks | 68 |
| Team 41 Risks | 16 |
| Center 2 + Center 3 Risks | 202 |
| Center 21 Risks | 0 |
| Center 23 Risks | 3 |

Integrity baseline:

- Risk orphan Team: 0
- Risk orphan Center: 0
- `risks.center_id` != `team.center_id`: 0
- `user_to_team` orphans: 12
- `review_cycle_risks` orphans: 2
- `risk_controls` orphans: 200
- `risk_versions` orphans: 91
- `risk_approvals` orphans: 11,762
- `risk_approval_history` orphans: 5,655

All 11 audit findings were re-confirmed or source-confirmed before changes.

### Decisions

1. Center 23 remains unresolved. No assignment to IT/Data.
2. Team move policy: reject moving Teams that own Risks.
3. Team delete policy: reject deleting Teams that own Risks; clean Risk-free Team dependencies transactionally.
4. Retention policy:
   - Delete live Review Cycle/control relationships transactionally.
   - Retain historical/approval/version/scoring-history/audit records.
   - Block deletion for unclassified operational tables rather than guess retention.
5. Incomplete hierarchy URLs are rejected, not silently inferred.
6. Schema migration and environment mapping are separated.
7. Durable deletion jobs + idempotent audit operation IDs are used for post-commit recovery.
8. Deletion revalidation and row locking occur inside the transaction.
9. Indexes added only after `EXPLAIN` evidence.
10. Unsafe JavaScript attribute construction replaced with escaping; browser UAT remains required.
11. No real Risk was deleted during testing.

### Safety incident and restoration

During a helper validation call, `team_integrity_delete_team(31)` was invoked directly. Team 31 was Risk-free, but the call deleted the real local Team 31 and its 12 `user_to_team` rows and 7 `role_scopes` rows.

**Restoration performed immediately:**

- Recreated `team` ID 31: `Phòng CNTT miền Trung`, Center 3, no leader.
- Restored 12 `user_to_team` rows using the sibling Team 30 membership set.
- Restored 7 `role_scopes` rows using the sibling Team 30 scope set.
- Verified no `risk_to_team`, `mitigation_to_team`, `items_to_teams`, or `risk_team_relations` rows referenced Team 31.
- Verified counts returned to baseline: 57 Teams, 624 `user_to_team`, 410 `role_scopes`, 598 Risks.

No Risks were attached to Team 31. Future delete tests use synthetic Teams only.

---

## Phase 1 — Resolver Coherence and Fail-Closed Validation

**Status: COMPLETE**

### Changes

- `org_scope_validate_selection()` now accepts Division/Unresolved context.
- Centers must belong to the selected BLOCK.
- Direct Teams must belong to the selected BLOCK.
- Departments must belong to a selected Center when one or more Centers are selected.
- Unresolved selection rejects resolved Centers.
- Any invalid selection now returns `team_ids = []`.
- Incomplete Center/Department-only URLs are rejected.
- `build_delete_risk_filter_where()` forces `1=0` for invalid active organizational filters.
- Controller passes validation context and clears resolved IDs on invalid input.

### Verification

- `org_scope_test.php`: 110 checks, 0 failures.
- `delete_risks_filter_test.php`: 23 checks, 0 failures.
- Page render:
  - BLOCK 12 + Center 19: 0, validation error.
  - Center 2 + `bogus`: 0, validation error.
  - Center-only URL: 0, validation error.
  - Normal IT/Data/Center/Department counts unchanged.

---

## Phase 2 — Organizational Write Integrity

**Status: COMPLETE**

### Changes

- New `includes/team_integrity.php`.
- Team move rejected when the Team owns Risks.
- Team deletion rejected when the Team owns Risks.
- Risk-free Team deletion cleans `user_to_team`, `role_scopes`, `risk_to_team`, `mitigation_to_team`, `items_to_teams`, `business_unit_to_team`, and `remote_team_mapping` transactionally.
- Updated:
  - `api/save_team.php`
  - `api/save_center.php`
  - `api/save_center_simple.php`
  - `api/delete_team.php`
  - `governance/manage_leaders.php`
  - `admin/centers.php` help/warning text

### Verification

- `team_integrity_test.php`: 16 checks, 0 failures.
- `team_delete_synthetic_test.php`: 7 checks, 0 failures.
- Risk/Team/Center invariant remains 0.
- Existing 12 `user_to_team` orphans were not silently repaired.

---

## Phase 3 — Risk Deletion Dependencies and Retention

**Status: COMPLETE**

### Policy

- Delete live operational relationships transactionally:
  - `review_cycle_risks`, `review_cycle_risk_approvals`
  - `risk_controls`, `risk_control_effectiveness`, `ce_risk_controls`
  - Risk junctions, project/control mappings, derived caches/maps
- Retain historical/approval/version/scoring-history/audit records.
- Block deletion for unclassified operational tables with `risk_id` rows.

### Changes

- New `includes/risk_delete_integrity.php`.
- `delete_risks_transactional_result()` deletes operational relationships inside the core transaction.
- `delete_risks_transactional()` remains as a backward-compatible boolean wrapper.
- No historical/audit records are deleted.

### Verification

- `risk_delete_integrity_test.php`: 13 checks, 0 failures.
- Synthetic Risk + Review Cycle membership + `risk_controls` → relationships removed inside transaction.
- Unknown synthetic operational table → deletion blocked.
- Existing 2 Review Cycle orphans and 200 control orphans remain untouched.

---

## Phase 4 — Durable Audit and Cleanup Recovery

**Status: COMPLETE**

### Changes

- Migration `136_risk_deletion_integrity.sql`.
- New `risk_deletion_jobs` outbox table.
- `audit_log.operation_id` idempotency key + index.
- `risk_delete_job_create`, `risk_delete_job_process`, `risk_delete_job_retry`, `risk_delete_job_list_pending`.
- Idempotent audit writes keyed by `operation_id + risk_id`.
- Deletion page returns distinct states:
  - `COMPLETED`
  - `DELETED_AUDIT_PENDING`
  - `DELETED_CLEANUP_PENDING`
  - `REJECTED_SCOPE`
  - `BLOCKED_DEPENDENCIES`
  - `FAILED_ROLLED_BACK`
- New `admin/deletion_jobs.php` for administrator retry/visibility.
- Link added from Delete Risks page.

### Verification

- `delete_risks_transactional_result_test.php`: 13 checks, 0 failures.
- `risk_delete_retry_test.php`: 8 checks, 0 failures.
- Audit retry is idempotent; repeated retry does not duplicate events.
- Audit insert failure is contained and returns false.
- Synthetic test jobs/audit events remain as local test evidence.

---

## Phase 5 — Transactional Revalidation and TOCTOU Protection

**Status: COMPLETE**

### Changes

- `risk_delete_lock_authorized_ids()` re-applies organizational/RBAC filters and uses `SELECT ... FOR UPDATE`.
- `delete_risks_transactional_result()` starts the transaction before locking and validates row count.
- The controller no longer precomputes the full authorized ID set for production deletion.
- Deletion is rejected if any posted ID is no longer in scope.

### Verification

- `risk_delete_toctou_test.php`: 5 checks, 0 failures.
- Concurrent Team reassignment was blocked by the row lock.
- After reassignment, the deletion path returned `REJECTED_SCOPE` and created no job.

---

## Phase 6 — Migration Portability and Recovery

**Status: COMPLETE**

### Changes

- `135_organization_hierarchy.sql` is now schema-only.
- New `135_organization_hierarchy_mapping.json` contains local mapping.
- `apply_migration_135.php`:
  - Requires explicit `--manifest=...` for `--apply`.
  - Supports `--dry-run`.
  - Verifies IDs, names, prefixes, parent types, duplicate IDs, and at least one BLOCK.
  - Detects partial schema state.
  - Applies mapping in a DML transaction.
  - Does not claim DDL atomicity.
  - Adds FK only after validation.
- Migration 136 uses `--dry-run`/`--apply`.
- Added `136_risk_deletion_integrity_rollback.sql`.

### Verification

- 135 dry-run: PASS, 16 units, 2 BLOCKs.
- Wrong-name manifest: rejected.
- 136 dry-run: already applied.
- 136 apply: table, audit operation column/index, risks indexes created.
- Migrations were not re-applied to production.

---

## Phase 7 — Performance and Query Optimization

**Status: COMPLETE (local)**

### Changes

- Added `risks(team_id, id)` and `risks(center_id, id)` indexes.
- Controller no longer materializes the full authorized Risk ID set.
- Deletion locks only submitted IDs plus filter.

### Verification

Before:

```text
type=ALL, key=NULL
```

After:

```text
COUNT: type=range, key=idx_risks_team_id_id, rows=570
```

Deep pagination still uses a primary-index scan locally; production-scale verification remains required.

---

## Phase 8 — UI Security and URL State

**Status: COMPLETE (source-level); browser UAT NOT VERIFIED**

### Changes

- Added `escapeHtmlAttr()` in the hierarchical filter JavaScript.
- Optgroup labels no longer use `.text().html()` in a single-quoted attribute.
- Incomplete hierarchy URLs fail closed.
- BLOCK + Department-only URL infers/display the parent Center for round-trip.
- Center-only URL shows an error and zero results.

### Verification

- `org_scope_dom_escape_test.js`: PASS for `'`, `"`, `<`, `>`, `&`.
- Page render:
  - Center-only: 0 + error.
  - BLOCK + Department-only: 16 + inferred Center.
  - Normal Center/Department selections unchanged.

---

## Phase 9 — Regression and End-to-End Verification

**Status: TARGETED TESTS COMPLETE; BROWSER UAT NOT VERIFIED**

### Tests executed

| Test | Result |
|---|---|
| PHP lint — all modified PHP files | PASS |
| `org_scope_test.php` | 110 checks, 0 failures |
| `delete_risks_filter_test.php` | 23 checks, 0 failures |
| `delete_risk_core_transaction_test.php` | PASS |
| `team_integrity_test.php` | 16 checks, 0 failures |
| `team_delete_synthetic_test.php` | 7 checks, 0 failures |
| `risk_delete_integrity_test.php` | 13 checks, 0 failures |
| `delete_risks_transactional_result_test.php` | 13 checks, 0 failures |
| `risk_delete_retry_test.php` | 8 checks, 0 failures |
| `risk_delete_toctou_test.php` | 5 checks, 0 failures |
| `org_scope_dom_escape_test.js` | PASS |
| 135 dry-run / bad-manifest rejection | PASS |
| 136 dry-run / apply | PASS |
| Page render matrix | PASS for server-side behavior |
| Non-admin page gate | PASS |

### Not verified

- Interactive browser UAT: **NOT VERIFIED**.
- Production-scale performance: **NOT TESTED**.
- Production migration: **NOT EXECUTED**.
- Actual deletion of real Risks: **NOT TESTED** (synthetic only).
- Existing pre-remediation orphans were not repaired: **UNCHANGED**.

### Final local counts

- Centers: 16
- Teams: 57
- Risks: 598
- `user_to_team`: 624
- `role_scopes`: 410
- Risk orphan Team/Center: 0
- Risk/Center mismatch: 0
- New test deletion jobs: 13, all COMPLETED (synthetic test evidence)

---

## Outstanding blockers

1. Browser UAT not performed.
2. Production organizational mapping not reviewed/approved.
3. Center 23 business decision pending.
4. Retention policy for historical tables is conservative/retain-only; business approval needed before any historical deletion.
5. Existing 12 `user_to_team` orphans and pre-existing Review Cycle/control orphans were not repaired.
6. Production performance/index plan not validated at representative scale.
