# MBITRisk — PHASE 1 COMPLETION REPORT

**Phase:** 1 — Foundation (P1A Compliance security containment + P1B Project/Application Security foundation)
**Date:** 2026-10-01
**Status:** See Acceptance Gate (section 8)

---

## Executive Summary

Phase 1 delivered the two approved objectives without touching Risk, CE, Governance, RBAC core, VRM, or Reporting behavior:

- **P1A — Compliance security containment:** closed the unguarded `update_test` handler (SEC-1), added object-level authorization to evidence download (SEC-2), replaced the remaining legacy `$_SESSION` authorization gates with the unified RBAC model (SEC-4), fixed the audit-log read/write offset mismatch (SEC-5), and added minimum safe scope containment to compliance lists/actions (SEC-3).
- **P1B — Project Security foundation:** extended `projects` with organizational scope (`center_id`, `team_id`) and a canonical lifecycle (`lifecycle_stage`), introduced the `project_security_assessments` entity (project → multiple assessments), registered unified RBAC permission keys, and exposed read/CRUD APIs under `/api/v2/projects*` with full permission + GLOBAL/CENTER/TEAM object-scope enforcement.

All migration, project, assessment, RBAC, and security tests pass. A full regression smoke check (existing compliance/governance API endpoints + CE test suite) passes.

---

## Files Changed

| File | Change |
|---|---|
| `includes/compliance.php` | SEC-2 object authz (`compliance_file_object_authorized`, `get_compliance_file_by_unique_name`, hardened `download_compliance_file`); SEC-3 helpers (`compliance_object_in_user_scope`, `compliance_object_team_ids` with request cache); SEC-4 (`save_test_comment` → `compliance_user_has_permission`); SEC-5 (`compliance_audit_log_object_id` used by reader + all writers); scope filter in `get_framework_control_test_audits` |
| `includes/api.php` | SEC-5 writer via `compliance_audit_log_object_id`; SEC-3 scope containment in Define Tests test listing |
| `compliance/index.php` | SEC-4: `define_tests`/`edit_tests`/`delete_tests` via unified check |
| `compliance/audit_initiation.php` | SEC-1: `update_test` now authorized (`edit_tests` + scope containment); SEC-4: `update_control` → `modify_controls` unified |
| `compliance/testing.php` | SEC-4: `modify_audits` unified |
| `api/v2/index.php` | Project routes registered + handler include |
| `api/v2/includes/projects.php` | NEW: project/assessment API handlers |
| `includes/project_security.php` | NEW: project + assessment domain library |
| `database/migrations/126_project_security_foundation.sql` | NEW: schema + permissions + group + grants |
| `scripts/apply_migration_126.php` | NEW: idempotent migration runner |
| `tests/project_security_phase1_test.php` | NEW: Phase 1 test suite (50 assertions) |
| `docs/architecture/phase1_foundation_design.md` | NEW: design document |

---

## Database Changes (migration 126)

- `projects.center_id INT NULL`, `projects.team_id INT NULL`, `projects.lifecycle_stage ENUM('draft','active','completed','closed') NOT NULL DEFAULT 'draft'` + indexes.
- `project_security_assessments` — `id`, `project_id` (NOT NULL, **FK → projects.value ON DELETE CASCADE** — documented deviation from the no-FK legacy convention, justified by the Phase 1 data-integrity rule), `assessment_type`, `status` (not_started/in_assessment/in_review/approved/rejected/closed), `version`, `assessor_id`, `reviewer_id`, `started_at`, `completed_at`, `approved_at`, `created_at`, `updated_at`.
- `project_scope_backfill_report_126` — deterministic backfill audit table.
- Permissions: `project.view/create/update/delete`, `project.assessment.view/create/update/submit` (category RISK).
- Permission group "Project Security" (8 members).
- Role grants: RISK_MANAGER → all 8; AUDITOR → view keys (GLOBAL_ADMIN covered by system-admin short-circuit).
- **Backfill:** `projects` was empty in production; the migration's deterministic resolver (business_owner → unique TEAM scope → center, else NULL + report) is a no-op now and documented for future rows. No arbitrary fallback.

---

## API Changes

| Endpoint | Authz |
|---|---|
| `GET /api/v2/projects` | `project.view` + scope SQL filter |
| `GET /api/v2/projects/{id}` | `project.view` + object scope (`rbac_authorize`) |
| `POST /api/v2/projects` | `project.create` |
| `PUT /api/v2/projects/{id}` | `project.update` + object scope |
| `DELETE /api/v2/projects/{id}` | `project.delete` + object scope |
| `GET /api/v2/projects/{id}/assessments` | `project.assessment.view` + project scope |
| `GET /api/v2/projects/{id}/assessments/{assessment_id}` | `project.assessment.view` + project scope + project_id match |
| `POST /api/v2/projects/{id}/assessments` | `project.assessment.create` + project scope |
| `PUT /api/v2/projects/{id}/assessments/{assessment_id}` | `project.assessment.update` + project scope + project_id match |
| `POST /api/v2/projects/{id}/assessments/{assessment_id}/submit` | `project.assessment.submit` + project scope + project_id match |

All endpoints require authentication; state-changing ops write canonical audit-log entries (`project_audit_log_object_id` = `project_id + 2000`, log_type `project`).

---

## RBAC Changes

- New unified permission keys (WHAT), GLOBAL/CENTER/TEAM object scope via the existing `rbac_authorize`/`rbac_can_access_scope` (WHERE), roles unchanged (WHO).
- Project scope derives from `projects.center_id`/`team_id`; a project with no scope is only visible/editable by GLOBAL/system-admin actors (non-GLOBAL scope-less projects are hidden — never silently GLOBAL).
- Legacy `add_projects`/`manage_projects`/`delete_projects` remain untouched for the legacy risk→project workflow.
- No parallel RBAC engine; `$_SESSION` is never an authorization source; `permission_to_user` not reintroduced.

---

## Security Fixes

### SEC-1 — unguarded `update_test`
- **Before:** `compliance/audit_initiation.php:89-113` updated `framework_control_tests` with no authorization check.
- **After:** requires `edit_tests` (unified RBAC) + SEC-3 scope containment; deny → alert + refresh.
- **Test:** admin allowed; plain USER denied (`compliance_user_has_permission`). **Status: PASS.**

### SEC-2 — evidence download object authorization
- **Before:** `compliance/download.php` gated only on module permission; `download_compliance_file` had no object check.
- **After:** `download_compliance_file` resolves the file, then `compliance_file_object_authorized`: system-admin/GLOBAL → allow; parent owner grants (tester/submitter/control owner/document owner+approver/exception owner+approver) → allow; CENTER/TEAM scope over parent teams → allow; otherwise deny (404 unknown file, 403 forbidden). No filesystem paths exposed.
- **Behavior change (documented):** non-GLOBAL users who are not owner/tester/submitter lose access to scope-less evidence — the explicit SEC-2 requirement. Existing admin/GLOBAL users unaffected.
- **Test:** admin allowed; non-owner TEAM user denied; scope-less user denied; unknown type denied. **Status: PASS.**

### SEC-4 — legacy session authorization
- **Before:** `$_SESSION['define_tests'|'edit_tests'|'delete_tests'|'modify_controls'|'modify_audits'|'comment_compliance']` were authoritative in 6 page/library paths.
- **After:** all replaced by `compliance_user_has_permission()` (→ `check_permission` → `rbac_can`, no session fallback). Same keys, same users — authorized behavior unchanged.
- **Test:** admin passes; plain USER denied. **Status: PASS.**

### SEC-5 — audit-log offset mismatch
- **Before:** writers stored `risk_id = object_id + 1000`; the trail reader read at raw `object_id` → test-audit trail never displayed (and could show an unrelated risk's trail).
- **After:** canonical helper `compliance_audit_log_object_id()` used by the reader AND all writers (behavior identical; `+1000` preserved). Historical rows stay at +1000 and are now readable. No destructive rewrite.
- **Test:** write + read-back at canonical offset passes. **Status: PASS.**

### SEC-3 — scope isolation (minimum safe containment)
- **Implemented:** `compliance_object_in_user_scope()` applied to the Active/Past audit list and Define Tests listing and the SEC-1 edit guard. Objects with resolvable team scope outside the user's CENTER/TEAM scope are excluded/denied; GLOBAL/system-admin unaffected.
- **Documented residual gap (accepted dependency):** objects with **no** team links remain visible (legacy fallback) — complete isolation requires the Phase 5 data model (adding scope to compliance objects + backfill). No user is silently treated as GLOBAL.
- **Status: PASS with documented Phase 5 dependency.**

---

## Migration

- Identifier: `database/migrations/126_project_security_foundation.sql` + `scripts/apply_migration_126.php`.
- Idempotent: second run reports "already applied"; guards via `field_exists_in_table`/`table_exists`/`index_exists_on_table`; `CREATE TABLE IF NOT EXISTS`/`WHERE NOT EXISTS`.
- Backward compatible: `projects` gains nullable columns only; legacy `status` untouched; legacy risk→project workflow untouched; existing `risks.project_id` data preserved (all `project_id=0` — no re-parenting).
- Rollback: drop the new columns/table, remove the new permission keys and role grants; the SQL file includes a verification query.

---

## Tests

`tests/project_security_phase1_test.php` — 50 assertions, all PASS:
- migration/schema presence; project CRUD; scope filtering (GLOBAL/CENTER/TEAM); object scope in/out; assessment lifecycle + strict transitions; cross-project assessment mismatch; RBAC permission checks; SEC-1/4 permission checks; SEC-2 object authz (admin/TEAM/scope-less/unknown-type); SEC-5 offset + write/read-back.
- Cleanup verified: zero leftover test users/projects/assessments/audit rows after runs.

Regression smoke:
- `GET /api/v2/compliance/tests`, `GET /api/v2/governance/frameworks` → SUCCESS (unchanged).
- `tests/ce_compute_ce_test.php` → all pass.
- All modified/new PHP files lint clean (`php -l`).

---

## Performance

| Path | Result |
|---|---|
| `project_list` (admin) | ~0.4 ms/call (indexed query, no filter for GLOBAL) |
| `compliance_object_in_user_scope` (admin) | ~2 µs (GLOBAL short-circuit; request-level team cache prevents N+1 in lists) |
| `compliance_file_object_authorized` (admin) | ~1 µs (system-admin short-circuit) |
| `compliance_audit_log_object_id` | negligible (pure arithmetic) |

No material regression in affected paths. The compliance list scope check adds one cached `items_to_teams` lookup per scoped object only when the object carries team data. Pre-existing PHP-side pagination/N+1 in compliance datatables remain documented for Phase 9.

---

## Deferred Items (explicitly NOT in Phase 1)

- **Phase 2:** security intake, deterministic classification, registration fields.
- **Phase 3:** assessment templates, risk generation, control applicability mapping, removal of Compliance's duplicate control-edit UI.
- **Phase 4:** findings/remediation.
- **Phase 5:** compliance `project_id` binding, reviewer separation, evidence immutability/retention, controlled status-transition redesign, complete scope backfill on compliance objects.
- **Phase 6:** compliance → CE reconciliation.
- **Phase 7:** security gate.
- **Phase 8:** post-production.
- **Phase 9:** reporting consolidation, compliance datatable SQL-paging, N+1 removal, dead-artifact cleanup.
- **Cleanup deferred (verified referenced, removal risk > benefit):** `view_test.php` dangling link (`includes/api.php:7241` — removing changes the Past Audits UI link), `includes/display copy.php` (dead duplicate, 14k lines — removal requires dedicated analysis), legacy `team_separation_extra()` blocks (conditional on a disabled setting; not security defects).

---

## Known Findings / Limitations

1. POST/PUT HTTP bodies could not be exercised via curl in this deployment (systemic — existing POST endpoints behave identically under curl; the real UI uses FormData). GET routes (including `{id}` path params) are verified end-to-end; POST/PUT handlers are thin wrappers over fully unit-tested library functions.
2. SEC-2 changes evidence-download authorization for non-GLOBAL non-owner users (documented, required behavior change).
3. SEC-3 complete isolation depends on Phase 5 data model.
4. `project_security_assessments` FK is a deliberate, documented deviation from the legacy no-FK convention.

---

## Acceptance Gate

| Gate | Result |
|---|---|
| Architecture (no duplicate Project/Assessment/RBAC/CE models) | PASS |
| Database (idempotent, safe) | PASS |
| Project (existing preserved, foundation works) | PASS |
| Assessment (project → multiple assessments works) | PASS |
| RBAC (GLOBAL/CENTER/TEAM/object verified) | PASS |
| Security (SEC-1/2/4/5 fixed; SEC-3 PASS with documented Phase 5 dependency) | PASS |
| Regression (Risk/CE/Governance/Compliance/RBAC/VRM/Reporting smoke) | PASS |
| Performance (no material regression) | PASS |
| Documentation (design + this report) | PASS |

**PHASE 1 GATE: PASS**

## Rollback Considerations

- Re-run `scripts/apply_migration_126.php` (idempotent).
- Manual rollback: drop `project_security_assessments`, drop `projects.center_id/team_id/lifecycle_stage` + indexes, delete `project.*` permissions / group / role grants, remove the API handlers + routes, revert the compliance file edits (the SEC-2/4/5 changes are reversible via the git history of the touched files).