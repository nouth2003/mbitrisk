# Project Management MVP — API & Service Design

## 1. Service Layer (`projects/mvp/services/`)

All classes live in `namespace Mvp;` with `Mvp`-prefixed filenames.

| Service | Responsibilities |
|---|---|
| `Mvp\ProjectAccessService` | `canView($uid)`, `canUpdate($uid)`, `resolve($uid, $projectId)` (reuses `project_get`, `project_in_user_scope`, `rbac_can`) |
| `Mvp\ProjectRiskService` | `list($uid, $projectId)` (reuses `project_risk_list` + enriches `risk_code`), `get($uid, $projectId, $riskId)` |
| `Mvp\ProjectControlService` | `librarySearch()`, `teamExists()`, `resolve()`, `listForRisk()`, `teams()`, `assignLibrary()`, `createLocal()`, `updateLocal()`, `delete()`, `setPrimaryTeam()` (atomic cascade to `INHERITED` measures + per-measure audit), `addSupportingTeam()`, `removeSupportingTeam()` |
| `Mvp\ProjectMeasureService` | `resolve()`, `teams()`, `list()`, `create()` (inherits control primary team as `INHERITED`), `update()`, `delete()`, `overridePrimary()`, `restoreInheritance()`, `addSupportingTeam()`, `removeSupportingTeam()` |
| `Mvp\ProjectControlAuditService` | `record()`, `listForObject()`, `listForProject()` |

## 2. JSON APIs (`projects/mvp/api/`)

All APIs reuse the `SimpleRisk` browser session (via `Mvp\initApiSession()`), enforce `401` on unauthenticated calls, `403` on missing permission (`project.view` for `GET`, `project.update` for `POST`), `403` on CSRF failure for `POST`, and `403`/`404` on out-of-scope or invalid project/risk/control/measure IDs.

### 2.1 `projects/mvp/api/controls.php`
- `GET ?action=library_search&q=...&limit=25` → `{ok:true, controls:[...]}` (active `ce_control_library` only)
- `GET ?action=list&project_id=...&risk_id=...` → `{ok:true, controls:[...]}`
- `GET ?action=get&project_id=...&risk_id=...&control_id=...` → `{ok:true, control:{...}, teams:{...}, measures:[...], audit:[...]}`
- `GET ?action=audit&project_id=...&risk_id=...&control_id=...` → `{ok:true, audit:[...]}`
- `POST` (JSON or form-encoded + `csrf_token` / `X-CSRF-Token`):
  - `action=assign_library` (`project_id`, `risk_id`, `library_control_id`)
  - `action=create_local` (`project_id`, `risk_id`, `control_code`, `control_name`, `framework`, `control_description`)
  - `action=update_local` (`project_id`, `risk_id`, `control_id`, `control_name`, `framework`, `control_description`)
  - `action=delete_control` (`project_id`, `risk_id`, `control_id`)
  - `action=set_primary_team` (`project_id`, `risk_id`, `control_id`, `team_id`)
  - `action=add_supporting_team` (`project_id`, `risk_id`, `control_id`, `team_id`)
  - `action=remove_supporting_team` (`project_id`, `risk_id`, `control_id`, `team_id`)

### 2.2 `projects/mvp/api/measures.php`
- `GET ?action=list&project_id=...&risk_id=...&control_id=...` → `{ok:true, measures:[...]}`
- `GET ?action=get&project_id=...&risk_id=...&control_id=...&measure_id=...` → `{ok:true, measure:{...}, teams:{...}, audit:[...]}`
- `GET ?action=audit&project_id=...&risk_id=...&control_id=...&measure_id=...` → `{ok:true, audit:[...]}`
- `POST` (JSON or form-encoded + CSRF):
  - `action=create` (`project_id`, `risk_id`, `control_id`, `measure_name`, `measure_description`, `status`, `sort_order`)
  - `action=update` (`project_id`, `risk_id`, `control_id`, `measure_id`, `measure_name`, `measure_description`, `status`, `sort_order`)
  - `action=delete` (`project_id`, `risk_id`, `control_id`, `measure_id`)
  - `action=override_primary` (`project_id`, `risk_id`, `control_id`, `measure_id`, `team_id`)
  - `action=restore_inheritance` (`project_id`, `risk_id`, `control_id`, `measure_id`)
  - `action=add_supporting_team` (`project_id`, `risk_id`, `control_id`, `measure_id`, `team_id`)
  - `action=remove_supporting_team` (`project_id`, `risk_id`, `control_id`, `measure_id`, `team_id`)

### 2.3 `projects/mvp/api/teams.php`
- `GET ?q=...&center_id=...` → `{ok:true, teams:[{id, name, center_id, center_name}], centers:[{id, name}]}`
