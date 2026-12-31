# Phase 0 — Project Control Management Specification

**Status:** TARGET SPECIFICATION (PROPOSED). No implementation performed.

This document specifies the **project-specific control implementation layer**: Applicable Controls, Project Control, Project Measures, team assignment, implementation workflow, evidence, validation, and finding integration. It implements the business requirement that "The Control Catalog is shared master data; Project Control and Project Measure records represent implementation instances for individual Projects" and that changing one Project never changes another or the shared Catalog.

---

## 1. Principles

1. **Shared Catalog vs Project instance separation.** The enterprise `ce_control_library` (and its assignment/measures) is shared master data. Project Control and Project Measure are **instance** records that reference (and snapshot) the catalog.
2. **No cross-project leakage.** Every project record carries `project_id`; every query filters by it; every permission check is project-scoped.
3. **Snapshot on adoption.** A Project Control snapshots the catalog version and relevant fields so later catalog edits do not alter project history.
4. **CE via canonical engine only.** Project implementation state ultimately produces per-risk OCE in `risk_control_effectiveness`, feeding the single `compute_ce_pipeline()` (see `RISK_CONTROL_CE_INTEGRATION.md`).

---

## 2. Applicable Controls

### 2.1 Workflow
1. **Recommend** — derive candidate Controls from the Project's organizational context and scope: `centers` (block/center), `team`, `project_security_profiles` (WEB-INTERNET/MOBILE/API/DATA-SENSITIVE/AI/THIRD-PARTY), security classification, and framework (ISO 27001:2022). A new `recommend_controls_for_project(project_id)` service computes a ranked candidate set.
2. **Select** — user manually selects from recommendations.
3. **Add outside recommendation** — user may add any catalog Control not in the recommendation list (justification optional).
4. **Mark Not Applicable** — user marks a Control Not Applicable with mandatory justification (Decision D-07).
5. **Approval** — Not-Applicable and final applicability require approval (separate approver; SoD — Decision D-07).

### 2.2 PROPOSED entity — `project_control`
| Field | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `project_id` | int | FK → `projects.value` (CASCADE) |
| `control_id` | varchar(64) | FK → `ce_control_library.control_id` |
| `catalog_version` | int | snapshot of catalog version at adoption |
| `control_snapshot` | json | snapshot of code/title/family/type at adoption |
| `applicability` | enum('recommended','selected','added','not_applicable') | |
| `applicability_justification` | text | required when `not_applicable` |
| `applicability_approved_by` / `_at` | int / datetime | |
| `created_by` / `created_at` / `updated_at` | | |

- **Unique:** `(project_id, control_id)`.

---

## 3. Project Measures (implementation instances)

A Project Measure is the **project-specific instance** of a catalog `control_measure`, with project-level teams, progress, evidence, and validation.

### 3.1 PROPOSED entity — `project_measure`
| Field | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `project_id` | int | FK → `projects.value` (CASCADE) |
| `project_control_id` | bigint | FK → `project_control.id` |
| `control_measure_id` | bigint | FK → `control_measure.id` (nullable — allows project-specific measures) |
| `measure_snapshot` | json | snapshot of measure name/description at creation |
| `primary_team_id` | int | FK → `team.value` |
| `primary_center_id` | int | derived |
| `assignment_source` | enum('inherited','overridden') | inherited from Project Control assignment, or overridden |
| `responsible_user_id` | int | accountable person |
| `start_date` / `due_date` | date | |
| `status` | enum('not_started','in_progress','implemented','validated','failed_validation','blocked','closed') | |
| `progress_percent` | tinyint | 0–100 |
| `implementation_note` | text | |
| `created_by` / `created_at` / `updated_at` | | |

### 3.2 PROPOSED entity — `project_measure_supporting_team`
| Field | Type | Notes |
|---|---|---|
| `project_measure_id` | bigint | FK → `project_measure.id` |
| `team_id` | int | FK → `team.value` |
| `center_id` | int | derived |

---

## 4. Project team assignment (inheritance + override)

- A Project Control inherits the enterprise Control Assignment's Primary Team by default; it may override per-project (Scenario 5 — Project 937 overriding to Team F does not affect Project 938 or the Catalog).
- A Project Measure inherits the **Project Control's** Primary Team by default; may override.
- `assignment_source` (inherited/overridden) is recorded at both Project Control and Project Measure level.
- Override at project level **never** mutates the shared Catalog assignment or another Project.

---

## 5. Implementation workflow

1. Create/select Applicable Controls → generate Project Measures from catalog Measures (or add project-specific Measures).
2. Assign Primary/Supporting teams and responsible person (default inherited; override allowed with audit).
3. Set start/due dates, status, progress.
4. Record Evidence.
5. Validate Measure (pass → `validated`; fail → `failed_validation` + Finding).
6. Progress and deadlines tracked; overdue surfaced in portfolio/dashboard.
7. Completion drives (indirectly) the risk's OCE through the canonical CE mechanism — **never** a direct, uncontrolled CE write.

---

## 6. Evidence

### 6.1 PROPOSED entity — `project_measure_evidence`
| Field | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `project_measure_id` | bigint | FK → `project_measure.id` |
| `file_id` | int | FK → `files` (reuse SimpleRisk file store) |
| `evidence_type` | enum('document','screenshot','log','report','other') | |
| `description` | text | |
| `uploaded_by` / `uploaded_at` | int / datetime | |
| `is_current` | tinyint | latest evidence marker |

- Evidence upload reuses the existing `upload_compliance_files()` storage path/pattern (with its file-type/size/access hardening from `RBAC_SECURITY_DESIGN.md`).
- Evidence is **project-scoped**; access is restricted to project scope + role (Decision D-13).

---

## 7. Validation

### 7.1 PROPOSED entity — `project_measure_validation`
| Field | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `project_measure_id` | bigint | FK → `project_measure.id` |
| `result` | enum('passed','failed') | |
| `validator_user_id` | int | **separate from owner (SoD)** |
| `validated_at` | datetime | |
| `notes` | text | |
| `oce_evidence` | json | optional proposed OCE for the related control |

- Validation is a distinct step from implementation and from CE effectiveness (per §4.5 requirement: do not equate implementation = validation = effective control = risk elimination).
- A Measure Owner **cannot** validate their own measure (SoD — see `RBAC_SECURITY_DESIGN.md`).

---

## 8. Finding integration

- A failed validation (`result='failed'`) creates a `project_findings` row (reuse the existing findings entity) with `source_type='control_measure_validation'`, `source_id=validation.id`, and `control_id`/`risk_id` provenance as applicable.
- Remediation/retest reuse the existing `project_finding_remediations`/`project_finding_retests` workflow.
- This mirrors the existing `compliance_assignment_finalize()` → `compliance_finding_from_result()` idempotency pattern (source-key idempotency).

---

## 9. Project-level history

- Every Project Control / Project Measure / Evidence / Validation change is versioned or audited.
- Adopted-catalog snapshots (`control_snapshot`, `measure_snapshot`, `catalog_version`) ensure historical records remain accurate after catalog changes (Scenario 6).
- Deletion is **soft** (archive), never hard, for project control/measure/evidence/validation records (Decision D-05 + H-01 remediation).

---

## 10. Relationship to the seven scenarios (Workstream D)

| Scenario | Covered by | Expected behavior |
|---|---|---|
| 1 Normal inheritance | §2/§4 | Measure inherits Primary Team; source = INHERITED |
| 2 Measure override | §4 | Measure overrides; parent Control unchanged |
| 3 Parent team changes | §5.2 (catalog) | inherited measures follow; overridden stay |
| 4 Supporting team changes | §5.2 | measure supporting teams independent |
| 5 Multiple projects | §1/§4 | project override isolated from catalog + other projects |
| 6 Catalog update after adoption | §2 snapshot | project history/evidence remain accurate |
| 7 Team deactivation | CONTROL_CATALOG_SPECIFICATION §5.3 | history readable; controlled reassignment |
