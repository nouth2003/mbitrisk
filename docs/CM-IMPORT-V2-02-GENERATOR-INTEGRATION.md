# CM-IMPORT-V2-02 — V2 CODE GENERATOR INTEGRATION AUDIT

**Audit ID:** `CM-IMPORT-V2-INTEGRATION-AUDIT-01`  
**Project Owner:** `bacpn5 — CTO`  
**Generator Inspected:** `code-mbrisk/includes/cm/CmCodeGeneratorService.php` (Read-only inspection; zero codes allocated)  
**Audit Date:** 2026-12-25

---

## 1. Deployed V2 Generator Verification (`VERIFIED`)

| Entity | Method in `CmCodeGeneratorService.php` | Sequence Key & Format | Registry Reservation (`cm_issued_code_registry`) | Collision Handling | Concurrency Safety |
|---|---|---|---|---|---|
| **Control Family** | `nextControlFamilyCode($db, $actorUserId)` (lines 48–59) | `CONTROL_FAMILY_V2` → `CF-001` (3-digit) | Reserves on allocation (lines 234–245); `bindIssuedCodeEntity()` binds `entity_id` | Checks `cm_issued_code_registry` + `cm_control_families.family_code`; skips up to 1,000 | `INSERT IGNORE` + `SELECT ... FOR UPDATE` + 3x deadlock retry (when no outer tx) |
| **Security Control** | `nextSecurityControlCode($db, $primaryTeamId, $actorUserId)` (lines 61–79) | `SC_TEAM:{TEAM_PREFIX}` → `{TEAM_PREFIX}-SC-001` (3-digit per-Team) | Reserves with `team_id` (lines 234–245); `bindIssuedCodeEntity()` binds `entity_id` | Checks `cm_issued_code_registry` + `ce_control_library.control_id`; skips up to 1,000; fails closed on `NULL`/invalid `team.prefix` or `team.status = 'INACTIVE'` (lines 118–149) | Per-Team row lock `FOR UPDATE` (independent Teams do not block each other) |
| **Control Measure (New)** | `nextMeasureCode($db, $actorUserId)` (lines 81–92) | `MEASURE_V2` → `CM-0001` (4-digit) | Reserves on allocation (lines 234–245); `bindIssuedCodeEntity()` binds `entity_id` | Checks **4 tables**: `cm_issued_code_registry`, `cm_measure_catalog.measure_code`, `framework_controls.control_number` (indexed `idx_fc_control_number`), `cm_measure_source_map.source_control_number`; auto-skips occupied numbers up to 1,000 | `SELECT ... FOR UPDATE` on `MEASURE_V2` + 3x retry |

---

## 2. Integration Audit: Existing Import Paths vs V2 Generator (`VERIFIED`)

### 2.1. `/governance/import_controls.php` (Target Page Under Audit)
- **Control Family V2 Integration:** **NOT INTEGRATED (0%).** Does not touch `cm_control_families` or `CmCodeGeneratorService`.
- **Security Control V2 Integration:** **NOT INTEGRATED (0%).** Does not resolve `team.value` or `team.prefix`; does not touch `ce_control_library` or `CmCodeGeneratorService`.
- **Control Measure V2 Integration:** **NOT INTEGRATED (0%).** Writes directly to legacy `framework_controls`, bypassing `cm_measure_catalog`, `cm_issued_code_registry`, and `CmCodeGeneratorService`.

### 2.2. Existing `control-management/api/index.php` (`bulk_import_security_controls`) — Gaps Found (`VERIFIED`)
Inspected `CmCatalogService::bulkImportSecurityControls()` (`includes/cm/CmCatalogService.php:1220-1349`) — this is the only existing V2-calling bulk import service, and it has **4 critical gaps** that must be closed before reusing it for Target Import:

1. **Team Resolution Missing `team.prefix` Support (`VERIFIED`, lines 1244–1299)**:
   - Currently loads `SELECT value AS id, name FROM team` and resolves `primary_team_owner` ONLY by numeric `team.value` or normalized `team.name`.
   - **Gap**: It does **NOT** resolve by `team.prefix` (e.g., `CLOUD`, `SOC`, `ITRISK`)! Adding `team.prefix` lookup (case-insensitive exact match against `team.prefix` + `team.status = 'ACTIVE'`) is essential for clean spreadsheet imports.
2. **Explicit `control_id` Bypasses V2 Naming Policy (`VERIFIED`, `CmCatalogService.php:48-59`)**:
   - When an Excel row supplies a non-empty `control_id`, `createControl()` accepts it directly without verifying `{TEAM_PREFIX}-SC-NNN` format or advancing `cm_code_sequences` (though it does bind `cm_issued_code_registry`). For V2 imports, internal codes should ALWAYS be V2-generated while the file's code is stored as `external_source_id`.
3. **Outer Transaction Disables Deadlock Retry (`VERIFIED`, `CmCodeGeneratorService.php:167-168`)**:
   - `bulkImportSecurityControls()` opens a single outer `$db->beginTransaction()` around up to 500 rows (`CmCatalogService.php:1234-1237`). Inside an outer transaction, `CmCodeGeneratorService::allocateWithRetry()` sets `$maxAttempts = 1` (cannot retry deadlocks locally without rolling back the whole batch).
   - **Mitigation for Concurrent Multi-Team Imports**: Sort batch rows deterministically by `(entity_type, primary_team_id)` before acquiring `cm_code_sequences` `FOR UPDATE` locks so two concurrent imports always lock `SC_TEAM:*` rows in identical ascending order (eliminating AB-BA deadlocks!).
4. **No Bulk Import Service for Control Family or New Control Measure (`VERIFIED`)**:
   - `CmControlFamilyService::createFamily()` and `CmCatalogService::createMeasure()` are single-record V2 methods — neither has a bulk/hierarchy file import wrapper or preview/dry-run validator yet.
