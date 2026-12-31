# Phase 0 — Control Catalog Specification

**Status:** TARGET SPECIFICATION (PROPOSED — no implementation performed).

This document specifies the **enterprise Control Catalog** layer: Control Master, Control Assignment (Primary/Supporting teams), Control Measures, and the inheritance/override rules. It addresses the Excel business structure (Sheet 1 "Control Assignment", Sheet 2 "Control Details") and Decisions D-01…D-07 in the Architecture Decision Register.

> All tables/fields below are **PROPOSED**. Existing tables that are reused are marked REUSED. Nothing has been created.

---

## 1. Control Master

### 1.1 Decision
**Reuse and extend the existing `ce_control_library` table as the shared Control master** (Decision D-01, option A/C hybrid). The Excel "Control Code" maps to a control identity key; "Control Family" maps to a new family/classification dimension; "Tên Control" maps to the localized title.

### 1.2 Existing fields reused (REUSED — `ce_control_library`)
| Excel / business concept | Existing field | Status |
|---|---|---|
| Control Code (Sheet 1 "Control"; Sheet 2 "Controls") | `ce_control_library.control_id` (varchar 64, unique) | REUSED (must define the authoritative code format) |
| Tên Control (name) | `ce_control_library.title` | REUSED |
| Control Family / classification | `ce_control_library.domain` (and/or `control_class`, `category`) | PARTIAL — no explicit "Control Family" field; domain is the closest |
| Control type (preventive/detective/corrective) | `ce_control_library.control_type` | REUSED |
| Framework | `ce_control_library.framework` (default 'ISO 27001') | REUSED |
| Description / guidance | `description`, `implementation_guidance`, `use_cases` | REUSED |
| Status (active/inactive) | `ce_control_library.status` | REUSED |

### 1.3 Fields requiring extension (NEW on `ce_control_library` or a child table)
| Field | Purpose | Recommendation |
|---|---|---|
| `control_family` | Excel "Control Family" | **NEW column** `control_family varchar(128)` (or map to an existing taxonomy table) — do NOT overload `domain` |
| `control_code_alt` / `external_code` | preserve exact Excel code if different from `control_id` | NEW column (import metadata) |
| `version` / `version_effective_from` | catalog versioning for snapshot-on-adoption (Scenario 6) | NEW (see §7) |

### 1.4 Fields that remain Excel import metadata (NOT part of Control master)
- Row number, sheet name, import batch id → belong in an import staging/audit table, not the Control master.

### 1.5 Field mapping table

| Excel Field | Existing System Field | Mapping Status | Gap | Recommendation |
|---|---|---|---|---|
| Control Family | `ce_control_library.domain` (partial) | PARTIAL | no dedicated "family" | add `control_family` |
| Control (Code) | `ce_control_library.control_id` | REUSABLE | none (if code format matches) | normalize to canonical code |
| Tên Control | `ce_control_library.title` | REUSABLE | none | reuse |
| Trung tâm (Center) | `centers` (plural) | REUSABLE | none | new `control_assignment.center_id` |
| Phòng ban (Department) | `team` | REUSABLE | none | new `control_assignment.team_id` |
| Vai trò (Business Role) | `user_business_roles` | REUSABLE (with decision) | role catalog is user-role-oriented | business decision Q-05 |
| Controls (Sheet 2 code) | `ce_control_library.control_id` | REUSABLE | must equal Sheet 1 Control | join key |
| Details (measure name) | — | **NEW ENTITY** | no measure entity | new `control_measure` |
| Mô tả biện pháp (measure description) | — | **NEW ENTITY** | no measure entity | new `control_measure.description` |

### 1.6 Explicit distinctions
1. **Reusable existing fields:** control_id, title, description, framework, domain, control_type, status, implementation_guidance.
2. **Fields requiring extension:** control_family, control_code_alt, version.
3. **Fields requiring new relationships:** control→center/team/business-role assignment (new junction).
4. **Fields requiring new entities:** Control Measure (new table).
5. **Fields remaining Excel import metadata:** row/sheet/batch provenance.
6. **Fields requiring business clarification:** exact "Vai trò" values and whether role is control-assignment-specific (Q-05).

---

## 2. Control Assignment (ownership at Control level)

**Rule:** exactly one Primary Team; zero or more Supporting Teams. Primary Team has overall accountability; Supporting Teams participate.

### 2.1 PROPOSED entity — `control_assignment`
| Field | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `control_id` | varchar(64) | FK → `ce_control_library.control_id` |
| `primary_team_id` | int | FK → `team.value` (NOT NULL — exactly one) |
| `primary_center_id` | int | FK → `centers.id` (derived from team for scope; NOT NULL) |
| `assignment_source` | enum('excel_import','manual') | provenance |
| `version` | int | increments on change |
| `is_active` | tinyint | current vs historical |
| `created_by` / `updated_by` | int | FK → `user.value` |
| `created_at` / `updated_at` | datetime | |

- **Unique:** `(control_id, version)`; a soft "current" pointer via `is_active=1` + unique `(control_id)` where `is_active=1` (partial unique or enforced in service).
- Primary Team accountability implies the assignment is **at Control level only** (never auto-copied to Measures; see §5).

### 2.2 PROPOSED entity — `control_supporting_team`
| Field | Type | Notes |
|---|---|---|
| `control_assignment_id` | bigint | FK → `control_assignment.id` |
| `team_id` | int | FK → `team.value` |
| `center_id` | int | FK → `centers.id` (derived) |
| `position` | enum('supporting') | future-proof |
| `created_at` | datetime | |

- Supporting teams may belong to **different organizational blocks** (no center restriction). This is a M2M junction.

---

## 3. Control Measures (implementation detail at Measure level)

**Rule:** a Measure is NOT a separate Control. One Control → many Measures. `Sheet1.Control = Sheet2.Controls` is the join key.

### 3.1 PROPOSED entity — `control_measure`
| Field | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `control_id` | varchar(64) | FK → `ce_control_library.control_id` |
| `code` | varchar(64) | unique measure code (derived from Excel row or generated) |
| `name` | varchar(255) | Excel "Details" |
| `description` | text | Excel "Mô tả biện pháp" |
| `version` | int | catalog version |
| `is_active` | tinyint | |
| `created_by` / `created_at` / `updated_at` | | |

---

## 4. Measure Primary / Supporting Teams + Inheritance

### 4.1 PROPOSED entity — `measure_assignment`
| Field | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `measure_id` | bigint | FK → `control_measure.id` |
| `primary_team_id` | int | FK → `team.value` (NOT NULL) |
| `primary_center_id` | int | FK → `centers.id` (derived) |
| `assignment_source` | enum('inherited','overridden') | **the key inheritance flag** |
| `version` | int | |
| `is_active` | tinyint | |
| `created_by` / `updated_by` / timestamps | | |

### 4.2 PROPOSED entity — `measure_supporting_team`
| Field | Type | Notes |
|---|---|---|
| `measure_assignment_id` | bigint | FK → `measure_assignment.id` |
| `team_id` | int | FK → `team.value` |
| `center_id` | int | derived |
| `created_at` | | |

---

## 5. Inheritance & Override Rules (Decision C — approved direction)

### 5.1 Core rule
**A Measure inherits the Primary Team of its parent Control by default (`assignment_source = 'inherited'`), but may override it (`assignment_source = 'overridden'`).**

### 5.2 Required behaviors (specification — to be implemented, with tests)

1. **On Measure create:** initialize `primary_team_id` from parent Control's current `primary_team_id`; set `assignment_source = 'inherited'`. (Scenario 1)
2. **On Measure override:** set `primary_team_id` to the new team; set `assignment_source = 'overridden'`; do **not** modify the parent Control assignment. (Scenario 2)
3. **On parent Control Primary Team change:** update **only** Measures whose `assignment_source = 'inherited'`; leave `overridden` measures untouched. Write an assignment-history row for each affected measure. (Scenario 3)
4. **On parent Control Supporting Team change:** do **not** propagate to Measures. Measure-level Supporting Teams are **independent** unless an explicit inheritance rule is approved (business decision Q-06). (Scenario 4)
5. **Assignment history:** every assignment change (Control or Measure, team or source) writes an immutable history row + audit entry. (see §8)
6. **Team rename/reorg/deactivate:** assignment rows store `team_id` + a snapshot of the team name/center at assignment time; deactivated teams remain readable for history. (Scenario 7)

### 5.3 Team deactivation behavior (Scenario 7)
- A deactivated team is never selectable for **new** assignments.
- Existing assignments remain readable (join preserves historical name via snapshot).
- A controlled reassignment workflow: when a team is deactivated, flag affected Controls/Measures as "needs reassignment" and route through the standard change workflow (not silent auto-change).

---

## 6. Supporting Team inheritance — explicit business decision

The requirements state "Supporting Teams at Measure level are independent from Supporting Teams at Control level unless an explicit inheritance rule is approved." **This is an open business decision (Q-06), recorded in the Decision Register.** The proposed default is: **do NOT auto-copy** Control Supporting Teams to Measures.

---

## 7. Versioning & Snapshot (Scenario 6 — catalog update after project adoption)

- **Control Master versioning:** `ce_control_library` gains an immutable version history (new table `control_catalog_version` or a `version` + history table). Any change to a Control's title/description/guidance creates a new version; old versions are never overwritten.
- **Project adoption snapshot:** when a Project adopts a Control, the Project Control record snapshots the **catalog version** (and key fields) at adoption time. Later catalog edits do NOT retroactively change project history or previously recorded evidence. (Decision D-03)
- **Recommended strategy:** append-only version table + immutable Project Control snapshot. Never mutate historical rows.

---

## 8. Audit & History requirements

- All Control Assignment and Measure Assignment changes are audited in `audit_log` (with the existing `log_type` convention; new `log_type`s `control_assignment` and `measure_assignment` recommended, plus a long-term migration to dedicated `object_type`/`object_id` — see L-03).
- Assignment history is retained in dedicated history tables (or an append-only `*_assignment` table with `version` + `is_active`).

---

## 9. Excel mapping summary (for `EXCEL_IMPORT_ANALYSIS.md`)

| Sheet | Column | Target |
|---|---|---|
| Control Assignment | Control Family | `ce_control_library.control_family` (NEW) |
| Control Assignment | Control | `ce_control_library.control_id` (join key) |
| Control Assignment | Tên Control | `ce_control_library.title` |
| Control Assignment | Trung tâm | `control_assignment.primary_center_id` → `centers.id` |
| Control Assignment | Phòng ban | `control_assignment.primary_team_id` → `team.value` |
| Control Assignment | Vai trò | `user_business_roles` (or new role dimension — Q-05) |
| Control Details | Controls | `control_measure.control_id` (join to Sheet 1 Control) |
| Control Details | Details | `control_measure.name` |
| Control Details | Mô tả biện pháp | `control_measure.description` |

> **Important:** "Do not create duplicate Control master data" — the import must **match** by Control Code and enrich `ce_control_library`, never insert a parallel control master. The exact Excel code format must be reconciled with `ce_control_library.control_id` (currently `ISO27001-A.5.x`). This is open question Q-04.
