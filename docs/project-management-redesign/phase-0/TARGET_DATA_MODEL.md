# Phase 0 — Target Data Model & ERD

**Status:** PROPOSED. No migrations created. All new tables are marked **PROPOSED**; reused tables are marked REUSED.

---

## 1. Logical Entities

### 1.1 Enterprise Control Catalog (shared master)

| Entity | Table | Status |
|---|---|---|
| Control master | `ce_control_library` | REUSED (extend with `control_family`, `control_code_alt`) |
| Control version history | `control_catalog_version` | **PROPOSED** (append-only) |
| Control assignment | `control_assignment` | **PROPOSED** |
| Control supporting teams | `control_supporting_team` | **PROPOSED** |
| Control measure | `control_measure` | **PROPOSED** |
| Measure assignment | `measure_assignment` | **PROPOSED** |
| Measure supporting teams | `measure_supporting_team` | **PROPOSED** |

### 1.2 Project Control layer (per-project instances)

| Entity | Table | Status |
|---|---|---|
| Project control | `project_control` | **PROPOSED** |
| Project measure | `project_measure` | **PROPOSED** |
| Project measure supporting teams | `project_measure_supporting_team` | **PROPOSED** |
| Project measure evidence | `project_measure_evidence` | **PROPOSED** |
| Project measure validation | `project_measure_validation` | **PROPOSED** |

### 1.3 Reused existing entities

| Entity | Table | Status |
|---|---|---|
| Project | `projects` | REUSED |
| Risk | `risks` / `risk_scoring` | REUSED |
| Project↔Risk | `project_risks` | REUSED (must fix C-01) |
| Risk↔Control OCE | `risk_control_effectiveness` | REUSED (canonical CE input) |
| Findings/remediation/retest | `project_findings` / `project_finding_remediations` / `project_finding_retests` | REUSED |
| Files | `files` | REUSED (evidence) |
| Team / Center / Role | `team` / `centers` / `user_business_roles` | REUSED |
| Audit | `audit_log` | REUSED (see L-03) |

---

## 2. Proposed Table Definitions

### `control_catalog_version`
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| control_id | varchar(64) | FK → ce_control_library.control_id |
| version | int | monotonic per control |
| title | varchar(255) | snapshot |
| description | text | snapshot |
| implementation_guidance | text | snapshot |
| changed_by / changed_at | | |
- UNIQUE (control_id, version).

### `control_assignment`
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| control_id | varchar(64) | FK → ce_control_library.control_id |
| primary_team_id | int NOT NULL | FK → team.value |
| primary_center_id | int NOT NULL | FK → centers.id (derived) |
| assignment_source | enum('excel_import','manual') | |
| version | int | |
| is_active | tinyint | current pointer |
| created_by/updated_by/timestamps | | |

- UNIQUE (control_id, version); current row = is_active=1 (enforced in service / partial index).
- **No ON DELETE CASCADE** to team/center (retain history — see §5).

### `control_supporting_team`
| Field | Type | Notes |
|---|---|---|
| control_assignment_id | bigint | FK → control_assignment.id |
| team_id | int | FK → team.value |
| center_id | int | derived |
- PK (control_assignment_id, team_id).

### `control_measure`
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| control_id | varchar(64) | FK → ce_control_library.control_id |
| code | varchar(64) | unique measure code |
| name | varchar(255) | Excel "Details" |
| description | text | Excel "Mô tả biện pháp" |
| version / is_active / timestamps | | |
- UNIQUE (control_id, code).

### `measure_assignment`
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| measure_id | bigint | FK → control_measure.id |
| primary_team_id | int NOT NULL | FK → team.value |
| primary_center_id | int NOT NULL | derived |
| assignment_source | enum('inherited','overridden') | **key flag** |
| version / is_active / timestamps | | |
- UNIQUE (measure_id, version).

### `measure_supporting_team`
| Field | Type | Notes |
|---|---|---|
| measure_assignment_id | bigint | FK → measure_assignment.id |
| team_id | int | |
| center_id | int | |
- PK (measure_assignment_id, team_id).

### `project_control`
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| project_id | int | FK → projects.value (CASCADE) |
| control_id | varchar(64) | FK → ce_control_library.control_id |
| catalog_version | int | snapshot |
| control_snapshot | json | snapshot code/title/family/type |
| applicability | enum('recommended','selected','added','not_applicable') | |
| applicability_justification | text | |
| applicability_approved_by/at | | |
| primary_team_id | int | project-level (inherited/overridden) |
| assignment_source | enum('inherited','overridden') | |
| created_by/timestamps | | |
- UNIQUE (project_id, control_id). Index (project_id), (control_id).

### `project_measure`
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| project_id | int | FK → projects.value (CASCADE) |
| project_control_id | bigint | FK → project_control.id |
| control_measure_id | bigint NULL | FK → control_measure.id (nullable for project-specific measures) |
| measure_snapshot | json | snapshot |
| primary_team_id | int | FK → team.value |
| primary_center_id | int | derived |
| assignment_source | enum('inherited','overridden') | |
| responsible_user_id | int | accountable person |
| start_date / due_date | date | |
| status | enum('not_started','in_progress','implemented','validated','failed_validation','blocked','closed') | |
| progress_percent | tinyint | |
| implementation_note | text | |
| created_by/timestamps | | |
- Index (project_id), (project_control_id), (status), (due_date).

### `project_measure_supporting_team`
- PK (project_measure_id, team_id).

### `project_measure_evidence`
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| project_measure_id | bigint | FK → project_measure.id |
| file_id | int | FK → files.id |
| evidence_type | enum | |
| description | text | |
| uploaded_by/at | | |
| is_current | tinyint | |
- Index (project_measure_id).

### `project_measure_validation`
| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| project_measure_id | bigint | FK → project_measure.id |
| result | enum('passed','failed') | |
| validator_user_id | int | SoD (≠ owner) |
| validated_at | datetime | |
| notes | text | |
| oce_evidence | json | optional OCE proposal |
- Index (project_measure_id).

---

## 3. Cardinality & Relationships

```mermaid
erDiagram
    CE_CONTROL_LIBRARY ||--o{ CONTROL_CATALOG_VERSION : "control_id"
    CE_CONTROL_LIBRARY ||--o{ CONTROL_ASSIGNMENT : "control_id"
    CE_CONTROL_LIBRARY ||--o{ CONTROL_MEASURE : "control_id"
    CE_CONTROL_LIBRARY ||--o{ PROJECT_CONTROL : "control_id"

    CONTROL_ASSIGNMENT ||--o{ CONTROL_SUPPORTING_TEAM : ""
    TEAM ||--o{ CONTROL_ASSIGNMENT : "primary_team_id"
    CENTERS ||--o{ CONTROL_ASSIGNMENT : "primary_center_id"

    CONTROL_MEASURE ||--o{ MEASURE_ASSIGNMENT : "measure_id"
    TEAM ||--o{ MEASURE_ASSIGNMENT : "primary_team_id"
    MEASURE_ASSIGNMENT ||--o{ MEASURE_SUPPORTING_TEAM : ""

    PROJECTS ||--o{ PROJECT_CONTROL : "project_id CASCADE"
    PROJECTS ||--o{ PROJECT_MEASURE : "project_id CASCADE"
    PROJECT_CONTROL ||--o{ PROJECT_MEASURE : "project_control_id"
    CONTROL_MEASURE ||--o{ PROJECT_MEASURE : "control_measure_id (nullable)"

    PROJECT_MEASURE ||--o{ PROJECT_MEASURE_EVIDENCE : ""
    PROJECT_MEASURE ||--o{ PROJECT_MEASURE_VALIDATION : ""
    PROJECT_MEASURE ||--o{ PROJECT_MEASURE_SUPPORTING_TEAM : ""
    PROJECT_MEASURE_VALIDATION ||--o{ PROJECT_FINDINGS : "source_type=control_measure_validation"

    PROJECTS ||--o{ PROJECT_RISKS : "project_id"
    RISKS ||--o{ PROJECT_RISKS : "risk_id (needs FK)"
    RISKS ||--o{ RISK_CONTROL_EFFECTIVENESS : "risk_id"
    CE_CONTROL_LIBRARY ||--o{ RISK_CONTROL_EFFECTIVENESS : "control identity"
```

---

## 4. PK / FK Strategy

- **Surrogate PKs** (bigint auto-inc) on all new tables; natural keys enforced via UNIQUE constraints.
- **FKs:**
  - `project_control.project_id` / `project_measure.project_id` → `projects.value` **ON DELETE CASCADE** only after the H-01 archive/soft-delete remediation is in place (or use RESTRICT + explicit soft-delete). Recommended: **soft-delete projects**, so use `ON DELETE RESTRICT` for new tables and explicit archive.
  - Assignment tables (`control_assignment`, `measure_assignment`) → team/center use **NO CASCADE** (or `RESTRICT`) to preserve history (Scenario 7).
  - `project_measure_evidence.file_id` → `files.id` RESTRICT.
  - **Add the missing FK on `project_risks.risk_id`** (C-01 remediation) or a documented retention-safe equivalent.
- **Control identity:** `ce_control_library.control_id` (varchar) is the canonical key; `project_control`/`control_assignment`/`control_measure` reference it by varchar. `risk_control_effectiveness.control_id` is int (`framework_controls.id`) — a **mapping** from `ce_control_library.control_id` → `framework_controls.id` must be established (Decision D-08) so project controls can produce OCE rows.

---

## 5. Soft-Delete / Archive Strategy

- **Projects:** soft-delete (archive) — no hard delete when child security records exist (H-01).
- **Control catalog:** `is_active`/`lifecycle_status` soft-deactivation; versions retained.
- **Assignments:** append-only (`version` + `is_active`) — never overwrite; historical rows retained (Scenario 7).
- **Project measures/evidence/validation:** soft-delete / archive; never hard-delete (evidence retention).

---

## 6. Snapshot / Versioning Strategy

- **Control master:** `control_catalog_version` append-only (Scenario 6).
- **Project adoption:** `project_control.control_snapshot` (JSON) + `catalog_version`; `project_measure.measure_snapshot` + measure version.
- **Assignments:** versioned rows; history table or `is_active` pointer.

---

## 7. Transaction Boundaries

| Operation | Boundary |
|---|---|
| Create Project Control + inherit assignment | single transaction |
| Create Project Measure + inherit assignment | single transaction |
| Override Primary Team (control or measure) | single transaction + history + audit |
| Cascade parent-team change to inherited measures | single transaction (all inherited measures + history) |
| Measure validation → finding | transaction (validation + idempotent finding) |
| Evidence upload | transaction (file + evidence row) |
| **Project↔Risk create+link (existing)** | **must become transactional (C-01)** |
| **Assessment generation (existing)** | **must become transactional (H-03)** |
| **CE recompute** | compute-only (pure math); persist via existing `ce_upsert_control_effectiveness` + score persist (already transactional in existing path) |

---

## 8. Index Strategy

- Every FK column indexed.
- `project_measure(due_date)`, `(project_id, status)` for overdue/portfolio queries.
- `control_assignment(control_id, is_active)` for current-assignment lookup.
- `project_control(project_id, applicability)` for applicability filters.

---

## 9. Explicit non-goals

- No second CE engine or CE calculation table (CE is computed-only, never stored — per `ce_control_normalization.php` principle).
- No duplication of the Control master into a project-only catalog.
- No hard-delete of historical Control/Measure/Evidence/Assignment data.
