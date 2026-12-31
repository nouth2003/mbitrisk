# Phase 0 — Target Functional Specification

**Status:** TARGET SPECIFICATION (PROPOSED). No implementation performed.

This document specifies all 12 Project Management modules with purpose, roles, inputs/outputs, main actions, data entities, workflow, authorization, audit, dependencies, and current vs target status.

**Legend — Current status:** `EXISTS` (working), `DEFECTIVE` (exists but broken/bypassable), `PARTIAL`, `API-ONLY`, `MISSING`. Target status is `TARGET` (to be designed/built per this spec).

---

## Module 1 — Project Portfolio

| Aspect | Specification |
|---|---|
| Purpose | Aggregate view of all projects: lifecycle, posture, risk distribution, control coverage, measure progress, gate status, overdue actions |
| Roles | Project Manager, Security Manager, Auditor, System Admin (read); scope-filtered |
| Inputs | Project list (scoped), filters (stage/classification/center/team/owner/type) |
| Outputs | Portfolio table + aggregate cards (high-risk count, gate status, overdue measures) |
| Actions | Filter, sort, search, navigate to Project Overview |
| Entities | `projects`, `project_risks`, `project_control`, `project_measure`, `security_gates`, `security_monitoring` |
| Authorization | `project.view` + project scope; `security_report_portfolio()` scope filters |
| Audit | read-only (no audit on view) |
| Dependencies | Reporting service, RBAC scope |
| Current | PARTIAL (`reports/security_portfolio.php` exists; lacks control coverage/measure progress) |
| Target | TARGET — add control coverage + measure progress + overdue columns |

## Module 2 — Project Overview

| Aspect | Specification |
|---|---|
| Purpose | Single-project hub: details, org context, classification, scope, owners, stage, posture, risk/control/gate summaries, outstanding issues |
| Roles | Project Owner, Project Manager, Security Manager, Assessor (read); scope-restricted |
| Inputs | project id |
| Outputs | Overview page with summary cards + links to sub-modules |
| Entities | `projects`, posture/risk/control/gate snapshots |
| Authorization | `project.view` + `project_in_user_scope` |
| Audit | read-only |
| Current | PARTIAL (`projects/detail.php` hub exists; no control summary, no gate interaction UI) |
| Target | TARGET — add Control summary, Gate summary, outstanding issues, measure progress |

## Module 3 — Project Assessment

| Aspect | Specification |
|---|---|
| Purpose | Assessment scope, security requirements, classification, risk identification, control applicability, approval, history |
| Roles | Security Assessor (create/update/submit), Security Manager (approve) |
| Inputs | assessment scope, requirements, template selection, profiles |
| Outputs | assessment record + generated risks + planned controls + approval state |
| Actions | create/list/get/update/submit/generate-risks/approve |
| Entities | `project_security_assessments`, `project_assessment_templates(_items)`, `project_assessment_to_risks`, `project_security_profiles(_links)`, `risks`, `risk_control_effectiveness` |
| Authorization | `project.assessment.view/create/update/submit` + scope; approval SoD |
| Audit | assessment create/submit/approve/generate |
| Current | PARTIAL — API-only; H-03 (non-atomic generation, `CONTROL_BASED`, no `project_risks` link) |
| Target | TARGET — transactional generation, canonical risk mode, `project_risks` link, UI, approval |

## Module 4 — Applicable Controls

| Aspect | Specification |
|---|---|
| Purpose | Recommend/select/manually add/mark N/A controls for a project; justification, approval, catalog version, project-specific assignment |
| Roles | Control Owner / Security Manager (select), Approver (N/A approval, SoD) |
| Inputs | project context (center/team/profiles/classification), control catalog |
| Outputs | `project_control` records with applicability + assignment snapshot |
| Actions | recommend, select, add, mark-N/A (justify), approve, assign teams |
| Entities | `project_control`, `ce_control_library`, `control_assignment` (reference) |
| Authorization | new `project.control.view/select/approve`; project scope; N/A approval SoD |
| Audit | selection, N/A justification, approval, assignment |
| Current | MISSING (greenfield) |
| Target | TARGET (per `PROJECT_CONTROL_MANAGEMENT_SPECIFICATION.md`) |

## Module 5 — Control Measures

| Aspect | Specification |
|---|---|
| Purpose | Measure list: implementation description, primary/supporting teams, inherited/overridden, responsible person, dates, status, progress, evidence, validation, findings, history |
| Roles | Measure Owner, Supporting Team, Validator (SoD), Auditor |
| Inputs | project measures, team assignments, dates, progress |
| Outputs | measure records + validation + findings |
| Actions | create/list/update/assign/record-progress/validate/record-evidence |
| Entities | `project_measure`, `project_measure_supporting_team`, `project_measure_evidence`, `project_measure_validation`, `project_findings` |
| Authorization | new `project.measure.*`; Primary vs Supporting differentiation; validator SoD |
| Audit | assignment change, progress, validation, evidence |
| Current | MISSING (greenfield) |
| Target | TARGET |

## Module 6 — Security Risks

| Aspect | Specification |
|---|---|
| Purpose | Create new risk, link existing, unlink safely, view current/target risk, link risks↔controls, preserve canonical risk identity |
| Roles | Risk Owner, Project Manager (link/unlink via `project.update`) |
| Inputs | risk fields or existing risk id |
| Outputs | canonical `risks` row + `project_risks` link + `risk_control_effectiveness` links |
| Actions | create, link, unlink, view, link-risk-to-control |
| Entities | `risks`, `risk_scoring`, `project_risks`, `risk_control_effectiveness` |
| Authorization | `project.update` + project scope + risk scope (link); unlink must gain risk-scope parity (L-01) |
| Audit | create/link/unlink (must not swallow errors — C-01) |
| Current | DEFECTIVE — C-01 (dangling), non-atomic, swallowed errors; L-01 unlink scope |
| Target | TARGET — FK/transaction/error propagation, atomic create+link, integrity |

## Module 7 — Treatment & Actions

| Aspect | Specification |
|---|---|
| Purpose | Mitigate/Accept/Avoid/Transfer; owner, deadline, progress, residual risk, approval |
| Roles | Risk Owner, Treatment Owner, Approver |
| Inputs | treatment strategy, owner, deadline, progress |
| Outputs | `mitigations` (+ `mitigation_to_team`, `mitigation_to_controls`) records |
| Actions | create/update treatment, assign, progress, approve |
| Entities | `mitigations`, `mitigation_to_team`, `mitigation_to_controls` |
| Authorization | risk treatment permissions; SoD for approval |
| Audit | treatment change/approval |
| Current | EXISTS (SimpleRisk mitigations) — project integration partial |
| Target | TARGET — link treatments to project risks/controls |

## Module 8 — Evidence & Findings

| Aspect | Specification |
|---|---|
| Purpose | Evidence upload/reference, ownership, access restriction, validation results, finding creation, remediation, retest, history |
| Roles | Measure Owner (upload), Validator (validate), Reviewer (remediation), Auditor |
| Inputs | files, validation result, finding data |
| Outputs | evidence + findings + remediations + retests |
| Actions | upload evidence, validate, create finding, remediate, retest |
| Entities | `project_measure_evidence`, `project_measure_validation`, `project_findings`, `project_finding_remediations`, `project_finding_retests`, `files` |
| Authorization | project scope + role; evidence access restriction; validator SoD |
| Audit | upload/validate/finding/remediation/retest |
| Current | PARTIAL — findings/remediation/retest API-only; measure evidence/validation MISSING |
| Target | TARGET |

## Module 9 — Security Gate

| Aspect | Specification |
|---|---|
| Purpose | Lifecycle gates: Initiation, Assessment, Design/Implementation, Security Testing, Security Approval, Operation/Closure; criteria, evidence, approvers, rejection, exception, audit |
| Roles | Gate Approver (SoD), Security Manager, Auditor |
| Inputs | gate policy/criteria, project evidence |
| Outputs | gate/evaluation/decision records + lifecycle transition |
| Actions | create/evaluate/submit/review/approve/conditional/block/override/reopen |
| Entities | `security_gates`, `security_gate_policies/criteria/evaluations/conditions`, `projects.lifecycle_stage` |
| Authorization | `project.security_gate.*`; override SoD (no owner override); **must be authoritative** |
| Audit | evaluate/decision/override/reopen (specific, not generic) |
| Current | PARTIAL/DEFECTIVE — C-02 bypass, API-only, only active→completed, 0 live |
| Target | TARGET — full state machine, gate authoritative for all transitions, UI, all six milestones |

## Module 10 — Monitoring & Reassessment

| Aspect | Specification |
|---|---|
| Purpose | Periodic + event-triggered review; changes in architecture/technology/data-classification/scope; overdue notifications; reassessment history |
| Roles | Monitoring Manager, Reviewer, Reassessor |
| Inputs | monitoring policy/triggers, project change events |
| Outputs | monitoring record, posture snapshots, reassessment requests |
| Actions | create/suspend/resume/detect/due-review/reassess |
| Entities | `security_monitoring(_policies/_triggers)`, `security_posture_snapshots`, `security_reassessment_requests/triggers` |
| Authorization | `project.monitoring.*` |
| Audit | monitoring/reassessment actions |
| Current | PARTIAL/DEFECTIVE — H-04 unscheduled, no UI |
| Target | TARGET — scheduled cron/worker + UI + notifications |

## Module 11 — Project Closure

| Aspect | Specification |
|---|---|
| Purpose | Outstanding risk assessment, transfer to operational owner, unfinished-measure handling, residual-risk acceptance, final approval, history preservation |
| Roles | Project Owner, Security Manager, Gate Approver |
| Inputs | closure decision, residual risk acceptance, transfer owner |
| Outputs | closure record + lifecycle `closed` |
| Actions | closure checklist, transfer, residual accept, final approve |
| Entities | `projects` (closure fields), `security_gates`, transfer records |
| Authorization | closure permission + gate/approval SoD |
| Audit | closure steps |
| Current | MISSING (only `closed` enum exists; no closure workflow) |
| Target | TARGET |

## Module 12 — Reporting

| Aspect | Specification |
|---|---|
| Purpose | Project posture, risk distribution, control coverage, measure implementation/validation, CE effectiveness, high-risk projects, team workload, overdue measures, gate status, portfolio comparison |
| Roles | All scoped users (read) |
| Inputs | project/risk/control/measure/gate/monitoring data |
| Outputs | reports/dashboards/export |
| Actions | view/export |
| Entities | read-only projections across all tables |
| Authorization | `project.view` + scope |
| Audit | read-only |
| Current | PARTIAL — posture/portfolio exist; missing control coverage/measure/workload/CE-effectiveness reports |
| Target | TARGET |

---

## Cross-module dependencies

```
Assessment (M3) ──► Security Risks (M6) ──► Treatment (M7)
Applicable Controls (M4) ──► Control Measures (M5) ──► Evidence & Findings (M8)
Risk × Control ──► CE integration (RISK_CONTROL_CE_INTEGRATION.md)
Security Gate (M9) ◄── evidence from M3/M4/M5/M8
Monitoring (M10) ◄── changes from M2/M3/M4/M6
Closure (M11) ◄── gate (M9) + residual risk (M7)
Reporting (M12) ◄── all
```
