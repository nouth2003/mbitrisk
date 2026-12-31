# CM-IMPORT-V2-03 — DATABASE MAPPING & SCHEMA EVIDENCE

**Audit ID:** `CM-IMPORT-V2-INTEGRATION-AUDIT-01`  
**Database Audited:** `mbrisk-db` / `mbriskdata` (Read-only `SHOW CREATE TABLE` & `information_schema`)  
**Audit Date:** 2026-12-25

---

## 1. Core Tables Schema & Key Inventory (`VERIFIED`)

| Table | Primary Key | Code / Unique Columns | Key Foreign Keys | Provenance / Lifecycle Columns | Current Role |
|---|---|---|---|---|---|
| **`framework_controls`** | `id` (`INT(11)` AI) | `control_number` (`VARCHAR(100)`, non-unique `idx_fc_control_number`) | None inbound from CM? No — **referenced by** `cm_legacy_control_registry`, `cm_measure_source_map`, `cm_control_family_framework_map`, `cm_legacy_control_measure_map` | `deleted`, `control_origin`, `definition_source`, `is_implicit`, `migration_source`, `submission_date` | Legacy Control source (3,068 total; 1,815 active non-bridge). **Currently written by legacy `import_controls.php`!** |
| **`cm_legacy_control_registry`** | `id` (`BIGINT UNSIGNED` AI) | `UNIQUE uq_lcr_framework_control (framework_control_id)` | `fk_lcr_framework_control` → `framework_controls.id` | `source_type`, `source_reference`, `source_batch_id`, `source_file_name`, `classification`, `lifecycle_status`, `governance_status`, `mapping_eligible`, `duplicate_group_key`, `is_cm_bridge` (`CHECK = 0`), `provenance_json` | Authoritative Legacy governance & eligibility registry (3,064 rows). |
| **`cm_control_families`** | `id` (`INT(10) UNSIGNED` AI) | `UNIQUE uq_cm_cf_code (family_code VARCHAR(64))` | None | `lifecycle_status` (`active`/`inactive`/`archived`), `owner_team_id`, `row_version`. **NO `external_source_id` column yet.** | Level 1 Control Family catalog (25 archived `ENT-CF-*` + V2 `CF-*`). |
| **`ce_control_library`** | `id` (`INT(11)` AI) | `UNIQUE uk_ce_lib_control_id (control_id VARCHAR(64))` | None | `control_entity_type` (`ENTERPRISE_CONTROL`/`SECURITY_CONTROL`), `status`, `approval_status`, `is_historical`, `historical_reason`, `row_version`. **NO `external_source_id` column yet.** | Level 2 Security Control & Enterprise Control catalog (44 EC active; 288 archived `SC-*` + V2 `{TEAM_PREFIX}-SC-*`). |
| **`cm_control_team_owners`** | `id` (`BIGINT UNSIGNED` AI) | `UNIQUE uq_cto_active_primary (active_primary_key)`, `UNIQUE uq_cto_active_pair (active_pair_key)` | `fk_cto_control` → `ce_control_library.id`; `fk_cto_team` → `team.value` | `ownership_type` (`PRIMARY`/`SUPPORTING`), `status` (`ACTIVE`/`ENDED`), `effective_from`, `effective_to`, `audit_operation_id` | Authoritative SC Team Ownership history. |
| **`cm_control_family_map`** | `id` (`BIGINT UNSIGNED` AI) | `UNIQUE uq_cfm_active_pair (active_pair_key)` | `fk_cfm_family` → `cm_control_families.id`; `fk_cfm_control` → `ce_control_library.id` | `membership_status` (`ACTIVE`/`REMOVED`), `added_by`, `added_at`, `removed_by`, `removed_at` | M:N Family ↔ Security Control membership. |
| **`cm_measure_catalog`** | `id` (`INT(10) UNSIGNED` AI) | `UNIQUE uq_cm_mc_code (measure_code VARCHAR(64))` | None | `source_origin` (`CATALOG`/`LEGACY_CONTROL`), `lifecycle_status` (`draft`/`review`/`approved`/`deprecated`), `row_version`. **NO `external_source_id` column yet.** | Level 3 Control Measure catalog (40 `CATALOG` + 12 `LEGACY_CONTROL`). |
| **`cm_measure_source_map`** | `id` (`BIGINT UNSIGNED` AI) | `UNIQUE uq_msm_measure (measure_id)`, `UNIQUE uq_msm_fc (source_framework_control_id)`, `UNIQUE uq_msm_lcr (source_legacy_registry_id)` | `fk_msm_measure` → `cm_measure_catalog.id`; `fk_msm_fc` → `framework_controls.id`; `fk_msm_lcr` → `cm_legacy_control_registry.id` | `source_control_number`, `duplicate_group_key`, `source_snapshot_json`, `sync_mode`, `bound_by`, `bound_at` | 1:1 Legacy-to-Measure provenance bridge (12 rows). Prevents duplicate Legacy Measure materialization at DB level! |
| **`cm_control_measure_map`** | `id` (`INT(10) UNSIGNED` AI) | `UNIQUE uq_cm_cmm (library_control_id, measure_id, version)`, `UNIQUE uq_cmm_active_pair (active_pair_key)` | `fk_cm_cmm_control` → `ce_control_library.id`; `fk_cm_cmm_measure` → `cm_measure_catalog.id` | `membership_status` (`ACTIVE`/`REMOVED`), `version`, `effective_from`, `effective_to`, `weight_l`, `weight_i` | M:N Versioned SC ↔ Measure association. Prevents duplicate active associations at DB level! |
| **`cm_control_family_framework_map`** | `id` (`BIGINT UNSIGNED` AI) | `UNIQUE uq_cffm_active_pair (active_pair_key)` | `fk_cffm_family` → `cm_control_families.id`; `fk_cffm_framework_control` → `framework_controls.id` | `membership_status` (`ACTIVE`/`REMOVED`) | Read-only historical archive (1 row). Retired per `DEC-ARCH-04`. |
| **`cm_legacy_control_measure_map`** | `id` (`BIGINT UNSIGNED` AI) | `UNIQUE uq_lcm_active_pair (active_pair_key)` | `fk_lcm_framework_control` → `framework_controls.id`; `fk_lcm_measure` → `cm_measure_catalog.id` | `source_type` (`LEGACY_CONTROL`), `membership_status` | Legacy-to-Measure map (0 rows). |
| **`cm_issued_code_registry`** | `code` (`VARCHAR(64)`) | `PRIMARY KEY (code)` | None (decoupled permanent ledger) | `entity_type`, `entity_id`, `team_id`, `issued_by`, `issued_at` | Permanent no-reuse code ledger (V2). |
| **`cm_code_sequences`** | `sequence_key` (`VARCHAR(64)`) | `UNIQUE uq_cm_seq_type_prefix (entity_type, prefix)` | None | `prefix`, `pad_length`, `last_value`, `is_active` | InnoDB `FOR UPDATE` sequence counters (V2). |
| **`team`** & **`team_prefix_registry`** | `team.value` (`INT(11)` AI); `tpr.prefix` (`VARCHAR(20)`) | `UNIQUE uk_team_prefix (prefix)`; `PRIMARY KEY (prefix)` | `fk_team_center` → `centers.id` | `team.prefix`, `team.status` (`ACTIVE`/`INACTIVE`) | 57/57 Teams with immutable Lock-on-Use prefixes. |

---

## 2. Additional Tables Touched by Legacy `/governance/import_controls.php` (`VERIFIED`)

Legacy `import_controls.php` also writes directly to 3 legacy junction tables (none of which belong to Control Management V2):
- `framework_control_type_mappings (control_id, control_type_id)` (line 172)
- `framework_control_mappings (control_id, framework, reference_name)` (line 182)
- `framework_control_to_assets (control_id, asset_id, control_maturity)` (line 193)

And reads legacy lookup tables via `parseDropdownValue()` / `parseOwner()`: `user`, `control_class`, `control_phase`, `control_priority`, `family`.

---

## 3. Schema Gaps for Target V2 Import (`RECOMMENDATION`)

No existing CM table currently stores **`external_source_id`** or **import batch history**:
1. **External Source ID & Idempotency**: Need either nullable `external_source_id VARCHAR(128) DEFAULT NULL` + `external_source_system VARCHAR(64) DEFAULT NULL` columns (or a normalized `cm_external_source_map (source_system, entity_type, external_source_id UNIQUE, internal_entity_id)`) to preserve External Source IDs for CF, SC, and New CM and detect cross-file duplicates deterministically.
2. **Import Audit & Batch History**: Need `cm_import_batches` + `cm_import_batch_items` (mirroring `risk_import_batches` / `risk_import_audit`) to record file checksum, actor, preview hash, row-level outcomes, and correlated `operation_id` into `cm_audit_log`.
