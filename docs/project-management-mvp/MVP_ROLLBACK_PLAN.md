# Project Management MVP — Rollback & Removal Plan

> **Important:** Do not execute destructive rollback automatically. Obtain explicit approval and verify whether any `mvp_*` tables contain business records requiring retention first.

---

## 1. Complete Inventory of MVP Artifacts

### 1.1 New Source Files (`projects/mvp/`)
- `projects/mvp/index.php`
- `projects/mvp/detail.php`
- `projects/mvp/risks.php`
- `projects/mvp/controls.php`
- `projects/mvp/measures.php`
- `projects/mvp/api/controls.php`
- `projects/mvp/api/measures.php`
- `projects/mvp/api/teams.php`
- `projects/mvp/includes/bootstrap.php`
- `projects/mvp/includes/authorization.php`
- `projects/mvp/includes/helpers.php`
- `projects/mvp/services/MvpProjectAccessService.php`
- `projects/mvp/services/MvpProjectRiskService.php`
- `projects/mvp/services/MvpProjectControlService.php`
- `projects/mvp/services/MvpProjectMeasureService.php`
- `projects/mvp/services/MvpProjectControlAuditService.php`
- `projects/mvp/assets/css/mvp.css`
- `projects/mvp/assets/js/mvp.js`
- `projects/mvp/README.md`

### 1.2 New Migration, Test & Documentation Files
- `database/migrations/142_mvp_project_controls.sql`
- `tests/mvp_project_controls_test.php`
- `docs/project-management-mvp/*.md` (12 files)

### 1.3 Modified Existing Files
- **None (0 shared core files modified).**

### 1.4 New Routes
- `/projects/mvp/index.php`
- `/projects/mvp/detail.php`
- `/projects/mvp/risks.php`
- `/projects/mvp/controls.php`
- `/projects/mvp/measures.php`
- `/projects/mvp/api/controls.php`
- `/projects/mvp/api/measures.php`
- `/projects/mvp/api/teams.php`

### 1.5 New Database Objects (`mvp_*` only)
- Tables:
  - `mvp_project_measure_teams`
  - `mvp_project_control_measures`
  - `mvp_project_control_teams`
  - `mvp_project_risk_controls`
  - `mvp_project_control_audit`
- Foreign Keys (internal to `mvp_*` only):
  - `fk_mvp_pct_control` (`mvp_project_control_teams.project_risk_control_id` → `mvp_project_risk_controls.id`)
  - `fk_mvp_pcm_control` (`mvp_project_control_measures.project_risk_control_id` → `mvp_project_risk_controls.id`)
  - `fk_mvp_pmt_measure` (`mvp_project_measure_teams.project_control_measure_id` → `mvp_project_control_measures.id`)
- Indexes:
  - `uq_mvp_prc`, `idx_mvp_prc_project`, `idx_mvp_prc_risk`
  - `uq_mvp_pct_team`, `idx_mvp_pct_control`
  - `idx_mvp_pcm_control`
  - `uq_mvp_pmt_team`, `idx_mvp_pmt_measure`
  - `idx_mvp_audit_project`, `idx_mvp_audit_object`

### 1.6 Permissions, Menu Registrations & External Dependencies
- **Permissions added:** None (reuses existing `project.view` and `project.update`).
- **Menu/sidebar registrations added:** None (direct URL entry point `/projects/mvp/index.php`).
- **External dependencies added:** None.

---

## 2. Exact Rollback Sequence

1. **Disable MVP entry point (non-destructive pause):**
   Deny access to `/projects/mvp/` via web server config or move `projects/mvp/` outside the webroot.
2. **Verify no retention-required business data exists in `mbriskdata`:**
   ```sql
   SELECT 'mvp_project_risk_controls' AS tbl, COUNT(*) FROM mbriskdata.mvp_project_risk_controls
   UNION ALL SELECT 'mvp_project_control_teams', COUNT(*) FROM mbriskdata.mvp_project_control_teams
   UNION ALL SELECT 'mvp_project_control_measures', COUNT(*) FROM mbriskdata.mvp_project_control_measures
   UNION ALL SELECT 'mvp_project_measure_teams', COUNT(*) FROM mbriskdata.mvp_project_measure_teams
   UNION ALL SELECT 'mvp_project_control_audit', COUNT(*) FROM mbriskdata.mvp_project_control_audit;
   ```
   (Export rows with `mariadb-dump` first if any records must be archived.)
3. **Remove MVP source, test, migration, and documentation files:**
   ```bash
   rm -rf /Users/code_prj/mbrisk/code-mbrisk/projects/mvp \
          /Users/code_prj/mbrisk/code-mbrisk/docs/project-management-mvp \
          /Users/code_prj/mbrisk/code-mbrisk/tests/mvp_project_controls_test.php \
          /Users/code_prj/mbrisk/code-mbrisk/database/migrations/142_mvp_project_controls.sql
   ```
4. **Drop MVP tables (only after Step 2 confirms retention approval) in FK-safe order:**
   ```sql
   DROP TABLE IF EXISTS mvp_project_measure_teams;
   DROP TABLE IF EXISTS mvp_project_control_measures;
   DROP TABLE IF EXISTS mvp_project_control_teams;
   DROP TABLE IF EXISTS mvp_project_risk_controls;
   DROP TABLE IF EXISTS mvp_project_control_audit;
   ```
   *(Run on both `mbriskdata` and `mbrisk_test123` if desired; synthetic demo data lives only in `mbrisk_test123`.)*
5. **Post-rollback verification:**
   - Confirm `projects/management.php` and `projects/detail.php` return HTTP 302/200 normally.
   - Run `tests/project_management_page_test.php` and `tests/project_management_ui_integration_test.php`.
   - Confirm `mbriskdata.projects`, `project_risks`, `risks`, `team`, `centers`, and `ce_control_library` row counts are unchanged.
