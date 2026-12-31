# PHASE 2 — CONTROL CODE TARGET ARCHITECTURE

**Project:** MBIT Risk Management System — Control Management  
**Project Owner:** `bacpn5 — CTO`  
**Mode:** DESIGN SPECIFICATION ONLY (No implementation authorized in Phase 2)  
**Date:** 2026-12-25

---

## 1. Confirmed Target Code Taxonomy

All four entity code structures below reflect **Owner-confirmed decisions (`CONFIRMED`)**:

| Entity | Target Format | Regex Pattern | Example | Sequence Scope | Team Prefix? | Center Prefix? | Immutability |
|---|---|---|---|---|---|---|---|
| **Control Family (CF)** | `CF-{SEQ3}` | `^CF-[0-9]{3,}$` | `CF-001` | Global, starts at `001` | **NO** | **NO** | Immutable after creation |
| **Security Control (SC)** | `{TEAM_PREFIX}-SC-{SEQ3}` | `^[A-Z0-9]{1,10}-SC-[0-9]{3,}$` | `CLOUD-SC-001` | Per-Team (`CLOUD-SC-001`, `SOC-SC-001`) or Global — see §3 & `DEC-CODE-06` | **YES** (Originating Primary Team) | **NO** | Immutable after creation |
| **Control Measure — Legacy** | *Original Legacy Code Preserved* | *(Unchanged)* | `LEG-MSR-10504` / original `control_number` | None (source-derived) | **NO** | **NO** | Strictly immutable; provenance preserved via `cm_measure_source_map` |
| **Control Measure — New** | `CM-{SEQ4}` | `^CM-[0-9]{4,}$` | `CM-0001` | Global new namespace, starts at `0001` with cross-table collision-skip | **NO** | **NO** | Immutable after creation; never reused |

> **Zero Coupling to Risk Management**: Risk codes remain strictly `{CENTER_PREFIX}-{RISK_ID}` (`includes/functions.php:30886-30925`). Neither `team.prefix` nor `CF-`/`SC-`/`CM-` codes are ever read or written by Risk Management.

---

## 2. Target Entity & Code Architecture Diagram

```mermaid
flowchart TD
    T["Team\n(team.value PK, team.prefix UNIQUE IMMUTABLE, e.g. CLOUD)"]
    CF["Control Family\n(cm_control_families: family_code = 'CF-001')"]
    SC["Security Control\n(ce_control_library: control_id = 'CLOUD-SC-001')"]
    OWN["SC Ownership History\n(cm_control_team_owners: 1 ACTIVE PRIMARY + 0..N SUPPORTING)"]
    CM_NEW["Control Measure (New)\n(cm_measure_catalog: source_origin='CATALOG', measure_code='CM-0001')"]
    CM_LEG["Control Measure (Legacy)\n(cm_measure_catalog: source_origin='LEGACY_CONTROL', code preserved)"]
    MSM["Provenance Bridge\n(cm_measure_source_map: 1:1 to framework_controls + cm_legacy_control_registry)"]
    FC["Legacy Source (Read-Only)\n(framework_controls: 1,803 baseline + 12 active business = 1,815)"]

    CF <-->|"M:N (cm_control_family_map)"| SC
    T -->|"Originating Prefix at SC Creation Only"| SC
    T -->|"fk_cto_team (authoritative current owner)"| OWN
    OWN -->|"fk_cto_control"| SC
    SC <-->|"M:N versioned (cm_control_measure_map)"| CM_NEW
    SC <-->|"M:N versioned (cm_control_measure_map)"| CM_LEG
    CM_LEG --- MSM --- FC
```

---

## 3. Security Control (`{TEAM_PREFIX}-SC-{SEQ3}`) Lifecycle & Edge-Case Governance

Because `{TEAM_PREFIX}` is embedded in `ce_control_library.control_id`, the architecture **must** cleanly separate **immutable identity** (`control_id`) from **mutable operational ownership** (`cm_control_team_owners`):

| Lifecycle Scenario | Required System Behavior | Enforcement Mechanism |
|---|---|---|
| **1. Team Renamed (`team.name` changes)** | `team.prefix` does **not** change (already enforced in Phase 1). All existing `{TEAM_PREFIX}-SC-NNN` codes remain unchanged. | Phase 1 `team_integrity_update_team()` |
| **2. Team Moved to Another Center (`team.center_id` changes)** | `team.prefix` does **not** change (independent of `centers.prefix`). All existing `{TEAM_PREFIX}-SC-NNN` codes remain unchanged. | Phase 1 `team_integrity_update_team()` |
| **3. Team Becomes Inactive** | Existing `{TEAM_PREFIX}-SC-NNN` codes remain valid and unchanged. `team.prefix` remains permanently reserved in `team_prefix_registry` (never reused). Creating *new* SCs under an inactive Team is **blocked** (`CmValidationException`). | Requires future `team.status` column (`ACTIVE`/`INACTIVE`) or active-team check in `CmCatalogService::createControl()` |
| **4. Team No Longer Authorized to Manage SC (Ownership Reassigned)** | `CmControlOwnershipService::reassignPrimaryTeam()` ends the old `PRIMARY` row (`status = 'ENDED'`) and creates a new `ACTIVE` `PRIMARY` row for the new Team. **`ce_control_library.control_id` is NEVER mutated** (`control_code_unchanged = true`). `{TEAM_PREFIX}` records the originating Team; `cm_control_team_owners` is the single source of truth for current ownership. | Already enforced in `CmControlOwnershipService.php:16,219` |
| **5. Team Prefix Missing (`NULL`) or Invalid at SC Creation** | **Fail-closed (`CmValidationException` HTTP 422)**: Reject SC creation / bulk import if the selected `primary_team_id` has `team.prefix IS NULL` or fails `^[A-Z0-9]{1,10}$`. Never fall back to `team.name`, `centers.prefix`, or `SC-NNN`. | Server-side gate in `CmCatalogService::createControl()` and `bulkImportSecurityControls()` |

---

## 4. Control Measure Dual-Origin Architecture (`DEC-CODE-03` & `DEC-CODE-04`)

1. **Legacy-Origin Measures (`source_origin = 'LEGACY_CONTROL'`)**:
   - All **1,815** active non-bridge `framework_controls` records (including the **1,803** `DEC-ARCH-02 Option B` baseline: 1,793 `ARCHIVED/PLACEHOLDER` + 9 `ACTIVE/PLACEHOLDER` + 1 `REVIEW_REQUIRED/BUSINESS`, plus 12 `ACTIVE/BUSINESS`) remain intact and unmodified.
   - `cm_measure_source_map` continues to provide 1:1 provenance binding (`source_framework_control_id`, `source_legacy_registry_id`, `source_control_number`, `duplicate_group_key`).
   - Legacy codes (`control_number` and bound `LEG-MSR-{fc_id}`) are **never** renamed to `CM-NNNN`.
   - Archived placeholders remain visible in UI with classification/status badges and non-importable by default.
2. **Newly Created Measures (`source_origin = 'CATALOG'`)**:
   - Generated strictly as `CM-0001`, `CM-0002`, ... (4-digit zero-padded; expands naturally to 5 digits at `CM-10000` without breaking regex `^CM-[0-9]{4,}$`).
   - Before issuing any candidate `CM-NNNN`, the generator verifies zero collision against:
     1. `cm_measure_catalog.measure_code` (all rows, including deprecated & legacy-bound),
     2. `framework_controls.control_number` (all Legacy Control records, active & retired),
     3. `cm_measure_source_map.source_control_number` (bound legacy snapshots),
     4. `cm_code_registry` (permanent issued-code ledger preventing reuse even if a row were ever removed).
   - Existing 35 `MSR-NNNNNN` and 5 `CM-A51x-M0x` rows in `cm_measure_catalog` remain untouched and valid.
