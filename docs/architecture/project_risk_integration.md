# MBITRisk — P6: Project ↔ Risk Integration

## Purpose

Complete the Project Management CE/Risk integration: a Project can create, link, unlink and view Security
Risks while **reusing the canonical SimpleRisk Risk / Control / CE / Treatment / RBAC engine**. No second
Risk or CE engine is introduced.

```
PROJECT → project_risks (relationship only) → risks → controls / CE → risk score → treatment
```

## Relationship layer

`project_risks` (migration 134) is a pure junction — **no duplicated risk/score/CE/control/treatment data**:

| Column | Meaning |
|---|---|
| `id` | PK |
| `project_id` | FK → `projects.value` ON DELETE CASCADE |
| `risk_id` | index only (legacy risk-table convention; no FK), matches `finding_risk_reconciliations` |
| `relationship_type` | `project_specific` / `linked` / `inherited` |
| `is_primary` | primary project risk flag (new project-created risks; linked = 0) |
| `created_by` / `created_at` / `updated_at` | provenance |

`UNIQUE(project_id, risk_id)` enforces duplicate prevention; `idx_pr_risk` indexes risk lookups. The migration
backfills existing canonical links from `risks.project_id` (Phase 3 assessment-generated risks) — additive,
non-destructive, idempotent.

## Service (`includes/project_risk.php`)

- `project_risk_create()` → `project_risk_submit_new()` via canonical `submit_risk()` (same pattern as Phase 3)
  + inserts the `project_specific`, `is_primary=1` relationship.
- `project_risk_link()` → validates project scope + risk scope (`user_can_access_risk_in_scope`) + duplicate;
  inserts a `linked`/`inherited`/`project_specific` relationship. **Never mutates the risk.**
- `project_risk_unlink()` → deletes only the `project_risks` row; the risk stays in Risk Management.
- `project_risk_list()` / `project_risk_get()` → batched SQL reads of canonical stored values
  (`risk_scoring` current/target/inherent, `risk_control_effectiveness` controls + OCE, `mitigations`
  treatment) — **no N+1, no `get_risk_scores()`, no `compute_ce_pipeline()`**.
- `project_risk_search()` / `project_risk_owner_options()` → server-side scoped search/options.
- Audit → canonical `audit_log` under the project object id (log_type `project`): "Project risk created/linked/unlinked".

## CE & risk-score consistency

The project layer **reads** canonical stored results:
- Current risk = `risk_scoring.current_risk`; Target risk = `risk_scoring.target_risk`; level via the same
  `map_score_to_level` the app uses.
- Current CE = stored `risks.ce_total_l/i` (or `risk_scoring.product_l/i` presentation), Target CE =
  `risk_scoring.ce_l_target/ce_i_target`. Display-only conversion of stored values; never a recomputation.

The invariant `Project risk score == Risk Management risk score` holds because both read the same canonical
columns — verified in tests (P6-06/P6-07).

## API (`/api/v2`)

- `GET /projects/{id}/risks` (list + filters) · `GET /projects/{id}/risks/search` · `GET /projects/{id}/risks/{risk_id}`
- `POST /projects/{id}/risks` (create new) · `POST /projects/{id}/risks/link` (link existing) · `DELETE /projects/{id}/risks/{risk_id}` (unlink)
- Read: `project.view` + project scope. Mutations: `project.update` + project scope (+ risk scope for links).

## UI (`projects/detail.php`)

"Security Risks" section with `+ Add Security Risk` (Create New / Link Existing), per-risk table
(Risk, Subject, Inherent/Current/Target, Current/Target CE, Treatment, Status), inline Controls badges,
"View" → canonical Risk Management (`management/view.php?id=`), and "Unlink" (risk persists).

## Reporting (`includes/security_reporting.php`)

Project-risk aggregation now uses the `project_risks` relationship via
`security_report_risk_project_condition()` (structured `project_id` OR `project_risks` subquery — never
subject/description string matching): Risk report, portfolio high-risk, project list risk counts,
project posture, control/CE report.

## RBAC / scope

`rbac_can('project.view'/'project.update')` + `project_in_user_scope` for project scope + `user_can_access_risk_in_scope`
for linked risks. No `$_SESSION['admin']` / `permission_to_user` / `check_permission()`.

## Tests

`tests/project_risk_integration_test.php` (33 assertions): create/link/unlink, duplicate rejection,
control integration, CE/risk-score consistency, treatment reflection, RBAC/scope denial, audit, data
integrity (no orphans), no-N+1, performance, regression. Full Phase 1–9 + CE regression PASS.