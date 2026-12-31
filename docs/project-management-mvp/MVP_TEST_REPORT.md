# Project Management MVP — Test Report

**Environment:** Local Docker (`mbrisk-web` PHP 8.3.30, `mbrisk-db` MariaDB 10.11.16)  
**Test Database:** `mbrisk_test123` (isolated via `test_db_guard()`; zero synthetic writes to `mbriskdata`)

---

## 1. PHP Syntax Verification

Command:
```bash
docker exec mbrisk-web sh -c 'find /var/www/simplerisk/projects/mvp /var/www/simplerisk/tests/mvp_project_controls_test.php -name "*.php" -print0 | xargs -0 -n1 php -l'
```
Result: Exit code `0` — all 17 PHP files (`index.php`, `detail.php`, `risks.php`, `controls.php`, `measures.php`, `api/controls.php`, `api/measures.php`, `api/teams.php`, `includes/bootstrap.php`, `includes/authorization.php`, `includes/helpers.php`, 5 services, and `tests/mvp_project_controls_test.php`) reported `No syntax errors detected`.

---

## 2. Isolated MVP Integration Test Suite (`mbrisk_test123`)

Command:
```bash
docker exec -e DB_DATABASE=mbrisk_test123 mbrisk-web php /var/www/simplerisk/tests/mvp_project_controls_test.php
```
Result: Exit code `0` — **`SUMMARY: 47 passed, 0 failed`**.

### Coverage Verified
- **DB Schema:** All 5 `mvp_*` tables present in `mbrisk_test123`.
- **Project Isolation:** Authorized Project 9001 accessible to scoped user 301; out-of-scope Project 9002 denied for user 301; GLOBAL admin (uid 9) accesses Project 9002.
- **Project–Risk Integrity:** Only valid Risk 5001 displayed (`risk_code = MVP-RSK-001`); dangling `project_risks` row (risk 999999) hidden and rejected by `ProjectRiskService::get` and `ProjectControlService::assignLibrary`; dangling row in `project_risks` preserved untouched. Unlinked Risk 5002 rejected on Project 9001.
- **Control Sources:** `librarySearch()` exposes only active verified controls (`ISO27001-A.5.1`), excluding inactive (`ISO27001-A.99.9`); unknown/inactive library controls rejected; verified library control assigned with `control_source = LIBRARY` and `snapshot_json`; duplicate assignment prevented; library control metadata read-only on `updateLocal()`; project-local control created & updated without modifying shared `ce_control_library`.
- **Team Assignment & Inheritance (Option C):**
  - Invalid team ID rejected.
  - Primary team assigned; Primary/Supporting overlap prevented; multiple supporting teams (including cross-center Team 203 in Center 102) accepted for authorized user; duplicate supporting team rejected.
  - Multiple measures created under one control; default `primary_team_mode = INHERITED` inherits parent primary team (201).
  - Overriding Measure 2 sets `OVERRIDDEN` (204) without changing parent control primary team (201).
  - Measure supporting team (204 on Measure 1) remains independent and does not sync to parent control.
  - Changing parent control primary team (201 → 202) cascades in a single transaction to `INHERITED` Measure 1 (→ 202), preserves `OVERRIDDEN` Measure 2 (204), preserves control supporting team (203), and removes any overlap on team 202.
  - `restoreInheritance()` resets Measure 2 to `INHERITED` (202) and clears prior supporting overlap cleanly.
- **Security & Audit:**
  - `project.view` vs `project.update` enforced (viewer 302 cannot update).
  - Cross-project IDOR on controls and measures rejected.
  - SQL injection payload in `librarySearch()` neutralized (0 rows).
  - All 10 expected audit actions recorded in `mvp_project_control_audit`; shared `audit_log` left with `0` rows.

---

## 3. HTTP Unauthenticated & API Security Checks

Command:
```bash
docker exec mbrisk-web sh -c '
curl -s -o /dev/null -w "HTTP=%{http_code} REDIRECT=%{redirect_url}\n" http://localhost/projects/mvp/index.php
curl -s -w "\nHTTP=%{http_code}\n" "http://localhost/projects/mvp/api/controls.php?action=library_search"
curl -s -X POST -w "\nHTTP=%{http_code}\n" http://localhost/projects/mvp/api/controls.php
curl -s -w "\nHTTP=%{http_code}\n" http://localhost/projects/mvp/api/measures.php
curl -s -w "\nHTTP=%{http_code}\n" http://localhost/projects/mvp/api/teams.php
'
```
Observed outputs:
- `GET /projects/mvp/index.php` (unauthenticated) → `HTTP=302 REDIRECT=http://localhost/index.php`
- `GET /projects/mvp/api/controls.php?action=library_search` (unauthenticated) → `{"ok":false,"error":"Authentication required"}`, `HTTP=401`
- `POST /projects/mvp/api/controls.php` (unauthenticated) → `{"ok":false,"error":"Authentication required"}`, `HTTP=401`
- `GET /projects/mvp/api/measures.php` (unauthenticated) → `{"ok":false,"error":"Authentication required"}`, `HTTP=401`
- `GET /projects/mvp/api/teams.php` (unauthenticated) → `{"ok":false,"error":"Authentication required"}`, `HTTP=401`

---

## 4. Authenticated UI Rendering & API Verification (`mbrisk_test123`)

- Rendered `projects/mvp/index.php` with authenticated session (`uid=9`) against `mbrisk_test123`:
  - `index_len=52681`, `has_css=1` (`../../css/style.min.css`), `has_mvp_css=1`, `has_mvp_js=1`, `has_old_depth1_css=0` (depth-1 paths rewritten cleanly), `has_title=1`, `has_primary_summary=1`, `has_proj_9001=1`.
- Rendered `detail.php?id=9001`, `risks.php?project_id=9001&risk_id=5001`, `controls.php`, and `measures.php`:
  - `detail_has_risk_code=1`, `risks_has_lib=1`, `risks_has_local=1`, `controls_has_measure=1`, `controls_has_audit=1`, `measures_has_audit=1`.
- Executed `api/teams.php` (GET), `api/controls.php` (GET `library_search`, POST invalid CSRF), and `api/measures.php` (GET `list`):
  - `teams.php` returned `{"ok":true,"teams":[...],"centers":[...]}` with 4 MVP teams.
  - `controls.php?action=library_search&q=ISO27001` returned `{"ok":true,"controls":[...]}` with `ISO27001-A.5.1`.
  - `POST controls.php` with `csrf_token=invalid` returned `{"ok":false,"error":"Invalid CSRF token"}`.
  - `measures.php?action=list` returned `{"ok":true,"measures":[...]}` with inherited and supporting teams.
