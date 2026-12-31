# MBITRisk — Phase 5A: Compliance Integration Discovery & Architecture Audit

**Date:** 2026-10-01
**Scope:** Read-only discovery/audit of the Compliance architecture as the baseline for Phase 5 (Compliance integration into Project/Security Assessment). No code, schema, migration, or data changes.

---

## A. Executive Summary

```
PHASE 5A DISCOVERY STATUS:
PASS WITH FINDINGS
```

Discovery is complete and the Phase 5 target is well understood, but several **explicit architecture decisions are required before implementation** (assignment layer, project/assessment binding point, SoD, finding trigger). The current Compliance implementation is a **legacy SimpleRisk test/audit island**: it has a definition (test) and an execution instance (audit snapshot) but **no assignment layer, no Project/Assessment binding, no reviewer/SoD, and no Finding integration**. Phase 5 can reuse the hardened Compliance core (RBAC, evidence SEC-2, audit offset) without re-architecting it, but it must introduce an assignment/binding model and a finding trigger.

Status rationale: PASS because the discovery questions were all answered from code/schema evidence and the target architecture is concrete; FINDINGS because (1) assignment semantics are absent, (2) project/assessment binding is absent and its placement needs a domain decision, (3) SoD is not enforced, and (4) no compliance→finding wiring exists.

---

## B. Current Architecture (evidence-based)

- Compliance lives in `compliance/index.php`, `compliance/audit_initiation.php`, `compliance/active_audits.php`, `compliance/past_audits.php`, `compliance/testing.php`, `compliance/download.php`; core logic in `includes/compliance.php`.
- API handlers in `includes/api.php:6599-7487` (v1) and `api/v2/includes/compliance.php` (v2, tests/tags/associations).
- Tables (live schema verified): `framework_control_tests` (definition), `framework_control_test_audits` (execution snapshot), `framework_control_test_results` (result), `framework_control_test_comments`, `framework_control_test_results_to_risks`, `compliance_files` (evidence), `test_status`, `test_results`, `items_to_teams` (team links), `tags`/`tags_taggees`.
- Current live data: 4 tests, 2 audits, 0 results, 4 evidence files (all `ref_type='documents'`), 0 team links.
- Authorization: hardened in Phase 1 — unified RBAC (`compliance_user_has_permission`), SEC-2 evidence object authz, SEC-3 deny-on-unscoped (`includes/compliance.php:135`), SEC-5 audit offset `compliance_audit_log_object_id()`.
- Audit: canonical `audit_log` via `write_log(object_id + 1000, uid, msg, 'test'|'test_audit')`.

## C. Compliance Component Inventory

Full inventory in `docs/architecture/phase5_compliance_component_inventory.md`. Summary:

| Component | Purpose | File/Table | RBAC | Lifecycle role |
|---|---|---|---|---|
| Define Tests | test definition CRUD | `framework_control_tests` | `define_tests`/`edit_tests`/`delete_tests` | DEFINITION |
| Initiate Audits | create execution from definition | `framework_control_test_audits` | `initiate_audits` | DEFINITION→EXECUTION |
| Active/Past Audits | list executions | `framework_control_test_audits` | `compliance` | EXECUTION |
| Test Execution (testing.php) | run audit, submit result+evidence | `framework_control_test_results`, `compliance_files` | `modify_audits` | EXECUTION→RESULT |
| Comments | discussion | `framework_control_test_comments` | `comment_compliance` | EXECUTION |
| Risk link | optional manual risk association | `framework_control_test_results_to_risks` | `riskmanagement` | RESULT→RISK (manual) |
| Evidence | files | `compliance_files` | `compliance` + SEC-2 object authz | EVIDENCE |
| Reopen/Delete | lifecycle mgmt | `framework_control_test_audits` | `reopen_audits`/`delete_audits` | EXECUTION |

## D. Definition / Assignment / Execution / Result Model

The current model **partially** matches the required conceptual model:

- **Definition** = `framework_control_tests` (id PK, `tester`, `test_frequency`, `last_date/next_date`, name/objective/steps/expected_results, `framework_control_id`). Reusable? No — each test is a concrete row bound to one control; not a catalog/template. Mutable; **not versioned**; executions snapshot it at initiation (so historical executions survive definition edits).
- **Assignment** = **MISSING.** No table or column binds a test to a Project or Assessment. `tester` (a user) and `items_to_teams` (team links, currently 0) are the only "assignment-like" attributes, and they are not scoped to a project/assessment.
- **Execution** = `framework_control_test_audits` (id PK, `test_id` → definition, `tester`, snapshot fields, `status` → `test_status.value`). Created by `initiate_test_audit()` as an `INSERT...SELECT` copy of the test. This IS a genuine execution instance.
- **Result** = `framework_control_test_results` (id PK, `test_audit_id`, `test_result` = lookup **name** string 'Pass'/'Inconclusive'/'Fail'/'' , summary, test_date, submitted_by, submission_date, last_updated). 1:1 with audit (no unique constraint on `test_audit_id` — SEC-10).

Gap: no Assignment object; execution→definition linkage exists but neither carries project/assessment context.

## E. Project / Assessment Binding

- `projects` (with `center_id`, `team_id`, `lifecycle_stage`, intake, classification) and `project_security_assessments` (project→many assessments, `template_id`, status) exist from Phase 1–3.
- Compliance has **zero** `project_id`/`assessment_id` columns, JSON, or joins. No session/URL/object-id path carries project/assessment context into compliance handlers. Verified: no `project` reference in `includes/compliance.php`; compliance tables have no such columns.
- Multiple assessments per project supported by the Phase 1 model (1→N); assessments can be reopened (status transitions), but compliance cannot distinguish which assessment an execution belongs to.

## F. Evidence Architecture

- `compliance_files` (BLOB content, `ref_id`/`ref_type`, `unique_name`, `version` unused for audits, `user`, `timestamp`).
- Created via `upload_compliance_files($ref_id, $ref_type, $files)`; download via `compliance/download.php` → `download_compliance_file()` → **SEC-2 object authz** (`compliance_file_object_authorized`).
- Mutability: `submit_test_result` silently deletes files whose `unique_name` is not re-posted (SEC-6). No versioning/hash. Reopen keeps old result/evidence.
- Finding evidence (Phase 4) uses `compliance_files` `ref_type='finding'` with SEC-2 authorization — **Phase 5 must reuse this same store**, not create another.

## G. Reviewer / SoD

- Tester = the `tester` field; submitter = `$_SESSION['uid']` at result save; reviewer = **not present**.
- `testing.php` submit is gated only by `modify_audits`; the submitter sets both status and result, and can set any `test_status` value. **No `tester != reviewer` enforcement anywhere (UI or server-side).**
- Classification: **FAIL** (SoD not enforced).

## H. Finding Integration

- Compliance currently stores failure **only as a test result** value ('Fail'); it does **not** create a Finding, a duplicate finding object, an exception, or a nonconformity. Verified: no `project_findings` reference in `includes/compliance.php`; `framework_control_test_results_to_risks` links to risks, not findings.
- Target: `Compliance Result → optional Finding (canonical project_findings)`. No new compliance-finding domain.

## I. Risk / CE Boundary

- Compliance **never** writes `risk_scoring` or `risk_control_effectiveness`, and never calls `compute_ce_pipeline()`. Verified by grep: no such references in `includes/compliance.php`.
- Compliance CAN (explicit user action): link a result to risks (`save_test_result_to_risk`) and **close** linked risks (`close_risks_by_test_result_id` → `close_risk`), which changes risk **status**, not score/OCE/CE.
- **Finding:** no automatic Risk/OCE/CE mutation. Boundary holds for Phase 5.

## J. Governance Control Integration

- Compliance references controls via `framework_control_tests.framework_control_id` → `framework_controls.id` (live). No duplicate control library. Control identifiers are live (not snapshotted); the audit snapshots test text but not the control's properties.
- Phase 5 must keep referencing `framework_controls`/`framework_control_mappings`; no `project_controls`/`security_controls`.

## K. RBAC

- Permissions: `compliance`, `comment_compliance`, `define_tests`, `edit_tests`, `delete_tests`, `initiate_audits`, `modify_audits`, `reopen_audits`, `delete_audits` (unified catalog).
- Scope: SEC-3 hardened — `compliance_object_in_user_scope()` denies unscoped objects for non-GLOBAL (`includes/compliance.php:135`); GLOBAL/system-admin see all. No legacy `$_SESSION['admin']`/`permission_to_user` authority.
- Missing for Phase 5: assignment-view/execute/review/approve granularity and project-scoped binding (see RBAC strategy).

## L. Audit Trail

- Events logged: test create/update/delete, audit initiate, result submit (AuditLog_TestAuditUpdated/Closed), reopen, comment, delete — via `write_log(compliance_audit_log_object_id(...), uid, msg, 'test'|'test_audit')` (+1000 offset). Evidence file changes and reviewer actions are **not** separately audited.

## M. Data Integrity

- No FKs in the compliance cluster (legacy no-FK convention). Missing FKs: `framework_control_tests.framework_control_id`→controls, audits.test_id→tests, results.test_audit_id→audits, results_to_risks.risk_id→risks, compliance_files.ref_id (polymorphic). No unique on `results.test_audit_id` (SEC-10). `delete_test_audit` orphans `compliance_files` (SEC-9). `items_to_teams` has no FK. Indexes: PK only (except `framework_control_tests` has a redundant `id` index).

## N. Historical Compatibility

- 4 tests / 2 audits / 0 results / 0 team links. Tests/audits have no project/assessment context today, so introducing binding is **additive and safe for history** (no existing row becomes ambiguous). Orphan risk: none today (results/links empty). The `test_status=0` sentinel exists for deleted statuses.

## O. API/UI Inventory

- APIs (v1+v2): `define_tests`, `test` (GET), `initiate_audits`, `active_audits`, `past_audits`, `save_audit_comment`, `reopen_audit`, `audit_initiation/initiate`, `audit_timeline`, `delete_audit`; v2: `tests`, `tests/associations`, `tests/tags`, `audits/tags`.
- UI: sidebar `Define Tests / Initiate Audits / Active Audits / Past Audits`; testing.php detail page; `compliance.js`. Audit initiation tree renders framework/control names as inert spans (Phase 3 de-dup).

## P. Security Findings

See `docs/architecture/phase5_compliance_security_audit.md`. Summary: SoD missing (HIGH), result immutability absent (MEDIUM), silent evidence overwrite (SEC-6, MEDIUM), no unique result constraint (SEC-10, MEDIUM), orphan evidence on delete (SEC-9, LOW-MEDIUM), no per-object project scope for compliance (deferred to Phase 5 binding).

## Q. Performance Findings

- `get_framework_control_test_audits` fetch-all + PHP filter/sort/paginate (no SQL paging); `getDefineTestsResponse` N+1 (per-control test+framework lookups); `get_audit_tests` correlated subquery; no FK indexes on `test_id`/`test_audit_id`. See performance section of the data-model doc.

## R. Proposed Phase 5 Target Architecture

See `docs/architecture/phase5_compliance_target_architecture.md` (Project → Assessment → Compliance Assignment → Execution → Evidence → Result → Finding).

## S. Proposed Data Model

See `docs/architecture/phase5_compliance_data_model_assessment.md` — table-by-table KEEP/EXTEND/NEW/DO NOT CHANGE.

## T–X. Migration / API / RBAC / Test Strategy + Gate

Detailed in the target-architecture doc. Executive gate:

```
PHASE 5 IMPLEMENTATION GATE:
BLOCKED
```

Concrete unresolved decisions before implementation (see target doc §"Required decisions"): (1) assignment layer shape, (2) binding placement (assignment-only vs execution/result too), (3) SoD model + reviewer granularity, (4) finding trigger policy (which results create findings), (5) project-scoped RBAC permissions, (6) historical-compat backfill approach.

---

## Evidence Index

- Schema/counts: live `DESCRIBE`/`SHOW COLUMNS`/`SELECT COUNT(*)` (read-only).
- Files: `includes/compliance.php`, `compliance/*.php`, `includes/api.php:6599-7487`, `api/v2/includes/compliance.php`, `api/{index,v2/index}.php`.
- Functions: `initiate_test_audit` (compliance.php), `submit_test_result`/`save_test_result` (compliance.php:2142/…), `save_test_result_to_risk`, `close_risks_by_test_result_id` (:3359), `compliance_file_object_authorized`, `compliance_object_in_user_scope` (:135), `compliance_audit_log_object_id`.
- Tables: all compliance tables (above).
- Permissions: `includes/upgrade.php:11386-11437`; `database/backup_legacy_125_before.sql`.