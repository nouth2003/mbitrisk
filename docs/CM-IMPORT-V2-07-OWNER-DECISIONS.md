# CM-IMPORT-V2-07 — OWNER DECISION REGISTER

**Audit ID:** `CM-IMPORT-V2-INTEGRATION-AUDIT-01`  
**Project Owner:** `bacpn5 — CTO`  
**Date:** 2026-12-25  
**Status:** **READ-ONLY AUDIT & DESIGN COMPLETE — AWAITING OWNER RATIFICATION BEFORE ANY IMPLEMENTATION.**

---

## Unresolved Owner Decisions (`DEC-IMP-01` .. `DEC-IMP-07`)

| Decision ID | Decision Required | Options | Technical Recommendation | Owner Approval |
|---|---|---|---|---|
| **DEC-IMP-01** | **Target URL & Legacy Page Replacement** | (A) Upgrade `/governance/import_controls.php` in-place into the unified V2 Control Management Import UI (retiring legacy `framework_controls` Excel upload) vs (B) Lock `/governance/import_controls.php` permanently and build a new page under `/control-management/import.php` | **(A)** Upgrade `/governance/import_controls.php` in-place (with tab/mode routing to `control-management/api/index.php`) so existing bookmarks & Governance menu work seamlessly while retiring legacy `framework_controls` writes. | **PENDING** |
| **DEC-IMP-02** | **External Source ID Storage** | (A) Normalized `cm_external_source_map` table (`UNIQUE (source_system, entity_type, external_source_id)`) vs (B) Add `external_source_id` column directly to each of `cm_control_families`, `ce_control_library`, `cm_measure_catalog` | **(A) `cm_external_source_map`** — additive, zero `ALTER` on core catalog tables, supports multi-source provenance (e.g., `NIST`, `ISO`, `INTERNAL_EXCEL`) and clean idempotency. | **PENDING** |
| **DEC-IMP-03** | **Duplicate Row Handling on Re-Import** | (A) Idempotent reuse/skip of existing entities matched by `external_source_id` (and create any new child associations) vs (B) Fail entire batch if any `external_source_id` already exists | **(A) Idempotent reuse/skip** with explicit preview labels (`CREATE NEW` / `REUSE EXISTING` / `ASSOCIATE` / `SKIP`), while failing closed on ambiguous title-only collisions without `external_source_id`. | **PENDING** |
| **DEC-IMP-04** | **Freeze Legacy `framework_controls` Writes (`gov_legacy_readonly_enabled`)** | (A) Set `settings.gov_legacy_readonly_enabled = '1'` when V2 Import goes live (prevents new unreviewed rows like `#10493..#10504`) vs (B) Keep `'0'` | **(A) Set `gov_legacy_readonly_enabled = '1'`** to permanently freeze Legacy Controls as a read-only provenance source and eliminate drift between `1,803` and `1,815+`. | **PENDING** |
| **DEC-IMP-05** | **Handling of the 12 Recent Manual Legacy Records (`#10493..#10504`) & `#10503` Title Typo** | (A) Keep all 12 as eligible Legacy Measure sources (`LEG-MSR-10493`..`10504`, already bound 1:1 in `cm_measure_source_map`) and optionally fix duplicated title text on `#10503` in a separate approved ticket vs (B) Keep all 12 untouched as-is | **(A)** Keep all 12 as eligible Legacy Measures (`LEG-MSR-10493`..`10504`); track `#10503` title cleanup separately so zero Legacy records are altered during import integration. | **PENDING** |
| **DEC-IMP-06** | **Imported Entity Initial Approval Status** | (A) Imported SCs & New CMs enter as `draft` (requiring Maker-Checker approval per `GOV-CM-06`) vs (B) Allow System Admin to import directly as `approved` | **(A) `draft`** (preserves existing Maker-Checker SoD invariant in `CmCatalogService::createControl()` and `createMeasure()`). | **PENDING** |
| **DEC-IMP-07** | **Import History & Batch Retention** | (A) Add `cm_import_batches` + `cm_import_batch_items` tables (mirroring `risk_import_batches`) + `cm_audit_log` correlation vs (B) Log to `cm_audit_log` only | **(A)** Add `cm_import_batches` + `cm_import_batch_items` for full file-checksum, preview-hash, and row-level import auditability. | **PENDING** |

---

*End of `CM-IMPORT-V2-INTEGRATION-AUDIT-01` (STRICT READ-ONLY AUDIT & DESIGN). Zero application files, database tables, sequences, or records were modified. Awaiting Project Owner (`bacpn5 — CTO`) ratification.*
