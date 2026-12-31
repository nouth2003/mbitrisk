# Phase A — Isolation & Dependency Audit

**Date:** 2026-12-16
**Module:** Project Management MVP (isolated)
**Mode:** Read-only audit (no code written yet at audit time).

---

## 1. Existing Project Management Architecture

| Entry point | Path | Role |
|---|---|---|
| Project list/CRUD | `projects/management.php` | `render_header_and_sidebar()` → `project.view` gate → `project_list()` → CRUD modals |
| Project detail | `projects/detail.php?id=937` | `project.view` + `project_in_user_scope()`; risk create/link/unlink via `project.update` |
| Project↔Risk service | `includes/project_risk.php` | `project_risk_list()`, `project_risk_get()`, `project_risk_search()` |
| Project domain | `includes/project_security.php` | `project_get()`, `project_list()`, `project_in_user_scope()`, `project_scope_sql_filter()` |
| RBAC | `includes/rbac_unified.php`, `includes/rbac_scope.php` | `rbac_can()`, `rbac_unified_load_user_scopes()`, `rbac_can_access_scope()` |
| Org | `includes/rbac_scope.php` | `get_centers_for_dropdown()`, `get_teams_for_dropdown()` |
| Control Library | `ce_control_library` (table), `includes/ce_control_library_db.php` | verified ISO 27001:2022 library (37 rows) |

**Runtime topology (verified):** host repo `/Users/code_prj/mbrisk/code-mbrisk` is **bind-mounted rw** to `/var/www/simplerisk` inside `mbrisk-web`. Writes to the host repo appear in the container app. DB is `mbrisk-db` (MariaDB 10.11.16, `mbriskdata`).

---

## 2. Reusable Components (safe for MVP reuse)

| Component | Source | Function | Input → Output | Auth behavior | Safe? |
|---|---|---|---|---|---|
| Project master | `includes/project_security.php` | `project_get($id)` | id → row (name decrypted) | none (caller must scope-check) | ✅ read-only |
| Project list | `includes/project_security.php` | `project_list($uid, $filters)` | → scoped rows | scope-filtered | ✅ |
| Project scope | `includes/project_security.php` | `project_in_user_scope($uid, $project)` | → bool | reuses `rbac_can_access_scope` | ✅ |
| Project↔Risk list | `includes/project_risk.php` | `project_risk_list($uid, $pid, $filters)` | → valid risks | scope + `INNER JOIN risks` (dangling hidden) | ✅ |
| Project↔Risk get | `includes/project_risk.php` | `project_risk_get($uid, $pid, $rid)` | → risk or null | scope | ✅ |
| RBAC | `includes/rbac_unified.php` | `rbac_can($uid, $perm)` | → bool | unified | ✅ |
| Scopes | `includes/rbac_unified.php` | `rbac_unified_load_user_scopes($uid)` | → scopes | — | ✅ |
| DB | `includes/functions.php` | `db_open()` / `db_close()` | → PDO | — | ✅ |
| Centers/Teams | `includes/rbac_scope.php` | `get_centers_for_dropdown()`, `get_teams_for_dropdown()` | → lists | — | ✅ |
| Decrypt | `includes/functions.php` | `try_decrypt($v)` | → plaintext | — | ✅ |
| Page bootstrap | `includes/renderutils.php` | `render_header_and_sidebar()` / `render_footer()` | session/auth/CSRF + chrome | session + permissions | ✅ |
| CSRF | `includes/csrf.php` | `csrf_token_field()`, `validate_csrf_token()` | token | session | ✅ |
| Control Library (read) | `ce_control_library` table | direct prepared SELECT | → verified controls | — | ✅ read-only |

**Authorization reuse decision:** MVP read pages gate on `project.view`; write actions gate on `project.update`; every project-scoped operation additionally calls `project_in_user_scope()`. **No new RBAC permissions, no RBAC redesign.**

---

## 3. Protected Modules (must NOT be copied/modified)

| System | Protection |
|---|---|
| Risk Engine | reuse `project_risk_list()` (read-only); never call `submit_risk()`, never modify `risks`/`risk_scoring` |
| CE Pipeline | never call/modify `compute_ce_pipeline()` or `risk_control_effectiveness` |
| Existing Project Management (`projects/management.php`, `projects/detail.php`) | untouched |
| Control Library | read-only SELECT; never insert/update/delete |
| Team/Center master | read-only; never modify `team`/`centers` |
| Auth / global RBAC | reuse only |
| Compliance / VRM | untouched |

---

## 4. Project–Risk Integrity Verification

Re-run 2026-12-16: `project_risks` = 2 rows, **both dangling** (`risk_id` 2739/2997 missing); `risks` = 598; `risks.project_id>0` = 0.

- `project_risk_list()` uses `INNER JOIN risks`, so **only valid relationships are displayed** — this satisfies "display only valid Project-Risk relationships."
- MVP validates `project_risk_get()` returns non-null before any control assignment (rejects invalid risk references).
- MVP **never** repairs/deletes dangling rows and never writes to `project_risks`.

**Implication for demo:** Project 937 has **0 valid linked risks** (both `project_risks` rows are dangling). Per §8.6 the demo must **not** create synthetic business records in the real DB. The demo path therefore uses a **separate isolated test database** (`mbrisk_test123` per `mbrisk_db_guard.php`) for synthetic project/risk/control data, while the MVP code remains identical and production-safe.

---

## 5. Team / Center Integration

- `team` (57 rows) = "Phòng ban"; `team.center_id` → `centers.id` (16 rows, BLOCK/CENTER hierarchy). `get_teams_for_dropdown()` returns `[{id, name}]`.
- MVP stores `team_id` only (validated against `team.value` via `SELECT COUNT(*)`); no FK to shared tables (see §9).

---

## 6. Control Library Mapping Status

- `ce_control_library` (37 rows, `control_id` like `ISO27001-A.5.1`, Vietnamese `title`, `framework` "ISO/IEC 27001:2022", `status='active'`). **Verified** in Phase 0.
- `control_catalog` (50), `control_definitions` (1802), `framework_controls` (3051) use **different id schemes** and are **NOT** used as MVP library source (unverified mappings).
- MVP library source = **`ce_control_library` only**, filtered to `status='active'`, exposing `control_id`, `title`, `framework`, `description`.
- Project-local Controls remain available for anything not in the verified library.

---

## 7. Authentication & Authorization Reuse

- Pages: `render_header_and_sidebar()` (session check + CSRF magic) + explicit `$uid = $_SESSION['uid']` + `rbac_can($uid, 'project.view')` + `project_in_user_scope()`.
- POST handlers: `validate_csrf_token($_POST['csrf_token'])` + `rbac_can($uid, 'project.update')` + object-level ownership checks (project/risk/control/measure all bound to `project_id`).

---

## 8. Proposed MVP Module Structure

```
projects/mvp/
├── index.php            # landing: accessible projects + summary
├── detail.php           # project detail: risks + control/measure counts
├── risks.php            # risk detail: assigned controls + add library/local
├── controls.php         # control detail: teams + measures + add measure
├── measures.php         # measure detail: override/inherit + teams
├── api/controls.php     # JSON API (library search, control ops)
├── api/measures.php     # JSON API (measure ops)
├── api/teams.php        # JSON API (team lookup)
├── services/MvpProjectAccessService.php
├── services/MvpProjectRiskService.php
├── services/MvpProjectControlService.php
├── services/MvpProjectMeasureService.php
├── services/MvpProjectControlAuditService.php
├── includes/bootstrap.php
├── includes/authorization.php
├── includes/helpers.php
├── assets/css/mvp.css
├── assets/js/mvp.js
└── README.md
```

All classes use `namespace Mvp;` and `Mvp`-prefixed classes/functions.

---

## 9. Proposed Database Tables (isolated)

Five new tables, all prefixed `mvp_`:
- `mvp_project_risk_controls` (control per risk per project; source LIBRARY/PROJECT_LOCAL; snapshot)
- `mvp_project_control_teams` (PRIMARY/SUPPORTING per control)
- `mvp_project_control_measures` (measures; `primary_team_mode` INHERITED/OVERRIDDEN)
- `mvp_project_measure_teams` (PRIMARY/SUPPORTING per measure)
- `mvp_project_control_audit` (MVP audit trail with object_type/object_id, no synthetic shared audit IDs)

**FK policy (isolation-first):** internal FKs only (control_teams/measures → risk_controls CASCADE; measure_teams → measures CASCADE). **No FKs to shared tables** (`projects`, `risks`, `team`, `centers`) to avoid blocking shared-record deletion or introducing cross-module side effects. Shared references are validated in the service layer.

---

## 10. Dependency & Rollback Analysis

- **No new external dependencies** (no composer/npm changes).
- **No shared-file modifications** (direct URL entry point `/projects/mvp/index.php`; no sidebar/menu edits).
- **Additive migration** `database/migrations/142_mvp_project_controls.sql` + `scripts/apply_migration_142.php` (idempotent, `CREATE TABLE IF NOT EXISTS`).
- **Removal = drop 5 `mvp_*` tables + delete `projects/mvp/` + `docs/project-management-mvp/`.** No existing record touched.

---

## 11. Identified Blockers

- **None that block implementation.** Project 937 has no valid linked risk, so the demo uses an isolated test database for synthetic data (documented; not a blocker, a demo-data constraint).

---

## 12. Implementation Readiness Decision

**READY.** The isolation boundary is safe: all reuse is read-only against shared modules; all writes are confined to `mvp_*` tables; no shared file, permission, table, or record is modified. Proceeding to Phase B–L.
