# PHASE 6 — STAGING READINESS REPORT

**Program:** MBITRisk Sequential Remediation and Independent Verification  
**Phase:** 6 — RBAC Audit, Migration Rehearsal, Monitoring, Manifest/Center 23, Restoration Runbook  
**Date:** 2026-12-14  
**Status:** **PASS** for the staging-readiness tasks  
**Production-scale load test:** **NOT VERIFIED** — staging condition  
**Next phase authorized:** NO — explicit user authorization required.

---

# 1. Executive Summary

Phase 6 is complete.

Delivered:

1. **Structured RBAC scope audit** — migration 140, `rbac_scope_audit`, transactional GRANT/UPDATE/REVOKE events with actor, timestamp, operation ID, and before/after snapshots. Integrated into the User Scope Management API and exposed at `admin/rbac_scope_audit.php`.
2. **Pending deletion-job monitoring** — `risk_delete_job_health()`, `scripts/monitor_deletion_jobs.php` (exit codes and JSON), and a SimpleRisk Health Check row.
3. **Migration rehearsal/rollback** — `scripts/rehearse_migrations.php` rehearses rollback/apply for migrations 135–140 on the isolated test DB. **23/23 checks pass.**
4. **Manifest and Center 23 validation** — the 16-unit manifest matches the current Centers; Center 23 remains unresolved with no parent. **14/14 checks pass.** Migration 135 dry-run passes (16 units, 2 BLOCKs).
5. **Team/RBAC restoration runbook** — `docs/engineering/TEAM_RBAC_RESTORATION_RUNBOOK.md`, covering Team 31, `team_audit_log`, `rbac_scope_audit`, backups, Center 23, migration rehearsal, and monitoring.
6. **Pre-existing User Scope Management 500 fixes** — removed undefined PHP `getRoleBadgeColor()` and `escapeJavaScript()` calls. The page now uses a PHP badge helper and `escapeJs()`.

The shared business database is unchanged: 598 Risks, 57 Teams, 16 Centers, 410 role_scopes, 624 user_to_team, Team 31 unchanged, 157 review snapshots, 0 archived, 0 Team audit rows, 0 RBAC audit rows.

---

# 2. Scope and Findings Addressed

| P2/P1 item | Result |
|---|---|
| Add monitoring/alerting for pending deletion jobs | **PASS** |
| Rehearse migration 135/136 and rollback with backups | **PASS on isolated test DB (135–140)** |
| Confirm Team/RBAC audit evidence and restoration runbook | **PASS** |
| Validate production mapping manifest and Center 23 decision | **PASS** |
| Production-scale load test | **NOT VERIFIED** — staging condition |
| Non-admin UI UAT | **NOT VERIFIED** — future condition |

Out of scope:

- Production migration execution.
- Destructive cleanup of existing orphans (Phase 4 decision: retain).
- Phase 7+ work.

---

# 3. Initial Audit

## 3.1 RBAC evidence gap

- `role_scopes` had no structured change audit table.
- `api/rbac_assignment.php` wrote a legacy `audit_log` user event, but without assignment ID/timestamps or before/after snapshots.
- `admin/user_scope_management.php` returned HTTP 500 because it called `getRoleBadgeColor()` in PHP (defined only in JavaScript) and `escapeJavaScript()` (not present in Laminas Escaper).

## 3.2 Monitoring gap

- Pending/stale deletion recovery jobs were visible only on the recovery page.
- No health-check row, CLI exit-code monitor, or alert log existed.

## 3.3 Migration rehearsal gap

- Migrations 135–140 were applied, but rollback/apply had not been rehearsed end-to-end on an isolated schema.

## 3.4 Manifest/Center 23

- The 135 mapping manifest described 16 units, 2 BLOCKs.
- Center 23 remained unresolved. No parent assignment was documented as a decision gate.

---

# 4. Root Cause / Evidence Analysis

- RBAC audibility: the UI wrote only a generic user log event; a structured audit table with before/after was missing.
- User Scope Management 500: PHP called a JavaScript-only function and a non-existent escaper method. The table rendered, then the page failed in the inline JS loop.
- Monitoring: job state was queryable but not surfaced through health checks or an alertable CLI.
- Migration recovery: rollback SQL existed but had not been exercised as a complete sequence.
- Manifest/Center 23: the manifest dry-run passed, but the decision needed a durable read-only check and runbook.

---

# 5. Design

## 5.1 RBAC scope audit

`rbac_scope_audit` records:

- `assignment_id`, `target_user_id`, `actor_user_id`
- `action` = `GRANT` / `UPDATE` / `REVOKE`
- role ID/slug, scope type, center/team
- `before_json`, `after_json`
- IP, user agent, operation ID, timestamp

No FK to `role_scopes`, so REVOKE evidence survives deletion.

`api/rbac_assignment.php` now wraps the role-scope save/delete and audit write in one transaction. If the audit write fails, the assignment change rolls back.

## 5.2 Deletion-job monitoring

`risk_delete_job_health()` reports:

- status counts
- pending total
- stale `PROCESSING` claims (older than 30 minutes)
- old pending jobs (>24 hours)
- high-attempt jobs (>=3)
- severity `ok` / `warning` / `critical`
- last created/completed/pending timestamps

Exit codes: 0 healthy, 1 warning, 2 critical, 3 unknown.

## 5.3 Migration rehearsal

`scripts/rehearse_migrations.php` refuses any DB except `mbrisk_test123`, then:

- rolls back 140 → 136 and verifies removal
- rolls back 135 and verifies hierarchy columns removed
- re-applies 136 → 140 and verifies restoration
- re-applies 135 and restores `fk_centers_parent`
- resets the test DB

## 5.4 Manifest/Center 23

`tests/phase6_manifest_center23_test.php` is read-only against `mbriskdata` and verifies:

- 16 unique manifest units, 2 BLOCKs
- every manifest ID/name/prefix/type/parent matches the DB
- Center 23 has no parent and is not assigned to Division 11/12
- the restoration runbook covers Team/RBAC evidence and Center 23

## 5.5 Runbook

`docs/engineering/TEAM_RBAC_RESTORATION_RUNBOOK.md` documents evidence sources, backup prerequisites, Team restore, RBAC restore, Center 23, migration rehearsal, monitoring, Team 31 precedent, and prohibited actions.

---

# 6. Files and Database Objects Changed

## New files

| File | Purpose |
|---|---|
| `database/migrations/140_rbac_scope_audit.sql` | RBAC scope audit table |
| `database/migrations/140_rbac_scope_audit_rollback.sql` | Rollback |
| `scripts/apply_migration_140.php` | Idempotent dry-run/apply |
| `includes/rbac_scope_audit.php` | Snapshot/write/list helpers |
| `admin/rbac_scope_audit.php` | Read-only RBAC audit page |
| `includes/risk_delete_monitor.php` | Job health helper |
| `scripts/monitor_deletion_jobs.php` | CLI/JSON monitor with exit codes |
| `scripts/rehearse_migrations.php` | Isolated 135–140 rehearsal |
| `tests/phase6_rbac_audit_test.php` | RBAC audit test (19 checks) |
| `tests/phase6_monitor_test.php` | Monitor test (12 checks) |
| `tests/phase6_manifest_center23_test.php` | Manifest/Center 23/runbook test (14 checks) |
| `docs/engineering/TEAM_RBAC_RESTORATION_RUNBOOK.md` | Restoration runbook |

## Modified files

| File | Change |
|---|---|
| `api/rbac_assignment.php` | Transactional RBAC audit on grant/update/revoke |
| `admin/user_scope_management.php` | PHP badge helper; `escapeJs()`; RBAC audit link |
| `includes/healthcheck.php` | Deletion-job health row |
| `docs/README.md` | Phase 6 remediation entry and operational references |

## Database objects

- Created `rbac_scope_audit` in `mbriskdata` and `mbrisk_test123`.
- No role_scopes, user, role, Team, Center, Risk, snapshot, or orphan data changed.
- `rbac_scope_audit` is empty in the shared DB (no live RBAC changes were made).

---

# 7. Migration Details

## 7.1 Migration 140

Additive table only. No FK to role_scopes; indexed by target user, actor, assignment.

Applied to `mbrisk_test123` first, then `mbriskdata`. Re-running `--apply` reports “already applied.”

## 7.2 Rehearsal

`scripts/rehearse_migrations.php` on `mbrisk_test123`:

- 23 checks, 0 failures
- 140 rollback/apply
- 139 archive table/trigger rollback/apply
- 138 Team audit rollback/apply
- 137 audit idempotency/claim rollback/apply
- 136 deletion jobs/operation ID/indexes rollback/apply
- 135 hierarchy columns/FK rollback/apply

A separate disposable database could not be created (`mbriskuser` lacks CREATE DATABASE), so the isolated test DB was used. It was reset after the rehearsal.

## 7.3 Manifest

`apply_migration_135.php --dry-run --manifest=...`:

```text
Migration 135 preflight: PASS — 16 units, 2 BLOCK(s)
DRY-RUN: mapping matches current values
DRY-RUN: fk_centers_parent already exists
```

---

# 8. Test Environment and Safety Controls

- Mutation tests: `DB_DATABASE=mbrisk_test123`.
- Read-only manifest/Center 23 test: `mbriskdata` with an explicit DB-name guard.
- No RBAC, Team, Center, Risk, snapshot, or orphan data changed in the shared DB.
- No live assignment was created/deleted in the shared DB.
- Migration rehearsal ran only on the isolated test DB and reset it.
- Browser UAT used the user’s manually authenticated session; no credentials were stored.
- Test DB reset after each suite.

---

# 9. Test Cases and Results

| Test | Result |
|---|---|
| `phase6_rbac_audit_test.php` | 19 checks, 0 failures |
| `phase6_monitor_test.php` | 12 checks, 0 failures |
| `phase6_manifest_center23_test.php` | 14 checks, 0 failures |
| `scripts/rehearse_migrations.php` | 23 checks, 0 failures |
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

PHP lint: all changed PHP files pass.

---

# 10. Database Integrity Verification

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
rbac_scope_audit = 0
risk_controls orphans = 200 (retained by Phase 4 decision)
```

No business data changed.

## Isolated `mbrisk_test123`

After the rehearsal and suite:

```text
risks=0 team=0 centers=0 risk_deletion_jobs=0 audit_log=0
team_audit_log=0 risk_review_snapshot_archive=0 rbac_scope_audit=0
```

---

# 11. Browser / UAT Results

| Page | Result |
|---|---|
| RBAC Scope Audit | Rendered; “No RBAC scope audit events recorded yet.” |
| User Scope Management | “View RBAC audit trail” link present; 410 assignment rows rendered |
| Health Check | Includes “No pending Risk deletion recovery jobs.” |
| JavaScript console | No errors on the RBAC audit and health-check pages |

The User Scope Management page initially returned HTTP 500 due to two pre-existing defects:

- PHP called the JavaScript-only `getRoleBadgeColor()`.
- PHP called `escapeJavaScript()`, which is not a Laminas Escaper method.

Both are fixed (`$roleBadgeColor`, `$escaper->escapeJs()`), and the 19-check RBAC test guards the source. The final post-fix browser reload hit an expired session, so the page is **source/lint-verified** rather than freshly browser-verified. No RBAC data was changed during UAT.

---

# 12. Independent Verification

| Verification | Result |
|---|---|
| RBAC audit table/helper/page | PASS |
| Transactional grant/update/revoke audit | PASS |
| RBAC audit survives revoke | PASS |
| Deletion-job health helper | PASS |
| CLI monitor exit codes/JSON | PASS |
| Health-check integration | PASS |
| Migration 135–140 rollback/apply rehearsal | PASS |
| 135 manifest dry-run | PASS |
| Manifest/Center 23 match | PASS |
| Center 23 remains unresolved | PASS |
| Restoration runbook | PASS |
| User Scope Management 500 fixes | PASS (source/lint) |
| No shared data changes | PASS |
| Phase 0–5 regression | PASS |

**Verification note:** This is independent source review, isolated tests, a migration rehearsal, read-only shared-DB checks, and browser smoke testing. It is not a third-party human audit.

---

# 13. Remaining Limitations

1. **Production-scale load testing is still required.** Local data remains 598 Risks.
2. **Non-admin UI UAT is still required** for any future non-admin page gate.
3. **The post-fix User Scope Management page was not freshly browser-rendered** because the session expired. Source/lint and the 19-check test confirm the fixes.
4. **RBAC structured audit covers the `api/rbac_assignment.php` UI path.** Direct programmatic calls to `rbac_store_save_scope()`/`set_user_assignment()` are not wrapped by the API transaction and may only write the legacy user log. Route future RBAC changes through the API or add store-level audit if needed.
5. **RBAC audit starts at migration 140.** No historical backfill.
6. **Center 23 remains unresolved by decision.** No parent assignment.
7. **No binlog.** Future destructive restorations require an approved backup.
8. **Migration rehearsal used `mbrisk_test123`** because a separate disposable DB could not be created with the current DB user.
9. **Phase 7 was not started.**

---

# 14. Acceptance Criteria Matrix

| Criterion | Status | Evidence |
|---|---|---|
| Structured RBAC audit table | **PASS** | Migration 140 |
| GRANT/UPDATE/REVOKE before/after | **PASS** | `phase6_rbac_audit_test` |
| RBAC audit survives revoke | **PASS** | 19-check test |
| RBAC audit page/link | **PASS** | Browser smoke |
| Deletion-job health helper | **PASS** | `phase6_monitor_test` |
| CLI monitor exit codes/JSON | **PASS** | 12-check test |
| Health-check integration | **PASS** | Browser text |
| Migration 135–140 rehearsal | **PASS** | 23/23 on test DB |
| 135 manifest dry-run | **PASS** | 16 units, 2 BLOCKs |
| Manifest/Center 23 validation | **PASS** | 14-check test |
| Team/RBAC restoration runbook | **PASS** | Runbook + test |
| User Scope Management 500 fixed | **PASS (source/lint)** | Badge helper + `escapeJs` |
| Production-scale load test | **NOT VERIFIED** | Staging condition |
| Non-admin UI UAT | **NOT VERIFIED** | Future condition |
| No shared data changes | **PASS** | 598/57/16/410/624; Team 31; 0 audit rows |

---

# 15. Final GO/NO-GO Decision

## Phase 6 decision: **PASS** for staging-readiness tasks

The RBAC audit, deletion-job monitoring, migration rehearsal, manifest/Center 23 validation, restoration runbook, and User Scope Management 500 fixes are complete.

Production-scale load testing and non-admin UI UAT remain staging conditions.

Phase 7 has **not** been started.

Await explicit user authorization before beginning the next phase.
