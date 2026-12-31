# CM-IMPORT-V2-05 — TARGET IMPORT ARCHITECTURE & WORKFLOW DESIGN

**Audit ID:** `CM-IMPORT-V2-INTEGRATION-AUDIT-01`  
**Project Owner:** `bacpn5 — CTO`  
**Mode:** DESIGN PROPOSAL ONLY (Not implemented; zero V2 generator changes)  
**Date:** 2026-12-25

---

## 1. Current vs Target Capability Mapping

| Workflow | Current `/governance/import_controls.php` | Existing `control-management/api/index.php` | Target V2 Import Architecture (`RECOMMENDATION`) |
|---|---|---|---|
| **A. Control Family Import** | Not supported | Single create only (`CmControlFamilyService::createFamily`) | Multi-row file import + dry-run preview → `CmCodeGeneratorService::nextControlFamilyCode()` (`CF-001`), preserves `external_source_id`, deduplicates by `external_source_id` or normalized `family_name`. |
| **B. Security Control Import** | Not supported | `parse_security_control_import_file` + `bulk_import_security_controls` (missing `team.prefix` lookup & `external_source_id`) | Multi-row file import + preview → resolves Family (`family_code` or `external_source_id`), resolves Team (`team.value` OR `team.prefix` OR `team.name`, requires `ACTIVE` + valid `team.prefix`), calls `CmCodeGeneratorService::nextSecurityControlCode()` (`{TEAM_PREFIX}-SC-001`), rejects `ENTERPRISE_CONTROL`, never mutates existing SC codes. |
| **C. Legacy Control Measure Import (Internal)** | Writes *new* legacy rows into `framework_controls` (anti-pattern!) | `CmMeasureSourceService::listUnifiedMeasureCandidates()` + `CmCatalogService::importMeasuresToControl()` | **Internal picker mode** on `/governance/import_controls.php`: displays all `1,815` active non-bridge Legacy Controls (`12` eligible + `1,803` ineligible with classification/status badges), allows associating ONLY eligible Legacy Controls with target V2 SCs via 1:1 `cm_measure_source_map` (`uq_msm_fc`) & `cm_control_measure_map` (`uq_cmm_active_pair`) — **zero duplicate catalog records**. |
| **D. New Control Measure Import (External File)** | Not supported | Single create only (`CmCatalogService::createMeasure`) | Multi-row file import + preview → calls `CmCodeGeneratorService::nextMeasureCode()` (`CM-0001`, 4-table collision-skip against Legacy & Catalog), preserves `external_source_id`, deduplicates before write. |
| **E. Complete 3-Level Hierarchy Import (Single File)** | Not supported | Not supported | Single workbook (3 sheets: `Control_Families`, `Security_Controls`, `Control_Measures` + optional `Associations` / parent ref columns) validated 100% before commit. |

---

## 2. Three Distinct Operations (Zero Ambiguity Rule)

Target `/governance/import_controls.php` MUST separate and label three distinct operations in both UI and backend APIs:

| Operation | Meaning | Database Action | V2 Code Generated? |
|---|---|---|---|
| **1. Create New Record** | New external Control Family, Security Control, or New Control Measure | `INSERT` into `cm_control_families` / `ce_control_library` / `cm_measure_catalog` + `cm_issued_code_registry` + `cm_external_source_map` | **YES** (`CF-001`, `{TEAM_PREFIX}-SC-001`, `CM-0001`) |
| **2. Import / Bind Existing Source Record** | Materialize an eligible Legacy Control (`framework_controls.id`) into `cm_measure_catalog` if not yet bound | Reuse existing `cm_measure_source_map.measure_id` if bound (`LEG-MSR-{fc_id}`); otherwise 1:1 bind via `CmMeasureSourceService::resolveOrBindLegacyMeasure()` | **NO** (preserves Legacy code & provenance) |
| **3. Create Association** | Link existing/imported Family ↔ SC or SC ↔ Measure | `INSERT` into `cm_control_family_map` (`uq_cfm_active_pair`) or `cm_control_measure_map` (`uq_cmm_active_pair`), idempotently skipping already-active pairs | **NO** |

---

## 3. Complete Hierarchy Single-File Import Workflow (`CF → SC → CM`)

```mermaid
flowchart TD
    U["1. Upload .xlsx / .csv\n(or Select Internal Legacy/Catalog Records)"]
    P["2. Parse & Stage (Read-Only Dry-Run)\n- Sheet 1: Control_Families (external_source_id, family_name, ...)\n- Sheet 2: Security_Controls (external_source_id, parent_cf_ref, team_ref, title, ...)\n- Sheet 3: Control_Measures (external_source_id, legacy_fc_id, parent_sc_ref, measure_name, ...)"]
    V["3. Full Pre-Write Validation (Fail-Closed)\n- Resolve in-file & existing DB parent refs\n- Validate Team (ACTIVE + valid team.prefix)\n- Check Legacy eligibility (DEC-ARCH-02 Option B)\n- Detect duplicates (external_source_id, active pairs, Legacy source)\n- Reject ENTERPRISE_CONTROL targets"]
    PR["4. Preview Screen + Checksum Token\n(Shows: Create New / Reuse Existing / Associate / Skip / Error counts)"]
    C["5. Confirm & Atomic Commit (Single InnoDB Transaction)\nOrder:\n  Step 5a: Lock & create CFs -> CF-001 (sorted)\n  Step 5b: Sort SCs by primary_team_id ASC -> lock SC_TEAM:* in deterministic order -> {TEAM_PREFIX}-SC-001\n  Step 5c: Bind eligible Legacy Measures (1:1 cm_measure_source_map) & create New Measures -> CM-0001\n  Step 5d: Create Family<->SC & SC<->Measure associations\n  Step 5e: Write cm_import_batches + cm_audit_log (single operation_id)"]

    U --> P --> V --> PR --> C
```

### Safe Import Order & Concurrency/Transaction Strategy
1. **Two-Phase Preview → Commit**: Preview endpoint (`POST ?action=preview_cm_import`) performs **zero DB writes**, returns a full row-by-row plan + SHA-256 payload hash (`preview_token`). Commit endpoint (`POST ?action=commit_cm_import`) re-validates under CSRF + `cm.catalog.manage` RBAC.
2. **Deterministic Lock Ordering (Deadlock Prevention)**:
   - Inside the single commit transaction, sort new Security Controls by `primary_team_id ASC` before calling `CmCodeGeneratorService::nextSecurityControlCode()`. Two concurrent multi-team imports will always lock `cm_code_sequences` rows (`CONTROL_FAMILY_V2` → `SC_TEAM:*` ascending → `MEASURE_V2`) in the **exact same order**, eliminating AB-BA deadlocks.
3. **All-or-Nothing Atomicity**: Any validation or DB error rolls back the entire transaction cleanly — rolling back `cm_code_sequences.last_value`, `cm_issued_code_registry`, `cm_control_families`, `ce_control_library`, `cm_control_team_owners`, `cm_measure_catalog`, and association rows together (zero partial imports, zero orphan codes).
4. **In-File Reference Resolution**:
   - `parent_cf_ref` resolves in order: (1) `external_source_id` in Sheet 1 of same file, (2) existing `cm_external_source_map`, (3) existing active `cm_control_families.family_code` (`CF-*`).
   - `parent_sc_ref` resolves in order: (1) `external_source_id` in Sheet 2 of same file, (2) existing `cm_external_source_map`, (3) existing active non-historical `SECURITY_CONTROL` `ce_control_library.control_id`.
   - `team_ref` resolves in order: (1) exact `team.prefix` (case-insensitive), (2) numeric `team.value`, (3) normalized `team.name` — then asserts `team.status = 'ACTIVE'` and valid `team.prefix`.
   - Legacy Measure reference (`legacy_fc_id`): resolves `framework_controls.id`, runs `CmMeasureSourceService::evaluateLegacyEligibility()` (blocking all 1,803 ineligible rows), and binds via `resolveOrBindLegacyMeasure()` (reusing existing `measure_id` if already bound).

---

## 4. Reusable Components vs Required Modifications

### Reuse Directly (Zero Redesign)
- `CmCodeGeneratorService.php` (V2 generator — **zero changes required**)
- `CmControlOwnershipService.php` (`assignInitialOwners`, `uq_cto_active_primary`)
- `CmControlFamilyService.php` (`createFamily`, `importControlsToFamily`)
- `CmCatalogService.php` (`createControl`, `createMeasure`, `importMeasuresToControl`)
- `CmMeasureSourceService.php` (`evaluateLegacyEligibility`, `resolveOrBindLegacyMeasure`, `listUnifiedMeasureCandidates`)
- `CmAuditService.php` (`record`, `uuidV4`)

### Required Additions (Pending Owner Approval)
1. **Schema Migration (152)**:
   - `cm_external_source_map (id, source_system, entity_type, external_source_id, internal_entity_id, created_at, UNIQUE (source_system, entity_type, external_source_id))`
   - `cm_import_batches` & `cm_import_batch_items` (audit & import history)
2. **Backend Service**: New `includes/cm/CmHierarchyImportService.php` (parser, dry-run validator, deterministic-order transactional executor) + add `team.prefix` lookup in `CmCatalogService::bulkImportSecurityControls()`.
3. **API & UI**: Replace legacy `/governance/import_controls.php` form with unified V2 Import UI (Tabs: *External File Import [CF / SC / CM / Full Hierarchy]* + *Internal Legacy & Catalog Association*) calling CSRF-protected, `cm.catalog.manage`-gated endpoints in `control-management/api/index.php`.
4. **Lock Legacy Direct Import**: Set `settings.gov_legacy_readonly_enabled = '1'` to stop unmonitored writes to `framework_controls`.

---

## 5. Data Integrity Risks & Test Plan

### Key Risks
- **R-IMP-01 (Legacy Leakage)**: Leaving `gov_legacy_readonly_enabled = 0` allows users to bypass V2 and write directly to `framework_controls`.
- **R-IMP-02 (Missing `external_source_id` Deduplication)**: Re-uploading the same Excel file without `cm_external_source_map` could duplicate CFs, SCs, or New CMs.
- **R-IMP-03 (Mixed Team Concurrency)**: Concurrent multi-team imports without sorted lock ordering could deadlock on `cm_code_sequences`.
- **R-IMP-04 (Enterprise Control Target Contamination)**: Allowing `parent_sc_ref` to match `ISO27001-*` (`ENTERPRISE_CONTROL`) would violate `DEC-CM01-04`.

### Verification Test Plan (Isolated `mbrisk_test123`)
1. **T-IMP-01**: CF-only import → `CF-001`, `CF-002` + `cm_issued_code_registry` + `cm_external_source_map` + duplicate re-upload skipped.
2. **T-IMP-02**: SC-only import resolving Team by `team.prefix` (`CLOUD`), `team.value`, and `team.name` → `CLOUD-SC-001`; reject `INACTIVE` Team, missing `prefix`, and `ENTERPRISE_CONTROL` target.
3. **T-IMP-03**: Legacy Measure internal import → verify 1,803 ineligible blocked, eligible Legacy bound 1:1 without duplicating `cm_measure_catalog`, duplicate active pair idempotently skipped.
4. **T-IMP-04**: New CM import → `CM-0001`, skips Legacy `CM-0002` → `CM-0003` without mutating `framework_controls`.
5. **T-IMP-05**: Complete single-file `CF → SC → CM` hierarchy import with in-file `external_source_id` refs + intentional error on last row verifying 100% atomic rollback (0 orphan rows/codes).
6. **T-IMP-06**: Concurrent multi-team hierarchy imports (2 parallel batches touching overlapping Teams) → 0 deadlocks, 0 duplicate codes.
7. **T-IMP-07**: RBAC & CSRF enforcement (`cm.catalog.manage` required; unauthenticated → 401; missing CSRF → 403) + `cm_import_batches` & `cm_audit_log` verified.
8. **T-IMP-08**: Risk Management & CE/OCE isolation regression (`phase1_team_prefix_test.php`, `phase2_control_code_test.php`, `ce_aggregation_safeguards_test.php`, `ce_pipeline_hardening_test.php`).
