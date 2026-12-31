# Project Management Risk Module — Integration Audit

**Audit Date:** 2026-12-15
**Mode:** Read-only static + read-only DB inspection. No tests executed (all relevant tests mutate fixtures); no source/schema/data changes.

---

## 1. Integration Architecture Overview

The module integrates across these domains/layers:

```
UI pages (projects/management.php, projects/detail.php, reports/security_*.php, compliance/assignments.php)
    │  canonical RBAC checks (rbac_can + project_in_user_scope) + global CSRF magic
    ▼
API v2 route handlers (api/v2/index.php + api/v2/includes/{projects,project_risks,security_gates,security_monitoring,reconciliations,compliance_assignments,reports}.php)
    │  api_v2_check_permission + rbac_authorize(project resource)
    ▼
Domain services:
  project_security.php / project_intake.php
  project_assessment.php ── submit_risk / submit_risk_scoring / risk_control_effectiveness
  project_risk.php       ── project_risks junction + submit_risk/submit_risk_scoring
  project_findings.php   ── project_findings/remediations/retests
  compliance_assignment.php ── compliance_assignments + finalized FAIL → project_findings
  finding_reconciliation.php ── finding_risk_reconciliations (manual Risk/CE change by reviewer)
  security_gate.php      ── security_gate_policies/criteria/gates/evaluations/conditions + projects.lifecycle_stage
  security_monitoring.php── security_monitoring/snapshots/reassessment requests/triggers
  security_reporting.php ── read-only projection across all canonical tables
    ▼
MySQL mbriskdata (projects, risks/risk_scoring, project_risks, project_* tables, security_* tables)
```

Cross-cutting: unified RBAC (`role_scopes` + `role_permissions`), CSRF/session/API auth (`head.php`/`includes/csrf.php`/`includes/api.php`/`api/v2/includes/api.php`), audit_log with `log_type` + synthetic `risk_id` offsets.

---

## 2. Project ↔ Risk Integration (Actual Implementation)

### 2.1 Implementation paths
| Path | What it writes/reads | Evidence |
|---|---|---|
| `project_risk_create()` → `project_risk_submit_new()` + `project_risk_link()` | Creates canonical `risks` via `submit_risk(..., project_id, 'RISK_BASED','LI_BASED', ...)`, seeds `risk_scoring` via `submit_risk_scoring()` then raw SQL `UPDATE risk_scoring` current/target (`includes/project_risk.php:53-127`); then inserts `project_risks` row (`:155-210`). No transaction across the two operations. | `includes/project_risk.php`; UI `projects/detail.php:53-57`; API `api/v2/includes/project_risks.php:116-130` |
| `project_risk_link()` | Validates project/scope, risk existence/scope via `user_can_access_risk_in_scope()`, relationship type, duplicate via query; `INSERT project_risks`; catches `Throwable`, sets `$id=0`, returns `['id'=>null,'error'=>null]` on failure (`:190-210`). | `includes/project_risk.php:155-210` |
| `project_assessment_generate_risks()` | Creates canonical `risks` via `submit_risk(..., 'CONTROL_BASED', null, 0)` (`:390`), calls `submit_risk_scoring($riskId,'5',...)`, resolves/assigns planned controls, inserts `project_assessment_to_risks` (`:416-425`). **Does not insert `project_risks`**. No transaction/status guard; silent `continue` on failed risk (`:405-407`). | `includes/project_assessment.php:311-437`; API `api/v2/includes/projects.php:561-585` |
| `project_risk_list()` | Reads `project_risks pr INNER JOIN risks r ON r.id = pr.risk_id` (`:333-354`) and batches controls/treatments; dangling relationships are silently omitted. | `includes/project_risk.php:299-390`; used by `projects/detail.php:84` |
| `project_risk_search()` | Search linkable risks within user risk scope, excludes ids already linked in `project_risks` (`:578+`). | `includes/project_risk.php:578-640` |
| Reporting projection | `security_report_risk_project_condition()` uses `(r.project_id = <project> OR r.id IN (SELECT pr.risk_id FROM project_risks pr WHERE pr.project_id = <project>))` (`includes/security_reporting.php:149-160`); risk report filter uses `r.project_id > 0 OR r.id IN (SELECT pr.risk_id...)` (`:716`). | `includes/security_reporting.php` |
| Risk deletion cleanup | Policy lists `project_risks` and `project_assessment_to_risks` under delete, retains findings/reconciliations (`includes/risk_delete_integrity.php:50-51,89-90`). Live orphans show cleanup/constraints not sufficient historically. | `includes/risk_delete_integrity.php`; migration 134 |

### 2.2 Data contract divergence and live proof
- **Live `project_risks`:** 2 rows only (id 28 `risk_id=2739`, id 44 `risk_id=2997`); both referenced risks absent in `risks` (`risk_exists=0`). `risks` count 598; `risks WHERE project_id=937` = 0; `risks WHERE project_id>0` = 0. Therefore all live relationship data is dangling and hidden from Project Detail (INNER JOIN).
- **Two-link model:** legacy `risks.project_id` pointer and explicit `project_risks` junction; reporting treats them with `OR`, Project Detail reads only `project_risks`, assessment generation writes only `risks.project_id` + `project_assessment_to_risks`, gate risk rank query reads `risks.project_id` only (`security_gate_project_risk_rank` in `includes/security_gate.php:478+`). Reconciliation validation also requires `risks.project_id === finding project` (`includes/finding_reconciliation.php:179-208`). Thus a risk linked only via `project_risks` (with `risks.project_id` not set) can be visible to Project Detail but invisible to gate/reconciliation/reporting risk-set logic depending on query path, and generated risks are visible to reporting/gate via `risks.project_id` but absent from Project Detail/project_risks.
- **Error behavior:** link insert exception is swallowed with `error=null` while returning `id=null`; callers show success when `error` is null (`projects/detail.php:53-57`), so a failed link can be reported as created/linked. `project_risk_create` returns `project_risk_id=null` but `error=null` if link returns no error — API may return SUCCESS with null project_risk_id (`api/v2/includes/project_risks.php:120-130`). No transaction means orphan Risk remains on link failure.
- **Design note:** migration 134 explicitly excludes FK on `risk_id` citing legacy convention; this decision is documented, but live orphan data shows the application-level reliance has failed in practice (finding C-01).

**Integration verdict (Project↔Risk): FAIL (Critical).** Must repair live data and converge relationship/FK/transaction/error semantics before integration can be trusted.

---

## 3. Cross-Phase Integration Map

| Phase / Area | Integration target | Evidence | Status / gap |
|---|---|---|---|
| Phase 1 Project foundation | `projects` schema/RBAC/UI/API | Migration 126, `project_security.php`, `projects/management.php`, `api/v2/includes/projects.php` | Implemented; lifecycle bypass C-02, delete cascade H-01 |
| Phase 2 Intake/classification | `project_create/update` intake + `project_reclassify`; UI modal fields; classification API | `project_intake.php`; `projects/management.php:500-540,631-671`; `projects.php:365-530` | Integrated; no direct defect observed; unverified behaviorally |
| Phase 3 Assessment → Risks/Controls | `submit_risk`, `submit_risk_scoring`, `risk_control_effectiveness` planned, `project_assessment_to_risks` | `project_assessment.php:311-437` | Partial: `CONTROL_BASED` mismatch, no transaction/status guard, no `project_risks` insert, silent skips; no UI |
| Phase 4 Findings/remediation | `project_findings`/remediations/retests, audit, API routes, evidence upload | `project_findings.php`; `projects.php:590-900`; migration 129 | Service/API complete; no UI; some non-transactional paths; no executed tests |
| Phase 5 Compliance assignment → finding | `compliance_assignment_finalize()` → `compliance_finding_from_result()` (idempotent `source_type='compliance'`, `source_id=result_id`) | `compliance_assignment.php:573-680`; `compliance/assignments.php`; API routes `:318-326` | UI+API integration present; finalize multi-step not explicitly transactional; live tables 0 rows; unverified |
| Phase 6 Reconciliation | Finding↔Risk decision & apply; risk validation via `risks.project_id`; CE recompute delegated to reviewer manually | `finding_reconciliation.php`, migration 131, API routes `:329-334` | API-only; apply doesn't enforce risk/CE change; depends on legacy pointer; no UI |
| Phase 7 Security Gate → lifecycle | Evaluation criteria across assessment/risks/controls/CE/compliance/findings/reconciliations/exceptions; decisions/override/reopen; milestone active→completed | `security_gate.php`; migration 132; API routes `:371-381`; `reports/security_posture.php:49-55` | API-only; lifecycle bypass C-02; only active→completed; gates=0 live; unverified |
| Phase 8 Monitoring/Reassessment | Monitoring policy/triggers, change fingerprint detection, due reviews, snapshots, reassessment workflow; read-only Risk/CE | `security_monitoring.php`; migration 133; API routes `:384-399` | API-only, **no scheduler/cron wiring**; due-review detection not routed; live tables 0; unverified |
| Phase 9 Reporting | Read-only projections portfolio/projects/posture/risks/CE/compliance/findings/reconciliation/gate/monitoring/exceptions; UI reports + API reports | `security_reporting.php`; `reports/security_portfolio.php`; `reports/security_posture.php`; API reports `:117-127` | Integrated read-only; uses OR relationship condition; UX/feature gaps; no executed tests |

---

## 4. Key Integration Gaps and Breakages

1. **Assessment generation vs Project Detail relationship (C-01/H-03):** generated risks create `risks` rows with `project_id` + mapping in `project_assessment_to_risks`, but no `project_risks` link. Project Detail's `project_risk_list()` only reads `project_risks`; generated risks would not appear there. Reporting uses `OR` so totals can disagree with UI.
2. **Lifecycle vs Security Gate (C-02):** generic project update/create API writes `lifecycle_stage` directly; Security Gate only writes lifecycle through a separate helper on decision/override, and only as active→completed. No condition checks preventing direct stage changes. UI hides the gap by stripping the field from edit POST, but API remains exposed.
3. **Project deletion vs all child security artifacts (H-01/H-02):** FK cascades erase findings/remediations/retests/reconciliations/compliance assignments/assessments/gates/monitoring/snapshots/reassessment data; no archive/retention/transactional safety; profile links/assessment-to-risk mappings lack FKs and can be orphaned; `risks.project_id` pointers are unconstrained (currently none live).
4. **Monitoring vs scheduling (H-04):** `includes/cron.php` job list has no security monitoring job; due-review detection `security_monitoring_detect_due_reviews()` has no HTTP route; change detection only through manual API `POST /projects/{id}/security-monitoring/detect`. No automatic trigger → reassessment pipeline in library usage.
5. **Risk model inconsistency (H-03/M-02):** `CONTROL_BASED` assessment risks vs `RISK_BASED`/`LI_BASED` project risks; reconciliation validates risk via legacy `risks.project_id` (a risk linked only via `project_risks` fails validation) and requires manual risk/CE change without verification; repair helper `project_risk_repair_ce_context()` not wired.
6. **UI ↔ API feature parity (H-04/M-04):** UI covers project management/detail CRUD+risk link actions, posture/portfolio reports, and compliance assignments. Assessments, findings/remediation/retest/evidence, reconciliation, gate, monitoring/reassessment are API-only. Sidebar has Project Management and Portfolio links plus compliance assignments; no menus/pages for other workflows.
7. **Audit/observability integration (L-03):** audit_log uses `risk_id` for synthetic object IDs (`project_id + 2000`, findings +3000, compliance +4000, reconciliation +5000, gates +6000, monitoring id), no `object_id` column; queries must filter `log_type`. Live counts: project 6,299 (e.g., risk_id 2937 = 26 rows for project 937), finding 947, compliance_assignment 1,160, finding_reconciliation 594, security_gate 1,645, security_monitoring 2,276; total 277,615.
8. **Auth/CSRF integration (M-01):** pages initialize csrf-magic via `head.php:30 include_csrf_magic()`; `projects/*` pages call `render_header_and_sidebar()` at top, so `csrf_init()`/`csrf_check()` executes before their POST handlers and `csrf_ob_handler` injects hidden `__csrf_magic` into POST forms; session-authenticated API requests invoke `csrf_init()` via `is_session_authenticated()` (`includes/api.php:200`). X-API-KEY path requires API Extra enabled and `authenticate_key()` definition was not found; `api_rbac_user_id()` reads only session uid, so non-session auth paths need verification. No live auth tests executed.
9. **Reporting/role integration (M-03/M-04):** reporting service applies RBAC/scope; UI gates `project.view`; 27 `project.*` perms with RISK_MANAGER/RISK_TEAM all 27 (broad); management search numeric project ID only due encrypted names; legacy `reports/projects.php` is unrelated old report.

---

## 5. Integration Verification Matrix (Evidence vs Not Executed)

| Integration path | Static code evidence | Read-only DB evidence | Executed runtime test |
|---|---|---|---|
| Project create/update/delete API/UI | `projects/management.php`, `project_security.php`, `api/v2/includes/projects.php` | 1 project draft; 0 child rows; 6 cascade FKs | **None (not executed)** |
| Classification/intake | `project_intake.php`, management modal fields | classification medium/points 7/calculated medium | **None** |
| Assessment → risk generation | `project_assessment.php`, API generate handler | 0 assessments, template 1/10 items, profiles 6 | **None** |
| Project–Risk link/create/unlink | `project_risk.php`, detail UI, API routes, migration 134 | 2 project_risks rows both dangling; risks project_id>0 = 0 | **None** |
| Findings/remediation/retest/evidence | `project_findings.php`, API handlers | tables 0; audit_history 947 | **None** |
| Compliance assignment → finding | `compliance_assignment.php`, `compliance/assignments.php`, API | table 0; audit_history 1,160 | **None** |
| Reconciliation | `finding_reconciliation.php`, API routes | table 0; audit_history 594; unique constraint | **None** |
| Security Gate → lifecycle | `security_gate.php`, API routes, migration 132, posture read | gates/evals/conditions 0; policy 1 + criteria 9 | **None** |
| Monitoring/Reassessment | `security_monitoring.php`, API routes, migration 133, cron list lacks job | monitoring/snapshots/requests/trigger rows 0; policy 1 + triggers 10; audit_history 2,276 | **None** |
| Reporting | `security_reporting.php`, portfolio/posture UI, API reports | 1 project; project_risks 2 dangling; risk counts | **None** |
| RBAC/CSRF/auth | `rbac_unified.php`, `api_rbac.php`, csrf-magic chain, `is_session_authenticated` | role_scopes/permissions counts; user 9 admin GLOBAL, user 101 RISK_MANAGER GLOBAL + RISK_TEAM scopes | **None** |

---

## 6. Recommended Integration Validation (Not Executed; Requires Approval)

1. **Data repair plan** for live dangling `project_risks` rows (investigate 2739/2997 history; reconcile with risk archive/retention; approve repair script in staging first).
2. **Converge Project↔Risk contracts:** pick canonical relationship source or define compatibility rules; ensure assessment generation inserts `project_risks` or explicitly deprecates legacy pointer usage; fix reporting/UI/gate/reconciliation queries consistently; add FK/retention policy.
3. **Enforce lifecycle governance in one state machine:** remove direct `lifecycle_stage` writes from generic update/create API or gate them; require Security Gate decision for active/completed/closed per approved rules; add SoD/rationale/audit tests.
4. **Protect destructive deletion:** draft-only hard delete or archive/soft delete with retention/restore; pre-delete dependency check; explicit cleanup/FK for profile links/assessment-to-risk rows and risk pointers.
5. **Make multi-step services transactional:** project_risk_create/link, assessment generation, project_set_profiles, compliance finalize if confirmed required, project update+reclassify; propagate errors instead of swallowing.
6. **Schedule monitoring:** add authenticated cron/worker invocation for `security_monitoring_detect_due_reviews()` and `security_monitoring_detect_changes()` with locking/idempotency, plus observability; route due-review detection through API if UI isn't built.
7. **Add UI workflows or formally scope API-only operation:** assessments/findings/reconciliation/gate/monitoring/reassessment; if API-only is accepted, deliver documented client/runbook and permission review.
8. **Execute full verification in isolated test environment:** all 12 existing tests plus new failure/CSRF/auth/RBAC/transaction/UI tests; record results and map to this matrix before readiness reconsideration.
