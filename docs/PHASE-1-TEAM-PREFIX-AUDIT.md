# PHASE 1 — TEAM PREFIX BASELINE AUDIT

**Project:** MBIT Risk Management System  
**Project Owner:** `bacpn5 — CTO`  
**Repository:** `/Users/code_prj/mbrisk/code-mbrisk`  
**Reference UI:** `https://localhost/admin/centers.php`  
**Audit Date:** 2026-12-25  
**Status:** Baseline snapshot captured **prior to any code or database modification**.

---

## 1. Edit Center vs Edit Team — Current State Comparison (`VERIFIED`)

| Dimension | Edit Center (`#centerModal`) | Edit Team (`#teamModal`) |
|---|---|---|
| **UI Page** | `code-mbrisk/admin/centers.php:196-267` | `code-mbrisk/admin/centers.php:269-303` |
| **Table Display** | `#centersTable` cols: Center Name, Actions, **Prefix**, Teams, Action Team (`centers.php:91-156`) | Rendered as bullet list inside each Center row (`centers.php:133-155`); **no Prefix displayed** |
| **Modal Fields** | `#centerId`, `#centerName`, `#centerPrefix` (`maxlength="10"`, uppercase), `#centerUnitType`, `#centerParentId`, `#teamIds` | `#teamId`, `#teamName` (`maxlength="50"`), `#teamCenterId` (**no Prefix field**) |
| **Live Validation API** | `GET ../api/validate_prefix.php` (`centers.php:702-736`) | None |
| **Save Endpoint** | `POST ../api/save_center_simple.php` (`centers.php:853`) *(Note: `api/save_center.php` exists but is unused by UI)* | `POST ../api/save_team.php` (`centers.php:907`) → `team_integrity_update_team()` |
| **Delete Endpoint** | `POST ../api/delete_center.php` (`centers.php:955`) | `POST ../api/delete_team.php` (`centers.php:931`) → `team_integrity_delete_team()` |
| **RBAC Gate** | Page: `admin/require_admin.php` (`check_admin => true`); API: `api/_require_admin_api.php` (`api_require_admin_actor(true)` = System Admin + CSRF) | Identical (`api_require_admin_actor(true)`) |
| **Database Table** | `centers` (`id` PK, `name`, `unit_type`, `parent_center_id`, `prefix VARCHAR(20) UNIQUE`, `created_at`) | `team` (`value` PK, `name VARCHAR(50)`, `center_id INT NULL FK`, `team_leader_user_id INT NULL`) — **no `prefix` column** |
| **Prefix Format Rules** | `^[A-Z0-9]+$`, max 10 chars in UI/API (`varchar(20)` in DB), uppercase auto-normalized | Not implemented yet |
| **Audit Trail** | `delete_center.php` calls `log_center_management()`; `save_center_simple.php` logs team moves to `team_audit_log` | `team_integrity.php` writes `CREATE`/`UPDATE`/`MOVE`/`DELETE` snapshots to `team_audit_log` (`includes/team_audit.php`) |

---

## 2. All Team CRUD Flows Audited (`VERIFIED`)

### 2.1. Primary Active Flow — `admin/centers.php`
- **Create / Edit**: `admin/centers.php:880-922` (`addNewTeam()`, `editTeam()`, `saveTeam()`) → `POST api/save_team.php` → `includes/team_integrity.php:356-455` (`team_integrity_update_team()`).
- **Delete**: `admin/centers.php:924-945` (`deleteTeam()`) → `POST api/delete_team.php` → `includes/team_integrity.php:458-537` (`team_integrity_delete_team()`).
- **Center Assignment Change**: `api/save_center_simple.php:112-125` and `api/save_center.php:158-174` update `team.center_id` only (never `team.name` or `team.prefix`) under `team_integrity_apply_center_team_changes()` row locks.
- **Auxiliary Read Endpoints**:
  - `api/get_teams_for_center.php` (`SELECT t.value as id, t.name FROM team t WHERE t.center_id = :center_id`)
  - `api/get_organization_tree.php` (`SELECT t.value as id, t.name FROM team t WHERE t.center_id = :center_id`)
  - `api/import_assignments.php` (read-only team lookup)
  - `api/search_users.php` (read-only team lookup)

### 2.2. Legacy Flow — `admin/add_remove_values.php`
- **Verified Status**: `'team'` is **NOT** registered in `$tableConfig` (`admin/add_remove_values.php:212-335`). Therefore, `POST` requests with `table_name=team` are rejected by `array_key_exists($_POST['table_name'], $tableConfig)` (`line 342`).
- **Residual Risk**: Orphaned closures `$customAddFunction_team` (`lines 16-33`, calling `add_name("team", $name)`) and `$customDeleteFunction_team` (`lines 35-55`, calling `delete_value("team", $value)`) still exist in the file. If ever re-registered in `$tableConfig`, they would bypass `team_integrity.php`, `team_audit_log`, and Team Prefix validation.
- **Remediation in Phase 1**: Replace/guard those orphaned closures so they fail closed and explicitly route Team CRUD through `admin/centers.php` / `includes/team_integrity.php`.

---

## 3. Team Usage in Control Management vs Risk Management (`VERIFIED`)

### 3.1. Control Management (Consumer of Team Prefix in Phase 2+)
- `includes/cm/CmControlOwnershipService.php` (`cm_control_team_owners.team_id` FK → `team.value`): 285 active `PRIMARY`, 3 active `SUPPORTING`.
- `includes/cm/CmCatalogService.php` (`createControl`, `bulkImportSecurityControls`): resolves `primary_team_id` by `team.value` or normalized `team.name`.
- `includes/cm/CmControlFamilyService.php` (`cm_control_families.owner_team_id` → `team.value`).
- `includes/cm/CmImplementationService.php`, `CmScopeService.php`, `CmTraceabilityService.php`.
- `governance/includes/cm_security_controls_panel.php`, `cm_control_family_panel.php`, `cm_enterprise_controls_panel.php`.

### 3.2. Risk Management (Strictly Isolated — Must Never Use Team Prefix)
- `includes/functions.php:7456-7463`, `30886-30925` (`generate_risk_code`): resolves `risks.team_id → team.center_id → centers.prefix`. **Zero references to `team.prefix`.**
- `includes/import/ImportService.php:3345-3370`: delegates to `generate_risk_code($risk_id)`.
- `includes/displayrisks.php`, `includes/reporting.php`, `includes/review_cycles.php`, `includes/review_cycles_display.php`: read `team.value`, `team.name`, `team.center_id`, and `centers.prefix` only.
- `role_scopes` (372 `TEAM`, 8 `CENTER`, 30 `GLOBAL`) and `user_to_team` (624 rows): join strictly on numeric `team.value`.

---

## 4. Database Baseline (`mbriskdata`) (`VERIFIED`)

- `centers`: **16 rows** (2 `BLOCK`, 14 `CENTER`), 0 NULL/empty prefixes, 0 duplicates.
- `team`: **57 rows**, `AUTO_INCREMENT = 70`, 0 unassigned (`center_id IS NULL`), 0 `prefix` column yet.
- `risks`: **598 rows**, 0 missing `risk_code`, 0 missing `center_id`, 0 missing `team_id`.
- `team_audit_log`: **0 rows** (table exists, created by Migration 138).
- Latest migration in `code-mbrisk/database/migrations/`: **148** (`148_case01_entity_separation_and_archive.sql`). Next migration number: **149** (`149_team_prefix.sql` / `149_team_prefix_rollback.sql`).

---

## 5. Planned Phase 1 Technical Design

1. **Schema (Migration 149)**:
   - `ALTER TABLE team ADD COLUMN prefix VARCHAR(20) DEFAULT NULL AFTER name, ADD UNIQUE KEY uk_team_prefix (prefix);`
   - `CREATE TABLE IF NOT EXISTS team_prefix_registry (prefix VARCHAR(20) NOT NULL, team_id INT(11) NOT NULL, assigned_by INT(11) NOT NULL DEFAULT 0, assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (prefix), KEY idx_tpr_team_id (team_id))` — guarantees DB-level **zero reuse of previously issued prefixes** even after a risk-free Team is deleted.
   - Zero existing Team rows are mutated by Migration 149 (all 57 existing Teams start with `prefix = NULL` pending Owner confirmation of `TEAM-PREFIX-MASTER.md`).
2. **Backend (`includes/team_integrity.php`, `includes/team_audit.php`, `api/save_team.php`, `api/validate_team_prefix.php`)**:
   - Format: `^[A-Z0-9]{1,10}$` (aligned with `centers.prefix`), uppercase-normalized.
   - Uniqueness: checked across both `team.prefix` and `team_prefix_registry.prefix`.
   - Create (`team_id == 0`): `prefix` is **mandatory**.
   - Edit (`team_id > 0`):
     - If existing `team.prefix` is **already set**: **immutable** (any attempt to change or clear it is rejected; rename and Center move preserve it unchanged).
     - If existing `team.prefix` is **NULL** (legacy transition): admin may keep it NULL when renaming/moving, OR assign an Owner-approved prefix once (which then locks permanently and registers in `team_prefix_registry`).
   - Audit: `team_audit_snapshot()` captures `prefix`, so `CREATE`, `UPDATE`, `MOVE`, `DELETE`, `CENTER_CHANGE` in `team_audit_log` all record before/after `prefix` state.
3. **UI (`admin/centers.php`)**:
   - Add `#teamPrefix` field to `#teamModal` mirroring `#centerPrefix` (uppercase normalization, `maxlength="10"`, live AJAX check against `api/validate_team_prefix.php`, validation icon, error message, immutability lock when already assigned).
   - Display `[PREFIX]` badge beside each Team name in `#centersTable` when assigned.
4. **Legacy Guard (`admin/add_remove_values.php`)**:
   - Guard orphaned `$customAddFunction_team` / `$customDeleteFunction_team` to fail closed.
