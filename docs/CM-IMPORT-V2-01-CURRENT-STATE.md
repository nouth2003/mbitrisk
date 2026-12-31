# CM-IMPORT-V2-01 — CURRENT STATE AUDIT (`/governance/import_controls.php`)

**Audit ID:** `CM-IMPORT-V2-INTEGRATION-AUDIT-01`  
**Project Owner:** `bacpn5 — CTO`  
**Target Page:** `https://localhost/governance/import_controls.php` (`code-mbrisk/governance/import_controls.php`)  
**Mode:** STRICT READ-ONLY AUDIT (No files modified, no imports executed, no DB writes)  
**Audit Date:** 2026-12-25

---

## 1. End-to-End Request Lifecycle Trace (`VERIFIED`)

```
GET/POST /governance/import_controls.php (monolithic server-rendered PHP — NO JavaScript, NO JSON API, NO preview)
  ├── Auth/Page Gate: render_header_and_sidebar(..., ['check_governance' => true]) (line 8)
  ├── Permission Gate: empty($_SESSION['add_new_controls']) -> redirect index.php (lines 16-19)
  ├── Read-Only Guard: CmLegacyControlReadOnlyGuard::assertLegacyMutable(..., 'LEGACY_IMPORT') (lines 31-45)
  │     └── LIVE STATUS: settings.gov_legacy_readonly_enabled = '0' (CURRENTLY UNLOCKED IN PRODUCTION!)
  ├── File Parse: PhpOffice\PhpSpreadsheet\IOFactory::load($file['tmp_name']) (line 64)
  ├── Row Loop (lines 84-213):
  │     ├── Duplicate check: SELECT id FROM framework_controls WHERE short_name = :short_name (lines 125-133)
  │     ├── INSERT INTO framework_controls (...) (lines 137-166)
  │     ├── INSERT INTO framework_control_type_mappings (lines 170-177)
  │     ├── INSERT INTO framework_control_mappings (lines 180-188)
  │     └── INSERT INTO framework_control_to_assets (lines 191-199)
  └── $db->commit() -> set_alert() -> refresh("index.php") (lines 211-225)
```

---

## 2. Detailed Component Inventory (`VERIFIED`)

| Dimension | Verified Current Implementation | Evidence (`code-mbrisk/governance/import_controls.php`) |
|---|---|---|
| **Supported Entities** | **Legacy `framework_controls` ONLY.** Zero support for Control Family (`cm_control_families`), Security Control (`ce_control_library`), or Control Measure (`cm_measure_catalog`). | Lines 137–199 |
| **Supported File Formats** | `.xlsx`, `.xls`, `.csv` via `PhpOffice\PhpSpreadsheet\IOFactory::load()` | Lines 56–64 |
| **Template & Columns** | Static download `Control_Import_Template.xlsx` (line 451). **17 positional columns** (`$row[0]`..`$row[16]`): `short_name*`, `long_name`, `description`, `supplemental_guidance`, `control_owner`, `control_class`, `control_phase`, `control_number`, `control_current_maturity`, `control_desired_maturity`, `control_priority`, `family`, `control_type`, `control_status`, `mitigation_percent`, `framework_mappings`, `asset_mappings`. | Lines 93–116, 459–477 |
| **Field Mapping** | Hardcoded positional index `$row[0]`..`$row[16]` (no header-name matching). Helpers: `parseOwner()` (lines 240–255), `parseDropdownValue()` (lines 260–275), `parseMaturity()` (280–283), `parseControlType()` (288–302), `parseControlStatus()` (307–310), `parsePercent()` (315–319), `parseFrameworkMappings()` (324–344), `parseAssetMappings()` (349–369). | Lines 93–116, 240–369 |
| **Validation** | Only checks `empty($control['short_name'])` (lines 119–123) and file extension (lines 56–60). **No preview/dry-run**, no Team/Prefix validation, no External Source ID, no code format validation. | Lines 56–60, 119–123 |
| **Duplicate Detection** | `SELECT id FROM framework_controls WHERE short_name = :short_name` (exact string match; ignores `deleted` flag and ignores `control_number`). | Lines 125–133 |
| **Insert / Update Behavior** | Insert-only; duplicates are skipped and appended to `$errors[]`. | Lines 129–133 |
| **Transactions & Error Handling** | Single `$db->beginTransaction()` (line 82) around entire loop; per-row `try/catch` (lines 135–204) skips failing rows and still `$db->commit()`s partial results (line 211). Top-level `catch` rolls back (lines 228–233). | Lines 82, 135–233 |
| **Audit Logs** | **NONE.** Never writes to `cm_audit_log` or `audit_log` on success. (Only `CmLegacyControlReadOnlyGuard::logDenial()` writes to `cm_audit_log` when blocked.) | Lines 31–226 |
| **RBAC & CSRF** | Checks `['check_governance' => true]` (line 8) and legacy `$_SESSION['add_new_controls']` (line 16). **Missing unified RBAC `cm.catalog.manage`** and **missing CSRF token validation** on `POST`. | Lines 8, 16–19, 30, 402 |
| **Import History** | **NONE.** No `cm_import_batches` / `cm_import_history` table exists in `mbriskdata` (`SHOW TABLES LIKE '%import%'` shows only `risk_import_*`). | DB query verified |

---

## 3. Existing Modern Import Components Available for Reuse (`VERIFIED`)

While `/governance/import_controls.php` is strictly legacy, reusable V2-adjacent components already exist in `control-management/api/index.php` and `includes/cm/`:
- `control-management/api/index.php:576-660` (`parse_security_control_import_file`): Header-alias Excel/CSV parser via PhpSpreadsheet (5 MB limit, `.xlsx/.xls/.csv`).
- `control-management/api/index.php:560-575` (`bulk_import_security_controls`) → `CmCatalogService::bulkImportSecurityControls()` (`includes/cm/CmCatalogService.php:1220-1349`): Bulk Security Control creation + optional Family linking, gated by `UI\requireApiAccess($uid, 'cm.catalog.manage')`.
- `CmControlFamilyService::createFamily()` (`includes/cm/CmControlFamilyService.php:1005-1075`) & `importControlsToFamily()` (M:N Family-SC association with `uq_cfm_active_pair`).
- `CmCatalogService::createMeasure()` (`includes/cm/CmCatalogService.php:453-502`) & `importMeasuresToControl()` (`lines 756-988`, M:N versioned SC-Measure association with `uq_cmm_active_pair`).
- `CmMeasureSourceService::listUnifiedMeasureCandidates()` & `resolveOrBindLegacyMeasure()` (`includes/cm/CmMeasureSourceService.php`): DEC-ARCH-02 Option B Legacy display + on-demand 1:1 provenance binding via `cm_measure_source_map`.
