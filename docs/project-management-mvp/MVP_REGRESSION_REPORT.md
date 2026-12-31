# Project Management MVP — Regression Report

**Scope:** Verify existing modules, core data integrity, and protected paths remain unchanged after implementing `projects/mvp/`.

---

## 1. Existing Module Test Results

| Suite | Command | Outcome | Notes |
|---|---|---|---|
| Project Management Page | `docker exec mbrisk-web php /var/www/simplerisk/tests/project_management_page_test.php` | **PASS** | Exit `0` (`PROJECT MANAGEMENT PAGE TEST SUITE: PASS`) |
| Project Management UI Integration | `docker exec mbrisk-web php /var/www/simplerisk/tests/project_management_ui_integration_test.php` | **PASS** | Exit `0` (`PROJECT MANAGEMENT UI INTEGRATION TEST SUITE: PASS`) |
| Project–Risk Integration | `docker exec mbrisk-web php /var/www/simplerisk/tests/project_risk_integration_test.php` | **PARTIAL (Pre-existing)** | `P6-01`..`P6-10` passed; failed only at pre-existing `integrity: no orphan project_risks` due to pre-existing dangling `project_risks` rows (risk IDs `2739`, `2997`) in `mbriskdata`. |
| CE Aggregation | `docker exec mbrisk-web php /var/www/simplerisk/tests/ce_aggregation_test.php` | **PASS** | Exit `0` (`All CE aggregation tests passed.`) |
| Control Library Recommendations | `docker exec mbrisk-web php /var/www/simplerisk/tests/ce_control_library_recommendation_test.php` | **PASS** | Exit `0` (`All recommendation scoring tests passed.`) |
| CE Pipeline Hardening | `docker exec mbrisk-web php /var/www/simplerisk/tests/ce_pipeline_hardening_test.php` | **PASS** | Exit `0` (`All Phase 4 hardening tests passed.`) |
| Compliance Assignment (Phase 5) | `docker exec mbrisk-web php /var/www/simplerisk/tests/compliance_assignment_phase5_test.php` | **PASS** | Exit `0` (`PHASE 5 (COMPLIANCE ASSIGNMENT) TEST SUITE: PASS`) |
| VRM Assignment Authorization | `docker exec mbrisk-web php /var/www/simplerisk/tests/vrm_assignment_authorization_test.php` | **PASS** | Exit `0` (`RESULT: 133 passed, 0 failed`) |
| Risk ID Invariants | `docker exec mbrisk-web php /var/www/simplerisk/tests/risk_id_invariant_test.php` | **PASS** | Exit `0` (`risk_id_invariant_test: OK`) |
| Risk ID Release Gate | `docker exec mbrisk-web php /var/www/simplerisk/scripts/risk_id_release_gate.php` | **WARN (Pre-existing)** | `risk_id_offset_check`, `risk_id_invariant_guard`, `risk_id_helper_test` all `OK`; failed at pre-existing legacy `audit_log.risk_id` rows (`check_audit_log_risk_ids`). |
| CE Compliance Intelligence | `docker exec mbrisk-web php /var/www/simplerisk/tests/ce_compliance_intelligence_test.php` | **FAIL (Pre-existing)** | `FAIL P: SoA non-empty` (pre-existing dataset state; MVP does not touch Compliance/SoA). |

---

## 2. Existing HTTP Entry Points & Protected Files

- `GET http://localhost/projects/management.php` (unauth) → `HTTP=302 REDIRECT=http://localhost/index.php`
- `GET http://localhost/projects/detail.php?id=937` (unauth) → `HTTP=302 REDIRECT=http://localhost/index.php`
- File modification check:
  - `projects/management.php` (timestamp `Dec 2 21:57`, untouched)
  - `projects/detail.php` (timestamp `Dec 2 19:27`, untouched)
  - `header.php`, `sidebar.php`, `footer.php`, `includes/*`: untouched.

---

## 3. Core Database Integrity Check (`mbriskdata`)

Verified after all MVP implementation and testing:

| Metric | Before MVP | After MVP |
|---|---|---|
| `mbriskdata.projects` | `1` | `1` |
| `mbriskdata.project_risks` | `2` (dangling `2739`, `2997`) | `2` (unchanged) |
| `mbriskdata.risks` | `598` | `598` |
| `mbriskdata.ce_control_library` (`active`) | `37` | `37` |
| `mbriskdata.team` | `57` | `57` |
| `mbriskdata.centers` | `16` | `16` |
| `mbriskdata.mvp_project_risk_controls` | `0` | `0` |
