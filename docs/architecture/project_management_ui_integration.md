# MBITRisk — Project Management UI Integration

## Purpose

The Project Management page (`/projects/management.php`) is the administrative entry point for the canonical Project entity. Project Detail (`/projects/detail.php?id=N`) is the central navigation hub for one project, and the Security Posture page (`/reports/security_posture.php?project_id=N`) is the read-only Phase 9 posture projection for one project.

## Root cause of blank Project Detail + broken Security Posture

`projects/management.php` populated its detail modal from a `data-json` attribute via jQuery:

```js
function rowOf(btn) { return JSON.parse($(btn).data('json')); }
```

jQuery's `.data()` **auto-parses** a `data-json` value that begins with `{` into a JavaScript object, so `JSON.parse("[object Object]")` threw a `SyntaxError` inside every modal click handler. The view-modal body therefore stayed empty (blank detail) and `#viewPostureLink` was never assigned its `href` (broken "Security Posture" button).

**Fix:** read the raw attribute with `.attr('data-json')` (returns the HTML-unescaped JSON string) → `JSON.parse` succeeds. In addition, Project Detail was moved from a modal to a real page.

## Routes / navigation

| Page | URL | Project param |
|---|---|---|
| Project Management | `projects/management.php` | list (`page`,`sort`,`filters`) |
| Project Detail | `projects/detail.php` | `?id=N` |
| Security Posture | `reports/security_posture.php` | `?project_id=N` |
| Portfolio | `reports/security_portfolio.php` | `?project_id=N` (optional) |

Navigation preserves the project id everywhere: management → detail (`id`), detail ↔ posture (`id` / `project_id`), detail → portfolio.

## APIs / services reused

- Canonical project services: `project_get`, `project_create`, `project_update`, `project_delete`, `project_in_user_scope`, `project_scope_sql_filter`.
- Phase 9 reporting projection: `security_report_project_posture` (single consolidated read).
- Canonical gate read: `security_gate_get_by_project`, `security_gate_latest_evaluation` (for failed criteria).
- Name resolution: `get_name_by_value` (bounded; no N+1 over the list).

## Compact Project Security Dashboard (Project Detail)

`projects/detail.php` renders a compact, information-dense dashboard above the existing **Security Risks** section. All dashboard markup and CSS are scoped under the root class `.project-security-dashboard`, so no rule can leak into the Security Risks markup (which lives outside the root and remains unchanged).

Layout (top → bottom):

| Area | Content | Notes |
|---|---|---|
| Compact header | icon, "Project Detail", project name, Project ID badge, Lifecycle badge, existing nav actions | ~45 px; no non-functional buttons; this page has no Edit Project action, so none was added |
| Project Overview | left: Project Owner, Technical Owner, Business Owner, Center, Team; right: Project Type, Planned Go-Live, Internet Exposure, Criticality, Third Party, Cloud, AI Used, Privileged Access | two columns; ID/Lifecycle live in the header; missing values render as `—`; categorical values are badges |
| Risk KPI strip | Total Risks (+ highest level), Current Risk Total, Target Risk Total, Planned Controls (+ Risks with Current CE) | values read from `security_report_project_posture` / stored scores; not recalculated |
| Security Posture grid | Classification, Compliance, Findings, Security Gate, Security Monitoring, Reassessment, Profiles, Reconciliation, Controls/CE Details | 3 columns desktop, 2 tablet, 1 mobile |
| Disclosures | Classification Source / Calculated / Override / Fingerprint; Gate Last Decision / Latest Evaluation; Monitoring review dates | native `<details>`/`<summary>`, collapsed by default, keyboard accessible, no JS or page reload |

Data sources are unchanged: `project_get()` for canonical project fields and `security_report_project_posture()` for the summary. Presentation-only formatting lives in small closures; no SQL, scoring, CE, classification, compliance, findings, gate, monitoring, or reassessment logic was added or changed. Secondary values are hidden in disclosures by default; primary risk KPIs, warnings, and actions are never hidden.

### Single-viewport targets (measured with headless Chrome)

| Viewport | Dashboard top→bottom | innerHeight | Fits above fold | Horizontal overflow |
|---|---|---|---|---|
| 1920×1080 | 124→694 | 993 | yes | none |
| 1440×900 | 124→729 | 813 | yes | none |
| 1024×800 | 124→864 | 713 | scrolls (2-col grid) | none |
| 414×896 | 124→1983 | 809 | stacked | none |

Section heights (desktop): header 45 px, Overview 98 px, KPI strip 69 px, Security Posture grid 291–327 px. The dashboard therefore fits in a single desktop viewport with the application's global header/sidebar; the Security Risks section remains below.

## Security Risks (preserved)

The Security Risks section below the dashboard is explicitly out of scope and was not modified: same markup/table, filters, pagination, Add Security Risk modal, buttons, IDs/selectors, event handlers, RBAC, and backend calls. Regression protection: the section was compared byte-for-byte before/after (identical, 11,710 bytes), and every dashboard CSS rule is scoped under `.project-security-dashboard`.

## RBAC / scope

- Module gate: `rbac_can($uid, 'project.view')` on every page + the API.
- Object scope: `project_in_user_scope` (GLOBAL/CENTER/TEAM) before rendering; out-of-scope → redirect with a meaningful message.
- `security_report_project_posture` itself enforces object scope (returns error when out of scope).
- No `$_SESSION['admin']` / `permission_to_user` / `check_permission()` authority.

## Boundaries (read-only)

Detail/Posture pages never write `risk_scoring`, `risk_control_effectiveness`, `framework_control_*`, `project_findings`, `finding_risk_reconciliations`, `security_gates`, `security_monitoring`, `document_exceptions`, or `projects`; never call `compute_ce_pipeline()` / `get_risk_scores()`. Verified by tests and static checks.

## Test plan

- `tests/project_management_ui_integration_test.php` — detail binding, posture sections, project-id propagation, GLOBAL/CENTER/TEAM + cross-scope denial, unknown-project error, navigation link checks, and boundary (no-mutation) assertions.
- `tests/project_management_page_test.php` — page CRUD/RBAC/scope/lifecycle/security + team→center derivation.
- `php -l projects/detail.php` — syntax check on the modified page.
- Live authenticated render of `projects/detail.php?id=937` — confirms live data (not hardcoded), 0 warnings/errors from the page, and byte-identical Security Risks section.
- Headless-Chrome layout measurement at 1920×1080 and 1440×900 — dashboard fits above the fold with no horizontal overflow; also checked 1024×800 and 414×896 (reflow/stack, no horizontal overflow).
- Full Phase 1–9 + CE + RBAC/reporting regression PASS; baseline restored across two runs.