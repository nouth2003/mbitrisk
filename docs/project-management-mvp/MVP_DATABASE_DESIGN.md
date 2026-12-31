# Project Management MVP — Database Design

**Migration File:** `database/migrations/142_mvp_project_controls.sql`  
**Strategy:** Additive-only (`CREATE TABLE IF NOT EXISTS`), `InnoDB`, `utf8mb4_unicode_ci`.

## 1. Entity Relationship Diagram

```text
projects.value (shared, read-only)   risks.id (shared, read-only)   ce_control_library.control_id (shared, read-only)
       │                                    │                              │
       └──────────────┬─────────────────────┘                              │
                      ▼ (validated in service layer)                       ▼ (snapshot + reference)
          [mvp_project_risk_controls]
             │                    │
             │ ON DELETE CASCADE  │ ON DELETE CASCADE
             ▼                    ▼
[mvp_project_control_teams]   [mvp_project_control_measures]
                                      │
                                      │ ON DELETE CASCADE
                                      ▼
                          [mvp_project_measure_teams]

[mvp_project_control_audit]  (standalone append-only MVP audit table)
```

## 2. Table Specifications

### 2.1 `mvp_project_risk_controls`
- `id` `INT UNSIGNED AUTO_INCREMENT PK`
- `project_id` `INT UNSIGNED NOT NULL`
- `risk_id` `INT UNSIGNED NOT NULL`
- `control_source` `ENUM('LIBRARY','PROJECT_LOCAL') NOT NULL`
- `library_control_id` `VARCHAR(64) NULL` (populated only for `LIBRARY`)
- `control_code` `VARCHAR(64) NOT NULL`
- `control_name` `VARCHAR(255) NOT NULL`
- `control_description` `TEXT NULL`
- `framework` `VARCHAR(128) NULL`
- `snapshot_json` `TEXT NULL` (immutable JSON snapshot of library control attributes at assignment time)
- `status` `VARCHAR(32) NOT NULL DEFAULT 'active'`
- `created_by`, `created_at`, `updated_by`, `updated_at`
- **Unique key:** `uq_mvp_prc (project_id, risk_id, control_code)` (prevents duplicate assignments)
- **Indexes:** `idx_mvp_prc_project (project_id)`, `idx_mvp_prc_risk (risk_id)`

### 2.2 `mvp_project_control_teams`
- `id` `INT UNSIGNED AUTO_INCREMENT PK`
- `project_risk_control_id` `INT UNSIGNED NOT NULL` (FK `fk_mvp_pct_control` → `mvp_project_risk_controls(id) ON DELETE CASCADE`)
- `team_id` `INT UNSIGNED NOT NULL` (validated against `team.value`)
- `assignment_type` `ENUM('PRIMARY','SUPPORTING') NOT NULL`
- `created_by`, `created_at`
- **Unique key:** `uq_mvp_pct_team (project_risk_control_id, team_id)` (prevents duplicate team & PRIMARY/SUPPORTING overlap)

### 2.3 `mvp_project_control_measures`
- `id` `INT UNSIGNED AUTO_INCREMENT PK`
- `project_risk_control_id` `INT UNSIGNED NOT NULL` (FK `fk_mvp_pcm_control` → `mvp_project_risk_controls(id) ON DELETE CASCADE`)
- `measure_name` `VARCHAR(255) NOT NULL`
- `measure_description` `TEXT NULL`
- `primary_team_mode` `ENUM('INHERITED','OVERRIDDEN') NOT NULL DEFAULT 'INHERITED'`
- `status` `VARCHAR(32) NOT NULL DEFAULT 'draft'`
- `sort_order` `INT NOT NULL DEFAULT 0`
- `created_by`, `created_at`, `updated_by`, `updated_at`
- **Index:** `idx_mvp_pcm_control (project_risk_control_id)`

### 2.4 `mvp_project_measure_teams`
- `id` `INT UNSIGNED AUTO_INCREMENT PK`
- `project_control_measure_id` `INT UNSIGNED NOT NULL` (FK `fk_mvp_pmt_measure` → `mvp_project_control_measures(id) ON DELETE CASCADE`)
- `team_id` `INT UNSIGNED NOT NULL` (validated against `team.value`)
- `assignment_type` `ENUM('PRIMARY','SUPPORTING') NOT NULL`
- `created_by`, `created_at`
- **Unique key:** `uq_mvp_pmt_team (project_control_measure_id, team_id)` (prevents duplicate team & PRIMARY/SUPPORTING overlap)

### 2.5 `mvp_project_control_audit`
- `id` `BIGINT/INT UNSIGNED AUTO_INCREMENT PK`
- `project_id` `INT UNSIGNED NULL`
- `risk_id` `INT UNSIGNED NULL`
- `object_type` `VARCHAR(32) NOT NULL` (`control` | `measure`)
- `object_id` `INT UNSIGNED NULL`
- `action` `VARCHAR(64) NOT NULL`
- `actor_user_id` `INT UNSIGNED NULL`
- `before_state` `TEXT NULL` (JSON)
- `after_state` `TEXT NULL` (JSON)
- `created_at` `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- **Indexes:** `idx_mvp_audit_project (project_id)`, `idx_mvp_audit_object (object_type, object_id)`

## 3. Foreign Key & Isolation Policy

- **Internal FKs only:** All foreign keys are strictly between `mvp_*` tables (`ON DELETE CASCADE`).
- **No FKs to shared core tables** (`projects`, `risks`, `team`, `centers`, `ce_control_library`, `user`) so existing delete/retention workflows never fail or get blocked by MVP rows.
- **Transactional writes:** Team assignment updates, primary team cascade to inherited measures, override, and inheritance restoration execute inside PDO transactions.
