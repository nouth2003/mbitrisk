# MBITRisk — Phase 9A: Portfolio & Security Reporting Discovery Report

**Date:** 2026-10-01
**Status:** Discovery complete. Implementation follows.

---

## A. Existing reports (inventory)

`reports/` (77 entries) + `api/reports/`. Existing reports are **risk-centric**:
- My Reporting (owner-scoped): Overview (`reports/index.php`), My Risk Dashboard, My Dynamic Risk Report, Risk Level Report (`my_high.php`), Closed By Date, Needing Review, Mitigations By Date, Open Risks By Team.
- Reporting Admin (`reporting_admin_access`): Overview, Risk Dashboard, Dynamic Risk Report, Risk Appetite, Risk Trend, Graphical, Connectivity Visualizer, Risk Average Over Time, Likelihood/Impact, Risk Advice, Portfolio Risk Strategy (CE-gated), Portfolio Uncertainty (CE-gated), Risks & Assets/Controls/Issues, Open Risks By Team By Level, High/Medium Risk, dates/comment/review reports, Compliance reports (dynamic audit/audit timeline), Governance (control gap analysis).
- **No portfolio-security, project-security-posture, or project-scoped reporting module exists.** Phase 9 fills this gap as a read-only projection of the Phase 1–8 canonical domains.

## B. Existing report permissions / RBAC

- Page gates: Reporting Admin = `reporting_admin_access` (`reports/require_reporting_admin.php`); My Reporting = default `access` + sidebar gate (`rbac_user_can_access_reporting_dashboard` OR `rbac_user_has_access`).
- Risk scope: `get_risk_scope_filter` / `get_risk_scope_query_fragment` / `rbac_scope_build_risk_sql_filter`; `rbac_scope_user_may_view_all` (requires `view_all_risks` + whitelist role).
- Project scope (Phase 1): `project_scope_sql_filter($uid, 'p')` (SQL-side) + `project_in_user_scope` (object). `project.view` granted to RISK_MANAGER + AUDITOR (+ GLOBAL_ADMIN via system-admin).
- API module gate: `api_v2_check_permission('project.view')`; object scope via `rbac_authorize(api_rbac_user_id(), 'project.view', api_v2_project_resource($project), true)`.
- **No `permission_to_user` / `$_SESSION['admin']` / `check_permission()` authority.**

## C. Existing reporting APIs

- `/api/reports/*` (v1, includes/api.php): `my_open_risk`, `high_risk`, `medium_risk`, `appetite`, `dynamic`, `my_risks_dynamic`, `recent_commented_risk`, `my_closed_risk`, `user_management_reports`, `risk_levels`, `governance/control_gap_analysis`.
- `/api/v2/reports/*`: `risk/average` + `risk/opencount` (both `api_v2_check_permission('viewrisks')`).
- `/api/reports/chart_data.php`: scoped chart data with `get_risk_scope_filter`.

## D. Existing menu architecture

- ACTIVE menu: `sidebar.php` — My Reporting (289–346), Reporting Admin (348–557). Gates via `can_show_sidebar_menu()` in `sidebar_visibility.php` (85–261).
- DORMANT: `includes/menu_config.php` + `menu_rbac.php` (not consumed at runtime — do not touch).
- Phase 9 adds entries **inside** the existing My Reporting / Reporting Admin blocks; no new parent menu.

## E. Existing report SQL / canonical sources

- **Canonical risk scores**: `risk_scoring` (calculated_risk = inherent, current_risk = current, target_risk = target; `ce_target_risk_column()` resolves target) + denormalized read cache `risks.risk_score_current/target/residual` (maintained by RiskScoreService). Score→level is resolved in PHP from `risk_levels` thresholds (`map_score_to_level` / `get_risk_level_name_from_levels`); the Phase 7 Gate uses `map_score_to_level` (score-based) — Phase 9 uses the same source for consistency.
- Dynamic risk builder: `make_full_risks_sql` (reporting.php:7010) applies status lifecycle SQL + `get_risk_scope_filter` + team/owner filters. Exports reuse a **cloned** scoped query (`get_risks_with_filters_cloned`).
- CE: `risk_control_effectiveness` (status current/planned, `ce_operating_percent`, `ce_target_percent`). Compliance: `compliance_assignments.status` + `framework_control_test_results.test_result` (finalized only). Findings: `project_findings` (severity/status). Reconciliation: `finding_risk_reconciliations.state`. Gate: `security_gates.state/decision` + `security_gate_evaluations` (criteria JSON). Monitoring: `security_monitoring.status/next_review_due` + `security_reassessment_requests`. Exceptions: `document_exceptions` (approved/status/next_review_date).

## F. my_open_risk performance investigation

- `my_open_risk_datatable` (api.php:14184) SQL selects stored `risk_scoring` columns (`calculated_risk`, `current_risk`, `residual_risk_new`, L/I) and the denormalized `risks.risk_score_current/target`; the per-row scoring helper `risk_calculation_datatable_score_values` has a **fast path** that uses these stored values → **0 `get_risk_scores()` calls per risk in normal mode**. `get_risk_scores()` is only invoked per-risk when `debug_recompute` is set or stored values are invalid.
- The residual N+1 risk concentrates in `high_risk_report_datatable` (api.php:12628) and `medium_risk_report_datatable` (api.php:13034), which call `risk_calculation_prefetch_ssot_bulk($risks)` **unconditionally** (that "bulk" prefetch still loops `get_risk_scores` once per risk, memoized), plus per-row `next_review()`→`get_last_review()` DB calls.
- **Phase 9 decision:** reporting is built purely SQL-side (stored canonical score columns + `risk_levels` thresholds); no `get_risk_scores()`/CE recomputation in reporting. Risk-calculation semantics are NOT changed. my_open_risk timing is measured in the Phase 9 performance test and reported.

## G. Export

- Existing PhpSpreadsheet XLSX exports (`export_report_my_risks.php` etc.) reuse a cloned scoped query. Phase 9 adds CSV export on report endpoints using the **same scoped SQL** as the UI (never bypasses RBAC).

---

## Decision gate

- New authoritative Risk/CE/Compliance/Finding domain required? **No** — reporting is a read-only projection.
- Risk/CE/Compliance/Finding/Gate/Monitoring semantics changed? **No**.
- RBAC can enforce report scope? **Yes** — `project_scope_sql_filter` + `project_in_user_scope` + `rbac_authorize`.
- Migration required? **No** — reporting needs no new tables; all reports aggregate canonical tables (indexed from Phases 1–8). Any required index is measured first.
- Composite "Security Score"? **No** — portfolio dashboard shows canonical metrics separately (per §39).
- Trend reports? Only where canonical history exists (`risk_scoring_history` etc.); otherwise NOT AVAILABLE.
- Policy gaps: none — reporting aggregates existing canonical states; no business policy is invented.

## Report categories (implemented)

1. Portfolio Security Posture (aggregate metrics)
2. Project Security Posture (per-project consolidated)
3. Risk Reporting (project risks by level, paginated)
4. Control / CE Reporting (aggregates, read-only)
5. Compliance Reporting (finalized semantics)
6. Finding / Remediation Reporting
7. Reconciliation Reporting
8. Security Gate Reporting (+ failures by criterion from evaluation JSON)
9. Post-Production Monitoring Reporting
10. Exception Reporting