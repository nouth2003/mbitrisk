# 05 — Proposed Database Design (`cm_*` + Controlled Extensions)

**Note:** This is a **Design Specification ONLY**. No SQL migration files are created or executed in this phase.

---

## 1. Controlled Extensions to Existing Tables

### 1.1 `ce_control_library` (`EXTEND` — Existing Table)
Preserve existing `id` (`INT PK`), `control_id` (`VARCHAR(64) UNI`), and all 37 active rows. Proposed additive columns:
- `control_objective TEXT NULL` — formal enterprise control objective.
- `version INT UNSIGNED NOT NULL DEFAULT 1` — catalog version number.
- `approved_by INT UNSIGNED NULL`, `approved_at DATETIME NULL` — governance approval metadata.

### 1.2 `risk_control_effectiveness` (`REUSE` / Optional `EXTEND`)
Existing table remains the CE Pipeline input. Optional additive traceability columns (zero impact on existing queries):
- `cm_risk_control_assessment_id INT UNSIGNED NULL` (indexed) — links synced row back to approved `cm_risk_control_assessments.id`.
- `sync_hash CHAR(64) NULL` — SHA-256 idempotency hash of synced payload.

---

## 2. New Proposed Tables (`cm_*` Prefix, InnoDB, `utf8mb4_unicode_ci`)

### 2.1 `cm_measure_catalog` (NEW)
Standardized reusable Control Measure catalog.
- `id INT UNSIGNED AUTO_INCREMENT PK`
- `measure_code VARCHAR(64) NOT NULL UNIQUE`
- `measure_name VARCHAR(255) NOT NULL`
- `description TEXT NULL`
- `measure_type ENUM('preventive','detective','corrective','directive') NOT NULL DEFAULT 'preventive'`
- `assessment_template_json JSON NULL`
- `version INT UNSIGNED NOT NULL DEFAULT 1`
- `status ENUM('draft','active','deprecated') NOT NULL DEFAULT 'draft'`
- `created_by INT UNSIGNED NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, `updated_by INT UNSIGNED NULL`, `updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP`

### 2.2 `cm_control_measure_map` (NEW)
Many-to-many Control ↔ Measure mapping carrying weights & criticality.
- `id INT UNSIGNED AUTO_INCREMENT PK`
- `library_control_id INT NOT NULL` (FK → `ce_control_library(id)`)
- `measure_id INT UNSIGNED NOT NULL` (FK → `cm_measure_catalog(id)`)
- `is_mandatory TINYINT(1) NOT NULL DEFAULT 0`
- `criticality ENUM('normal','high','critical') NOT NULL DEFAULT 'normal'`
- `weight_l DECIMAL(6,4) NOT NULL DEFAULT 1.0000` (check `>= 0`)
- `weight_i DECIMAL(6,4) NOT NULL DEFAULT 1.0000` (check `>= 0`)
- `gate_cap_l DECIMAL(5,4) NULL` (`PROPOSED – BUSINESS APPROVAL REQUIRED`)
- `gate_cap_i DECIMAL(5,4) NULL` (`PROPOSED – BUSINESS APPROVAL REQUIRED`)
- `effective_from DATE NOT NULL`, `effective_to DATE NULL`
- `version INT UNSIGNED NOT NULL DEFAULT 1`
- `UNIQUE KEY uq_cm_cmm (library_control_id, measure_id, version)`
- `KEY idx_cm_cmm_measure (measure_id)`

### 2.3 `cm_control_implementations` (NEW)
Scoped deployment of a Control.
- `id INT UNSIGNED AUTO_INCREMENT PK`
- `library_control_id INT NOT NULL` (FK → `ce_control_library(id)`)
- `scope_type ENUM('ORGANIZATION','CENTER','TEAM','SYSTEM','APPLICATION') NOT NULL`
- `scope_id INT UNSIGNED NOT NULL` (maps to `0` for ORG, `centers.id`, `team.value`, `assets.id`, or `projects.value`)
- `primary_team_id INT UNSIGNED NOT NULL` (validated against `team.value`)
- `supporting_team_ids_json JSON NULL` (or normalized `cm_implementation_teams` child table matching MVP pattern — recommended normalized child table for relational integrity)
- `framework_control_id INT NULL` (bridge to canonical `framework_controls.id` required by `risk_control_effectiveness.control_id`)
- `status ENUM('planned','active','suspended','retired') NOT NULL DEFAULT 'active'`
- `assessment_cycle ENUM('monthly','quarterly','semi_annual','annual') NOT NULL DEFAULT 'quarterly'`
- `version INT UNSIGNED NOT NULL DEFAULT 1`
- `created_by`, `created_at`, `updated_by`, `updated_at`
- `UNIQUE KEY uq_cm_impl_scope (library_control_id, scope_type, scope_id)`
- `KEY idx_cm_impl_team (primary_team_id)`

### 2.4 `cm_implementation_measures` (NEW)
Concrete Measure instance within a Control Implementation.
- `id INT UNSIGNED AUTO_INCREMENT PK`
- `implementation_id INT UNSIGNED NOT NULL` (FK → `cm_control_implementations(id) ON DELETE CASCADE`)
- `measure_id INT UNSIGNED NOT NULL` (FK → `cm_measure_catalog(id)`)
- `applicability ENUM('applicable','not_applicable') NOT NULL DEFAULT 'applicable'`
- `is_mandatory TINYINT(1) NOT NULL DEFAULT 0`
- `owner_team_id INT UNSIGNED NOT NULL`
- `primary_team_mode ENUM('INHERITED','OVERRIDDEN') NOT NULL DEFAULT 'INHERITED'`
- `implementation_status ENUM('planned','implemented','validated','exception','not_implemented') NOT NULL DEFAULT 'planned'`
- `exception_id INT UNSIGNED NULL` (optional reference to `document_exceptions.id`)
- `UNIQUE KEY uq_cm_im (implementation_id, measure_id)`
- `KEY idx_cm_im_team (owner_team_id)`

### 2.5 `cm_measure_assessments` (NEW — Append-Only History)
Period-scoped assessment per Implementation Measure. Never overwrites prior periods.
- `id INT UNSIGNED AUTO_INCREMENT PK`
- `implementation_measure_id INT UNSIGNED NOT NULL` (FK → `cm_implementation_measures(id)`)
- `assessment_period VARCHAR(32) NOT NULL` (e.g. `2026-Q4`)
- `de_percent DECIMAL(5,4) NULL` (informational only; never enters CE math)
- `oce_l DECIMAL(5,4) NULL` (validated against CE buckets or `[0, 0.9]`)
- `oce_i DECIMAL(5,4) NULL`
- `assessment_state ENUM('NOT_ASSESSED','NOT_IMPLEMENTED','FAILED','NOT_APPLICABLE','APPROVED_EXCEPTION','VALIDATED') NOT NULL DEFAULT 'NOT_ASSESSED'`
- `workflow_status ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft'`
- `evidence_summary TEXT NULL`, `evidence_file_ids_json JSON NULL`
- `assessor_id INT UNSIGNED NOT NULL`, `approver_id INT UNSIGNED NULL`, `approved_at DATETIME NULL`
- `methodology_version VARCHAR(32) NOT NULL DEFAULT 'oce_v1'`
- `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- `KEY idx_cm_ma_period (implementation_measure_id, assessment_period, workflow_status)`

### 2.6 `cm_control_assessments` (NEW — Append-Only History)
Aggregated Control Implementation OCE for a period.
- `id INT UNSIGNED AUTO_INCREMENT PK`
- `implementation_id INT UNSIGNED NOT NULL` (FK → `cm_control_implementations(id)`)
- `assessment_period VARCHAR(32) NOT NULL`
- `weighted_oce_l DECIMAL(5,4) NOT NULL`, `weighted_oce_i DECIMAL(5,4) NOT NULL`
- `gate_l DECIMAL(5,4) NULL`, `gate_i DECIMAL(5,4) NULL`
- `gate_triggered_measure_ids_json JSON NULL`
- `final_oce_l DECIMAL(5,4) NOT NULL`, `final_oce_i DECIMAL(5,4) NOT NULL`
- `workflow_status ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft'`
- `formula_version VARCHAR(32) NOT NULL DEFAULT 'oce_weighted_gate_v1'`
- `valid_until DATE NULL`
- `approved_by INT UNSIGNED NULL`, `approved_at DATETIME NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`
- `KEY idx_cm_ca_impl_period (implementation_id, assessment_period, workflow_status)`

### 2.7 `cm_risk_control_mappings` (NEW)
Risk-level binding to a Control Implementation.
- `id INT UNSIGNED AUTO_INCREMENT PK`
- `risk_id INT NOT NULL` (validated against `risks.id`)
- `library_control_id INT NOT NULL` (FK → `ce_control_library(id)`)
- `implementation_id INT UNSIGNED NOT NULL` (FK → `cm_control_implementations(id)`)
- `stage ENUM('current','target') NOT NULL DEFAULT 'current'`
- `applicability ENUM('applicable','not_applicable') NOT NULL DEFAULT 'applicable'`
- `coverage_l DECIMAL(5,4) NOT NULL DEFAULT 1.0000`
- `coverage_i DECIMAL(5,4) NOT NULL DEFAULT 1.0000`
- `justification TEXT NULL`
- `workflow_status ENUM('draft','submitted','approved','rejected') NOT NULL DEFAULT 'draft'`
- `approved_by INT UNSIGNED NULL`, `approved_at DATETIME NULL`
- `created_by`, `created_at`, `updated_at`
- `UNIQUE KEY uq_cm_rcm (risk_id, implementation_id, stage)`
- `KEY idx_cm_rcm_risk (risk_id, stage)`

### 2.8 `cm_risk_control_assessments` (NEW — Append-Only History)
Immutable Risk-level OCE snapshot synced to `risk_control_effectiveness`.
- `id INT UNSIGNED AUTO_INCREMENT PK`
- `risk_control_mapping_id INT UNSIGNED NOT NULL` (FK → `cm_risk_control_mappings(id)`)
- `control_assessment_id INT UNSIGNED NOT NULL` (FK → `cm_control_assessments(id)`)
- `impl_oce_l DECIMAL(5,4) NOT NULL`, `impl_oce_i DECIMAL(5,4) NOT NULL`
- `coverage_l DECIMAL(5,4) NOT NULL`, `coverage_i DECIMAL(5,4) NOT NULL`
- `applied_oce_l DECIMAL(5,4) NOT NULL`, `applied_oce_i DECIMAL(5,4) NOT NULL`
- `workflow_status ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft'`
- `methodology_version VARCHAR(32) NOT NULL DEFAULT 'oce_risk_v1'`
- `synced_rce_id INT NULL` (traceability to `risk_control_effectiveness.id`)
- `synced_at DATETIME NULL`
- `approved_by INT UNSIGNED NULL`, `approved_at DATETIME NULL`, `created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`

---

## 3. Transaction & Concurrency Design

- **Optimistic Locking:** Every mutable entity (`cm_measure_assessments`, `cm_control_assessments`, `cm_risk_control_mappings`) uses `version` or `workflow_status` guard in `WHERE id = :id AND workflow_status = 'submitted'` inside a single InnoDB transaction to prevent double-approval / TOCTOU races.
- **Idempotent CE Sync:** Syncing an approved `cm_risk_control_assessments` row into `risk_control_effectiveness` computes `sync_hash`, executes `INSERT ... ON DUPLICATE KEY UPDATE` on `(risk_id, control_id, status)` within the approval transaction, then enqueues/invokes existing `ce_recalculate_risk` (`compute_ce_pipeline()`).
