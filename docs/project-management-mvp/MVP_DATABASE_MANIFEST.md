# Project Management MVP — Database Ownership & Dependency Manifest

## 1. Owned Tables (MVP-Only)

| Table | Owner | Migration | Shared Core Alterations |
|---|---|---|---|
| `mvp_project_risk_controls` | Project Management MVP | `142_mvp_project_controls.sql` | None |
| `mvp_project_control_teams` | Project Management MVP | `142_mvp_project_controls.sql` | None |
| `mvp_project_control_measures` | Project Management MVP | `142_mvp_project_controls.sql` | None |
| `mvp_project_measure_teams` | Project Management MVP | `142_mvp_project_controls.sql` | None |
| `mvp_project_control_audit` | Project Management MVP | `142_mvp_project_controls.sql` | None |

## 2. Foreign Keys

| Constraint | Table | Column | References | On Delete |
|---|---|---|---|---|
| `fk_mvp_pct_control` | `mvp_project_control_teams` | `project_risk_control_id` | `mvp_project_risk_controls(id)` | `CASCADE` |
| `fk_mvp_pcm_control` | `mvp_project_control_measures` | `project_risk_control_id` | `mvp_project_risk_controls(id)` | `CASCADE` |
| `fk_mvp_pmt_measure` | `mvp_project_measure_teams` | `project_control_measure_id` | `mvp_project_control_measures(id)` | `CASCADE` |

## 3. Indexes

| Table | Index | Type | Columns |
|---|---|---|---|
| `mvp_project_risk_controls` | `PRIMARY` | Primary | `id` |
| `mvp_project_risk_controls` | `uq_mvp_prc` | Unique | `project_id, risk_id, control_code` |
| `mvp_project_risk_controls` | `idx_mvp_prc_project` | Index | `project_id` |
| `mvp_project_risk_controls` | `idx_mvp_prc_risk` | Index | `risk_id` |
| `mvp_project_control_teams` | `PRIMARY` | Primary | `id` |
| `mvp_project_control_teams` | `uq_mvp_pct_team` | Unique | `project_risk_control_id, team_id` |
| `mvp_project_control_teams` | `idx_mvp_pct_control` | Index | `project_risk_control_id` |
| `mvp_project_control_measures` | `PRIMARY` | Primary | `id` |
| `mvp_project_control_measures` | `idx_mvp_pcm_control` | Index | `project_risk_control_id` |
| `mvp_project_measure_teams` | `PRIMARY` | Primary | `id` |
| `mvp_project_measure_teams` | `uq_mvp_pmt_team` | Unique | `project_control_measure_id, team_id` |
| `mvp_project_measure_teams` | `idx_mvp_pmt_measure` | Index | `project_control_measure_id` |
| `mvp_project_control_audit` | `PRIMARY` | Primary | `id` |
| `mvp_project_control_audit` | `idx_mvp_audit_project` | Index | `project_id` |
| `mvp_project_control_audit` | `idx_mvp_audit_object` | Index | `object_type, object_id` |

## 4. Read-Only Dependencies on Shared Tables

| Shared Table | Access Mode | Validation Purpose |
|---|---|---|
| `projects` | `SELECT` via `project_get()`, `project_list()` | Verify project exists and is in user scope |
| `project_risks` + `risks` | `SELECT` (`INNER JOIN`) via `project_risk_list()`, `project_risk_get()` | Verify valid project-risk link; exclude dangling rows |
| `ce_control_library` | `SELECT ... WHERE status = 'active'` | Search & snapshot verified Library controls |
| `team` | `SELECT` (`get_all_teams()`, `COUNT(*)`) | Validate `team_id` and resolve team display names |
| `centers` | `SELECT id, name` | Display center metadata in team lookup |
| `roles`, `role_permissions`, `role_scopes` | `SELECT` via `rbac_can()`, `project_in_user_scope()` | Fail-closed RBAC & scope checks |

## 5. Prohibited Side Effects

- Zero triggers on shared tables.
- Zero writes to `projects`, `project_risks`, `risks`, `risk_scoring`, `risk_control_effectiveness`, `ce_control_library`, `team`, `centers`, or `audit_log`.
