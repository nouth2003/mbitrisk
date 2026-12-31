# MBIT Risk Management System — Center Prefix & Team Prefix Architecture Audit

**Task ID:** `TEAM-PREFIX-AUDIT-01`  
**Mode:** STRICT READ-ONLY / AUDIT-FIRST (Discovery, Analysis & Design Proposal Only)  
**Target:** Existing Center Prefix (`https://localhost/admin/centers.php`) & Proposed Team Prefix Architecture  
**Project:** MBIT Risk Management System  
**Project Owner:** `bacpn5 — CTO`  
**Audit Date:** 2026-12-25  
**Active Webroot Verified:** `/Users/code_prj/mbrisk/code-mbrisk` (mounted to `/var/www/simplerisk` in `docker-compose.yml:170-172`; served via `nginx/default.conf:20-23` → `mbrisk-web:80`)  
**Active Database Verified:** MariaDB 10.11 container `mbrisk-db`, schema `mbriskdata`

> **Classification Legend**
> - **VERIFIED**: Directly confirmed from repository source code, database DDL, and read-only SQL queries.
> - **PARTIALLY VERIFIED**: Partial evidence exists; full confirmation requires runtime write testing or business confirmation.
> - **NOT VERIFIED / NOT TESTED**: Cannot be executed or confirmed under strict read-only audit rules (reason explicitly stated).
> - **RECOMMENDATION**: Proposed target architecture or governance rule — **not** existing system behavior.

---

## 1. Executive Summary

This read-only technical audit traced the existing **Center Prefix** implementation end-to-end across UI, backend PHP controllers/APIs, MariaDB schema, live data, and cross-module dependencies, and audited the current **Team** and **Security Control** architecture to propose a consistent **Team Prefix** mechanism.

### Key Verified Findings

1. **Center Prefix Is Manually Assigned, Mutable, and Risk-Code Focused (`VERIFIED`)**
   - Center Prefixes are manually entered in `code-mbrisk/admin/centers.php` (not auto-generated from Center Name or sequences).
   - **Critical Backend Discrepancy (`VERIFIED`)**: `admin/centers.php:853` submits Center create/edit forms to `api/save_center_simple.php`, **not** `api/save_center.php`. Unlike `save_center.php`, `save_center_simple.php` omits PHP-level uniqueness checks for `prefix` and `name`, omits the minimum-length-of-2 check (`validate_length($prefix, 20, 2)`), and omits `htmlspecialchars(strip_tags(...))` sanitization. Uniqueness on `centers.prefix` is still enforced at the database layer by `UNIQUE KEY prefix (prefix)`, but `centers.name` has **no** database-level `UNIQUE` constraint.
   - **No Immutability Guard (`VERIFIED`)**: Both `save_center_simple.php:105` and `save_center.php:137` allow `UPDATE centers SET ... prefix = ?` on existing Centers without blocking changes when Risks already exist. However, existing `risks.risk_code` values are persisted at creation time (`includes/functions.php:7457-7463`) and are not retroactively rewritten—so changing a Center Prefix causes historical and new Risk codes for the same Center to diverge.
   - **Clean Live Data (`VERIFIED`)**: `centers` contains **16 rows** (2 `BLOCK` divisions, 14 `CENTER` units), with **0 NULL/empty prefixes**, **0 duplicate prefixes**, and **0 duplicate names**. One Center (`id = 23`, prefix `KVH`) has `parent_center_id = NULL` (unresolved hierarchy).

2. **Team Architecture Has No Prefix/Code Today and Follows a 0..1 Parent Relationship (`VERIFIED`)**
   - `team` table (`value` PK, `name`, `center_id`, `team_leader_user_id`) has **57 active rows**, **0 unassigned teams**, **no `status`/`is_active` column**, **no `prefix`/`team_code` column**, and **no `UNIQUE` constraint on `team.name`**.
   - Each Team belongs to **0 or 1** row in `centers` via `team.center_id` (`fk_team_center` → `centers.id`). Critically, `team.center_id` can point either to a `CENTER` (55 teams) **or directly to a `BLOCK` division** (2 teams: `value = 51` *Rủi ro Khối CNTT* under `BLOCK` `CNTT`, and `value = 53` *Phòng Kiến trúc dữ liệu* under `BLOCK` `KDL`).
   - Teams that own Risks cannot be moved between Centers or deleted (`includes/team_integrity.php`). Two CRUD surfaces exist: modern `admin/centers.php` → `api/save_team.php`/`delete_team.php` (audited via `team_audit_log`), and legacy `admin/add_remove_values.php` (bypasses `team_integrity.php`).

3. **Existing Security Control Code & Ownership Architecture (`VERIFIED`)**
   - Security Controls live in `ce_control_library` (332 total rows: 44 `ENTERPRISE_CONTROL` with `ISO27001-*`, **288 `SECURITY_CONTROL`** rows all formatted as `SC-NNNNNN` from `SC-000001` through `SC-000380`, including 3 protected historical rows).
   - `includes/cm/CmCodeGeneratorService.php` (R1-H Stage 2) already implements transaction-safe `SELECT ... FOR UPDATE` sequence generation via `cm_code_sequences` (`SC-NNNNNN`, `MSR-NNNNNN`, `ENT-CF-NNN`), explicitly designed to be independent of Team/Center.
   - **Sequence Drift Detected (`VERIFIED`)**: `cm_code_sequences` currently shows `SECURITY_CONTROL.last_value = 8`, whereas `ce_control_library` already contains codes up to `SC-000380` (due to bulk-imported explicit codes).
   - `includes/cm/CmControlOwnershipService.php` + `cm_control_team_owners` (285 active `PRIMARY`, 3 active `SUPPORTING`) already enforce 1 active `PRIMARY` Team Owner per Security Control, full `ENDED` history retention, and **never mutate `ce_control_library.control_id`** on Team reassignment.

4. **55-Team Proposed Prefix Dataset Audit (`VERIFIED`)**
   - All **55 proposed prefixes** are **100% unique** (55/55), strictly uppercase alphanumeric (`^[A-Z0-9]+$`), length 3–10 characters, with **0 collisions** against the 16 existing `centers.prefix` values.
   - **1 Reserved-Namespace Collision (`VERIFIED`)**: `#41 RISK` (*Phòng Quản lý RR&TT*) collides with the system's fallback risk-code prefix `'RISK'` (`includes/functions.php:30921`, `ImportService.php:3366`).
   - **2 Existing DB Teams Omitted (`VERIFIED`)**: `team.value = 51` (*Rủi ro Khối CNTT*) and `team.value = 65` (*Phòng Thanh toán*) exist in `mbriskdata.team` but are absent from the 55-team list.
   - **2 Name Discrepancies (`VERIFIED`)**: `#52` is listed as *Phòng Kiểm thử UDNB* vs DB `team.value = 10` *Phòng Kiểm thử UD nội bộ*; `#17` has minor casing difference (*Số* vs *số*).

5. **Primary Architectural Recommendation (`RECOMMENDATION`)**
   - Adopt **Option D — Hybrid Architecture**: preserve immutable `team.value` PK, add an independent, globally unique, immutable `team.prefix` (or `team.team_code`, `VARCHAR(20) UNIQUE`), and keep `centers.prefix` strictly as an independent organizational/Risk-code attribute (never concatenated into Team Prefix or Security Control codes).
   - Preserve all **288 existing `SC-NNNNNN`** Security Control codes untouched. If adopting `{TEAM_PREFIX}-SC-{SEQUENCE}` for **new** Security Controls, use a **Global 6-digit sequence** backed by `cm_code_sequences` (reconciled above `380`) with strict immutability of `control_id` after creation.

---

## 2. Existing Center Prefix Implementation

### 2.1. UI Inspection (`/admin/centers.php`) — `VERIFIED`

| Audit Question | Verified Behavior | Source Evidence |
|---|---|---|
| Where Center Prefix is displayed | Column 3 (`Prefix`) of `#centersTable` (`sortTable(2)`), rendered in bold or `-` if empty. Also displayed in `[PREFIX] Center Name` badges/labels across User Management, Risk Views, Review Cycles, Org Tree, Projects, and VRM. | `code-mbrisk/admin/centers.php:95,127-131` |
| Can users create a new Center Prefix? | Yes, via "Add New Center" button → `#centerModal` → input `#centerPrefix` (`name="prefix"`). | `code-mbrisk/admin/centers.php:81-83,210-217` |
| Manually entered or auto-generated? | **Manually entered** by System Admin. No auto-generation from Center Name or sequence exists. | `code-mbrisk/admin/centers.php:212-213` |
| Editable after Center creation? | **Yes.** `editCenter(centerId)` loads `response.center.prefix` into `#centerPrefix` as a fully editable text input (not `readonly` or `disabled`). | `code-mbrisk/admin/centers.php:662-699` |
| Mandatory? | **Yes.** HTML `required` attribute on `#centerPrefix`, client-side `prefixValid` gate on `#saveCenterBtn`, and backend `empty($prefix)` rejection. | `code-mbrisk/admin/centers.php:212,832-839`; `api/save_center_simple.php:57-60` |
| Duplicate Prefix rejected? | **Frontend**: Live AJAX check via `GET ../api/validate_prefix.php` (`centers.php:702-736`) disables Save button if duplicate. **Backend (`save_center_simple.php`)**: No explicit PHP check; relies on MariaDB `UNIQUE KEY prefix` throwing PDOException (HTTP 200 JSON `{success: false, message: "Error saving center: ..."}`). **Runtime write test**: `NOT TESTED` (strict read-only audit rule). | `code-mbrisk/admin/centers.php:702-736`; `api/validate_prefix.php:25-32`; `api/save_center_simple.php:105-110` |
| Validation location (FE vs BE) | **Both FE and BE.** FE auto-uppercases and strips non-`[A-Z0-9]` on `input` (`centers.php:565-582`), enforces `maxlength="10"`, and calls `validate_prefix.php`. BE re-validates format and max length (`<= 10`). | `code-mbrisk/admin/centers.php:212,565-582`; `api/save_center_simple.php:63-71` |
| Length & allowed characters | **UI / `validate_prefix.php` / `save_center_simple.php`**: 1–10 chars, regex `/^[A-Z0-9]+$/` (uppercase ASCII letters & digits only; no spaces, hyphens, underscores, or Vietnamese diacritics). **Note**: Unused `save_center.php:63` checks `validate_length($prefix, 20, 2)` (min 2 chars) then `strlen($prefix) > 10` (line 83). **DB column**: `varchar(20)`. | `code-mbrisk/admin/centers.php:212,569`; `api/validate_prefix.php:15-23`; `api/save_center_simple.php:63-71`; `api/save_center.php:63-86` |
| Associated identifier | Associated directly with `centers` row (`centers.id`, `centers.name`, `centers.unit_type`). There is **no separate `center_code` column**; `centers.prefix` is the sole short code for a Center/BLOCK. | `centers` DDL; `code-mbrisk/admin/centers.php:205-224` |

### 2.2. Backend Request Lifecycle Trace — `VERIFIED`

1. **Page Controller & RBAC (`VERIFIED`)**
   - `code-mbrisk/admin/centers.php:7-10`: Requires `admin/require_admin.php:18` (`add_session_check(['check_admin' => true])`) and `render_header_and_sidebar(['select2'], permissions: ['check_admin' => true])`. Generates CSRF token (`centers.php:22`).
2. **Read Endpoint (`VERIFIED`)**
   - `code-mbrisk/api/get_center.php:2-3`: Enforces `api_require_admin_actor(false)` (`api/_require_admin_api.php:17-22` → `api_secure_init(false)` + `rbac_api_require_system_admin($actor_id)`). Reads `centers` and `team.value WHERE center_id = ?`.
3. **Live Validation Endpoint (`VERIFIED`)**
   - `code-mbrisk/api/validate_prefix.php:2-3`: Enforces `api_require_admin_actor(false)`. Validates `prefix` against `/^[A-Z0-9]+$/`, `strlen <= 10`, and `SELECT id FROM centers WHERE prefix = ? AND id != ?`. Also validates `check_name` uniqueness against `centers.name`.
4. **Form Submission Handler (`VERIFIED`)**
   - `code-mbrisk/admin/centers.php:841-855`: `saveCenter()` posts `center_id`, `center_name`, `prefix`, `unit_type`, `parent_center_id`, `team_ids`, `csrf_token` to **`../api/save_center_simple.php`** (NOT `api/save_center.php`).
   - `code-mbrisk/api/save_center_simple.php:2-3`: Enforces `api_require_admin_actor(true)` (authenticated System Admin + CSRF verification).
   - Validates `unit_type` (`BLOCK`/`CENTER`) and `parent_center_id` via `org_scope_validate_center_parent()` (`includes/org_scope.php`).
   - Validates `!empty($center_name)`, `!empty($prefix)`, `/^[A-Z0-9]+$/`, `strlen($prefix) <= 10`.
   - Validates Team moves/unassignments via `team_integrity_validate_center_team_changes()` (pre-check) and `team_integrity_apply_center_team_changes()` (transactional `SELECT ... FOR UPDATE` inside `beginTransaction()`, `save_center_simple.php:85`).
   - Executes `INSERT INTO centers (name, prefix, unit_type, parent_center_id)` or `UPDATE centers SET name = ?, prefix = ?, unit_type = ?, parent_center_id = ? WHERE id = ?` (`save_center_simple.php:105-110`).
   - Updates `team.center_id` for selected/deselected teams and writes `team_audit_log` via `team_audit_center_changes()` (`save_center_simple.php:125`).
   - **Audit Gap (`VERIFIED`)**: Neither `save_center_simple.php` nor `save_center.php` calls `log_center_management()` (`includes/audit_log.php:152`). Only `api/delete_center.php:73` invokes `log_center_management()`.
5. **Delete Handler (`VERIFIED`)**
   - `code-mbrisk/api/delete_center.php:2-3,31-67`: Enforces `api_require_admin_actor(true)`. Blocks deletion if `centers` has child Centers (`parent_center_id`), assigned Teams (`team.center_id`), assigned Risks (`risks.center_id`), or Review Cycles (`risk_review_cycles.center_id`).
6. **Prefix Generation Mechanism Classification (`VERIFIED`)**
   - Among the 5 audit criteria: Center Prefix uses **#2 — Manual Prefix Assignment** (admin-entered uppercase alphanumeric string, 1–10 chars, globally unique). It does **not** auto-generate from Center Name, use a hardcoded rule, or generate a sequence.
   - Risk Code generation uses `generate_risk_code($risk_id)` (`code-mbrisk/includes/functions.php:30886-30925`): resolves `risks.team_id` → `team.center_id` → `centers.prefix`, returning `"{$center['prefix']}-{$risk_id}"` (or fallback `'RISK-' . (int) $risk_id` if prefix is empty).

---

## 3. Center Prefix Database Structure

### 3.1. `centers` Table DDL — `VERIFIED`

Extracted via read-only `SHOW CREATE TABLE centers` on `mbrisk-db` / `mbriskdata`:

```sql
CREATE TABLE `centers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) DEFAULT NULL,
  `unit_type` enum('BLOCK','CENTER') NOT NULL DEFAULT 'CENTER',
  `parent_center_id` int(11) DEFAULT NULL,
  `prefix` varchar(20) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `prefix` (`prefix`),
  KEY `idx_centers_parent` (`parent_center_id`),
  CONSTRAINT `fk_centers_parent` FOREIGN KEY (`parent_center_id`)
    REFERENCES `centers` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=24 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
```

### 3.2. Schema Observations — `VERIFIED`

- **Primary Key**: `centers.id` (`INT(11) AUTO_INCREMENT`).
- **Name Field**: `centers.name` (`VARCHAR(255) DEFAULT NULL`) — **no `NOT NULL` and no `UNIQUE` constraint** at DB level.
- **Center Code / Prefix Field**: `centers.prefix` (`VARCHAR(20) DEFAULT NULL`) — **sole code column**; enforced globally unique by `UNIQUE KEY prefix (prefix)`. Note schema/UI mismatch: DB allows 20 chars, UI/API cap at 10 chars.
- **Status Field**: **None.** `centers` has no `status`, `is_active`, or `deleted` column; all 16 rows are active.
- **Self-Referencing Hierarchy**: `unit_type` (`BLOCK` | `CENTER`) and `parent_center_id` (FK `fk_centers_parent` → `centers.id`).
- **Inbound Foreign Keys to `centers.id` (`VERIFIED` via `information_schema.KEY_COLUMN_USAGE`)**:
  - `centers.parent_center_id` (`fk_centers_parent`)
  - `team.center_id` (`fk_team_center`, `ON DELETE SET NULL ON UPDATE CASCADE`)
  - `role_scopes.center_id` (`fk_role_scopes_center`, `ON DELETE CASCADE`)
  - `_archive_rbac_assignments.center_id` (`fk_assignments_center`)
- **Legacy Tables Present (`VERIFIED`)**:
  - `risk_prefixes` (7 rows, `uk_prefix_code` on `prefix_code`): explicitly deprecated for risk-code generation (`includes/functions.php:7243`: *"The old risk_prefixes table is no longer used for prefix generation"*), still left-joined for historical fallback in `includes/functions.php:31128` and `includes/review_cycles.php:685`.
  - `center` (singular, 9 rows): legacy table not referenced by `admin/centers.php`.

### 3.3. Live Data Audit (`centers`) — `VERIFIED`

| Metric | Count | Status |
|---|---|---|
| Total Center records | 16 | `VERIFIED` |
| Active / Inactive Centers | 16 Active / 0 Inactive (no status column) | `VERIFIED` |
| Division (`BLOCK`) records | 2 (`KDL`, `CNTT`) | `VERIFIED` |
| Center (`CENTER`) records | 14 (13 with `BLOCK` parent, 1 unresolved: `id=23` `KVH`) | `VERIFIED` |
| NULL or empty `prefix` values | 0 | `VERIFIED` |
| Duplicate `prefix` values | 0 | `VERIFIED` |
| Duplicate `name` values | 0 | `VERIFIED` |
| Prefix format consistency | 100% match `^[A-Z0-9]{3,8}$` (lengths 3–8) | `VERIFIED` |

Existing `centers` inventory (`SELECT id, name, unit_type, parent_center_id, prefix FROM centers ORDER BY id`):

| ID | Unit Type | Parent ID | Prefix | Length | Center / Division Name |
|---:|---|---:|---|---:|---|
| 1 | `CENTER` | 12 | `TTQTCNTT` | 8 | Trung tâm Quản trị CNTT - Khối CNTT |
| 2 | `CENTER` | 12 | `TTATTT` | 6 | Trung tâm An toàn thông tin - Khối CNTT |
| 3 | `CENTER` | 12 | `TTVHDVCN` | 8 | Trung tâm VHDVCN - Khối CNTT |
| 4 | `CENTER` | 12 | `TTCNS` | 5 | Trung tâm Công nghệ số - Khối CNTT |
| 6 | `CENTER` | 12 | `TTCNNT` | 6 | Trung tâm Công nghệ nền tảng - Khối CNTT |
| 7 | `CENTER` | 12 | `TTAI` | 4 | Trung tâm AI - Khối CNTT |
| 8 | `CENTER` | 12 | `TTBA` | 4 | Trung tâm BA - Khối CNTT |
| 9 | `CENTER` | 12 | `TTHT` | 4 | Trung tâm Hạ tầng - Khối CNTT |
| 10 | `CENTER` | 12 | `TTDBCL` | 6 | Trung tâm Đảm bảo chất lượng - Khối CNTT |
| 11 | `BLOCK` | `NULL` | `KDL` | 3 | Khối Dữ liệu |
| 12 | `BLOCK` | `NULL` | `CNTT` | 4 | Khối CNTT |
| 19 | `CENTER` | 11 | `TTCNDL` | 6 | Trung tâm Công nghệ dữ liệu - Khối Dữ liệu |
| 20 | `CENTER` | 11 | `TTMHDK` | 6 | Trung tâm Mô hình kinh doanh - Khối Dữ liệu |
| 21 | `CENTER` | 11 | `TTPTKD` | 6 | Trung tâm Phân tích kinh doanh - Khối Dữ liệu |
| 22 | `CENTER` | 11 | `TTQTDL` | 6 | Trung tâm Quản trị dữ liệu - Khối Dữ liệu |
| 23 | `CENTER` | `NULL` | `KVH` | 3 | Trung tâm Thanh toán và tài trợ thương mại - Khối Vận hành |

---

## 4. Existing Team Architecture

### 4.1. `team` Table DDL — `VERIFIED`

```sql
CREATE TABLE `team` (
  `value` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(50) NOT NULL,
  `center_id` int(11) DEFAULT NULL,
  `team_leader_user_id` int(11) DEFAULT NULL
    COMMENT 'User ID of the Team Leader responsible for Level 1 approval',
  PRIMARY KEY (`value`),
  KEY `idx_team_center_id` (`center_id`),
  CONSTRAINT `fk_team_center` FOREIGN KEY (`center_id`)
    REFERENCES `centers` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=70 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
```

### 4.2. Team Properties, UI, RBAC & Integrity — `VERIFIED`

| Aspect | Verified State | Evidence |
|---|---|---|
| Primary Key | `team.value` (`INT(11) AUTO_INCREMENT`, currently 57 rows, `AUTO_INCREMENT = 70`) | `team` DDL; live `SELECT COUNT(*) FROM team` = 57 |
| Team Name | `team.name` (`VARCHAR(50) NOT NULL`); **no `UNIQUE` constraint** in DB | `team` DDL |
| Team Code / Prefix | **Does not exist.** Zero references to `team_code` in PHP codebase (`batch_search` = 0 matches). | `team` DDL; repo-wide search |
| Team Status | **Does not exist.** No `status`, `is_active`, or soft-delete column. | `team` DDL |
| Team Creation / Edit UI | **Primary**: `code-mbrisk/admin/centers.php:270-303,886-940` (`#teamModal`) → `api/save_team.php` / `api/delete_team.php` → `includes/team_integrity.php:356-537`. **Legacy surface**: `code-mbrisk/admin/add_remove_values.php:16-47` still defines `$customAddFunction_team` / `$customDeleteFunction_team` (bypasses `team_integrity.php` and `team_audit_log`). | `admin/centers.php`; `api/save_team.php`; `admin/add_remove_values.php` |
| Team Import / Export | **None.** No dedicated `import_team` or `export_team` endpoint exists. Security Control bulk import resolves `Primary Team Owner` by `team.value` (numeric) or normalized `team.name` (`CmCatalogService.php:1244-1299`). | Repo search; `includes/cm/CmCatalogService.php:1244-1299` |
| Team Audit Trail | `team_audit_log` (no FK to `team` so DELETE survives; logs `CREATE`, `UPDATE`, `MOVE`, `DELETE`, `CENTER_CHANGE`, `LEADER_CHANGE`, `RESTORE`). Currently 0 rows in `mbriskdata`. | `includes/team_audit.php:145-204`; `team_audit_log` DDL |
| Team RBAC & Membership | `role_scopes` (`team_id` FK → `team.value`, `ON DELETE CASCADE`): **372 `TEAM`**, **8 `CENTER`**, **30 `GLOBAL`** rows. `user_to_team` (no FK, composite PK `(user_id, team_id)`): **624 rows**. | `role_scopes` & `user_to_team` DDL + counts |
| Team-Related Tables | `team`, `team_audit_log`, `user_to_team`, `role_scopes`, `cm_control_team_owners`, `cm_implementation_teams`, `risk_team_relations`, `risk_to_team`, `mitigation_to_team`, `items_to_teams`, `mvp_project_control_teams`, `mvp_project_measure_teams`, `user_business_role_team_assignments`. | `SHOW TABLES LIKE '%team%'`; `KEY_COLUMN_USAGE` |
| Inbound FKs to `team.value` | `cm_control_team_owners.team_id` (`fk_cto_team`), `risk_team_relations.team_id` (`risk_team_relations_ibfk_2`), `role_scopes.team_id` (`fk_role_scopes_team`), `_archive_rbac_assignments.team_id`. | `information_schema.KEY_COLUMN_USAGE` |
| Team Identity Independence | Team has an independent internal numeric PK (`team.value`), **not** derived from Center. However, Team currently has **no independent human-readable code/prefix**; its Risk codes are derived from `team.center_id → centers.prefix`. | `team` DDL; `includes/functions.php:30886-30925` |

---

## 5. Center-Team Relationship

### 5.1. Verified Cardinality & Hierarchy — `VERIFIED`

From `team` DDL (`team.center_id INT(11) DEFAULT NULL`, `fk_team_center` → `centers.id`) and `includes/org_scope.php:6-17`:

- **Cardinality**: **Zero-or-One Center/BLOCK per Team (`0..1`)**, **Zero-or-Many Teams per Center/BLOCK (`0..N`)**. A Team **cannot** belong to multiple Centers simultaneously because `team.center_id` is a single scalar foreign key.
- **3-Tier Organizational Model (`includes/org_scope.php:8-14`)**:
  - `BLOCK` (`centers.unit_type = 'BLOCK'`, `parent_center_id IS NULL`)
  - `CENTER` (`centers.unit_type = 'CENTER'`, `parent_center_id = block.id`) — or unresolved if `parent_center_id IS NULL` (e.g., `id = 23` `KVH`)
  - `TEAM` (`team.center_id = center.id` **OR** directly attached to a `BLOCK` where `team.center_id = block.id`)
- **Direct-to-BLOCK Teams Verified in Live Data (`VERIFIED`)**:
  - `team.value = 51` (*Rủi ro Khối CNTT*) → `center_id = 12` (`Khối CNTT`, `unit_type = BLOCK`, prefix `CNTT`)
  - `team.value = 53` (*Phòng Kiến trúc dữ liệu*) → `center_id = 11` (`Khối Dữ liệu`, `unit_type = BLOCK`, prefix `KDL`)
- **Write-Integrity Protection (`VERIFIED`)**:
  - `includes/team_integrity.php:141-345,382-395`: A Team that owns **1 or more Risks** (`SELECT COUNT(*) FROM risks WHERE team_id = ?`) **cannot be moved** to another Center/BLOCK and **cannot be deleted** until its Risks are reassigned. This explicitly protects `risks.center_id`, `risks.risk_code`, and RBAC `CENTER` scope from silently diverging.

---

## 6. Prefix Usage Dependency Map

### 6.1. Repository-Wide Usage of `centers.prefix` — `VERIFIED`

| Module | File & Line(s) | Usage Type | Breaking Risk if `centers.prefix` Changes? |
|---|---|---|---|
| **Risk Management (Creation)** | `code-mbrisk/includes/functions.php:7456-7463`, `30886-30925` (`generate_risk_code`) | Concatenates `centers.prefix . '-' . $risk_id` into immutable `risks.risk_code` (598/598 risks populated; 0 missing). | **MEDIUM**: Existing `risks.risk_code` rows do **not** break (stored verbatim), but new risks get the new prefix while old risks keep the old prefix, splitting search/reporting by prefix. |
| **Risk Import** | `code-mbrisk/includes/import/ImportService.php:3345-3370` (`ensureRiskCode`) | Calls `generate_risk_code($risk_id)`; falls back to spreadsheet `prefix_code` / `reference_id` or `'RISK-' . $risk_id`. | **MEDIUM**: Same prefix split on newly imported risks. |
| **Risk URL / Routing** | `code-mbrisk/includes/functions.php:30956-31008` (`validate_risk_code_format`, `get_risk_by_code`, `get_risk_url`) | Looks up `risks.risk_code` verbatim (`/management/view.php?code=TTHT-123`). | **LOW** for existing codes (stored); **NO** broken links unless `risk_code` is mutated. |
| **Review Cycles & Snapshots** | `code-mbrisk/includes/review_cycles.php:664,803,866-899`; `includes/functions.php:31098-31155` (`resolve_risk_prefix_code`, `create_risk_review_snapshot`) | Stores `risk_code` and `prefix_code` (parsed from `risk_code` before first `-`) into `risk_review_snapshots`. `review_cycles_display.php:827-828` renders `[PREFIX] Center Name`. | **LOW**: Snapshots are immutable archives; UI labels update dynamically. |
| **UI Display & Org Tree** | `admin/centers.php:127`, `admin/access_control_management.php:438`, `admin/user_management.php:521,552`, `admin/view_user_details.php:249,281`, `api/get_organization_tree.php:13`, `governance/manage_leaders.php:103`, `includes/displayrisks.php:1336,1379,1407`, `includes/org_scope.php:84,108,266`, `includes/reporting.php:528`, `projects/management.php:67`, `vrm/api/vendor_risk_templates_api.php:106`, `vrm/vendors.php:791` | Display-only badges/dropdown labels (`[PREFIX] Center Name`). | **NONE** (display refreshes dynamically). |
| **Security Controls / Control Management** | `includes/cm/CmCodeGeneratorService.php:67` | Uses **`cm_code_sequences.prefix`** (`SC`, `MSR`, `ENT-CF`), **NOT** `centers.prefix`. | **NONE** — `centers.prefix` is **not** used in Security Controls or Control Management today. |
| **Access Control (RBAC)** | `role_scopes` (`center_id`, `team_id`) | Uses numeric IDs (`centers.id`, `team.value`), **never** `centers.prefix`. | **NONE**. |
| **Audit Logs** | `includes/audit_log.php:152` (`log_center_management`), `team_audit_log` | `log_center_management` logs `center_id` + `center_name` (only called in `delete_center.php:73`). `team_audit_log` logs `team.value`, `name`, `center_id`. | **NONE** (historical text unaffected). |

### 6.2. Live `risks.risk_code` Prefix Distribution — `VERIFIED`

All **598** risks in `mbriskdata.risks` have non-null `risk_code`, `center_id`, and `team_id`:
`TTVHDVCN` (134), `TTHT` (128), `TTATTT` (68), `TTBA` (50), `TTCNNT` (40), `TTDBCL` (36), `TTAI` (32), `TTQTCNTT` (30), `TTCNS` (28), `CNTT` (22), `TTQTDL` (11), `KDL` (7), `TTMHDK` (5), `TTCNDL` (4), `KVH` (3). *(Note: `TTPTKD` currently has 0 risks.)*

---

## 7. Team Prefix Options Comparison

| Criterion | Option A: Independent Team Prefix (`{TEAM_PREFIX}-SC-{SEQ}`) | Option B: Center + Team Prefix (`{CENTER_PREFIX}-{TEAM_PREFIX}-SC-{SEQ}`) | Option C: Center + Team Sequence (`{CENTER_PREFIX}-T001-SC-{SEQ}`) | Option D: Hybrid Architecture (`team.value` PK + independent `team.prefix` + independent `center_id`) |
|---|---|---|---|---|
| **Example Team Code** | `CLOUD` | `TTHT-CLOUD` | `TTHT-T001` | `CLOUD` (with `team.value = 40`, `center_id = 9` [`TTHT`]) |
| **Example SC Code** | `CLOUD-SC-000381` (15 chars) | `TTVHDVCN-ITSUPPORT-SC-000381` (28 chars) | `TTVHDVCN-T001-SC-000381` (23 chars) | `CLOUD-SC-000381` (15 chars; fits `varchar(64)` easily) |
| **Readability** | High — immediately identifies operational team | Low — verbose, redundant prefixes (`TTHT-DCINFRA`) | Very Low — opaque `T001` requires lookup table | High — concise, business-readable |
| **Org Restructuring Impact (Team moves Center)** | Low — prefix unaffected | **HIGH** — Team prefix & historical SC codes become stale/misleading when Team moves Center or BLOCK | **HIGH** — `T001` tied to old Center; moving Team breaks Center-sequence alignment | **NONE** — `team.value` & `team.prefix` are independent of `centers.id` / `centers.prefix` |
| **Direct-to-BLOCK Teams (`KDL`, `CNTT`)** | Works cleanly | Awkward (`KDL-DATAARC` vs `TTCNDL-BIGDATA`) | Awkward (`KDL-T001`) | Works cleanly — `center_id` remains an orthogonal org attribute |
| **Compatibility with `cm_control_team_owners` (DEC-02A)** | Good, if `control_id` stays immutable on ownership transfer | Poor — double coupling (Center + Team) | Poor — opaque and coupled to Center | **BEST** — aligns directly with `team.value` FK, `cm_control_team_owners`, `role_scopes`, and `org_scope.php` |
| **Code Length Risk** | Low (max 10 + 4 + 6 = 20 chars) | High (up to 8 + 1 + 10 + 4 + 6 = 29 chars; up to 35+ if Center prefix reaches 10) | Medium (up to 25 chars) | Low (max 20 chars) |
| **Governance Complexity** | Low (single global uniqueness namespace) | High (compound uniqueness + cascade rules) | Medium (per-Center counter management) | Low (single global uniqueness namespace + clear separation of identity vs hierarchy) |

---

## 8. Recommended Team Prefix Architecture (`RECOMMENDATION`)

### 8.1. Recommendation: **Option D — Hybrid Architecture**

**Center Prefix MUST remain an independent organizational attribute** (governing Division/Center hierarchy, UI grouping, and Risk codes `{CENTER_PREFIX}-{RISK_ID}`). **Team Prefix MUST NOT inherit `centers.prefix`.**

Rationale grounded in verified MBIT architecture:
1. `team.value` is already the immutable internal surrogate PK referenced by `role_scopes`, `user_to_team`, `risks.team_id`, `risk_team_relations`, and `cm_control_team_owners`.
2. `team.center_id` is an organizational placement attribute that may point to a `CENTER`, a `BLOCK` directly (`KDL`, `CNTT`), or `NULL` (unresolved). Coupling Team Prefix to `centers.prefix` would break or create permanent semantic drift during reorganizations.
3. Security Control ownership in `cm_control_team_owners` (`CmControlOwnershipService.php`) already supports **PRIMARY Team Owner reassignment** while keeping `ce_control_library.control_id` immutable. Decoupling `team.prefix` from `centers.prefix` avoids compounding organizational drift.

### 8.2. Target Relationship Diagram (`RECOMMENDATION`)

```mermaid
flowchart TD
    B["Division / BLOCK\n(centers.id, unit_type='BLOCK', prefix='CNTT'/'KDL')"]
    C["Center\n(centers.id, unit_type='CENTER', parent_center_id, prefix='TTHT')"]
    T["Team\n(team.value [Immutable PK], team.prefix [Unique Immutable Code, e.g. 'CLOUD'], team.center_id)"]
    R["Risk\n(risks.id, risks.team_id, risks.center_id, risk_code='{CENTER_PREFIX}-{risk_id}')"]
    O["Control Ownership\n(cm_control_team_owners: 1 ACTIVE PRIMARY + 0..N SUPPORTING, soft-ended to ENDED)"]
    SC["Security Control\n(ce_control_library.id, control_id='{TEAM_PREFIX}-SC-{GLOBAL_SEQ}' [Immutable])"]
    SEQ["Global Sequence\n(cm_code_sequences: SECURITY_CONTROL, FOR UPDATE)"]

    B -->|"1 : N (parent_center_id)"| C
    B -.->|"0..N Direct Teams (center_id)"| T
    C -->|"1 : N (team.center_id)"| T
    T -->|"1 : N (risks.team_id)"| R
    C -.->|"Prefix for Risk Code only"| R
    T -->|"1 : N (fk_cto_team)"| O
    O -->|"N : 1 (fk_cto_control)"| SC
    SEQ -->|"Atomic Global Sequence"| SC
    T -.->|"Initial Prefix at Creation Only\n(Never mutated on transfer)"| SC
```

### 8.3. Recommended Database Design (`RECOMMENDATION` — Do Not Execute Without Approval)

1. **Add `prefix` (or `team_code`) to `team`**:
   - Column: `prefix VARCHAR(20) DEFAULT NULL` (nullable during rollout phase; can transition to `NOT NULL` after all 57 teams are populated and approved).
   - Constraint: `UNIQUE KEY uk_team_prefix (prefix)` (globally unique across `team`, matching `centers.prefix`).
   - Audit columns (optional, recommended): `prefix_locked TINYINT(1) NOT NULL DEFAULT 1` or enforce immutability in `team_integrity.php` + audit in `team_audit_log`.
2. **Optional Lifecycle Support (Future Governance)**:
   - Currently `team` has no `is_active` / `status` column. If Teams will be deactivated/merged/split rather than hard-deleted, adding `status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE'` allows preserving `prefix` reservation for inactive Teams.
3. **Database-Level Guard Alignment**:
   - Keep `team.value` untouched as PK.
   - Add `team_prefix` snapshot into `team_audit_snapshot()` (`includes/team_audit.php:66`) so every Team creation/edit is auditable.

### 8.4. Recommended Team Prefix Validation & Governance Rules (`RECOMMENDATION`)

| Governance Dimension | Recommended Rule |
|---|---|
| **Uniqueness Scope** | **Global** across all rows in `team` (including inactive/historical Teams) via `UNIQUE KEY uk_team_prefix (prefix)`. Also reject collisions with `centers.prefix` and reserved prefixes at application validation layer. |
| **Length** | Minimum **2** characters, Maximum **10** characters (matches `centers.prefix` UI cap and accommodates all 55 proposed prefixes, whose lengths are 3–10). DB column `VARCHAR(20)` for parity with `centers.prefix`. |
| **Allowed Characters** | `^[A-Z][A-Z0-9]{1,9}$` (must start with uppercase ASCII letter; uppercase letters + digits only; no spaces, hyphens, underscores, punctuation, or Vietnamese diacritics). |
| **Normalization** | Auto-trim and `strtoupper()` on both frontend and backend before regex validation; reject non-ASCII / diacritics explicitly (never silently transliterate ambiguous Vietnamese characters without admin review). |
| **Duplicate Detection** | Case-insensitive check (via `utf8mb4_general_ci` / uppercase normalization) on live AJAX validation + backend pre-check + DB `UNIQUE KEY` enforcement. |
| **Reserved Prefixes** | Block: `SC`, `MSR`, `ENT`, `CF`, `RISK`, `ADMIN`, `SYS`, `SYSTEM`, `ALL`, `NONE`, `NULL`, `TEST`, `TMP`, `TEMP`, `DEFAULT`, `GLOBAL`, `UNASSIGNED`, `LEGACY`, `ISO`, `MB`, plus any existing `centers.prefix`. |
| **Immutability** | **Immutable once assigned** (especially once any Security Control, Risk, or audit record exists). Editing `team.prefix` disabled in UI (`readonly`) and rejected in `team_integrity_update_team()` unless an explicit DBA/CTO break-glass procedure is invoked. |
| **Inactive Teams** | Retain `team.prefix` permanently (never free or reuse) so historical Security Control codes remain unambiguous. |
| **Team Renaming** | Allowed (`team.name` editable); `team.prefix` **remains unchanged** (name is display metadata; prefix is stable code). |
| **Team Transfer Between Centers** | Allowed when `team_integrity_validate_move()` passes (0 owned Risks or explicit Risk reassignment workflow); `team.prefix` and all existing Security Control codes **remain unchanged**. |
| **Team Mergers & Splits** | **Merge**: Deprecate/inactivate absorbed Team(s) while keeping their prefixes reserved; surviving or newly created merged Team keeps/gets its own prefix; existing SC codes keep their original `control_id` while `cm_control_team_owners` reassigns `PRIMARY` ownership (`ENDED` → `ACTIVE`). **Split**: New child Team(s) receive new unique prefixes; historical SC codes keep their original `control_id` and transfer ownership via `CmControlOwnershipService::reassignPrimaryTeam()`. |

---

## 9. Proposed 55-Team Prefix Mapping

### 9.1. Automated Verification Summary (`VERIFIED`)

- **Total Input Teams**: 55
- **Unique Prefixes**: **55 / 55 (0 duplicates)**
- **Format Compliance (`^[A-Z0-9]+$`)**: **55 / 55 (100%)**
- **Length Range**: Min **3** (`APP`, `DBA`, `SOC`), Max **10** (`RETAILTECH`); 3 prefixes are 9–10 chars (`ITSUPPORT`=9, `MODELTECH`=9, `RETAILTECH`=10)
- **Collisions with Existing `centers.prefix` (16 values)**: **0**
- **Collisions with System Reserved Prefixes**: **1 (`#41 RISK`)**
- **DB Alignment (`mbriskdata.team`, 57 rows)**: 53 exact name matches, **2 name discrepancies** (`#17`, `#52`), **2 DB teams missing from input list** (`team.value = 51`, `65`).

### 9.2. Complete 55-Team Cross-Reference Table (Proposed Values — Not Approved)

| # | Input Team Name | DB `team.value` | Current Center/BLOCK (`prefix`) | Proposed Prefix | Len | Audit Status / Notes |
|---:|---|---:|---|---|---:|---|
| 1 | Phòng Điện toán đám mây | 40 | Trung tâm Hạ tầng (`TTHT`) | `CLOUD` | 5 | OK |
| 2 | Phòng Quản trị ứng dụng | 34 | Trung tâm VHDVCN (`TTVHDVCN`) | `APP` | 3 | CLARITY NOTE (see §9.3) |
| 3 | Phòng Hạ tầng máy chủ | 38 | Trung tâm Hạ tầng (`TTHT`) | `SERVER` | 6 | OK |
| 4 | Phòng Hạ tầng TTDL | 39 | Trung tâm Hạ tầng (`TTHT`) | `DCINFRA` | 7 | OK |
| 5 | Phòng Hỗ trợ DVCNTT | 30 | Trung tâm VHDVCN (`TTVHDVCN`) | `ITSUPPORT` | 9 | OK (9 chars) |
| 6 | Phòng Quản trị CSDL | 35 | Trung tâm VHDVCN (`TTVHDVCN`) | `DBA` | 3 | OK |
| 7 | Phòng Kiến trúc dữ liệu | 53 | **Khối Dữ liệu (`KDL`) [BLOCK]** | `DATAARC` | 7 | OK (Direct-to-BLOCK Team) |
| 8 | Phòng Công nghệ Ngôn ngữ và TN | 28 | Trung tâm AI (`TTAI`) | `LANGTECH` | 8 | OK |
| 9 | Phòng Công nghệ thị giác máy tính | 27 | Trung tâm AI (`TTAI`) | `CVTECH` | 6 | OK |
| 10 | Phòng Công nghệ trợ lý ảo | 26 | Trung tâm AI (`TTAI`) | `VATECH` | 6 | OK |
| 11 | Phòng Nghiên cứu PT & UD AI | 29 | Trung tâm AI (`TTAI`) | `AIRND` | 5 | OK |
| 12 | Phòng Giám sát & Điều tra ANM | 41 | Trung tâm ATTT (`TTATTT`) | `SOC` | 3 | OK |
| 13 | Phòng Vận hành ATTT | 42 | Trung tâm ATTT (`TTATTT`) | `SECOPS` | 6 | OK |
| 14 | Phòng Đảm bảo ATTT | 43 | Trung tâm ATTT (`TTATTT`) | `SECGOV` | 6 | OK |
| 15 | Phòng BA dịch vụ số | 5 | Trung tâm BA (`TTBA`) | `BADIG` | 5 | OK |
| 16 | Phòng BA hỗ trợ KD | 11 | Trung tâm BA (`TTBA`) | `BABIZ` | 5 | OK |
| 17 | Phòng BA Khách hàng Số | 4 | Trung tâm BA (`TTBA`) | `BACUST` | 6 | CASE DIFF: DB is `Phòng BA Khách hàng số` |
| 18 | Phòng BA nguồn vốn & UDQL | 14 | Trung tâm BA (`TTBA`) | `BATREAS` | 7 | OK |
| 19 | Phòng BA Quản trị DN | 13 | Trung tâm BA (`TTBA`) | `BACORP` | 6 | OK |
| 20 | Phòng BA tài trợ TM&SQ | 7 | Trung tâm BA (`TTBA`) | `BATFS` | 5 | CLARITY NOTE (see §9.3) |
| 21 | Phòng BA tín dụng và quản trị rủi ro | 6 | Trung tâm BA (`TTBA`) | `BACR` | 4 | CLARITY NOTE (see §9.3) |
| 22 | Phòng Kiểm thử Dữ liệu | 62 | Trung tâm CNDL (`TTCNDL`) | `DATATEST` | 8 | OK |
| 23 | Phòng Tích hợp và Phát triển dữ liệu Big data | 61 | Trung tâm CNDL (`TTCNDL`) | `BIGDATA` | 7 | OK |
| 24 | Phòng Tích hợp và phát triển dữ liệu kinh doanh | 63 | Trung tâm CNDL (`TTCNDL`) | `BIZDATA` | 7 | OK |
| 25 | Phòng Tích hợp và phát triển dữ liệu nền tảng | 64 | Trung tâm CNDL (`TTCNDL`) | `PLATDATA` | 8 | OK |
| 26 | Phòng Công nghệ tự động hoá | 19 | Trung tâm CNNT (`TTCNNT`) | `AUTOTECH` | 8 | OK |
| 27 | Phòng Giải pháp QTNB | 18 | Trung tâm CNNT (`TTCNNT`) | `BIZSOL` | 6 | CLARITY NOTE (see §9.3) |
| 28 | Phòng Kiến trúc ứng dụng | 21 | Trung tâm CNNT (`TTCNNT`) | `APPARC` | 6 | OK |
| 29 | Phòng Ngân hàng lõi | 17 | Trung tâm CNNT (`TTCNNT`) | `COREBANK` | 8 | OK |
| 30 | Phòng Tích hợp | 20 | Trung tâm CNNT (`TTCNNT`) | `INTEG` | 5 | OK |
| 31 | Phòng Công nghệ dịch vụ số | 22 | Trung tâm CNS (`TTCNS`) | `DIGTECH` | 7 | OK |
| 32 | Phòng Công nghệ KHCN | 23 | Trung tâm CNS (`TTCNS`) | `RETAILTECH` | 10 | OK (10 chars, max) |
| 33 | Phòng Công nghệ quản lý khách hàng | 25 | Trung tâm CNS (`TTCNS`) | `CUSTTECH` | 8 | OK |
| 34 | Phòng Công nghệ quy trình tự động | 24 | Trung tâm CNS (`TTCNS`) | `BPMAUTO` | 7 | OK |
| 35 | Phòng Mạng & TBĐC | 37 | Trung tâm Hạ tầng (`TTHT`) | `NETWORK` | 7 | OK |
| 36 | Phòng Công nghệ mô hình | 60 | Trung tâm MHKD (`TTMHDK`) | `MODELTECH` | 9 | OK (9 chars) |
| 37 | Phòng Mô hình kinh doanh | 59 | Trung tâm MHKD (`TTMHDK`) | `BIZMODEL` | 8 | OK |
| 38 | Phòng Phân tích khách hàng cá nhân | 56 | Trung tâm PTKD (`TTPTKD`) | `RETAILAN` | 8 | MINOR CLARITY NOTE |
| 39 | Phòng Phân tích khách hàng Doanh nghiệp | 57 | Trung tâm PTKD (`TTPTKD`) | `CORPAN` | 6 | MINOR CLARITY NOTE |
| 40 | Phòng Phân tích quản trị | 58 | Trung tâm PTKD (`TTPTKD`) | `MGMTAN` | 6 | MINOR CLARITY NOTE |
| 41 | Phòng Quản lý RR&TT | 2 | Trung tâm QTCNTT (`TTQTCNTT`) | `RISK` | 4 | **RESERVED COLLISION** (see §9.3) |
| 42 | Phòng Quản lý đầu tư và đối tác | 3 | Trung tâm QTCNTT (`TTQTCNTT`) | `INVEST` | 6 | OK |
| 43 | Phòng Quản trị và CNTT tập đoàn | 1 | Trung tâm QTCNTT (`TTQTCNTT`) | `GROUPIT` | 7 | OK |
| 44 | Phòng Chính sách & Chất lượng dữ liệu | 54 | Trung tâm QTDL (`TTQTDL`) | `DATAGOV` | 7 | OK |
| 45 | Phòng Quản lý cấu trúc dữ liệu | 55 | Trung tâm QTDL (`TTQTDL`) | `DATASTR` | 7 | CLARITY NOTE (see §9.3) |
| 46 | Phòng CNTT miền Nam | 32 | Trung tâm VHDVCN (`TTVHDVCN`) | `ITSOUTH` | 7 | OK |
| 47 | Phòng CNTT miền Trung | 31 | Trung tâm VHDVCN (`TTVHDVCN`) | `ITCENT` | 6 | OK |
| 48 | Phòng Kiểm soát tác động & GPNT | 36 | Trung tâm VHDVCN (`TTVHDVCN`) | `IMPSOL` | 6 | CLARITY NOTE (see §9.3) |
| 49 | Phòng Vận hành HT CNTT | 33 | Trung tâm VHDVCN (`TTVHDVCN`) | `ITOPS` | 5 | OK |
| 50 | Phòng Kiểm thử nghiệp vụ lõi | 9 | Trung tâm ĐBCL (`TTDBCL`) | `CORETEST` | 8 | OK |
| 51 | Phòng Kiểm thử UD số | 8 | Trung tâm ĐBCL (`TTDBCL`) | `DIGTEST` | 7 | OK |
| 52 | Phòng Kiểm thử UDNB | 10 | Trung tâm ĐBCL (`TTDBCL`) | `INBTEST` | 7 | **NAME DIFF** (DB: `Phòng Kiểm thử UD nội bộ`) + CLARITY NOTE |
| 53 | Phòng Nền tảng kiểm thử | 15 | Trung tâm ĐBCL (`TTDBCL`) | `TESTPLAT` | 8 | OK |
| 54 | Phòng QLDA và TKTN | 16 | Trung tâm ĐBCL (`TTDBCL`) | `PMOTKTN` | 7 | **OPAQUE ACRONYM** (see §9.3) |
| 55 | Phòng ĐBCL DV CNTT | 12 | Trung tâm ĐBCL (`TTDBCL`) | `ITQAS` | 5 | OK |

### 9.3. Recommended Corrections & Business Clarifications (`RECOMMENDATION`)

*(No existing or proposed codes were silently changed; recommendations are listed separately for CTO review.)*

| Item | Proposed | Issue Identified | Recommended Alternative | Rationale |
|---|---|---|---|---|
| **#41** `Phòng Quản lý RR&TT` | `RISK` | Collides with system fallback risk prefix `'RISK'` (`functions.php:30921`, `ImportService.php:3366`) and omits *Tuân thủ* (Compliance). | `ITRISK` or `RISKCOMP` | Avoids reserved system namespace and reflects Risk & Compliance scope. |
| **#54** `Phòng QLDA và TKTN` | `PMOTKTN` | Mixes English (`PMO`) with opaque Vietnamese acronym (`TKTN`). | `PMO` or `PMOIMPL` (confirm `TKTN` meaning) | Improves cross-team readability and consistency with English abbreviations. |
| **#52** `Phòng Kiểm thử UDNB` (DB: `Phòng Kiểm thử UD nội bộ`) | `INBTEST` | `INB` reads as "Inbound" rather than *Nội bộ* (Internal Apps). | `INTTEST` or `INTAPPTEST` | Clearly represents Internal Application Testing; confirm canonical team name in DB. |
| **#27** `Phòng Giải pháp QTNB` | `BIZSOL` | `QTNB` (*Quản trị nội bộ*) is Internal/Corporate Admin, not general Business Solutions. | `INTSOL` or `CORPSOL` | Avoids semantic overlap with `#16 BABIZ` and `#24 BIZDATA`. |
| **#48** `Phòng Kiểm soát tác động & GPNT` | `IMPSOL` | `IMPSOL` could be read as "Implementation Solutions" instead of Impact Control & Platform Solutions. | `IMPCTRL` (or confirm `IMPSOL`) | Better reflects *Kiểm soát tác động* (Impact Control). |
| **#2** `Phòng Quản trị ứng dụng` | `APP` | Very generic; sits under Operations (`TTVHDVCN`) vs `#28 APPARC` under Platform (`TTCNNT`). | `APPOPS` or `APPADMIN` (optional) | Clarifies operational App Administration role. |
| **#20 / #21 / #45** | `BATFS`, `BACR`, `DATASTR` | Mildly opaque abbreviations (`TFS`, `CR`, `STR`). | Keep if internally standard, or document glossary | Confirm business glossary definitions (`Trade Finance & Settlement`, `Credit & Risk`, `Data Structure`). |

### 9.4. Existing Database Teams Missing from the 55-Team Input List (`VERIFIED`)

| DB `team.value` | DB `team.name` | Current Center/BLOCK (`prefix`) | Recommended Action (`RECOMMENDATION`) |
|---:|---|---|---|
| `51` | `Rủi ro Khối CNTT` | `Khối CNTT` (`CNTT`) [`BLOCK`] | Confirm whether this Team owns Security Controls; if yes, assign a prefix (e.g., `ITDIVRISK` or `CNTTRISK`). |
| `65` | `Phòng Thanh toán` | `Trung tâm Thanh toán và tài trợ thương mại - Khối Vận hành` (`KVH`) [`CENTER`, `parent_center_id = NULL`] | Assign a prefix (e.g., `PAYMENT` or `PAYOPS`) before enforcing `NOT NULL` on `team.prefix`. |

---

## 10. Security Control Code Generation Design (`RECOMMENDATION`)

### 10.1. Current Baseline vs Proposed Format

- **Existing Baseline (`VERIFIED`)**: `ce_control_library.control_id` (`VARCHAR(64) NOT NULL`, `UNIQUE KEY uk_ce_lib_control_id`) currently holds 44 `ENTERPRISE_CONTROL` (`ISO27001-*`) and **288 `SECURITY_CONTROL`** (`SC-000001` .. `SC-000380`). `CmCodeGeneratorService::nextSecurityControlCode()` (`includes/cm/CmCodeGeneratorService.php:29-88`) allocates `SC-NNNNNN` using InnoDB `SELECT ... FOR UPDATE` on `cm_code_sequences`.
- **Proposed Format (`RECOMMENDATION`)**: `{TEAM_PREFIX}-SC-{SEQUENCE}` (e.g., `CLOUD-SC-000381`, `SOC-SC-000382`).

### 10.2. Governance Decisions for `{TEAM_PREFIX}-SC-{SEQUENCE}` (`RECOMMENDATION`)

| Dimension | Technical Recommendation | Justification |
|---|---|---|
| **Sequence Scope** | **Global sequence** (`cm_code_sequences.sequence_key = 'SECURITY_CONTROL'`, 6-digit zero-padded) | Guarantees global uniqueness regardless of prefix changes/retirements; reuses the already-tested `FOR UPDATE` row lock (`tests/sc_code_governance_db_test.php:DB-10`); avoids maintaining 57+ dynamic sequence rows. |
| **Sequence Reconciliation** | Reconcile `cm_code_sequences.last_value` from `8` to `>= 380` (current max numeric suffix in `ce_control_library`) prior to enabling | Eliminates the currently verified drift (`last_value = 8` vs `SC-000380` in `ce_control_library`) that would otherwise trigger `CmConflictException` collisions on `SC-000009`..`SC-000380`. |
| **Sequence Reset** | **Never reset.** Monotonically increasing only. | Prevents historical collisions and preserves audit traceability. |
| **Deleted/Deprecated Code Reuse** | **Never reuse.** Security Controls are soft-deprecated (`approval_status = 'deprecated'`, `status = 'inactive'`), never hard-deleted (`CmCatalogService.php:1080-1180`). | Preserves referential integrity with `cm_audit_log`, `cm_control_implementations`, and `cm_risk_control_mappings`. |
| **Team Transfer / Ownership Reassignment** | **Existing `control_id` MUST remain unchanged.** | Already mandated by `CmControlOwnershipService.php:16,108,219` (`control_code_unchanged = true`). Reassigning `PRIMARY` Team Owner updates `cm_control_team_owners` (`ENDED` → `ACTIVE`) without mutating `control_id`. |
| **Concurrency Protection** | Mandatory InnoDB `SELECT ... FOR UPDATE` on `cm_code_sequences` inside the control-creation transaction + fail-closed `SELECT 1 FROM ce_control_library WHERE control_id = :code` + DB `UNIQUE KEY uk_ce_lib_control_id`. | Already proven under 10-way concurrency in `tests/sc_code_governance_db_test.php:DB-10` and `DB-11`. |
| **Imported Codes Validation** | For bulk import (`CmCatalogService::bulkImportSecurityControls`, `control-management/api/index.php:560`): if `control_id` is omitted, auto-generate `{PRIMARY_TEAM_PREFIX}-SC-{GLOBAL_SEQ}` from resolved `primary_team_id`; if explicitly supplied, validate regex `^([A-Z][A-Z0-9]{1,9}-)?SC-[0-9]{6}$`, verify prefix matches resolved Primary Team (or reject/warn), check DB uniqueness, and advance `cm_code_sequences.last_value` if imported numeric suffix exceeds it. | Prevents future sequence drift like the existing `8` vs `380` gap. |
| **Database-Level Uniqueness** | Already enforced by `UNIQUE KEY uk_ce_lib_control_id (control_id)` on `ce_control_library`. | Must remain enforced; never drop or relax. |

---

## 11. Existing Data Compatibility (`VERIFIED` Analysis + `RECOMMENDATION`)

Adopting **Option D (Hybrid Architecture)** with a new nullable-then-populated `team.prefix` column is **100% non-breaking** for all existing production data:

| Existing Asset / Relationship | Impact Assessment | Basis |
|---|---|---|
| **Existing `team.value` IDs (57 rows)** | **Zero change.** Primary keys remain intact. | `team` DDL |
| **User-to-Team (`user_to_team`, 624 rows)** | **Zero impact.** Joins on `team.value`. | `user_to_team` DDL |
| **RBAC Role Scopes (`role_scopes`, 372 `TEAM` + 8 `CENTER` + 30 `GLOBAL`)** | **Zero impact.** FKs reference `team.value` and `centers.id`, never prefix. | `role_scopes` DDL |
| **Existing Security Controls (`ce_control_library`, 288 `SC-*` + 44 `ISO27001-*`)** | **Zero impact if preserved.** Existing `SC-000001`..`SC-000380` remain valid under `uk_ce_lib_control_id` and `cm_control_team_owners` (`fk_cto_control`). Do **not** rewrite existing `control_id` values. | `ce_control_library` & `cm_control_team_owners` DDL |
| **Risk Ownership & Risk Codes (`risks`, 598 rows)** | **Zero impact.** `risks.team_id`, `risks.center_id`, and `risks.risk_code` (`{CENTER_PREFIX}-{id}`) remain untouched. | `risks` query; `includes/functions.php:30886-30925` |
| **CE / OCE Engines & Formulas** | **Zero impact.** Governance/scoring engines join on numeric `ce_control_library.id`, never parsing `team.prefix`. | Read-only verification |
| **Audit History (`team_audit_log`, `cm_audit_log`, `risk_review_snapshots`)** | **Zero impact.** All historical logs remain immutable and valid. | `team_audit_log` DDL; `includes/team_audit.php` |

---

## 12. Risks and Mitigations

| # | Risk | Severity | Mitigation |
|---|---|---|---|
| R-01 | **`cm_code_sequences` Drift (`last_value = 8` vs `SC-000380`)**: Auto-generating `SC-000009` collides with existing codes if not reconciled. | **HIGH** | Reconcile `cm_code_sequences.last_value` to `MAX(numeric suffix)` (currently `>= 380`) before enabling new SC code generation, and update bulk import to advance `last_value` on explicit imports. |
| R-02 | **Dual Team CRUD Paths (`admin/centers.php` vs legacy `admin/add_remove_values.php`)**: Legacy page can create Teams without a `prefix` or audit log. | **HIGH** | Disable or redirect Team mutations in `admin/add_remove_values.php` to `admin/centers.php` / `team_integrity.php` during implementation. |
| R-03 | **Inconsistent Center Save Endpoints (`save_center_simple.php` vs `save_center.php`)**: Active endpoint lacks explicit PHP uniqueness/sanitization checks and Center Prefix immutability guard. | **MEDIUM** | Consolidate Center save logic, add `log_center_management()` audit calls, and consider locking `centers.prefix` once Risks exist. |
| R-04 | **Missing DB Teams in 55-Team List (`value = 51`, `65`) & Name Mismatch (`#52`)**: Mapping by name during migration could fail or leave 2 Teams without prefixes. | **MEDIUM** | Key migration strictly by verified `team.value` IDs (not name strings) and obtain CTO sign-off for Teams `#51` and `#65` before migration. |
| R-05 | **Reserved Prefix Collision (`#41 RISK`)**: Using `RISK` as a Team Prefix blurs the boundary with fallback Risk codes (`RISK-{id}`). | **MEDIUM** | Replace `#41 RISK` with `ITRISK` or `RISKCOMP` prior to approval. |
| R-06 | **Semantic Drift After Ownership Transfer**: If `CLOUD-SC-000381` is later reassigned to `SECOPS`, the prefix still reads `CLOUD`. | **LOW** | Explicitly document that `{TEAM_PREFIX}` represents the **originating** Team (immutable identifier), while **current** ownership is always authoritative in `cm_control_team_owners`. |
| R-07 | **No Soft-Delete / `status` Column on `team`**: Hard-deleting a risk-free Team removes its `prefix` row, potentially allowing accidental reuse. | **MEDIUM** | Either add `team.status` (`ACTIVE`/`INACTIVE`) or maintain a `team_prefix_registry` / audit check preventing reuse of any previously issued prefix. |

---

## 13. Proposed Implementation Phases (`RECOMMENDATION` — Not Authorized Yet)

> **STRICT NOTICE**: No phase below is authorized for execution under `TEAM-PREFIX-AUDIT-01`. Execution requires explicit CTO approval of all Owner Decisions (§14).

1. **Phase 1 — Owner Decisions & Prefix Sign-Off**
   - Resolve `DEC-TP-01` through `DEC-TP-05`, finalize the 55+2 Team Prefix list (including `#41`, `#52`, `#54`, and DB Teams `#51` & `#65`).
2. **Phase 2 — Schema Migration (Isolated Staging/Test DB First)**
   - Add `team.prefix VARCHAR(20) DEFAULT NULL` + `UNIQUE KEY uk_team_prefix (prefix)`.
   - Reconcile `cm_code_sequences.last_value` (`SECURITY_CONTROL`) to `>= 380`.
   - Rollback plan: drop `uk_team_prefix` and `team.prefix` (zero impact on existing FKs or data).
3. **Phase 3 — Backfill Existing 57 Teams**
   - Populate `team.prefix` by immutable `team.value` PK inside a transaction with `team_audit_log` entries.
   - Verify 0 NULLs, 0 duplicates, 0 reserved collisions.
4. **Phase 4 — Backend, UI & Validation Hardening**
   - Add Team Prefix field + live validation (`api/validate_team_prefix.php`) to `admin/centers.php` `#teamModal` (editable on create, `readonly` on edit if immutable).
   - Enforce validation & immutability in `includes/team_integrity.php` and include `prefix` in `team_audit_snapshot()`.
   - Gate/retire Team creation in legacy `admin/add_remove_values.php`.
   - Update `CmCodeGeneratorService::nextSecurityControlCode($db, ?string $teamPrefix)` and `CmCatalogService::createControl()` / `bulkImportSecurityControls()`.
5. **Phase 5 — Verification & UAT**
   - Extend `tests/sc_code_governance_db_test.php` (concurrency, uniqueness, immutability, transfer preservation) against isolated `mbrisk_test123`.
   - Verify zero regression on Risk codes, RBAC `role_scopes`, `org_scope.php`, and CE/OCE engines.

---

## 14. Owner Decision Requests

| Decision ID | Decision Required | Options | Technical Recommendation | Owner Approval |
|---|---|---|---|---|
| DEC-TP-01 | Team Prefix architecture | A / B / C / D | **Option D (Hybrid Architecture)**: Immutable `team.value` PK + independent globally unique `team.prefix` + independent `team.center_id` (`centers.prefix` NOT inherited) | PENDING |
| DEC-TP-02 | Prefix uniqueness scope | Global / Per Center | **Global** (`UNIQUE KEY uk_team_prefix (prefix)` across all Teams, plus application-level check against `centers.prefix` and reserved words) | PENDING |
| DEC-TP-03 | Team Prefix immutability | Immutable / Editable | **Immutable** once assigned (editable only at Team creation; locked on edit and never mutated on Team rename, Center transfer, or merger) | PENDING |
| DEC-TP-04 | SC sequence scope | Global / Per Team | **Global** 6-digit sequence via existing `cm_code_sequences` (`SECURITY_CONTROL`, reconciled to `>= 380`) producing `{TEAM_PREFIX}-SC-{GLOBAL_SEQ}` | PENDING |
| DEC-TP-05 | Existing Team migration | Preserve / Remap | **Preserve** all existing `team.value` IDs, `risks.risk_code`, and 288 existing `SC-NNNNNN` Security Control codes; backfill `team.prefix` onto all 57 existing Teams (including `#51` and `#65`) without mutating historical codes | PENDING |

### Additional Sign-Off Items for Project Owner (`bacpn5 — CTO`)
- **MAP-01**: Approve replacement for `#41 RISK` (*Phòng Quản lý RR&TT*) → recommend `ITRISK` or `RISKCOMP`.
- **MAP-02**: Confirm prefixes for unclear abbreviations (`#54 PMOTKTN`, `#52 INBTEST`, `#27 BIZSOL`, `#48 IMPSOL`) and confirm canonical DB name for `team.value = 10` (*Phòng Kiểm thử UD nội bộ* vs *UDNB*).
- **MAP-03**: Confirm prefix assignment (or exclusion) for the 2 existing DB Teams not in the 55-team list: `team.value = 51` (*Rủi ro Khối CNTT*) and `team.value = 65` (*Phòng Thanh toán*).

---

*End of Audit Report (`TEAM-PREFIX-AUDIT-01`). No code, schema, database records, or configurations were modified. Awaiting Project Owner decision.*
