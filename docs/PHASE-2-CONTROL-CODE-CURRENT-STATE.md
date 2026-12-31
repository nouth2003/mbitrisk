# PHASE 2 — CONTROL CODE CURRENT STATE AUDIT

**Project:** MBIT Risk Management System — Control Management  
**Project Owner:** `bacpn5 — CTO`  
**Mode:** STRICT AUDIT & DESIGN ONLY (No implementation, no destructive SQL, no production deployment)  
**Database Audited:** `mbrisk-db` / `mbriskdata`  
**Audit Date:** 2026-12-25

---

## 1. Current Code Inventory Across Control Management (`VERIFIED`)

| Entity | Authoritative Table | Code Column | Unique Constraint | Current Pattern(s) | Row Count | Current Generator |
|---|---|---|---|---|---:|---|
| **Control Family (CF)** | `cm_control_families` | `family_code` (`VARCHAR(64)`) | `uq_cm_cf_code` | `ENT-CF-001` .. `ENT-CF-025` | 25 (21 active, 4 archived) | `CmCodeGeneratorService::nextControlFamilyCode()` (`ENT-CF`, pad 3, `last_value = 25`) |
| **Enterprise Control (EC)** | `ce_control_library` (`control_entity_type='ENTERPRISE_CONTROL'`) | `control_id` (`VARCHAR(64)`) | `uk_ce_lib_control_id` | `ISO27001-A.5.*` | 44 | Seeded / manual ISO framework codes |
| **Security Control (SC)** | `ce_control_library` (`control_entity_type='SECURITY_CONTROL'`) | `control_id` (`VARCHAR(64)`) | `uk_ce_lib_control_id` | `SC-000001` .. `SC-000380` | 288 (285 active, 3 historical) | `CmCodeGeneratorService::nextSecurityControlCode()` (`SC`, pad 6, `last_value = 8` — **DRIFTED** vs `SC-000380`) |
| **Control Measure — Catalog** | `cm_measure_catalog` (`source_origin='CATALOG'`) | `measure_code` (`VARCHAR(64)`) | `uq_cm_mc_code` | `MSR-000001`..`MSR-000035` (35), `CM-A51x-M0x` (5) | 40 | `CmCodeGeneratorService::nextMeasureCode()` (`MSR`, pad 6, `last_value = 35`) |
| **Control Measure — Legacy Materialized** | `cm_measure_catalog` (`source_origin='LEGACY_CONTROL'`) | `measure_code` (`VARCHAR(64)`) | `uq_cm_mc_code` | `LEG-MSR-10493` .. `LEG-MSR-10504` | 12 | `CmMeasureSourceService::resolveOrBindLegacyMeasure()` (`LEG-MSR-{fc_id}`), 1:1 bound in `cm_measure_source_map` |
| **Legacy Control Source** | `framework_controls` + `cm_legacy_control_registry` | `framework_controls.control_number` | None (PK `id`) | Legacy framework numbers (0 rows match `^CM-[0-9]+`) | 3,068 total; **1,815** active non-bridge (`1,803` baseline + `12` `ACTIVE/BUSINESS`) | External / legacy SimpleRisk import |

---

## 2. Current `cm_code_sequences` State (`VERIFIED`)

```sql
sequence_key      | entity_type      | prefix | pad_length | last_value | is_active
------------------+------------------+--------+------------+------------+----------
CONTROL_FAMILY    | CONTROL_FAMILY   | ENT-CF | 3          | 25         | 1
MEASURE           | MEASURE          | MSR    | 6          | 35         | 1
SECURITY_CONTROL  | SECURITY_CONTROL | SC     | 6          | 8          | 1
```

**Verified Gaps in Current Generator (`code-mbrisk/includes/cm/CmCodeGeneratorService.php:1-97`):**
1. **Sequence Drift on `SECURITY_CONTROL`**: `last_value = 8`, whereas `ce_control_library` already contains `SC-000001`..`SC-000380` (due to bulk imports supplying explicit `control_id` values without advancing `cm_code_sequences`).
2. **Global-Only Keying**: `cm_code_sequences` has `UNIQUE KEY uq_cm_seq_type_prefix (entity_type, prefix)` and `allocateNext()` currently supports only 1 fixed prefix per `sequence_key` — no Team Prefix parameter for `{TEAM_PREFIX}-SC-{SEQ}`.
3. **No Collision-Skip Loop**: `allocateNext()` checks a single candidate against one target table (`$targetTable.$targetColumn`) and throws `CmConflictException` on collision; it does **not** check cross-table Legacy Control codes (`framework_controls.control_number`, `cm_measure_source_map.source_control_number`) and does **not** auto-skip existing codes for `CM-0001`.

---

## 3. Legacy Control Baseline Verification (`VERIFIED`)

Re-verified against `mbriskdata`:
- `framework_controls`: **3,068** total rows, **1,819** active (`deleted = 0`), **1,815** active non-bridge (`COALESCE(control_origin, '') NOT IN ('cm_bridge', 'synthetic_target')`).
- `cm_legacy_control_registry` (**3,064** rows):
  - `ARCHIVED` / `PLACEHOLDER`: **1,793** (visible, non-importable by default per `DEC-ARCH-02 Option B`)
  - `ACTIVE` / `BUSINESS`: **12** (eligible, materialized into `cm_measure_catalog` as `LEG-MSR-10493`..`10504` via `cm_measure_source_map`)
  - `ACTIVE` / `PLACEHOLDER`: **9** (visible, fail-closed non-importable per `DEC-ARCH-02B`)
  - `REVIEW_REQUIRED` / `BUSINESS`: **1** (`#10475`, fail-closed per `DEC-ARCH-02C`)
  - `RETIRED` / `UNKNOWN` (1,050) + `RETIRED` / `TECHNICAL` (199) = **1,249** retired rows.
- Breakdown check: `1,793 + 9 + 1 = 1,803` baseline records + `12` newly imported `ACTIVE/BUSINESS` records = `1,815` active non-bridge records. **0** rows in `framework_controls` have `control_number` matching `^CM-[0-9]+`.

---

## 4. Complete Foreign Key & Cross-Reference Map (`VERIFIED`)

### Inbound Foreign Keys to `cm_control_families.id` (25 rows)
- `cm_control_family_map.family_id` (`fk_cfm_family`) — **114** rows
- `cm_control_family_framework_map.family_id` (`fk_cffm_family`) — **1** row (read-only historical archive)
- `cm_control_family_enterprise_archive.family_id` (`fk_cfea_family`) — **38** rows (Case-01 archive)

### Inbound Foreign Keys to `ce_control_library.id` (332 rows: 44 EC + 288 SC)
- `cm_control_family_map.enterprise_control_id` (`fk_cfm_control`) — **114** rows
- `cm_control_family_enterprise_archive.enterprise_control_id` (`fk_cfea_control`) — **38** rows (EC only)
- `cm_control_team_owners.library_control_id` (`fk_cto_control`) — **289** rows (285 active PRIMARY, 3 active SUPPORTING, 1 ENDED — SC only)
- `cm_control_measure_map.library_control_id` (`fk_cm_cmm_control`) — **67** rows (**62** linked to SC, **5** linked to EC)
- `cm_control_implementations.library_control_id` (`fk_cm_impl_control`) — **4** rows (**ALL 4 linked to EC `ISO27001-*`**, **0 linked to SC**)
- `cm_risk_control_mappings.library_control_id` (`fk_cm_rcm_control`) — **2** rows (**BOTH linked to EC `ISO27001-A.5.1`**, **0 linked to SC**)
- `cm_legacy_enterprise_map.enterprise_control_id` (`fk_lem_enterprise_control`) — **4** rows (EC only)
- `cm_enterprise_security_control_map` (`fk_escm_security`, `fk_escm_enterprise`) — **0** rows

### Inbound Foreign Keys to `cm_measure_catalog.id` (52 rows)
- `cm_control_measure_map.measure_id` (`fk_cm_cmm_measure`) — **67** rows
- `cm_implementation_measures.measure_id` (`fk_cm_im_measure`) — **5** rows
- `cm_legacy_control_measure_map.measure_id` (`fk_lcm_measure`) — **0** rows
- `cm_measure_source_map.measure_id` (`fk_msm_measure`) — **12** rows (1:1 provenance bridge to `framework_controls` & `cm_legacy_control_registry`)

### Audit & Assessment Tables
- `cm_audit_log`: **939** rows (no FK to entity tables — survives deprecation/rebuild).
- `cm_control_assessments`: **0** rows; `cm_measure_assessments`: **0** rows; `cm_risk_control_assessments`: **0** rows.

---

## 5. APIs, UI & RBAC Surfaces Audited (`VERIFIED`)

- **UI Panels**: `governance/index.php`, `governance/includes/cm_control_family_panel.php`, `cm_security_controls_panel.php`, `cm_enterprise_controls_panel.php`, `cm_legacy_manage_panel.php`; `control-management/implementations.php`, `assessments.php`, `risk_mappings.php`.
- **API Controller**: `control-management/api/index.php` (enforces `UI\requireApiAccess($uid, 'cm.catalog.manage')` and `CmScopeService::hasValidScope($db, $uid)`).
- **Services**: `CmCatalogService.php`, `CmControlFamilyService.php`, `CmControlOwnershipService.php`, `CmCodeGeneratorService.php`, `CmMeasureSourceService.php`, `CmAuditService.php`.
