# PRODUCTION DEPLOYMENT REPORT — TEAM PREFIX & CONTROL CODE V2

**Deployment Timestamp:** `2026-12-25 21:54 +07:00`  
**Authorization:** Project Owner (`bacpn5 — CTO`) explicit acceptance & direct production go-live on `https://localhost` (no Git workflow)  
**Production Webroot:** `/Users/code_prj/mbrisk/code-mbrisk` (bind-mounted live to `mbrisk-web:/var/www/simplerisk`, proxied via `mbrisk-nginx` HTTPS `443`)  
**Production Database:** `mbrisk-db` (`mariadb:10.11`) → `mbriskdata`  
**Pre-Deployment Backup:** `/Users/code_prj/mbrisk/backups/local_pre_phase2_code_v2_20261225/mbriskdata_pre_150.sql` (200 MB, SHA-256 `de89a26c57dc1157dea6f92af6134037fc9d4874e27a367f205b84ae4d03f409`)

---

## 1. Deployed Release Scope

### Database Migrations Applied on `mbriskdata`
1. `code-mbrisk/database/migrations/149_team_prefix.sql` — `team.prefix` (`UNIQUE`), `team_prefix_registry`.
2. `code-mbrisk/database/migrations/150_control_code_v2_and_archive.sql` — `team.status`, `cm_issued_code_registry`, `framework_controls.idx_fc_control_number`, `cm_code_sequences` V2 (`CF`, `CM`, per-Team `SC_TEAM:{PREFIX}`), Option 2 Controlled Archival of legacy 25 `ENT-CF-*` & 288 `SC-*` (0 `DELETE` statements).
3. `code-mbrisk/database/migrations/151_backfill_57_team_prefixes.sql` — Transactional backfill of all 57 Owner-approved Team Prefixes + `team_prefix_registry` + `team_audit_log`.

### Application Files Live in `mbrisk-web`
- `includes/team_integrity.php` (Team Prefix validation, Lock-on-Use policy, registry enforcement)
- `includes/team_audit.php` (`team_audit_snapshot()` captures `prefix`)
- `api/save_team.php` & `api/validate_team_prefix.php` (System Admin RBAC + CSRF + Lock-on-Use live validation)
- `admin/centers.php` (`#teamPrefix` in `#teamModal`, `[PREFIX]` badges, Lock-on-Use UI)
- `admin/add_remove_values.php` (legacy Team CRUD closures fail-closed)
- `includes/cm/CmCodeGeneratorService.php` (V2 generator: `CF-001`, `{TEAM_PREFIX}-SC-001`, `CM-0001` with 4-table collision-skip & deadlock retry)
- `includes/cm/CmCatalogService.php` & `includes/cm/CmControlFamilyService.php` (wired to V2 generator + `cm_issued_code_registry`)

---

## 2. Post-Deployment Production Verification (`VERIFIED`)

| Verification Gate | Result | Evidence |
|---|---|---|
| **PHP Lint (`php -l`)** | **PASS (9/9)** | 0 syntax errors across all 9 deployed PHP files in `mbrisk-web`. |
| **Protected CE/OCE Files** | **PASS** | `ce_pipeline.php` (`4900063b...`), `CmOceEngine.php` (`b40d66c5...`), `ce_aggregation_safeguards.php` (`9df6ab7a...`) untouched. |
| **CE/OCE Regression Suites** | **PASS** | `ce_aggregation_safeguards_test.php` **PASS** \| `ce_pipeline_hardening_test.php` **PASS**. |
| **Phase 1 & Phase 2 Suites** | **PASS (32/32)** | `phase1_team_prefix_test.php` **24/24 PASS** \| `phase2_control_code_test.php` **8/8 PASS** (incl. 10-way concurrency). |
| **API RBAC Security (`https://localhost`)** | **PASS** | Unauthenticated `validate_team_prefix.php` → **HTTP 401**; `save_team.php` → **HTTP 401**. |
| **Container Health** | **PASS** | `mbrisk-web` (healthy), `mbrisk-db` (healthy), `mbrisk-nginx` (Up). |
| **Production DB Integrity (`mbriskdata`)** | **PASS** | `LIVE_DB=mbriskdata`, `TEAMS=57/57` unique prefixes (`team_prefix_registry=57`), `CONTROL_FAMILY_V2=CF (last_value=1)`, `MEASURE_V2=CM (last_value=0)`, `SC_TEAM:BACUST=BACUST-SC (last_value=1)`, `ENT_CTRL=44` active, `LEGACY_ACTIVE_NON_BRIDGE=1,815`, `RISKS=598`, `RCM=2`, `IMPL=4`. |

---

## 3. Rollback Procedure (No-Git Environment)

- **Database Rollback:** Restore full pre-deployment snapshot `/Users/code_prj/mbrisk/backups/local_pre_phase2_code_v2_20261225/mbriskdata_pre_150.sql` (verified SHA-256) OR run reverse migrations `151_backfill_57_team_prefixes_rollback.sql` → `150_control_code_v2_and_archive_rollback.sql` → `149_team_prefix_rollback.sql` in reverse order.
- **Status:** **LIVE IN PRODUCTION ON `https://localhost` — VERIFIED & ACCEPTED.**
