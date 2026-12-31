# Project Management MVP — Security & RBAC Design

## 1. Authentication & Authorization Reuse

The MVP reuses the existing unified RBAC and project-scope enforcement with **zero** new roles or permissions:

| Operation Class | Session Check | RBAC Permission | Object / Scope Validation |
|---|---|---|---|
| View MVP pages / GET APIs | `$_SESSION['uid'] > 0` + `session_check()` | `rbac_can($uid, 'project.view')` | `project_in_user_scope($uid, $project)` |
| Risk-level view / list | Same | `rbac_can($uid, 'project.view')` | `project_risk_get($uid, $projectId, $riskId) !== null` |
| Control / Measure / Team mutations (UI POST & API POST) | Same | `rbac_can($uid, 'project.update')` | Full hierarchy ownership: `measure -> control -> (project_id, risk_id)` |
| Team lookup (`api/teams.php`) | Same | `rbac_can($uid, 'project.view')` | Read-only master lookup |

All checks are **fail-closed**: missing session, missing permission, unknown project, out-of-scope project, unlinked/dangling risk, or cross-project control/measure IDs return HTTP `401`/`403`/`404` (API) or redirect with an error alert (UI).

## 2. CSRF Protection

- All UI forms embed `get_csrf_token()` as `csrf_token`.
- All API `POST` calls require `csrf_token` in body (form or JSON) or `X-CSRF-Token` header, validated via `validate_csrf_token()`.

## 3. Input Validation, SQL Injection & IDOR Prevention

- **Prepared statements only:** Every query in `projects/mvp/` uses PDO prepared statements with explicit `PDO::PARAM_INT` / `PDO::PARAM_STR` bindings.
- **No trust in client-supplied relationships:** Every control and measure service method validates the full chain (`project_id` in scope → `risk_id` validly linked in `project_risks` + `risks` → `control_id` belongs to `(project_id, risk_id)` → `measure_id` belongs to `control_id`). Cross-project IDOR attempts fail in `ProjectControlService::resolve()` and `ProjectMeasureService::resolve()`.
- **Library control immutability:** `assignLibrary()` verifies `status = 'active'` in `ce_control_library` server-side; `updateLocal()` rejects any control with `control_source !== 'PROJECT_LOCAL'`.
- **HTML escaping:** Every UI output passes through `Mvp\esc()` (`htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`).
- **Transaction safety:** Multi-table updates (`setPrimaryTeam`, `create`, `overridePrimary`, `restoreInheritance`) run inside `beginTransaction()` / `commit()` / `rollBack()`.
