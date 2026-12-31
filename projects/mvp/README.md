# Project Management MVP (`projects/mvp/`)

Standalone, removable MVP module demonstrating:

`Project -> Project Risks -> Primary Controls (Library | Project-Local) -> Control Measures -> Primary Team (Inherited/Overridden) / Supporting Teams`

## Entry Points

- UI Landing Page: `/projects/mvp/index.php`
- Project Detail: `/projects/mvp/detail.php?id=<project_id>`
- Risk Controls: `/projects/mvp/risks.php?project_id=<project_id>&risk_id=<risk_id>`
- Control Detail: `/projects/mvp/controls.php?project_id=<project_id>&risk_id=<risk_id>&control_id=<control_id>`
- Measure Detail: `/projects/mvp/measures.php?project_id=<project_id>&risk_id=<risk_id>&control_id=<control_id>&measure_id=<measure_id>`
- JSON APIs:
  - `/projects/mvp/api/controls.php`
  - `/projects/mvp/api/measures.php`
  - `/projects/mvp/api/teams.php`

## Isolation & Rollback

- Zero changes to existing `projects/management.php`, `projects/detail.php`, core RBAC, Risk Engine, CE Pipeline, Compliance, or VRM.
- All writes are confined to `mvp_*` tables (`database/migrations/142_mvp_project_controls.sql`).
- Removal instructions: see `docs/project-management-mvp/MVP_ROLLBACK_PLAN.md`.
