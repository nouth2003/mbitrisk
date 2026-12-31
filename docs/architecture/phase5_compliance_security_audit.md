# MBITRisk — Phase 5A: Compliance Security Audit

Focused read-only security review of the current Compliance integration (as the baseline Phase 5 must not regress). Classification is descriptive.

---

## Findings (prioritized)

| # | Severity | Finding | Evidence | Status |
|---|---|---|---|---|
| S-1 | HIGH | **No reviewer/SoD**: submitter sets status+result; `tester == submitter == reviewer`; any `modify_audits` user can self-approve any status (including Closed). UI-only gating. | `compliance/testing.php:35`; `save_test_result` sets status directly; `display_testing` renders status dropdown | OPEN (Phase 5) |
| S-2 | HIGH | **No project/assessment scope on compliance objects**: compliance is global unless a team link exists; with SEC-3 hardening, unscoped objects are denied to non-GLOBAL, but there is no center/team derivation for tests/audits beyond `items_to_teams` (0 rows). | `compliance_object_in_user_scope` (`includes/compliance.php:135`) | Phase 1 SEC-3 (deferred full isolation) |
| S-3 | MEDIUM | **Result tampering / no immutability**: a reopened audit keeps the old result and can be re-submitted with a new result; no versioning. | `reopen_test_audit`, `save_test_result` | OPEN |
| S-4 | MEDIUM | **Silent evidence overwrite/delete** on submit (SEC-6): files not re-posted are deleted; no file-level audit. | `submit_test_result` → delete loop | OPEN (Phase 1 noted) |
| S-5 | MEDIUM | **No UNIQUE(test_audit_id)** on results (SEC-10): concurrent submits can duplicate result rows. | schema `framework_control_test_results` | OPEN |
| S-6 | MEDIUM | **Evidence orphaned on audit delete** (SEC-9): `delete_test_audit` does not remove `compliance_files`. | `delete_test_audit` | OPEN |
| S-7 | MEDIUM | **Evidence download object authz is by parent only**: `compliance_file_object_authorized` allows tester/submitter/control-owner/scope; does not distinguish reviewer role. | `compliance_file_object_authorized` | PASS for Phase 1 SEC-2; SoD gap |
| S-8 | LOW | **Content-Type reflected from stored value** on download. | `download_compliance_file` | mitigated by upload whitelist |
| S-9 | LOW | **Dangling `compliance/view_test.php`** link (api.php:7241) → 404. | `includes/api.php:7241` | OPEN (deferred) |
| S-10 | INFO | **Direct SQL manipulation paths**: all compliance writes use prepared statements; IDs cast with `(int)`; no SQLi found in traced paths. | code review | PASS |

## Authorization model (verified)

- Unified RBAC only (`compliance_user_has_permission` → `check_permission` → `rbac_can`). No `$_SESSION['admin']` / `permission_to_user` authority.
- Mutation APIs: `api_rbac_require('compliance')` + exact key (`initiate_audits`, `delete_audits`, `reopen_audits`).
- Evidence: SEC-2 (`compliance/download.php` → 404/403). Finding evidence (Phase 4) uses the same path with `ref_type='finding'`.
- Scope: SEC-3 deny-on-unscoped; GLOBAL/system-admin see all.

## IDOR / cross-scope

- Object ids are cast `(int)` and read via prepared statements — no SQLi/type-confusion IDOR found.
- The main exposure is **missing project-scope** for compliance objects (S-2) and the **absence of a reviewer step** (S-1); both are Phase 5 concerns, not regressions.

## Phase 5 must NOT regress

- SEC-2 evidence authorization (incl. `finding` case).
- SEC-3 deny-on-unscoped (do not reintroduce a GLOBAL fallback when adding project binding).
- SEC-5 audit offset (`compliance_audit_log_object_id`).
- SEC-4 unified RBAC gates (no legacy session fallback).