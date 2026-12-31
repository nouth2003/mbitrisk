# Phase 1 — Foundation Design

**Scope:** P1A Compliance security containment (SEC-1/2/4/5 + SEC-3 minimum) and P1B Project/Application Security foundation (`projects` scope+lifecycle, `project_security_assessments`, RBAC, APIs, migration, tests).
**Status:** Approved design — implementation follows.

---

## A. Existing Project model (preflight result)

- Table `projects` (live schema): `value` (PK int11), `name` varchar(100), `due_date` timestamp NULL, `consultant` int NULL, `business_owner` int NULL, `data_classification` int NULL, `order` int NOT NULL DEFAULT 999999, `status` int NOT NULL DEFAULT 1.
- `status` semantics: 1 Active, 2 On Hold, 3 Completed, 4 Canceled (reporting.php:4993-5001 CASE map). Managed by `get_project_status`/`update_project_status` (functions.php:13229/13443) and drag-drop `update_project_status_api` (api.php:13364).
- CRUD: `add_project` (functions.php:26418), `update_project` (:26451), `get_project` (:26483), `get_projects` (:13709). Generic value-table helpers `add_name/get_value_by_name/delete_value` also write `projects` (api.php:3106, 13135-13316).
- Callers: risk form dropdown (`displayrisks.php:3748`), mgmt-review project attach (api.php:3106-3115, 5165-5185), `update_risk_project`, `clone_risk_project` (functions.php:13328), reports (`reports/projects_and_risks.php`, reporting.php project filters), `get_project_by_risk_id`, `get_risks_by_project_id`, `get_project_risks`.
- Relationship: `risks.project_id` (indexed, upgrade.php:10788) — **no FK**. Many risks : 1 project.
- **Live data:** `projects` is **empty** (0 rows); all 598 risks have `project_id = 0` (Unassigned). No org scope on projects today.
- Authorization today: `add_projects`/`delete_projects`/`manage_projects` (legacy user columns + RBAC keys) — no scope checks.

## B. Existing Assessment model — reuse decision

- `assessments` (upgrade.php:7934): `id`, `name`, `created` — the A&A **questionnaire container**. Related: `assessment_questions`, `assessment_answers`, `assessment_scoring`, `pending_risks`.
- It is a questionnaire/self-assessment tool (process_assessment → pending_risks → push to risks). **Not bound to projects; no lifecycle/status; no reviewer; no version.**
- **Decision: NOT reusable** for the Project Security Assessment. Create `project_security_assessments` (a project-bound, versioned, lifecycle-driven assessment record). No overlap with the A&A questionnaire tables.

## C. Project lifecycle model

- Legacy `status` (1-4 planning status, used by Manage Projects UI + reporting CASE) is **kept untouched**.
- New canonical security lifecycle field: `projects.lifecycle_stage` ENUM(`draft`,`active`,`completed`,`closed`) NOT NULL DEFAULT `draft`. One canonical field for the security lifecycle. `status` and `lifecycle_stage` are documented as two distinct concepts (legacy planning status vs security lifecycle); they are not duplicate aliases.
- Phase 1 exposes the field and validates transitions (draft→active→completed→closed, reversible active↔draft). No security gate semantics.

## D. Assessment lifecycle (Phase 1 states only)

`project_security_assessments.status` ENUM(`not_started`,`in_assessment`,`in_review`,`approved`,`rejected`,`closed`) DEFAULT `not_started`.
Phase 1 allows forward transitions and reopen; **no approval workflow, no gate, no expiry** (Phase 7). Project lifecycle and Assessment lifecycle remain separate.

## E. RBAC model

New permission keys (unified catalog, category RISK, group "Project Security"):
- `project.view`, `project.create`, `project.update`, `project.delete`
- `project.assessment.view`, `project.assessment.create`, `project.assessment.update`, `project.assessment.submit`

| Operation | Permission | Scope | Authorization |
|---|---|---|---|
| List projects | `project.view` | GLOBAL/CENTER/TEAM | `rbac_authorize(uid,'project.view',null,true)` + SQL scope filter |
| View project | `project.view` | object scope | `rbac_authorize(uid,'project.view',{id,center_id,team_id},true)` |
| Create project | `project.create` | — | `rbac_authorize(uid,'project.create',null,true)` |
| Update project | `project.update` | object scope | `rbac_authorize(uid,'project.update',resource,true)` |
| Delete/archive project | `project.delete` | object scope | `rbac_authorize(uid,'project.delete',resource,true)` |
| List assessments | `project.assessment.view` | project scope | resource = parent project |
| View assessment | `project.assessment.view` | project scope | resource = parent project |
| Create assessment | `project.assessment.create` | project scope | resource = parent project |
| Update assessment | `project.assessment.update` | project scope | resource = parent project |
| Submit/complete assessment | `project.assessment.submit` | project scope | resource = parent project |

Scope check is the existing `rbac_can_access_scope()` via `rbac_authorize()`: GLOBAL → true; CENTER → matches `center_id`; TEAM → matches `team_id`. **Project scope is derived from the project's `center_id`/`team_id`** — no new scope engine.
Legacy `add_projects`/`manage_projects` remain for the legacy risk→project assignment workflow (untouched).

## F. Scope model

- GLOBAL: system admin / any GLOBAL scope row → all.
- CENTER: projects with `center_id` in the user's center set.
- TEAM: projects with `team_id` in the user's team set.
- List SQL filter: `(p.center_id IN (:cs)) OR (p.team_id IN (:ts))` for non-GLOBAL users; GLOBAL → no filter.
- Assessments inherit the parent project's scope.

## G. Data migration strategy

- `projects` is empty → **no backfill required**. Migration still includes an idempotent backfill/verification query that reports any pre-existing rows resolved as follows: `team_id` from `business_owner`'s team membership if unique; `center_id` from that team; else NULL (no arbitrary fallback). Given zero rows, this is a no-op but provides a deterministic rule for any future row.
- Migration numbering: next available = **126** (last is 125). Applied via `scripts/apply_migration_126.php` following the established SQL-file + PHP-guard pattern (recent migrations 119-125 use this; upgrade.php is not modified).

## H. Compliance security fixes

### SEC-1 — unguarded `update_test` (`compliance/audit_initiation.php:89-113`)
Add `check_permission('edit_tests')` before the update (unified RBAC). Add object-scope containment: deny if the test's teams resolve and are outside the user's scope (reuse SEC-3 helper). Preserves legitimate workflow; UI is not a boundary.

### SEC-2 — evidence download object authorization
`download_compliance_file()` (includes/compliance.php:2103) is the single choke point used by both `compliance/download.php` and `governance/download.php`. Add `compliance_file_object_authorized($uid, $file)`:
1. system admin / GLOBAL scope → allow.
2. ref_type `test_audit` → allow if user is audit `tester`, or result `submitted_by`, or audit/test team scope matches, or control owner.
3. ref_type `documents` → allow if user is `document_owner`/`approver` or team scope matches (`team_ids` CSV).
4. ref_type `exceptions` → allow if user is exception `owner`/`approver`.
5. otherwise deny (403). Unknown ref_type → deny.
Invalid `unique_name` → 404. No filesystem paths exposed.

### SEC-4 — legacy session authorization
Replace authoritative `$_SESSION['perm'] == 1` gates with `check_permission('perm')` (unified, no session fallback):
- `compliance/index.php:21` `define_tests`, `:91` `edit_tests`, `:192` `delete_tests`
- `compliance/audit_initiation.php:47` `modify_controls`
- `compliance/testing.php:35` `modify_audits`
- `includes/compliance.php:1245` `comment_compliance`

### SEC-5 — audit-log offset mismatch
Writers store `risk_id = object_id + 1000` (compliance.php:1882,2398,2413; api.php:7419). Reader `display_test_audit_trail` (compliance.php:1517) reads at raw id → mismatch. Fix: introduce `compliance_audit_log_object_id($object_id)` returning `$object_id + 1000`, use it in the reader **and** all writers (behavior identical; +1000 convention preserved). Historical records stay at +1000 and become readable. No destructive rewrite.

### SEC-3 — scope isolation (minimum safe containment)
- Add `rbac_scope_build_compliance_filter($uid, $tableAlias)` returning SQL/params: if GLOBAL → empty filter; else `(teams joined via items_to_teams are in user's team set) OR (object has no team links)`. Apply to `get_framework_control_test_audits` (audit list) and `getDefineTestsResponse` test listing.
- Objects with **no** team links remain visible (legacy fallback) — documented residual gap: full isolation requires Phase 5 backfill of team/center on compliance objects. Non-GLOBAL users are **not** silently granted GLOBAL; objects with resolvable teams outside scope are excluded.
- Evidence download (SEC-2) is stricter: deny when scope cannot be positively established (except tester/submitter/owner grants).

## I. Backward compatibility

| Workflow | Impact |
|---|---|
| Risk → project assignment (mgmt review, risk form) | None — uses `add_projects`/`manage_projects`; projects gains nullable columns only |
| Manage Projects UI / reporting CASE on `status` | None — `status` untouched; `lifecycle_stage` new |
| Compliance define/edit/delete test, submit result, comment | Authorization now unified (`check_permission`); same keys, same users, **behavior unchanged for authorized users** |
| Compliance evidence download | Non-GLOBAL users without tester/submitter/owner/scope grant now denied (documented SEC-2 behavior change) |
| Compliance audit trail display | Now correctly shows `test_audit` logs (previously empty/incorrect) |
| Audit log history | Preserved; +1000 convention unchanged |
| A&A assessments | Untouched |

## J. Files to change (planned)

- Migration: `database/migrations/126_project_security_foundation.sql`
- Apply script: `scripts/apply_migration_126.php`
- New: `includes/project_security.php`, `api/v2/includes/projects.php`
- Modified: `api/v2/index.php` (routes + require), `includes/compliance.php` (SEC-2/4/5, SEC-3 filter), `compliance/index.php`, `compliance/audit_initiation.php`, `compliance/testing.php` (SEC-1/4), `includes/api.php` (SEC-5 writer)
- Tests: `tests/project_security_phase1_test.php`, `tests/compliance_security_phase1_test.php`
- Docs: this design, `docs/phases/PHASE_1_COMPLETION_REPORT.md`