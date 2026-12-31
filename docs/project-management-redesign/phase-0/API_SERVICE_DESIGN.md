# Phase 0 — API & Service Design

**Status:** PROPOSED. No APIs implemented.

All new routes are registered behind `api_v2_is_authenticated()` and use `api_v2_check_permission()` + `rbac_authorize(..., project_resource)`. All write operations are idempotent and transactional per `TARGET_DATA_MODEL.md` §7.

**Legend — verbs:** `GET` read, `POST` create, `PUT` update, `DELETE` soft-delete/archive (never hard for project/control/measure/evidence).

---

## 1. Control Catalog APIs

| Method | Route | Request | Response | Auth | Notes |
|---|---|---|---|---|---|
| GET | `/controls` | filters (family, framework, status, q) | control list | `project.control.view` | paged |
| GET | `/controls/{control_id}` | — | control + versions | `project.control.view` | |
| POST | `/controls` | title, family, code, framework, type | control | (admin/control owner) | idempotent by code |
| PUT | `/controls/{control_id}` | fields | control + new version | control owner | creates `control_catalog_version` |
| POST | `/controls/{control_id}/assignment` | primary_team_id, supporting_team_ids[] | assignment | control owner | exactly one primary |
| PUT | `/controls/{control_id}/assignment` | primary_team_id? | assignment + history | control owner | cascades to inherited measures |
| GET | `/controls/{control_id}/measures` | — | measure list | `project.control.view` | |
| POST | `/controls/{control_id}/measures` | name, description, code | measure | control owner | inherit primary team |
| PUT | `/measures/{measure_id}/assignment` | primary_team_id? | assignment (override) | control owner / measure owner | sets `overridden` |

## 2. Project Control APIs

| Method | Route | Request | Response | Auth | Notes |
|---|---|---|---|---|---|
| GET | `/projects/{id}/controls/recommendations` | — | recommended controls | `project.control.view` | `recommend_controls_for_project()` |
| GET | `/projects/{id}/controls` | applicability filter | project controls | `project.control.view` | |
| POST | `/projects/{id}/controls` | control_id, applicability | project_control | `project.control.select` | snapshot catalog version |
| PUT | `/projects/{id}/controls/{pc_id}` | applicability, justification, primary_team_id | project_control | `project.control.select` | N/A requires justification |
| POST | `/projects/{id}/controls/{pc_id}/approve` | decision | project_control | `project.control.approve` | SoD |
| POST | `/projects/{id}/controls/{pc_id}/assign` | primary_team_id, supporting[] | assignment | `project.control.assign` | override; never mutates catalog |

## 3. Project Measure APIs

| Method | Route | Request | Response | Auth | Notes |
|---|---|---|---|---|---|
| GET | `/projects/{id}/measures` | status, overdue | measures | `project.measure.view` | |
| POST | `/projects/{id}/measures` | project_control_id, control_measure_id?, name, description | measure | `project.measure.update` | inherit team |
| PUT | `/projects/{id}/measures/{m_id}` | status, progress, dates, responsible | measure | `project.measure.update` (own/assigned) | |
| PUT | `/projects/{id}/measures/{m_id}/assign` | primary_team_id, supporting[] | assignment | `project.control.assign` | override |
| POST | `/projects/{id}/measures/{m_id}/evidence` | file, type, description | evidence | `project.measure.evidence.upload` | idempotent; project-scoped |
| POST | `/projects/{id}/measures/{m_id}/validate` | result (pass/fail), notes, oce_evidence | validation | `project.measure.validate` | SoD; fail → finding |
| GET | `/projects/{id}/measures/{m_id}/history` | — | history | `project.measure.view` | |

## 4. Risk–Control Linking APIs

| Method | Route | Request | Response | Auth | Notes |
|---|---|---|---|---|---|
| POST | `/projects/{id}/risks/{risk_id}/controls` | control_id, phase | `risk_control_effectiveness` link | `project.update` + risk scope | planned |
| PUT | `/projects/{id}/risks/{risk_id}/controls/{control_id}` | effectiveness_likelihood/impact, confidence | OCE row | governed change | through `ce_upsert_control_effectiveness` + change-control |

> **CE is never computed via API.** CE recomputation happens through the existing score engine when OCE changes. No new CE endpoint.

## 5. Security Gate / Monitoring / Reporting APIs (existing, refactor)

| Domain | Routes (existing) | Target change |
|---|---|---|
| Security Gate | `/projects/{id}/security-gate...` | make gate authoritative for lifecycle; add all six milestones |
| Monitoring | `/projects/{id}/security-monitoring...`, `/reassessments...` | add scheduled invocation (cron/worker); add due-review route |
| Reporting | `/reports/...` | add control coverage, measure progress, CE-effectiveness, workload, overdue |

---

## 6. Cross-cutting API requirements

| Aspect | Requirement |
|---|---|
| HTTP semantics | proper status codes (201/204/400/401/403/404/409/422) |
| Request validation | whitelist + type + enum validation; reject unknown fields |
| Authorization | permission + object scope on every handler; project_id bound to path |
| Transaction boundary | per `TARGET_DATA_MODEL.md` §7 |
| Idempotency | create-by-natural-key; evidence upload dedup; validation→finding source-key idempotency |
| Audit event | one `audit_log` row per state change, specific `log_type`, no swallowed errors |
| Error handling | explicit error object; never return `error=null` + `id=null` as success (fix C-01) |
| Concurrency | guarded `UPDATE ... WHERE version = :expected`; optimistic locking on assignment/validation |

---

## 7. Service Boundaries Summary

- **Reuse (refactor only):** `project_security.php`, `project_risk.php`, `project_assessment.php`, `security_gate.php`, `security_monitoring.php`, `security_reporting.php`.
- **New:** `control_catalog_service`, `project_control_service`, `project_measure_service` (each a thin domain layer delegating to `ce_control_library_db.php` and the canonical CE engine for scoring).
- **Never modified:** `ce_pipeline.php` (CE SSOT).
- **Never duplicated:** CE computation, risk engine, control master data.
