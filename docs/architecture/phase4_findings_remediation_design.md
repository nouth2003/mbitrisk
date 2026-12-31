# Phase 4 — Findings & Remediation Design

**Date:** 2026-10-01
**Status:** Implemented (see `docs/phases/PHASE_4_COMPLETION_REPORT.md`).

---

## 1. Domain model

```
project_findings
 ├── project_id (NOT NULL, FK → projects.value ON DELETE CASCADE)
 ├── assessment_id ?  (project_security_assessments)
 ├── assessment_item_id ?  (project_assessment_template_items)
 ├── risk_id ?  (risks — reference only, never mutated)
 ├── control_id ?  (framework_controls — reference only)
 ├── exception_id ?  (document_exceptions — canonical exception model)
 ├── source_type  ENUM(assessment|security_test|compliance|security_review|manual_review)
 ├── source_id ?  (auditable source object id)
 ├── title / description
 ├── severity  ENUM(informational|low|medium|high|critical)
 ├── status    ENUM(open|assigned|in_remediation|ready_for_retest|retest_failed|retest_passed|pending_review|closed|reopened)
 ├── owner_id ?  (finding owner — Security Team typically)
 ├── due_date ?
 ├── created_by / created_at / updated_at / closed_at / closed_by

project_finding_remediations
 ├── finding_id (FK → project_findings ON DELETE CASCADE)
 ├── description / owner_id ? / due_date ?
 ├── status ENUM(open|in_progress|completed) + completed_at/by + evidence_ref
 ├── UNIQUE(finding_id, description)  ← duplicate prevention

project_finding_retests
 ├── finding_id (FK → project_findings ON DELETE CASCADE)
 ├── result ENUM(pass|fail) / comment / reviewer_id / retested_at
```

Evidence: `compliance_files` (`ref_type='finding'`, `ref_id = finding_id`) — reuses the canonical file store and the SEC-2 object-authorization path.

## 2. Relationships / reuse (no parallel models)

- Risk: findings reference `risks.id`; **never** mutate risk score / likelihood / impact / OCE / CE.
- Control: findings reference `framework_controls.id`; Governance remains authoritative.
- Exception: findings reference `document_exceptions.id`; no new exception engine.
- Evidence: `compliance_files` + `compliance_file_object_authorized('finding')`.
- Audit: `write_log(finding_id + 3000, uid, msg, 'finding')` → canonical `audit_log`.
- RBAC: unified `permissions` + `role_permissions` + `role_scopes`; object scope = parent project center/team via `rbac_authorize(resource)`.

## 3. Lifecycle (server-side validated)

```
open → assigned → in_remediation → ready_for_retest → (retest) retest_passed → pending_review → closed
    ↘                       ↘ (retest fail) retest_failed → in_remediation
closed → reopened → in_remediation|assigned
```
- `finding_retest` requires `ready_for_retest` + all remediations completed.
- `finding_review/close` requires `pending_review` + all remediations completed.
- Invalid transitions rejected with an explicit error.

## 4. RBAC

New keys (category RISK, group "Project Security"): `project.finding.view/create/update/assign/retest/close`. Grants: RISK_MANAGER (all), AUDITOR (view). Object scope via the parent project's `center_id`/`team_id` (GLOBAL/CENTER/TEAM); unscoped projects visible only to GLOBAL/system-admin.

## 5. Scope

Finding inherits the parent project's scope. Cross-team / cross-center denied via `rbac_authorize` resource scope. Evidence authorization (SEC-2 path) resolves the finding → project → scope + owner/creator grants.

## 6. Audit trail

Every create/update/assign/severity change/owner change/due-date change/status transition/remediation create+update/retest/review/close/reopen writes a canonical `audit_log` entry (actor, timestamp, object, action, old/new where applicable).

## 7. Evidence

Upload: `upload_compliance_files($finding_id, 'finding', ...)` via `POST /projects/{id}/findings/{fid}/evidence`. Download: `compliance/download.php` → `compliance_file_object_authorized('finding')`. IDOR tested.

## 8. Security Gate consumption (Phase 7)

Phase 4 exposes structured data: `finding_list(project_id, {status,severity,owner_id})` with SQL filtering — open/critical/high counts, overdue remediation (`due_date < today AND status != completed`), failed retests (`retest_failed`), pending reviews — for the future gate without N+1.

## 9. Duplicate prevention / idempotency

- `finding_create`: an identical non-closed finding (project + source_type + source_id + title) returns the existing id (`duplicate=true`).
- Remediation: `UNIQUE(finding_id, description)` constraint (DB-enforced) + friendly duplicate error.

## 10. Explicit non-goals (deferred)

Phase 5 compliance binding; Phase 6 CE reconciliation; Phase 7 gate; Phase 8 post-production; Phase 9 reporting redesign; new CE/Risk/Control/RBAC/Exception engines.