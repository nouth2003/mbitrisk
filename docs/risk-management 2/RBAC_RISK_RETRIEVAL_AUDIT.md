# RBAC Risk Retrieval Audit — Global Code Scan

**Date:** 2026-06-28  
**Scope:** `code-mbrisk/` — all paths that read from `risks`  
**Method:** Static analysis (grep + call-graph review). No CodeGraph MCP tool present in workspace.  
**Constraint:** Findings only — no code changes.

---

## Canonical RBAC filter (what to use)

There is **no** function named `get_risks_by_user_scope()`. Approved equivalents:

| Function | File | Purpose |
|----------|------|---------|
| `get_risk_scope_filter($user_id)` | `includes/permissions.php:1807` | SQL fragment `AND (...)` on `risks.*` |
| `get_risk_scope_query_fragment($user_id, $alias)` | `includes/permissions.php:1909` | Aliased fragment + params |
| `build_scope_condition($user_id)` | `includes/rbac_scope.php:503` | Wrapper → `get_risk_scope_query_fragment('r')` |
| `user_can_access_risk_in_scope($user_id, $risk_id)` | `includes/permissions.php:1933` | Single-risk scope check |
| `can_view_risk($user_id, $risk)` | `includes/permissions.php:1295` | PHP-level per-row check |
| `api_guard_risk_view($risk_id)` | `includes/api_rbac_guards.php:60` | API: permission + `user_can_access_risk_in_scope` |
| `enforce_risk_access($risk, $action)` | `includes/middleware.php:35` | Page: `can_view_risk` + redirect |

**Legacy (insufficient alone):** `get_user_teams_query()` from `extras/separation/` — pre-RBAC team model, not `team_id`/`center_id` assignments.

---

## Executive summary

| Severity | Count | Theme |
|----------|-------|-------|
| **P0 Critical** | 6 | Unscoped or all-risks list endpoints |
| **P1 High** | 12+ | RBAC replaced by owner-only or legacy team separation |
| **P2 Medium** | 8+ | Single-risk fetch without scope in SQL (relies on caller) |
| **P3 Low / By design** | 5 | Intentional admin / `view_all_risks` bypass |

**Root cause:** `get_risks()` — central SimpleRisk list function — does **not** call `get_risk_scope_filter()`. When `team_separation_extra()` is disabled, it returns **all open risks** to any caller with module permission.

---

## P0 — Critical violations (must fix)

### V-01 — `get_risks()` default path: no RBAC scope

| | |
|---|---|
| **File** | `includes/functions.php` |
| **Lines** | `10534–10561` (sort_order=0, no team separation) |
| **Query** | `FROM risk_scoring a LEFT JOIN risks b ... WHERE b.status != "Closed"` — **no scope** |
| **Impact** | Any caller returns **all non-closed risks** org-wide |
| **Callers** | `get_risk_table()` ~12104, `api.php` datatables, `api/v2/includes/risks.php:56`, `reporting.php:767`, `governance/document_exceptions.php:59`, `compliance/testing.php:212`, `display.php:9765` |
| **Fix** | Inject `AND {get_risk_scope_filter($_SESSION['uid'])}` with alias `b.` → `risks.` replacement; or replace `get_risks()` body with scoped query helper |

### V-02 — `get_risks()` sort_order=21: `SELECT * FROM risks`

| | |
|---|---|
| **File** | `includes/functions.php` |
| **Lines** | `12046–12052` |
| **Query** | `SELECT * FROM risks ORDER BY id ASC` |
| **Impact** | Full table dump including closed risks |
| **Fix** | Remove or gate behind `api_guard_system_admin()`; add `get_risk_scope_filter` |

### V-03 — API v2 `GET /risks` (no id)

| | |
|---|---|
| **File** | `api/v2/includes/risks.php` |
| **Lines** | `52–61` |
| **Code** | `$risks = get_risks(0, "id", "asc");` |
| **Impact** | Authenticated `viewrisks` user receives **all risks** (V-01) |
| **Fix** | Use `get_risk_scope_query_fragment(api_rbac_user_id(), 'b')` in dedicated list endpoint; deprecate unscoped `get_risks()` |

### V-04 — `my_open_risk_datatable()` — owner filter, not RBAC scope

| | |
|---|---|
| **File** | `includes/api.php` |
| **Lines** | `13788–13821` (no team separation branch) |
| **Filter** | `b.owner = :uid` OR `1=1` if `is_risk_mgmt_viewer_role()` |
| **Impact** | Users see only **owned** risks, not team/center scope; viewers see **all** risks without `get_risk_scope_filter` |
| **Fix** | Replace with `get_risk_scope_filter(api_rbac_user_id())` aliased to `b`; map `RISK_MGMT_VIEWER` → `view_all_risks` in RBAC, not SQL `1=1` |

### V-05 — `get_risks_and_issues_rows()` — no RBAC when separation off

| | |
|---|---|
| **File** | `includes/reporting.php` |
| **Lines** | `5001–5053` |
| **Query** | `FROM risks a ... WHERE 1` + optional `get_user_teams_query` only |
| **Impact** | Report returns all tagged open risks |
| **Fix** | Append `build_scope_condition($_SESSION['uid'])` always |

### V-06 — Mitigation queue datatables via `get_risks(1|2|3)`

| | |
|---|---|
| **File** | `includes/api.php` |
| **Lines** | `7701`, `8207`, `9128` |
| **Impact** | Inherits V-01 — full risk rows in JSON responses |
| **Fix** | Scoped list function before datatable shaping |

---

## P1 — High: legacy team separation instead of RBAC

These apply `get_user_teams_query()` **only when** `team_separation_extra()` is true. With RBAC-only deployments (separation off), they fall through to **unscoped** queries.

| ID | File | Lines | Function / context |
|----|------|-------|-------------------|
| V-07 | `functions.php` | `10563–10600` | `get_risks()` sort_order=0 + separation |
| V-08 | `functions.php` | `10600–11620` | `get_risks()` sort_order 1–20 mitigation queues |
| V-09 | `functions.php` | `11705–11971` | `get_risks()` closed/recent/grouped reports |
| V-10 | `api.php` | `13824–13860` | `my_open_risk_datatable()` separation branch |
| V-11 | `cloned_functions.php` | `942–958` | `get_risks_with_filters_cloned()` scope=`all` → team query only |
| V-12 | `cloned_functions.php` | `879–916` | `get_my_risks_only_dynamic()` → `owner = :user_id` only |
| V-13 | `reporting.php` | `11211–11226` | `get_risk_connectivity_for_asset()` — post-filter `strip_no_access_risks` only if separation on |
| V-14 | `reporting.php` | `11318+` | `get_risk_connectivity_for_control()` — same pattern |
| V-15 | `functions.php` | `10345–10369` | `get_risks_by_project_id()` — **no scope at all** |
| V-16 | `functions.php` | `10262–10309` | `get_risks_unassigned_project()` — uses `get_risk_scope_filter` ✅ (good reference) |

**Fix pattern:** Always append `get_risk_scope_filter($uid)` (with correct table alias). Do not branch on `team_separation_extra()` for authorization.

---

## P2 — Medium: single-risk fetch without SQL scope

`get_risk_by_id()` loads by ID; scope enforced **only if caller** runs `enforce_risk_access` / `api_guard_risk_view`.

| ID | File | Lines | Issue |
|----|------|-------|-------|
| V-17 | `functions.php` | `9892–9970` | SQL filter = separation only; no RBAC in query |
| V-18 | `functions.php` | `30495–30503` | `get_risk_by_code()` — unscoped lookup (enumeration) |
| V-19 | `review_cycles.php` | `652–699` | `get_cycle_risks()` — no scope on cycle members |
| V-20 | `review_cycles.php` | `948` | `SELECT ... FROM risks WHERE id = :id` |
| V-21 | `functions.php` | `13205` | `SELECT * FROM risks WHERE id = :risk_id` (duplicate risk) |
| V-22 | `functions.php` | `25526` | `SELECT * FROM risks WHERE id IN (...)` bulk |

**Mitigation in place:** `management/view.php:243` calls `enforce_risk_access()`; `api_guard_risk_view()` uses `user_can_access_risk_in_scope`.

**Gap:** Any new endpoint calling `get_risk_by_id()` without guard = IDOR.

**Fix:** Add scope to `get_risk_by_id()` optional param `$user_id`, or require `user_can_access_risk_in_scope` inside function.

---

## P3 — Intentional bypass (document, do not remove silently)

| Mechanism | File | Behavior |
|-----------|------|----------|
| `rbac_can(..., 'view_all_risks')` | `permissions.php:1814` | `get_risk_scope_filter` → `1=1` |
| `GLOBAL` assignment / `GLOBAL_ADMIN` | `permissions.php:1843–1849` | Full org access |
| `reporting_view_all_risks` admin | `reporting_view_all_risks.php:63–66` | Skip scope if `admin_manage` |
| `reporting_viewer` admin | `reporting_viewer.php:50–53, 87–94` | Skip scope if `PERMISSION_ADMIN_MANAGE` |
| `can_view_risk` owner/submitter | `permissions.php:1308–1316` | Access outside team scope |

**ISO note:** Document in SoD matrix; ensure `view_all_risks` is not granted to operational roles.

---

## Correct implementations (reference)

| File | Lines | Pattern |
|------|-------|---------|
| `api/my_risks_data.php` | `17–27` | `get_risk_scope_query_fragment($actor_id, 'r')` |
| `api/my_dynamic_risks.php` | `52` | `get_risk_scope_filter` aliased to `b` |
| `includes/review_cycles.php` | `784–806` | `get_available_risks_for_cycle()` scoped |
| `api/v2/includes/risks.php` | `132, 187` | Tags API uses `get_risk_scope_filter` |
| `governance/index.php` | `212–213` | COUNT with scope |
| `includes/permissions.php` | `1954` | `user_can_access_risk_in_scope` |
| `includes/reporting_viewer.php` | `86–94` | `build_scope_condition` for non-admin |

---

## Admin / legacy functions returning all risks

| File | Lines | Notes |
|------|-------|-------|
| `scripts/delete_all_risks.php` | `25, 108` | Admin script — OK if CLI-gated |
| `scripts/ownership_migration_health.php` | `28` | Migration — OK |
| `functions.php` | `15802, 19044` | `COUNT(id) FROM risks` for login stats — aggregate only |
| `api/delete_center.php` | `40` | Admin precondition check |

---

## `can_view_risk` vs `get_risk_scope_filter` inconsistency

`can_view_risk()` grants access to **owner** and **submitted_by** regardless of team/center (`permissions.php:1308–1316`).

`get_risk_scope_filter()` does **not** include owner unless `RBAC_COMPAT_MODE` / `$include_legacy_owner=true`.

**Impact:** List endpoints using scope SQL **hide** risks the user could open via detail view (false negative). List endpoints using owner-only SQL **miss** team-scoped risks (false positive for wrong dimension).

**Fix:** Single scope definition used for both list SQL and `can_view_risk` (or SQL includes owner when policy requires).

---

## Recommended remediation order

1. **P0:** Patch `get_risks()` — add `get_risk_scope_filter` to all branches; fix API v2 list.
2. **P0:** Fix `my_open_risk_datatable()` — replace owner/`1=1` with scope fragment.
3. **P1:** Audit all `FROM risks` in `reporting.php` — add `build_scope_condition`.
4. **P1:** Replace `get_risks_with_filters_cloned` / `get_my_risks_only_dynamic` owner filter with scope fragment.
5. **P2:** Harden `get_risk_by_id()` with mandatory scope check parameter.
6. **Test:** Extend `scripts/rbac_production_audit.php` — compare `get_risks()` row count vs scoped COUNT per test user.

---

## Scan statistics

| Metric | Value |
|--------|-------|
| Files with `FROM risks` / `JOIN risks` | ~55 PHP files |
| `get_risk_scope_filter(` call sites | **~15** |
| `get_user_teams_query(` call sites | **~40** |
| `get_risks(` call sites | **~20** |
| `SELECT * FROM risks` literal | **5** in application code |

---

## Verdict

**RBAC filtering is not globally enforced on risk retrieval.** The system has correct primitives (`get_risk_scope_filter`, `user_can_access_risk_in_scope`, API guards) but the **dominant list path `get_risks()` and several report/API datatables bypass them**. Detail views are better protected via `enforce_risk_access` / `api_guard_risk_view`.

At ~500 risks / 29 teams / 100 users, impact is **data segregation failure** for any user with `viewrisks` who is not in legacy team separation mode.
