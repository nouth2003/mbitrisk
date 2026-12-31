# PHASE 1 — TEAM PREFIX ACCEPTANCE TEST REPORT

**Project:** MBIT Risk Management System — Control Management  
**Project Owner:** `bacpn5 — CTO`  
**Test Suite:** `code-mbrisk/tests/phase1_team_prefix_test.php`  
**Target Database:** Isolated `mbrisk_test123` (`DB_DATABASE=mbrisk_test123`, `test_db_guard()` enforced)  
**Execution Date:** 2026-12-25  
**Result:** **24 / 24 PASSED, 0 FAILED**

---

## 1. PHP Syntax Verification (`php -l` inside `mbrisk-web`)

All 7 modified/created PHP files passed with **0 syntax errors**:
- `includes/team_audit.php` — PASS
- `includes/team_integrity.php` — PASS
- `api/save_team.php` — PASS
- `api/validate_team_prefix.php` — PASS
- `admin/centers.php` — PASS
- `admin/add_remove_values.php` — PASS
- `tests/phase1_team_prefix_test.php` — PASS

---

## 2. Acceptance Test Matrix (All 12 Required Criteria)

| Req # | Test ID | Acceptance Criterion | Result | Evidence / Output |
|---:|---|---|---|---|
| 1 | `T01a`, `T01b` | Create Team with valid Prefix | **PASS** | Lowercase `tpcloud` auto-normalized to `TPCLOUD`, persisted in `team.prefix` and `team_prefix_registry`. |
| 2 | `T02a`, `T02b` | Create Team with duplicate / previously issued Prefix | **PASS** | Active duplicate rejected (`Team Prefix already exists.`); deleted Team's prefix `TPREUSE` rejected (`Team Prefix has already been issued and cannot be reused.`). |
| 3 | `T03a`–`T03d` | Create Team with invalid format / missing Prefix | **PASS** | Rejected empty string, hyphen (`TP-CLOUD`), Vietnamese diacritic (`PHÒNG1`), and whitespace (`TP 01`). |
| 4 | `T04a`, `T04b` | Create Team with Prefix exceeding length limit | **PASS** | 11-char prefix (`TP123456789`) rejected; 10-char prefix (`TP12345678`) accepted. |
| 5 | `T05` | Edit Team Name while preserving Prefix | **PASS** | Team renamed cleanly; `team.prefix` remained `TPCLOUD`. |
| 6 | `T06` | Move Team to another Center while preserving Prefix | **PASS** | Team moved from Center A (`P1CA`) to Center B (`P1CB`); `team.prefix` remained `TPCLOUD`. |
| 7 | `T07a`–`T07d` | Attempt to change/clear assigned Prefix + legacy transition | **PASS** | Changing (`TPCLOUD` → `TPNEW`) and clearing (`TPCLOUD` → `""`) both rejected with 0 spurious audit rows. Legacy `NULL`-prefix Team allowed transition rename → one-time assignment (`TPLEGACY`) → locked immutable. |
| 8 | `T08a`, `T08b` | Verify both Team CRUD flows (`centers.php` & `add_remove_values.php`) | **PASS** | `admin/centers.php` includes `#teamPrefix` + `validate_team_prefix.php`; `admin/add_remove_values.php` excludes `'team'` from `$tableConfig` and fails closed on legacy closures. |
| 9 | `T09` | Verify RBAC enforcement | **PASS** | `api/save_team.php` enforces `api_require_admin_actor(true)` (System Admin + CSRF); `api/validate_team_prefix.php` enforces `api_require_admin_actor(false)` (System Admin). |
| 10 | `T10a`, `T10b` | Verify Audit Log (`team_audit_log`) | **PASS** | `CREATE`, `MOVE`, and first-time legacy `UPDATE` snapshots accurately capture `before_json`/`after_json` `team.prefix`. |
| 11 | `T11` | Verify User-to-Team & Role Scopes unaffected | **PASS** | `user_to_team` (`utt=1`) and `role_scopes` (`rs=1`, `scope_type='TEAM'`) remained intact after rename & move. |
| 12 | `T12a`, `T12b` | Verify Risk Management isolation | **PASS** | `generate_risk_code()` generated `P1CB-1` (Center Prefix ONLY, ignoring `TPCLOUD`); zero references to `team.prefix` in `includes/functions.php` and `includes/import/ImportService.php`. |

---

## 3. Post-Test Local Database Integrity Check (`mbriskdata`)

Verified after test completion that `mbriskdata` was completely untouched by the test run:
- `centers`: **16** rows (unchanged)
- `team`: **57** rows, **57** with `prefix IS NULL` (zero unconfirmed prefixes assigned)
- `team_prefix_registry`: **0** rows
- `risks`: **598** rows, **0** missing `risk_code`
