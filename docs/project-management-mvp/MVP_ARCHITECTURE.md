# Project Management MVP — Architecture

## 1. Module Boundary

All MVP code resides strictly inside `/Users/code_prj/mbrisk/code-mbrisk/projects/mvp/` under PHP namespace `Mvp` and `mvp_`-prefixed database tables:

```text
projects/
├── management.php                   # Protected existing module (UNTOUCHED)
├── detail.php                       # Protected existing module (UNTOUCHED)
└── mvp/
    ├── index.php                    # Landing: scoped projects + valid risks + controls/measures + primary teams
    ├── detail.php                   # Project detail: valid linked risks + control/measure counts
    ├── risks.php                    # Risk detail: assigned controls + Library selector + Local creation
    ├── controls.php                 # Control detail: primary/supporting teams + measures + control audit
    ├── measures.php                 # Measure detail: inherit/override primary team + supporting teams + audit
    ├── api/
    │   ├── controls.php             # JSON API for control search/CRUD/team assignment/audit
    │   ├── measures.php             # JSON API for measure CRUD/inheritance/team assignment/audit
    │   └── teams.php                # JSON API for verified team + center lookup
    ├── services/
    │   ├── MvpProjectAccessService.php
    │   ├── MvpProjectRiskService.php
    │   ├── MvpProjectControlService.php
    │   ├── MvpProjectMeasureService.php
    │   └── MvpProjectControlAuditService.php
    ├── includes/
    │   ├── bootstrap.php            # Core includes + session init + depth-2 chrome adapter
    │   ├── authorization.php        # Fail-closed session, RBAC, scope, and ownership guards
    │   └── helpers.php              # Output escaping, team/center lookups, JSON output
    ├── assets/
    │   ├── css/mvp.css              # MVP UI badges & layout styles
    │   └── js/mvp.js                # Live library search & progressive UI enhancement
    └── README.md
```

## 2. Why `projects/mvp/` Is Used Safely (Depth-2 Chrome Adapter)

Core SimpleRisk templates (`head.php`, `header.php`, `sidebar.php`, `footer.php`) assume a depth-1 directory (`../css/...`, `../index.php`). Rather than modifying shared templates or moving the module out of `projects/mvp/`:

- `Mvp\initSession()` initializes the `SimpleRisk` session and checks authentication/session validity **before** any HTML output, redirecting unauthenticated users to `../../index.php` (`/index.php`).
- All `POST` handlers, permission checks, and object-scope guards execute **before** `Mvp\renderPageStart()` outputs HTML, preventing `headers already sent` issues.
- `Mvp\renderPageStart()` and `Mvp\renderPageEnd()` wrap `render_header_and_sidebar()` and `render_footer()` with output buffering (`ob_start()` / `ob_get_clean()`) and rewrite depth-1 `../` root asset and sidebar links to `../../` within the MVP boundary.

## 3. Core Reuse vs. Exclusion

| Layer | Reused (Read-Only / Guard) | Excluded (Never Copied or Mutated) |
|---|---|---|
| Project Master | `project_get()`, `project_list()`, `project_in_user_scope()` | Project creation/lifecycle/gate transitions |
| Project–Risk | `project_risk_list()`, `project_risk_get()` (`INNER JOIN risks`) | `project_risk_link()`, `project_risk_unlink()`, `submit_risk()` |
| Control Library | Read-only prepared `SELECT` on `ce_control_library WHERE status='active'` | `control_catalog`, `control_definitions`, `framework_controls`, CE calculation |
| Org / Teams | `get_all_teams()`, `team`, `centers` (read-only validation) | Team/Center CRUD, `compute_ce_pipeline()`, `risk_control_effectiveness` |
| Auth & RBAC | `SimpleRisk` session, `rbac_can('project.view'|'project.update')`, `validate_csrf_token()` | New roles, permissions, or global RBAC schema changes |
