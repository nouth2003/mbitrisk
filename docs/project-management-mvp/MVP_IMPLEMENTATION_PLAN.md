# Project Management MVP — Implementation Plan

**Module:** `projects/mvp/`  
**Strategy:** Parallel Isolated MVP Module (Audit → Design → Implement → Test → Demonstrate)  
**Prerequisite Audit:** [PHASE_A_ISOLATION_AUDIT.md](PHASE_A_ISOLATION_AUDIT.md)

---

## 1. Scope & Workflow

The MVP implements an isolated, removable workflow:

```text
PROJECT (canonical projects, read-only)
  └─▶ PROJECT RISKS (canonical project_risks INNER JOIN risks, read-only)
        └─▶ PRIMARY CONTROLS (mvp_project_risk_controls: LIBRARY | PROJECT_LOCAL)
              ├─ Primary Team (1) + Supporting Teams (0..N) [mvp_project_control_teams]
              └─▶ CONTROL MEASURES [mvp_project_control_measures]
                    ├─ Primary Team (INHERITED | OVERRIDDEN)
                    └─ Supporting Teams (0..N, independent) [mvp_project_measure_teams]
```

## 2. Execution Phases

| Phase | Deliverable / Action | Status Target |
|---|---|---|
| A. Audit | Verify existing `projects/`, `project_risks`, `ce_control_library`, `team`, `centers`, RBAC | Done (`PHASE_A_ISOLATION_AUDIT.md`) |
| B. Isolation Design | Define `projects/mvp/` module boundary, `Mvp` namespace, path-depth adapter | Done (`MVP_ARCHITECTURE.md`) |
| C. Database Design | Define 5 additive `mvp_*` tables in `142_mvp_project_controls.sql`, manifest | Done (`MVP_DATABASE_DESIGN.md`, `MVP_DATABASE_MANIFEST.md`) |
| D. Services | Implement `MvpProjectAccessService`, `MvpProjectRiskService`, `MvpProjectControlService`, `MvpProjectMeasureService`, `MvpProjectControlAuditService` | Implemented & hardened |
| E. Security & RBAC | Reuse `rbac_can('project.view'|'project.update')`, `project_in_user_scope()`, CSRF, prepared statements, IDOR checks | Done (`MVP_SECURITY_AND_RBAC.md`) |
| F. APIs & UI | Implement JSON APIs (`api/controls.php`, `api/measures.php`, `api/teams.php`), pages (`index.php`, `detail.php`, `risks.php`, `controls.php`, `measures.php`), `assets/css/mvp.css`, `assets/js/mvp.js` | Implemented |
| G. Testing | Execute isolated DB tests against `mbrisk_test123`, HTTP/auth/CSRF/IDOR tests in Docker, and regression checks | Verified (`MVP_TEST_REPORT.md`, `MVP_REGRESSION_REPORT.md`) |
| H. Demonstration | Document synthetic demo dataset in `mbrisk_test123` (never mutating `mbriskdata` core tables) | Verified (`MVP_DEMO_GUIDE.md`) |
| I. Rollback Plan | Document full removal manifest and non-destructive verification steps | Verified (`MVP_ROLLBACK_PLAN.md`) |

## 3. Non-Negotiable Constraints

1. **Zero modification** to existing `projects/management.php`, `projects/detail.php`, `includes/`, `sidebar.php`, `header.php`, `footer.php`, `ce_control_library`, `risks`, `risk_scoring`, `risk_control_effectiveness`, `team`, `centers`, `compliance`, or `vrm`.
2. **Zero synthetic business records** inserted into `mbriskdata` for demo/testing.
3. **Fail-closed authorization** on every page and API endpoint.
4. **No new Composer/npm dependencies** and no production deployment.
