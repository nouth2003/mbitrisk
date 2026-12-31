# MBITRisk — Phase 5 Compliance Target Architecture (Proposal)

**Status:** Architecture proposal only. No implementation. Read in conjunction with
`phase5a_compliance_discovery.md`, `phase5_compliance_data_model_assessment.md`,
`phase5_compliance_security_audit.md`, `phase5_compliance_component_inventory.md`.

---

## 1. Architecture decisions (explicit answers)

### Project binding
Live in a new **Assignment** object (`compliance_assignments.project_id → projects.value`). Do **not** add `project_id` to `framework_control_tests` (definitions are reusable across projects/assessments).

### Assessment binding
Live on the same **Assignment** (`assessment_id → project_security_assessments.id`, nullable). An assignment binds one Project + optional Assessment + one Test Definition + assignee + reviewer.

### Assignment
`compliance_assignments`:
- id, project_id, assessment_id?, test_id → `framework_control_tests.id`, assignee_id (tester), reviewer_id?, status, due_date?, created_by/at, updated_at.
- Unique (project_id, assessment_id, test_id) — prevents duplicate assignment of the same definition to the same project/assessment (idempotency).

### Execution
Reuse `framework_control_test_audits` as the execution instance; optionally add nullable `assignment_id` so an execution traces to its assignment (and thus project/assessment) without duplicating columns.

### Result
Reuse `framework_control_test_results`; add `UNIQUE(test_audit_id)` (hardening) and, conceptually, a `finding_id` reference is created by a **trigger service** (not stored on the result by compliance).

### Evidence
Reuse `compliance_files` (`ref_type='test_audit'` already; SEC-2 object authz already resolves parent scope). No new evidence store.

### Finding
A Phase 5 trigger service reads a submitted Result (Fail, or configured policy) and **creates a canonical `project_findings`** row (source_type='compliance', source_id=result_id, project_id from assignment, control_id from the test's `framework_control_id`, optional risk_id). No compliance-finding table.

### Control
Reference `framework_controls.id` via `framework_control_tests.framework_control_id` (live). No parallel control universe.

### Risk
Reference only: the Assignment/Result may link to risks via the existing `framework_control_test_results_to_risks` (manual) or the created Finding's `risk_id`. Phase 5 must **not** mutate risk score / OCE / CE.

### CE
Deliberately **outside Phase 5**. No CE calculation, no OCE/CE writes, no `compute_ce_pipeline` calls from compliance code. (Phase 6 owns reconciliation.)

### RBAC (conceptual)
New unified keys in the "Project Security"/Compliance groups: `compliance.assignment.view/create/assign`, `compliance.execution.submit`, `compliance.result.review`, `compliance.finding.trigger` (or reuse `project.finding.*`). All object scope = Assignment's project center/team via `rbac_authorize(resource)`. Grant to RISK_MANAGER (assign/review), AUDITOR (view), TEAM_LEAD (assign within team), CONTROL_OWNER (evidence/result within scope).

### SoD
Enforce `reviewer_id != assignee_id` and `reviewer_id != submitter_id` **server-side** at result finalization; a result may only be finalized by the reviewer (not the tester). Introduce a finalization state (e.g., extend `test_status` with 'Reviewed'/'Approved' or a `reviewed_by` field) — domain decision.

### Audit
Use canonical `audit_log`: events `assignment_created`, `assignment_assigned`, `execution_initiated`, `result_submitted`, `result_reviewed`, `result_finalized`, `finding_created`, `evidence_uploaded`, `evidence_deleted`, `result_reopened`. Object ids via the existing offset scheme (compliance +1000; findings +3000).

## 2. Target data flow

```
PROJECT → SECURITY ASSESSMENT (Phase 1-3)
            ↓
      COMPLIANCE ASSIGNMENT (NEW)
            ├── Test Definition (framework_control_tests — reused, unbound)
            ├── Assignee (tester)
            └── Reviewer (SoD: reviewer != tester)
                    ↓
              TEST EXECUTION (framework_control_test_audits + assignment_id?)
                    ├── EVIDENCE (compliance_files ref_type='test_audit'; SEC-2)
                    ↓
              COMPLIANCE RESULT (framework_control_test_results; unique per audit)
                    │
        ┌───────────┴───────────┐
      PASS/OK                 FAIL (or configured policy)
        │                       │
        │                       ▼
        │                    FINDING (canonical project_findings; source_type='compliance')
        │                       │
        └──────────────→ SECURITY REVIEW (Phase 7 gate consumes data)
```

## 3. Migration strategy (conceptual)

- NEW `compliance_assignments` (additive, idempotent `CREATE TABLE IF NOT EXISTS`); nullable `assignment_id` on `framework_control_test_audits` (no backfill needed — production has 2 audits, 0 results).
- `UNIQUE(test_audit_id)` on results as a separately-approved hardening item.
- Historical compatibility: legacy audits have no assignment → remain valid snapshots; a domain decision defines whether legacy audits map to an "unassigned" bucket.
- Rollback: drop new table/columns; no destructive rewrite of existing compliance rows.
- FK sequencing: create table → create FK → add nullable column → (hardening) unique index.

## 4. API strategy (conceptual)

- `GET/POST /api/v2/projects/{id}/compliance/assignments`
- `GET/PUT /api/v2/projects/{id}/compliance/assignments/{assignment_id}`
- `POST .../assign` (tester/reviewer, SoD check)
- `POST .../execute` (initiate audit from assignment)
- `POST .../result/submit` (tester), `POST .../result/review|finalize` (reviewer, SoD)
- `POST .../finding` (trigger service; or automatic on finalize)
All with authentication + RBAC + project-scope + input validation + audit.

## 5. Test strategy (Phase 5)

Unit (transition/SoD/finding-trigger logic), integration (assignment→execute→evidence→result→finding), RBAC (GLOBAL/CENTER/TEAM/cross-team/cross-center/unscoped), SoD (tester≠reviewer enforced), evidence (SEC-2 incl. finding ref), lifecycle (result immutability after finalize), historical compatibility (legacy audits unaffected), project isolation, assessment isolation (project X/A vs project X/B distinct), finding integration (canonical only), Risk immutability, CE immutability, performance (no N+1 in assignment/result lists).

## 6. Phase 6 boundary (explicit)

Phase 5 MUST NOT: auto-lower risk, auto-lower OCE, auto-increase CE, compute CE, create a second CE engine, or mutate Risk Score as a side effect of PASS/FAIL. Phase 6 owns `Result → Reconciliation Required → Risk/Security Review → optional Risk/OCE change → CE recomputation`.

## 7. Implementation gate

```
PHASE 5 IMPLEMENTATION GATE:
BLOCKED
```

Required decisions before implementation:
1. Assignment layer shape (new `compliance_assignments` vs execution-column approach) — recommended: Assignment object.
2. Whether `framework_control_test_audits` carries `assignment_id` or resolves project/assessment only through the assignment (recommended: nullable `assignment_id`).
3. SoD model: reviewer field + finalization state on result; confirm the finalization state (new `test_status` value vs `reviewed_by`).
4. Finding trigger policy: which results (Fail only? Inconclusive?) create a `project_findings` row, and whether it is automatic-on-finalize or explicit.
5. RBAC permission set for assignment/execute/review/finalize (new keys vs reuse).
6. Historical backfill policy for legacy audits (unassigned bucket vs manual mapping).