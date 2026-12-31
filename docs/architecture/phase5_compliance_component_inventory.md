# MBITRisk — Phase 5A: Compliance Component Inventory

Read-only inventory of every Compliance-related component. Evidence = file/table/endpoint.

---

## 1. Pages / UI

| Page | Purpose | Includes | Guard |
|---|---|---|---|
| `compliance/index.php` | Define Tests (per-control test table) | `render_header_and_sidebar(check_compliance)`, `compliance.php` | `check_compliance`; POSTs via `compliance_user_has_permission` |
| `compliance/audit_initiation.php` | Initiate audits tree + test edit | compliance.php | `check_compliance` |
| `compliance/active_audits.php` | Active audit list + delete | compliance.php | `check_compliance` |
| `compliance/past_audits.php` | Past audit list + reopen | compliance.php | `check_compliance` |
| `compliance/testing.php` | Execute a test audit (result + evidence + risk link) | compliance.php | `check_compliance`; `modify_audits` on submit |
| `compliance/download.php` | Evidence download | compliance.php | `check_compliance` + SEC-2 object authz |
| `compliance/view_test.php` | **DANGLING** (referenced `includes/api.php:7241`; file absent) | — | — |
| `includes/display copy.php` | dead duplicate of display.php | — | — |

JS: `js/simplerisk/pages/compliance.js` (treegrid init + tag selectize).

## 2. Core library — `includes/compliance.php`

| Function | Role | Write |
|---|---|---|
| `display_framework_controls_in_compliance` | Define Tests datatable shell | — |
| `add_framework_control_test` | create definition | `framework_control_tests` + teams + tags |
| `update_framework_control_test` / `delete_framework_control_test` | definition CRUD | same |
| `get_framework_control_test_by_id` / `_by_control_id` | read | — |
| `get_framework_control_test_audit_by_id` | read execution+result | — |
| `initiate_framework_control_tests` / `initiate_test_audit` | definition→execution | `framework_control_test_audits` + blank result + team/tag copy |
| `get_framework_control_test_audits` | list executions | — (fetch-all + PHP filter) |
| `submit_test_result` / `save_test_result` | submit result + evidence | results + audits.status + teams/tags + files |
| `save_test_comment` | comment | `framework_control_test_comments` |
| `download_compliance_file` / `compliance_file_object_authorized` | evidence download (SEC-2) | — |
| `save_test_result_to_risk` / `delete_test_result_to_risk_by_result_id` | result→risk link | `framework_control_test_results_to_risks` |
| `close_risks_by_test_result_id` | explicit close of linked risks | `risks.status` via `close_risk` (not score/CE) |
| `compliance_user_has_permission` / `compliance_object_in_user_scope` / `compliance_audit_log_object_id` | RBAC / SEC-3 / SEC-5 helpers | — |

## 3. API endpoints

v1 (`api/index.php:362-371`) and mirrored in v2 (`api/v2/index.php:287-296`):

| Route | Handler (includes/api.php) | Guard |
|---|---|---|
| POST `/compliance/define_tests` | `getDefineTestsResponse` :6781 | `compliance` |
| GET `/compliance/test` | `getTestResponse` :6956 | `compliance` |
| GET `/compliance/initiate_audits` | `getInitiateTestAuditsResponse` :6990 | `compliance` |
| POST `/compliance/active_audits` | `getActiveTestAuditsResponse` :7264 | `compliance` |
| POST `/compliance/past_audits` | `getPastTestAuditsResponse` :7165 | `compliance` |
| POST `/compliance/save_audit_comment` | `saveTestAuditCommentResponse` :7391 | `compliance` |
| POST `/compliance/reopen_audit` | `reopenTestAuditResponse` :7458 | `compliance`+`reopen_audits` |
| POST `/compliance/audit_initiation/initiate` | `initiateFrameworkControlTestsResponse` :6599 | `compliance`+`initiate_audits` |
| GET `/compliance/audit_timeline` | `auditTimelineResponse` :6632 | `compliance` |
| POST `/compliance/delete_audit` | `deleteTestAuditResponse` :7428 | `compliance`+`delete_audits` |

v2-only: `GET /compliance/tests`, `/tests/associations`, `/tests/tags`, `/audits/tags` (`api/v2/includes/compliance.php`).

## 4. Tables

| Table | Semantic type | Key | Notes |
|---|---|---|---|
| `framework_control_tests` | DEFINITION | id | tester/frequency/dates/name/steps/expected_results/framework_control_id; `desired_frequency` dup |
| `framework_control_test_audits` | EXECUTION | id | snapshot of test at initiation; `status`→test_status; no project/assessment |
| `framework_control_test_results` | RESULT | id | test_result name string; no unique on test_audit_id (SEC-10) |
| `framework_control_test_comments` | EXECUTION | id | |
| `framework_control_test_results_to_risks` | RESULT→RISK | id | manual link |
| `compliance_files` | EVIDENCE | id | ref_id/ref_type polymorphic; version unused for audits |
| `test_status` | CONFIGURATION | value | 1..5 |
| `test_results` | CONFIGURATION | value | Pass/Inconclusive/Fail |
| `items_to_teams` | ASSIGNMENT-ish | (item_id,team_id,type) | 0 links today; no FK |
| `tags`/`tags_taggees` | CONFIGURATION | id | types 'test','test_audit' |

## 5. Migrations

All compliance tables created in `includes/upgrade.php` (monolithic ladder): tests :8700, audits :8770, results :8793, files :8808, comments :8826, test_status :8972, test_results :9978, tags :9996/10008, items_to_teams :10296, results_to_risks :12645. No dedicated file migration exists for compliance.

## 6. Permissions

`compliance`, `comment_compliance`, `define_tests`, `edit_tests`, `delete_tests`, `initiate_audits`, `modify_audits`, `reopen_audits`, `delete_audits` (seeded `includes/upgrade.php:11386-11437`).

## 7. Audit integration

`write_log(compliance_audit_log_object_id(id), uid, msg, 'test'|'test_audit')` → canonical `audit_log`.

## 8. Tests (repository)

Phase 1-4 suites exercise compliance hardening indirectly (SEC-1/2/4/5 via `hardening_phase1to3_test.php`, `findings_remediation_phase4_test.php`). No dedicated compliance-execution test suite exists (documented gap for Phase 5 test strategy).