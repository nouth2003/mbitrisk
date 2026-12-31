# MBITRisk — Phase 7A: Security Gate Discovery Report

**Date:** 2026-10-01
**Status:** Discovery complete. Implementation follows.

---

## 1. Project lifecycle

- `projects.lifecycle_stage` ENUM('draft','active','completed','closed') DEFAULT 'draft' — canonical security lifecycle (Phase 1, migration 126).
- `projects.status` INT (1=Active, 2=On Hold, 3=Completed, 4=Cancelled) — legacy SimpleRisk status, NOT a lifecycle (mapping at `includes/reporting.php:4993`).
- No lifecycle transition map exists; `lifecycle_stage` is validated at write time only (`project_create`/`project_update`, `includes/project_security.php`).
- `planned_go_live` DATE (Phase 2, migration 127) — the go-live date field; there is no distinct `go_live` lifecycle stage.
- **Gap (documented, not redesigned):** the lifecycle is minimal (`draft → active → completed → closed`) with no enforced milestone. Per Phase 7 §5 the existing lifecycle is preserved; the Security Gate enforces the controlled release milestone as the **`active → completed`** transition (the closest existing stage to "release / go-live" given `planned_go_live`).

## 2. Existing lifecycle transitions / approval mechanisms

| Mechanism | Entity | Column | Transitions map | Location |
|---|---|---|---|---|
| Security assessment | `project_security_assessments.status` | not_started/in_assessment/in_review/approved/rejected/closed | `$GLOBALS['PROJECT_ASSESSMENT_TRANSITIONS']` | `includes/project_security.php:35` |
| Finding | `project_findings.status` | open/assigned/in_remediation/ready_for_retest/retest_failed/retest_passed/pending_review/closed/reopened | `$GLOBALS['PROJECT_FINDING_TRANSITIONS']` | `includes/project_findings.php:32` |
| Reconciliation | `finding_risk_reconciliations.state` | reconciliation_required/in_review/accepted_no_change/risk_change_required/applied | `$GLOBALS['RECONCILIATION_TRANSITIONS']` | `includes/finding_reconciliation.php:27` |
| Compliance assignment | `compliance_assignments.status` | assigned/in_progress/submitted/under_review/finalized | `$GLOBALS['COMPLIANCE_ASSIGNMENT_TRANSITIONS']` | `includes/compliance_assignment.php:30` |
| Exception approval | `document_exceptions.approved/approver/approval_date/next_review_date` | Open/Closed (`document_exceptions_status`) | `approve_exception` | `includes/governance.php:3389` |
| Risk approval | `risk_approval_status` | DRAFT/PENDING_APPROVAL/APPROVED/REJECTED | — | `includes/risk_approval_status.php:15` |

No project-level gate/approval existed before Phase 7.

## 3. Exception model (canonical)

`document_exceptions`: `value` (PK), `name`, `policy_document_id`, `framework_id`, `control_framework_id`, `owner`, `additional_stakeholders`, `creation_date`, `review_frequency`, `next_review_date`, `approval_date`, `approver`, `approved` TINYINT, `description`, `justification`, `file_id`, `associated_risks`, `status` (1=Open, 2=Closed). Findings reference `project_findings.exception_id`.

## 4. Security assessment state (Phase 3)

`project_security_assessments` (project_id FK→projects, status ENUM, assessor_id, reviewer_id, template_id, timestamps). Profiles: `project_security_profiles` (WEB-INTERNET/MOBILE/API/DATA-SENSITIVE/AI/THIRD-PARTY) via `project_security_profile_links`. Risks generated per template item (`project_assessment_generate_risks`).

## 5. Classification (Phase 2)

`projects.security_classification` ENUM low/medium/high/critical, computed deterministically by `classify_project_security_risk` (`includes/project_intake.php:282`) with tiers `security_classification_tiers` (low 0-4, medium 5-9, high 10-16, critical 17+).

## 6. Risk / CE read state (Phase 3/6 canonical)

- `risks` (project_id, status, submission_date) + `risk_scoring` (CLASSIC_likelihood, CLASSIC_impact, calculated_risk, current_risk, target_risk).
- Risk level: canonical `get_risk_level_name()` → `risk_levels` thresholds (Low=1, Medium=6, High=12, Very High=20) — NOT hardcoded.
- CE: `risk_control_effectiveness` (risk_id, control_id, status current/planned, ce_operating_percent, ce_target_percent, ce_level_l/i). Computed ONLY by `compute_ce_pipeline()`.
- Assessment→risk linkage: `project_assessment_to_risks`.

## 7. Findings (Phase 4) / Reconciliation (Phase 6)

- Findings: `project_findings` (severity informational/low/medium/high/critical; status lifecycle). Closed = resolved (via remediation/retest/review).
- Reconciliation: `finding_risk_reconciliations`; terminal states `accepted_no_change`, `applied`; non-terminal `reconciliation_required`, `in_review`, `risk_change_required`.

## 8. Compliance (Phase 5)

`compliance_assignments` (project_id, assessment_id, test_id, assignee_id, reviewer_id, status). Results: `framework_control_test_results` (UNIQUE per audit). Only `finalized` = complete. FINALIZED FAIL → canonical Finding (`source_type='compliance'`).

## 9. Project ownership / scope

Owners: `business_owner`, `consultant`, `project_owner`, `technical_owner` (user ids). Scope: `center_id` + `team_id`; unified RBAC `role_scopes` GLOBAL/CENTER/TEAM. Helpers: `project_scope_sql_filter`, `project_in_user_scope`, `project_resolve_scope`.

## 10. RBAC (unified)

`rbac_authorize($uid, $permission, $resource, true)` + `api_v2_check_permission`. Permissions `project.*` (view/create/update/delete/assessment.*/finding.*/reconciliation.*) in the **Project Security** group. Grants: RISK_MANAGER all, AUDITOR view. No `permission_to_user`/`$_SESSION['admin']`/`check_permission()` authority.

## 11. Audit conventions

Canonical `audit_log`, `write_log(object_id + offset, uid, message, log_type)`. Offsets: projects +2000, findings +3000, compliance assignments +4000, reconciliations +5000 → **Security Gate uses +6000** (no conflict).

## 12. API conventions

Leaf router in `api/v2/index.php`; project-scoped handlers in `api/v2/includes/*.php`; pattern: `api_v2_check_permission(perm)` → load object → `rbac_authorize(api_rbac_user_id(), perm, resource, true)` → service call → `api_v2_json_result`.

## 13. Existing configuration for gate criteria

- `security_classification_tiers`, `risk_levels`, `project_security_profiles`, `document_exceptions_status` — canonical lookups.
- No existing project-gate policy table. Phase 7 introduces minimal `security_gate_policies` + `security_gate_criteria` configuration (per roadmap `docs/audit/implementation_roadmap.md:151`).

## 14. Design decision summary

- Gate model: `security_gate_policies` (config) + `security_gate_criteria` (per-criterion config) + `security_gates` (one per project; decision state machine + fingerprint) + `security_gate_evaluations` (explainable history; latest authoritative) + `security_gate_conditions` (conditional-pass conditions).
- State machine (stored): `not_ready → ready_for_review → in_review → passed | passed_with_conditions | blocked`; terminal → `not_ready` via authorized reopen. Stale derived from fingerprint mismatch on terminal states.
- Criteria (configurable, classification-aware; default policy seeds documented rules — see `phase7_security_gate.md` §5).
- SoD: approver ≠ gate requester (created_by) and ≠ project owner.
- Lifecycle integration: approve/override performs the controlled `active → completed` transition in the same transaction as the decision + audit.
- Permissions: `project.security_gate.view/evaluate/review/approve/override` (Project Security group; RISK_MANAGER all, AUDITOR view+evaluate).
- Audit offset +6000, log_type `security_gate`.
- No Phase 8 (post-production/monitoring) scope.