# MBITRisk — Phase 9: Portfolio & Security Reporting

**Status:** Implemented (see `docs/phases/PHASE_9_IMPLEMENTATION_REPORT.md`).

---

## Report inventory

| Category | Service | Endpoint |
|---|---|---|
| Portfolio Security Posture | `security_report_portfolio` | `GET /api/v2/reports/portfolio-security` |
| Project list + posture summary | `security_report_projects` | `GET /api/v2/reports/projects` |
| Project Security Posture | `security_report_project_posture` | `GET /api/v2/reports/project-security/{id}` |
| Risk Reporting | `security_report_risks` | `GET /api/v2/reports/risks` |
| Control / CE Reporting | `security_report_controls_ce` | `GET /api/v2/reports/controls-ce` |
| Compliance Reporting | `security_report_compliance` | `GET /api/v2/reports/compliance` |
| Finding / Remediation | `security_report_findings` | `GET /api/v2/reports/findings` |
| Reconciliation | `security_report_reconciliations` | `GET /api/v2/reports/reconciliations` |
| Security Gate | `security_report_gates` | `GET /api/v2/reports/security-gates` |
| Monitoring / Reassessment | `security_report_monitoring` | `GET /api/v2/reports/monitoring` |
| Exceptions | `security_report_exceptions` | `GET /api/v2/reports/exceptions` |

## Canonical data sources

- Risks/scores: `risk_scoring` stored columns (`calculated_risk`=inherent, `current_risk`=current, `target_risk`=target) + denormalized `risks.risk_score_*` read cache.
- Risk level: `risk_levels` thresholds via the same score-based mapping the Security Gate uses (`map_score_to_level`) — reports never recompute levels.
- CE: `risk_control_effectiveness` stored operating CE (status=current, `ce_operating_percent`) — reports never call `compute_ce_pipeline()`.
- Compliance: `compliance_assignments.status` + `framework_control_test_results.test_result` (finalized-only semantics).
- Findings: `project_findings` severity/status. Reconciliation: `finding_risk_reconciliations.state`. Gate: `security_gates` + `security_gate_evaluations`. Monitoring: `security_monitoring` + `security_reassessment_requests/triggers`. Exceptions: `document_exceptions`.

## RBAC / Scope

- Module gate: `project.view` (RISK_MANAGER, AUDITOR, GLOBAL_ADMIN) via `api_v2_check_permission`.
- Scope: `project_scope_sql_filter($uid, 'p')` applied in every report query (SQL-side). Object-level `project_in_user_scope` + `rbac_authorize` for `/project-security/{id}`.
- GLOBAL → full dataset; CENTER → center projects; TEAM → team projects; no scope → no data (never a leak).
- No `permission_to_user` / `$_SESSION['admin']` / `check_permission()` authority.

## SQL design / performance

- All reports are SQL-side aggregation with JOINs / GROUP BY / scalar subqueries over indexed columns — no load-everything-then-filter-in-PHP, no per-risk `get_risk_scores()`, no `compute_ce_pipeline()`.
- `risk_level` buckets computed in SQL via `risk_levels` thresholds (consistent with the Gate).
- Pagination (`page`, `page_size` ≤500) and sorting via validated allowlists (client field → canonical column); all parameters bound.

## Filters / exports

- Portfolio/projects filters: center, team, lifecycle, classification, gate_state, monitoring_status. Risks: project, center, team, risk_level, status, owner. Others: center/team (+ state/severity where relevant).
- CSV export (`?export=csv`) streams the **same scoped SQL** as the UI; never bypasses RBAC.

## Historical semantics

- Reports show current canonical state; `generated_at` is the report timestamp, never substituted for domain timestamps.
- Trend reports are NOT fabricated: where no legitimate historical snapshot exists, trends are omitted (NOT AVAILABLE).

## Security boundaries (read-only)

Phase 9 never writes `risk_scoring`, `risk_control_effectiveness`, `framework_control_*`, `project_findings`, `finding_risk_reconciliations`, `security_gates`, `security_monitoring`, `security_reassessment_requests`, `document_exceptions`, or `projects`. Verified by tests (W–Z) and static scans.

## my_open_risk

Investigated (see discovery): `my_open_risk_datatable` is fast-path safe (stored `risk_scoring`/`risks.risk_score_current` columns; 0 `get_risk_scores()` per risk in normal mode). The residual N+1 risk concentrates in `high_risk`/`medium_risk` reports (unconditional `risk_calculation_prefetch_ssot_bulk`). Phase 9 reports use stored canonical scores only; risk-calculation semantics unchanged. Measured fast-path query: sub-second.

## UI

Minimal read-only page `reports/security_portfolio.php` (My Reporting → "Portfolio Security Posture") renders the portfolio metrics and a drillable project list + project posture. No duplicate menus.

## Limitations

- Project names/risk subjects are encrypted; portfolio `search` filters by project id only (cannot LIKE-match encrypted text).
- Gate "failures by criterion" tallies the latest evaluation JSON (bounded; one per gate).
- Existing XLSX exports reuse their own cloned scoped query; Phase 9 adds CSV export on the report endpoints.