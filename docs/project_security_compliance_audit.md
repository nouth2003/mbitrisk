# PROJECT INFORMATION SECURITY / COMPLIANCE MODULE — END-TO-END BUSINESS FLOW AUDIT

**Project:** `/Users/code_prj/mbrisk/code-mbrisk`
**Question:** Can the current system support the real business requirement — a project-level Information Security assessment lifecycle (assess before start, control/monitor during execution, final assessment at completion)?
**Method:** Read-only code + migration inspection. No code, schema, configuration or data was modified.
**Date:** 2026-10-01

---

## 1. Executive Summary

### Can the current system support the real business requirement? **PARTIALLY**

**No** for the core lifecycle itself; **yes** for most of the individual building blocks that the lifecycle would need.

The codebase **does contain a `projects` entity** and **does link risks to projects** (`risks.project_id`), and it contains a full-risk, full-CE, full-Governance, full-RBAC stack. But the existing "Project" is a **thin risk-grouping label** (name, due date, consultant, business owner, data classification, and a coarse 4-state status `Active / On Hold / Completed / Canceled`). It is **not** a business context that carries a security assessment, a start gate, an approval, a review history, findings, or a final assessment.

The `/compliance` module (test/audit/evidence) is **completely disconnected from the Project** — `includes/compliance.php` contains **zero** references to `project`. The `assessments` module (A&A) is questionnaire-based and is also **not bound to a Project**.

Therefore the real business flow:

```
PROJECT → SECURITY ASSESSMENT → RISKS → CONTROLS → INITIAL REPORT → GATE →
EXECUTION → MONITORING → PERIODIC REVIEW → FINDINGS → FINAL ASSESSMENT → CLOSURE
```

can be **assembled by wiring existing modules**, but it does **not exist today** and **cannot be performed end-to-end without new wiring** (a project-bound security-assessment object and a start/closure gate are genuinely missing).

The preferred architecture — **Project Security Assessment as a thin orchestration layer that reuses Risk, Control, CE, RBAC and Reporting** — is the right one, and the evidence strongly supports it: the risk model already carries `project_id`, `team_id`, `center_id`, approval, CE, current/target scoring, review history, and management reviews. The recommendation is to **extend, not replace**: enrich the `projects` table, add a `project security assessment` wrapper, and bind the existing risk/control/CE/reporting objects to it. Do **not** create `ProjectRisk`, `ProjectControl`, `ProjectCE`, `ComplianceRisk` etc.

---

## 2. Current Architecture

### 2.1 The Project entity (discovery result — it EXISTS, but is minimal)

| # | Question | Answer | Evidence |
|---|---|---|---|
| 1 | Does a Project entity exist? | **Yes** — `projects` table | `projects` INSERT/UPDATE/SELECT at `includes/functions.php:26430,26463,26487` |
| 2 | Which table represents it? | `projects` | columns `value, name(encrypted), status, order, due_date, consultant, business_owner, data_classification` (upgrade.php:12544-12564 adds the last four; `status`/`order` used in functions.php:13290,13313,13443) |
| 3 | Is Project linked to Risk? | **Yes** — `risks.project_id` (indexed, upgrade.php:10788-10790; `submit_risk` inserts it, functions.php:7316/7397; `get_risks_by_project_id` functions.php:10430) | many risks per one project |
| 4 | Is Project linked to Control? | **No direct link.** Only indirectly via `risk → mitigation_to_controls → framework_controls` and `risk → risk_control_effectiveness` | no `project_id` anywhere in control tables |
| 5 | Is Project linked to Compliance? | **No** — 0 matches for "project" in `includes/compliance.php` | compliance tables have no project column |
| 6 | Is Project linked to Asset? | **No direct link.** Only indirectly via `risk → affected assets` | no `project_id` on assets |
| 7 | Is Project linked to Team/Center? | **No.** `projects` has no `center_id`/`team_id`; only `business_owner` (a user) | upgrade.php:12556-12564 |
| 8 | Project lifecycle/status? | **Coarse only:** `status` 1=Active, 2=On Hold, 3=Completed, 4=Canceled (drag-drop update, `update_project_status` functions.php:13443, `get_project_status` functions.php:13229, `update_project_status_api` api.php:13364). No security lifecycle, no gate | reporting.php:4993-5001 (CASE on p.status) |

### 2.2 How a risk gets assigned to a project today
1. On the risk submission form (`create_dropdown("projects", ...)`, `includes/displayrisks.php:3748`).
2. In the **management review** flow: when a reviewer chooses `next_step = 2` ("consider for project"), the submitted `project` value is attached (`includes/api.php:3106-3115` and `:5165-5185`); a new project name typed inline is created via `add_name("projects", ...)` guarded by `add_projects` RBAC.
3. `update_risk_project()` persists `risks.project_id`; `clone_risk_project()` (functions.php:13328) duplicates a risk into a project for planning.

### 2.3 The Compliance module (summary, from the companion audit)
Test/audit/evidence execution layer (`framework_control_tests → _test_audits → _test_results → compliance_files`), with manual optional risk links (`framework_control_test_results_to_risks`). No project linkage, no CE feedback, no org scoping (see `docs/compliance_module_audit.md`).

### 2.4 The Assessments (A&A) module — the nearest "assessment" concept
- `assessments`, `assessment_questions`, `assessment_answers`, `assessment_scoring`, `pending_risks` tables (upgrade.php).
- Flow: `process_assessment()` (includes/assessments.php:91) derives **pending risks** from questionnaire answers (`pending_risks`, :161); `push_pending_risk()` (:222) converts a pending risk into a real `risks` row.
- **Conclusion:** it is a questionnaire / control self-assessment tool. It is **not** bound to `projects` and is **not** a project security risk assessment. Reusable only as a risk-identification input, not as the project-assessment container.

---

## 3. Current Compliance Flow

(Copied from companion audit for completeness — the module's own flow is unchanged and self-contained.)

```
Framework → Control → Test (define) → Audit (initiate = snapshot) → Result (Pass/Fail/Inconclusive)
   → Evidence (compliance_files) → optional manual Risk link → Reporting (Active/Past/Timeline)
```

Key point for this audit: **the Compliance flow has no Project dimension**. A control test cannot be scoped to a project, cannot produce a project finding, and its result has no effect on any project-level status.

---

## 4. Current Project/Risk/Control Relationships

```
                    projects (thin: name/status/order/due_date/consultant/business_owner/data_classification)
                        │
                        │ risks.project_id (indexed) — MANY risks : 1 project
                        ▼
        ┌─────────────────────────── risks ────────────────────────────┐
        │  status / approval_status / approval_level / team_id /       │
        │  center_id / owner / assessment(free text) / reference_id /  │
        │  risk_mode / calculation_method / project_id                 │
        └──────┬───────────────────────┬───────────────────────────────┘
               │ mitigation_to_controls │ risk_control_effectiveness (OCE, status current/planned)
               ▼                        ▼
        framework_controls         CE engine → risk_scoring
        (org controls, DE)         (CLASSIC inherent / current / target)
```

- **Project → Risk:** exists (`risks.project_id`).
- **Risk → Control:** exists (`mitigation_to_controls` for baseline; `risk_control_effectiveness` for per-risk OCE; hybrid resolver `ce_hybrid_scoring.php:21-125`).
- **Project → Control:** does **not** exist directly. To get "controls for a project" you must traverse project → risks → mitigations → controls.
- **Project → CE:** does not exist directly; CE is per-risk. No `project_id` in any CE table.
- **Project → Compliance:** does not exist.

**Implication:** all project-level security information is derivable by joining `risks.project_id`, but the system has no project-level view that does this, and no project-level object to hang a report/assessment/gate on.

---

## 5. Current Governance Integration

- Governance owns frameworks/controls/documents/exceptions (unchanged from companion audit).
- Controls are org-wide (`framework_controls`, no center/team). A project cannot define its own control set except implicitly through the risks linked to it.
- `control_type` (Standalone / Project / Enterprise, upgrade.php:12488-12491) exists as a **classification** on controls ("this is a project-type control") but is not wired to the `projects` table — it is descriptive only.
- Review cycles are **risk** review cycles (center+year, Team-Lead → Center-Director approval, snapshots). They are **not** project review cycles, but they are reusable for "periodic review" of the risks within a project (a project in center X can be reviewed through the center's cycle).

**Governance finding:** the pieces for control oversight exist and are reusable; what is missing is a project-level binding and a project-security gate.

---

## 6. Current CE Integration

(Authoritative model from companion audit: CE = stored OCE in `risk_control_effectiveness`; DE informational; aggregation `1−Π(1−CE_i)`; scores written to `risk_scoring.current_risk/target_risk`.)

Relevant to this audit:
- **Compliance test results do not feed CE** (no reference to `framework_control_test_results` in any `ce_*.php`).
- CE is **risk-scoped**, so a project's CE is only the aggregate of the CE of its linked risks. Nothing computes or displays "project CE".
- A compliance PASS/FAIL and CE for the same control can disagree silently.
- For the project-security model, CE is the correct engine for "control effectiveness" per risk; a project dashboard should **roll up** risk-level CE, not re-implement it.

**CE finding:** reuse `risk_control_effectiveness` + `risk_scoring` as the project's control-effectiveness source; add only a roll-up/report, not a new CE model.

---

## 7. Current RBAC Integration

- Unified RBAC: `role_scopes` (GLOBAL/CENTER/TEAM) → `roles` → `role_permissions` → `permissions` (`rbac_unified.php:280-322`). Risks are scope-filtered (`rbac_scope.php:672-798`, `get_risk_scope_filter` permissions.php:1792).
- **Projects are NOT scope-filtered**: no `center_id`/`team_id` on `projects`, and no `rbac_can_access_scope` call for any project operation.
- Project permissions are `add_projects`, `delete_projects`, `manage_projects` — present both as legacy `user.*` columns (upgrade.php:10929-10941) and as RBAC permission keys (upgrade.php:11369-11381). The API uses `rbac_api_can('add_projects')` (api.php:3106) — unified, but coarse (no scope).
- The Compliance module repeats the RBAC findings of the companion audit (legacy session flags on page handlers, one unguarded `update_test`, no scope).

**RBAC finding:** to fit `Khối → Trung tâm → Phòng`, Project must carry `center_id`/`team_id` and be filtered by `role_scopes` exactly like risks. Today a project (and all its risks) is visible to anyone who can read the risk lists, without project-level scope.

---

## 8. Current Reporting

Existing project-related reporting:
- `reports/projects_and_risks.php` (legacy full-HTML report) → `get_projects_and_risks_table()` — projects with assigned risks.
- `risks_and_assets` report supports a **project filter** and prints `project_status` (`reporting.php:4936-5214`).
- Risk reports (`dynamic_risk_report`, `risks_open_by_team`, etc.) filter by team/center, not by project security status.
- No report shows: project risk trend, project control status/effectiveness roll-up, project findings, project review history, initial-vs-current-vs-final assessment.

**Reporting finding:** the underlying data (risk scores, mgmt reviews, CE, snapshots) exists to build a project security report; the report itself does not exist.

---

## 9. Business Gaps

| # | Gap | Detail |
|---|---|---|
| G1 | No project-bound **Security Assessment** object | No container for "assessment of project X"; `assessments` module is questionnaire-based and unbound |
| G2 | No **pre-project start gate** | Project can be created and "Active" with no security assessment; nothing blocks start |
| G3 | No **project approval workflow** | No "security review → approval → start" state; `projects.status` is a manual 4-way drag-drop |
| G4 | No **project owner/team model** | Only a single `business_owner` user; no project owner role, no project team, no security reviewer |
| G5 | No **finding entity** | A FAIL test or a high risk produces no actionable finding bound to project/control/due date/owner |
| G6 | No **project-level control plan** | Controls exist at risk/org level; a project cannot declare its planned control set |
| G7 | No **final assessment / closure gate** | `status=3 Completed` is manual; no final security sign-off |
| G8 | No **project evidence repository** | `compliance_files` is bound to audit ids and documents; nothing binds evidence to a project |

---

## 10. Architecture Gaps

| # | Gap | Detail |
|---|---|---|
| A1 | Project is a label, not a context | `projects` lacks center/team, lifecycle enum, security state, reviewer, dates |
| A2 | Compliance is disconnected | `includes/compliance.php` has zero `project` references; compliance tests cannot be scoped to a project |
| A3 | CE is risk-only | no project roll-up of OCE/CE/current/target |
| A4 | Two "assessment" words, no object | `assessments` = questionnaires; `risks.assessment` = free-text field; neither is a project security assessment |
| A5 | Review cycles are center/year, not project | periodic project review must be approximated via risk review cycles |
| A6 | No project dashboard | no single screen aggregates project risks/controls/CE/findings |

---

## 11. Data Model Gaps

| # | Gap | Needed (minimal) |
|---|---|---|
| D1 | `projects` needs org scope + lifecycle | add `center_id`, `team_id`, richer `status`/`lifecycle_stage`, `security_assessment_*` fields (or a child table) |
| D2 | No assessment object | either `projects.*` assessment fields or a small `project_assessments` table (see §15 justification) |
| D3 | No project↔finding link | findings (if introduced) need `project_id`; or reuse risks with a `project_id` already present |
| D4 | No project↔compliance-test link | add `project_id` to `framework_control_tests`/`_test_audits` (or bind via control→risk→project) |
| D5 | No project versioning/history | reuse `audit_log` (risk_id can hold project id with a distinct log_type) + `risk_review_snapshots`/`risk_control_snapshot` for risk state; no new history engine |

**Avoid (explicitly prohibited duplicates):** `ProjectRisk` (reuse `risks.project_id`), `ProjectControl` (reuse `framework_controls` + `mitigation_to_controls`), `ProjectCE` (reuse `risk_control_effectiveness`), `ComplianceRisk/Control/CE`.

---

## 12. Workflow Gaps

| # | Gap | Detail |
|---|---|---|
| W1 | **No assessment-before-start gate** | nothing enforces "security assessment complete ⇒ project may start"; a project can go straight to Active |
| W2 | No review→approval chain for the project | risk review cycles provide the mechanism but nothing applies it at project level |
| W3 | FAIL → finding → remediation not closed | status 4 "Remediation Required" exists in `test_status` but has no owner/target date/verification; no project-level remediation list |
| W4 | No periodic project review scheduling | no project review dates, no overdue escalation (cron has no compliance/project hooks) |
| W5 | No final sign-off | closure is a manual status flip |

---

## 13. Security / RBAC Gaps

| # | Gap | Detail |
|---|---|---|
| R1 | Projects unscoped | any user who can read risks can read all projects and all their risks regardless of center/team |
| R2 | Compliance legacy gates persist | `compliance/index.php:21,91,192`, `compliance/testing.php:35`, `save_test_comment` (compliance.php:1245) use stale `$_SESSION` flags |
| R3 | Unguarded `update_test` | `compliance/audit_initiation.php:89-113` updates a test with no permission check |
| R4 | No per-object authorization | evidence download (`compliance/download.php`), project ops — no scope check |

---

## 14. Duplicate / Legacy Functionality

| Item | Status | Evidence |
|---|---|---|
| `projects` as label-only entity | **KEEP but extend** | functions.php:26430; reporting.php:4993 |
| `plan_projects_show_all` setting + "Plan Projects" concept | **LEGACY** (dedicated page gone; setting remains) | upgrade.php:9019; admin/index.php:47-51 |
| `reports/projects_and_risks.php` legacy HTML report | **REFACTOR** onto v2 datatable | reports/projects_and_risks.php |
| `clone_risk_project` | **KEEP** (useful for planning) | functions.php:13328 |
| `assessments` (A&A questionnaire) module | **KEEP** as risk-identification input; do not overload | includes/assessments.php:91-222 |
| Compliance module (test/audit) | **KEEP** but bind to project/CE (see roadmap) | companion audit |
| `control_type` = Project/Enterprise classification | **KEEP** as descriptive metadata; optionally wire to projects | upgrade.php:12488-12491 |
| Risk lifecycle derivation (`risk_lifecycle.php`) | **KEEP** — the correct state engine for risks | risk_lifecycle.php:26-56 |

---

## 15. Target Architecture (validated against the codebase)

```
                    PROJECT  (projects: add center_id, team_id, lifecycle/status, security state)
                       │
                       ▼
         SECURITY ASSESSMENT  (NEW thin wrapper: state, reviewer, dates, gate result;
                               OR assessment fields on projects — see justification)
                       │
          ┌────────────┼────────────┐
          ▼            ▼            ▼
     RISKS (risks.project_id)   CONTROLS (framework_controls via
     └─ risk_scoring            mitigation_to_controls + compliance tests)
        inherent/current/target        │
     └─ risk_control_effectiveness     ▼
        (OCE per risk, CE engine)     CE (reuse; roll up per project)
          │                            │
          └──────────────┬─────────────┘
                         ▼
             RISK STATUS (current vs target, per project roll-up)
                         │
                         ▼
           PERIODIC REVIEW (reuse risk review cycles + mgmt_reviews,
                             optionally project-scoped)
                         │
                         ▼
             SECURITY REPORTING (projects_and_risks → unified v2 report:
                                  risk trend, control status, CE, findings, history)
                         │
                         ▼
             FINAL ASSESSMENT + PROJECT CLOSURE (gate on security state)
```

### Why this is minimal-change
- `risks.project_id` **already exists** and is indexed (upgrade.php:10788). Project risks need **zero** new risk tables.
- Inherent/current/target, approval, CE, reviews, snapshots all already exist at risk level — reuse directly.
- Controls and CE are already reachable from risks (`mitigation_to_controls`, `risk_control_effectiveness`).
- RBAC scoping machinery (`role_scopes`, `get_risk_scope_filter`) already exists — apply the same pattern to `projects.center_id/team_id`.
- Compliance tests can be bound to a project via `project_id` on the test (or by linking through controls of the project's risks) without a new control universe.

### Justification for the ONE genuinely new object
A **Security Assessment** (project-bound) is required because no existing object represents "an approved, dated, reviewed security assessment of a specific project":
- `projects` today = label only; no assessment fields.
- `assessments` = questionnaires, unbound to projects.
- `risks` = individual risks, not an assessment container.
Two options, both minimal:
1. **Lowest cost:** add `center_id`, `team_id`, `lifecycle_stage`, `security_assessment_status`, `security_reviewer`, `assessment_date`, `assessment_approval_date` columns to `projects`, plus a `project_findings` table if findings are wanted as first-class objects.
2. **Cleaner:** one `project_security_assessments` table (project_id, state, reviewer, dates, gate) and reuse risks/controls/CE underneath.

Either way the risk/control/CE models are **not** duplicated.

---

## 16. Recommended Minimal-Change Solution

1. **Enrich `projects`** with `center_id`, `team_id`, `lifecycle_stage` enum, `security_assessment_status`, reviewer + date fields (migration in implementation phase).
2. **Introduce the project-security gate:** a state machine on the project (`Draft → Assessment → Review → Approved → Started → In Progress → Completed → Closed`), enforced at API level so a project cannot reach `Started` before the assessment is `Approved`. Mirror the existing risk review-cycle approval pattern (`review_cycles.php:52-61`, `process_approval_action` :2260) rather than inventing a new engine.
3. **Bind compliance to project:** add `project_id` to `framework_control_tests`/`framework_control_test_audits` so a project's control testing is scoped and reportable. (Or bind at the control→risk→project join if test-per-project granularity is unnecessary.)
4. **Roll up CE at project level:** new read-only report/aggregation over `risk_control_effectiveness` + `risk_scoring` for the project's risks (current vs target CE, count effective/ineffective controls). No new CE model.
5. **Findings:** reuse `risks` (they already carry `project_id`, owner, status, dates, approval) plus optional `project_findings` only if a lighter-weight action item than a full risk is required. Avoid a third issue model if risks suffice.
6. **Periodic review:** reuse `mgmt_reviews` (`next_review_date`, functions.php:9320) and/or risk review cycles; add a project-scoped review view.
7. **RBAC:** give `projects` `center_id`/`team_id` and filter with the same `role_scopes` helpers used for risks; migrate the Compliance page handlers to `rbac_authorize()` and fix the unguarded `update_test` handler.
8. **Reporting:** build the project security report on the existing v2 datatable framework (single aggregation source), reusing `projects_and_risks` data plus CE/current/target and review history.

---

## 17. Implementation Roadmap

- **Phase 1 (no-risk):** document project semantics; retire dead `plan_projects` remnants; fix compliance RBAC legacy checks and the unguarded `update_test`; fix compliance audit-trail offset; remove `view_test.php`/`display copy.php`.
- **Phase 2 (model):** extend `projects` (scope + lifecycle + assessment fields); add project-security state machine + API gate; wire `project_id` into compliance tests.
- **Phase 3 (reuse):** project-level CE/risk roll-up report; project findings (risks or `project_findings`); periodic review view reusing `mgmt_reviews`/review cycles; unify reporting.
- **Phase 4 (RBAC):** scope projects by `role_scopes`; align UI/API/business/scope authorization for all project & compliance operations.
- **Phase 5 (closure):** final assessment workflow and security sign-off before `Completed`/`Closed`; final project security report.

---

## 18. Required Business Gap Table

| Requirement | Current Capability | Gap | Existing Component Reusable? | Recommended Change | Priority |
|---|---|---|---|---|---|
| Project registration | `projects` table (name, business_owner, due_date, data_classification) | No center/team/scope; no project team | Yes — extend `projects` | add center_id/team_id, lifecycle, security fields | HIGH |
| Pre-project security assessment | `assessments` module (questionnaires) + `risks.assessment` (free text) | No project-bound assessment object | Partial — questionnaire engine reusable as input | add `project_security_assessments` or assessment fields on `projects` | **CRITICAL** |
| Initial risk assessment | `risks` + `risk_scoring` (CLASSIC inherent) + CE | Not wrapped in a project assessment | **Yes — reuse fully** | create project risks with `project_id`; assessment wrapper | **CRITICAL** |
| Control identification | `framework_controls` + `mitigation_to_controls` | No project control plan | **Yes — reuse** | bind project's risks' controls; optional planned-control set | HIGH |
| Initial security report | `reports/projects_and_risks.php` (legacy) | No assessment report with risk summary/CE | Partial | build v2 project security report | HIGH |
| Project start gate | none | project can start without assessment | Review-cycle approval pattern reusable | enforce assessment-approved → started state machine | **CRITICAL** |
| Risk monitoring | risk lists, mgmt reviews, review cycles, CE | Not project-scoped dashboard | **Yes — reuse** | project risk roll-up view | HIGH |
| Control monitoring | compliance tests (control-level) + CE (risk-level) | Tests not project-scoped; CE not rolled up | **Yes — reuse** | add `project_id` to tests; CE roll-up report | HIGH |
| Periodic review | `mgmt_reviews` (next_review_date) + risk review cycles | No project review schedule | **Yes — reuse** | project review view over existing reviews | MEDIUM |
| New risk during project | `submit_risk(project_id=...)` works | Nothing breaks original assessment (there is none) | **Yes — reuse** | link new risks to project; keep assessment snapshot | MEDIUM |
| Findings | none (FAIL optional manual risk) | no finding entity | Partial — risks can serve as findings | findings = project risks, or `project_findings` | MEDIUM |
| Evidence | `compliance_files` (audit/doc bound) | not project-bound | Partial | bind evidence to project/assessment context | LOW |
| Risk history | `audit_log`, `risk_scoring` history, `risk_review_snapshots`, `risk_control_snapshot` | risk-level only | **Yes — reuse** | project history = roll-up of risk history | MEDIUM |
| Security reporting | risk reports + legacy projects_and_risks | no project status/trend/final report | Partial | unified project security report (v2) | HIGH |
| Final assessment | none | no final sign-off | Review-cycle pattern reusable | final assessment state + closure gate | HIGH |
| Project closure | `projects.status=3` manual | no security closure gate | Partial | gate `Completed` on final assessment approved | HIGH |

---

## 19. Required Final Business Flow

```
PROJECT CREATED .................. MISSING as a security context (exists as label; needs scope+lifecycle)
      ↓
SECURITY ASSESSMENT .............. MISSING (needs project-bound assessment object)
      ↓
IDENTIFY RISKS ................... EXISTS (risks.project_id, inherent scoring) — reuse
      ↓
IDENTIFY CONTROLS ................ PARTIAL (via risk→mitigation_to_controls) — reuse
      ↓
INITIAL SECURITY RISK REPORT ..... MISSING (data exists; report does not)
      ↓
SECURITY REVIEW / APPROVAL ....... MISSING at project level (pattern exists in risk review cycles)
      ↓
PROJECT START .................... MISSING (no gate; can start without assessment)
      ↓
IMPLEMENTATION ................... OUT OF SCOPE (system monitors; no execution tracking)
      ↓
PERIODIC SECURITY REVIEW ......... PARTIAL (risk mgmt_reviews + review cycles exist; not project-scoped)
      ↓
RISK / CONTROL STATUS UPDATE ..... EXISTS (risk_scoring, CE, compliance test results) — reuse
      ↓
NEW RISKS / FINDINGS ............. PARTIAL (new risk with project_id works; findings missing)
      ↓
REMEDIATION ...................... PARTIAL (status 4 Remediation Required; no owner/dates/verification)
      ↓
RE-ASSESSMENT .................... MISSING (no assessment lifecycle to re-run)
      ↓
FINAL SECURITY ASSESSMENT ........ MISSING
      ↓
PROJECT COMPLETION ............... PARTIAL (manual status=3; no security closure)
      ↓
FINAL SECURITY REPORT ............ MISSING
```

**Steps already implemented (reusable):** Identify risks, identify controls, risk/control status update, risk history, new risk during project.
**Steps missing:** assessment object, initial report, review/approval, start gate, periodic project review, findings, remediation workflow, re-assessment, final assessment, closure gate, final report.

---

## 20. Evidence Standard — key references

- `projects` table: `includes/functions.php:26430` (INSERT), `:26463` (UPDATE), `:26483` (get_project); `includes/upgrade.php:12544-12564` (due_date/consultant/business_owner/data_classification); `reporting.php:4993-5001` (status enum mapping 1-4).
- `risks.project_id`: `includes/upgrade.php:10788-10790` (index); `includes/functions.php:7316,7397` (submit_risk), `:10430` (get_risks_by_project_id), `:10400` (get_project_by_risk_id), `:13328` (clone_risk_project).
- Project assignment via mgmt review: `includes/api.php:3106-3115`, `:5165-5185`.
- Project permissions: `includes/upgrade.php:10929-10941` (user cols), `:11369-11381` (RBAC keys), `includes/api.php:3106` (`rbac_api_can('add_projects')`).
- Risk form project dropdown: `includes/displayrisks.php:3748`.
- Compliance has no project: `includes/compliance.php` (0 matches for `project`).
- Assessments module: `includes/assessments.php:91` (process_assessment), `:161` (pending_risks insert), `:222` (push_pending_risk).
- Risk lifecycle: `includes/risk_lifecycle.php:26-56`.
- Management review / next_review_date: `includes/functions.php:9320` (submit_management_review), api.php:3106 (next_step=2 ⇒ project).
- Review cycle approval pattern (reuse candidate): `includes/review_cycles.php:52-61`, `:2260`.
- CE tables (reuse): `risk_control_effectiveness` (upgrade.php:784), `risk_scoring` (upgrade.php:800-813), `risk_control_snapshot` (upgrade.php:1798).
- Reporting: `reports/projects_and_risks.php`; `includes/reporting.php:4936-5214` (project filter + project_status).
- RBAC scope helpers (reuse): `includes/rbac_scope.php:672-798`; `includes/permissions.php:1792-1838`.

---

## 21. Feature Classification (Compliance module features vs. project security)

| Compliance Feature | Purpose | Relationship to Project | Classification |
|---|---|---|---|
| Define Tests | control test definitions | none | **KEEP** (needs `project_id` binding) |
| Initiate Audits | schedule control audits | none | **KEEP** (optionally project-scoped) |
| Active/Past Audits | track test execution | none | **KEEP** |
| Test Result (Pass/Fail) | compliance status of a control | none; manual risk link only | **REFACTOR** → feed CE/findings |
| Evidence (`compliance_files`) | control audit evidence | not project-bound | **KEEP**; bind to project context |
| Test comments | collaboration | none | **KEEP** |
| Result↔Risk link | manual association | via risk | **MOVE TO RISK** semantics (auto-suggest) |
| Framework/Control edit in `audit_initiation.php` | duplicated governance editing | none | **MOVE TO GOVERNANCE** |
| Audit Timeline / Dynamic Audit Report | control testing reports | none | **KEEP**; extend to project roll-up |

---

## 22. CRITICAL QUESTION — Answer

> Is the current Compliance module the correct place to implement Project Information Security Assessment, or should Project Security Assessment be a separate capability that reuses Governance, Risk, Control, CE, RBAC and Reporting?

**Separate capability that reuses the existing stack.**

Evidence:
1. The Compliance module is a control **test/audit execution** layer; it has no project linkage (0 matches), no CE feedback, no risk lifecycle, no assessment container, and no approval workflow.
2. The **Risk module already carries the project link** (`risks.project_id`, indexed), inherent/current/target scoring, approval, CE, management reviews, and review cycles — i.e. all the state a project security assessment needs to track is **risk state**, not compliance-test state.
3. The **CE engine is authoritative** for control effectiveness and must not be duplicated inside Compliance or a new module.
4. The **RBAC scope machinery** (`role_scopes` GLOBAL/CENTER/TEAM) is designed for risks/VRM; a project capability must plug into it, which implies adding scope to `projects` and reusing the existing filter helpers.
5. The `assessments` (A&A) module already provides questionnaire-based risk identification — reusable as an assessment *input*.

Therefore: **Project Security Assessment should be a thin orchestration capability (project context + assessment state + gate + reports) implemented over the existing Risk / Control / CE / RBAC / Reporting modules**, with the Compliance test/audit module contributing control-test evidence and findings to it. Do **not** build it inside the Compliance module as-is, and do **not** create parallel risk/control/CE models.

---

## 23. Final Response

```
PROJECT SECURITY / COMPLIANCE AUDIT COMPLETE

Business requirement:
A project-level Information Security lifecycle: assess security risks before a new
software/project initiative starts, define controls/mitigations, produce an initial
security risk report, then monitor risks/controls throughout execution with periodic
reviews, findings, and a final security assessment before project completion.

Current capability:
PARTIALLY

Main architectural finding:
A `projects` table and a `risks.project_id` link exist, but the "Project" is only a
thin risk-grouping label (name/status/owner/due-date/classification) with a coarse
4-state status. There is no project-bound security assessment object, no start/closure
gate, and no project-level dashboard; the Compliance module has zero project linkage.

Main business gap:
There is no pre-project security assessment, no gate forcing the assessment to complete
before the project starts, and no final assessment/sign-off before closure — a project
can be created and set to Active with no security review at all.

Main data-model gap:
No entity represents "the security assessment of a project." The nearest candidates
(assessments/A&A questionnaires, risks.assessment free-text) are unbound to projects.
The minimal fix is to enrich `projects` (center_id/team_id/lifecycle/security state)
and add a thin project-assessment wrapper — reusing risks/controls/CE unchanged.

Main workflow gap:
No assessment → review → approval → start state machine for projects; no project-scoped
periodic review; FAIL → finding → remediation → verification is not closed; closure is
a manual status flip.

Main Governance integration finding:
Frameworks/controls/org-controls are reusable and correctly owned by Governance, but a
project has no direct control plan — controls are reachable only via project→risks→
mitigation_to_controls. Compliance control tests are not project-scoped.

Main Risk/CE integration finding:
The risk model already carries project_id, approval, CE, current/target scoring, review
history — all reusable. But CE is per-risk and compliance test results never feed CE, so
a project-level CE roll-up and a compliance→CE/status feed are missing.

Main RBAC finding:
Projects have no center/team and are not filtered by role_scopes GLOBAL/CENTER/TEAM;
Compliance retains legacy session-flag gates and an unguarded update_test handler. A
project capability must plug into the existing scope helpers, not bypass them.

Recommended target architecture:
A thin Project Security Assessment capability over the existing stack: extend `projects`
(scope + lifecycle + security state), add a project-assessment wrapper and an
assessment-approved → started gate, bind compliance tests to projects, roll up
risk_control_effectiveness/risk_scoring per project, reuse risk review cycles/mgmt
reviews for periodic review, and report through the unified v2 datatable. No new
ProjectRisk/ProjectControl/ProjectCE/ComplianceRisk models.

Recommended next implementation phase:
Phase 1 cleanup (compliance RBAC hardening, fix audit-trail offset, remove dead
artifacts) + Phase 2 model (enrich projects, add assessment state machine + start gate,
bind compliance tests to projects), then Phase 3 reuse (project CE/risk roll-up,
findings, periodic review) and Phase 4 RBAC scoping.

Report:
docs/project_security_compliance_audit.md
```