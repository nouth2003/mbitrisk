# 06 — Old-to-New Table Mapping

| Existing Table / View | Existing Purpose (`mbriskdata`) | New Logical Entity | Action | Data Transformation | Risk |
|---|---|---|---|---|---|
| `ce_control_library` (37 rows) | Verified ISO 27001:2022 enterprise controls | Control Catalog | **EXTEND** | Preserve all 37 `id` & `control_id` values; add `control_objective`, `version`, `approved_by/at` | Low (additive) |
| `ce_control_library_translations` (148 rows) | English title/description translations | Control Catalog i18n | **REUSE** | Keep matching 74 rows; flag 37 orphan pairs for separate review (do not delete automatically) | Low |
| `control_catalog` (50 rows) | AI optimizer/recommendation catalog | Legacy AI Catalog | **NO CHANGE** (future **DEPRECATE** after AI adapter update) | Keep intact so AI optimizer does not regress; optionally map `external_id` → `ce_control_library.control_id` in Phase 2 | Medium (AI regression if altered) |
| `framework_controls` (3,051 rows; 1,802 live, 1,801 implicit) | SimpleRisk operational & implicit controls; `rce.control_id` target | Operational Bridge / Legacy Control | **REUSE** | Preserve all IDs; `cm_control_implementations.framework_control_id` bridges approved implementations into `rce.control_id`; do NOT bulk-convert implicit rows into Control Catalog | High if IDs mutated |
| `control_definitions` (VIEW) | Read view over `framework_controls WHERE deleted=0` | Legacy View | **NO CHANGE** | Untouched | None |
| `risk_control_effectiveness` (1,328 rows; 12 live, 1,316 orphan) | Primary CE Pipeline input (`current`/`planned`) | Existing CE Input | **EXTEND** (optional traceability cols) / **REUSE** | Keep all live rows & unique key `(risk_id, control_id, status)`; quarantine/archive 1,316 orphans only with separate approval; sync approved `cm_risk_control_assessments` here | High (CE Pipeline SSOT) |
| `risk_control_instances` (VIEW) | Read view over `risk_control_effectiveness` | Legacy View | **NO CHANGE** | Untouched | None |
| `risk_controls` (200 rows; 100% orphan) | Legacy risk-control table | Legacy | **DEPRECATE** (after archive approval) | Do not migrate orphans; retain read-only until formally retired | Low |
| `ce_risk_controls` (2 rows) | Legacy CE risk-control table | Legacy | **DEPRECATE** (after verification) | Retain read-only | Low |
| `mitigations` (501) / `mitigation_to_controls` (7) | Free-text mitigation plans & links | Risk Treatment | **NO CHANGE** | Preserved; treatment strategy triggers remain authoritative | None |
| `risk_scoring` (598) & `*_scoring_history` | Risk scoring & trends | Existing Scoring | **NO CHANGE** | Updated exclusively via existing CE Pipeline | None |
| `ce_change_log` (2,706) & `ce_effectiveness_audit_log` (624) | CE field audit trails | Existing CE Audit | **REUSE** | Continue logging synced `rce` updates; pair with `cm_*` audit events | Low |
| `ce_control_evidence` (0 rows) | Unused evidence table | Measure Evidence | **REUSE** or **EXTEND** | Link evidence records to `cm_measure_assessments` | Low |
| `team` (57), `centers` (16), `assets` (5), `projects` (1) | Master Org / Scope tables | Implementation Scope & Owners | **NO CHANGE** | Read-only references from `cm_control_implementations` & `cm_implementation_measures` | None |
| `roles`, `permissions`, `role_permissions`, `role_scopes` | Unified RBAC | Control Mgmt RBAC | **EXTEND** (additive permission keys only) | Add `cm.*` permission keys mapped to existing roles; never use `permission_to_user` | Low |
| `mvp_project_risk_controls` / `mvp_project_control_measures` (0 rows) | Isolated Project MVP | Isolated Demo Module | **NO CHANGE** | Remains isolated & removable; Option C inheritance pattern adopted into `cm_implementation_measures` | None |
| *(None — new)* | — | `cm_measure_catalog`, `cm_control_measure_map`, `cm_control_implementations`, `cm_implementation_measures`, `cm_measure_assessments`, `cm_control_assessments`, `cm_risk_control_mappings`, `cm_risk_control_assessments` | **CREATE** | Additive tables only; zero loss of existing IDs, DE/OCE, or audit history | Low (clean rollback) |
