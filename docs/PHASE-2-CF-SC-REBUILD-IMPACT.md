# PHASE 2 — CONTROL FAMILY & SECURITY CONTROL REBUILD IMPACT ANALYSIS

**Project:** MBIT Risk Management System — Control Management  
**Project Owner:** `bacpn5 — CTO`  
**Mode:** STRICT READ-ONLY IMPACT ANALYSIS (NO `DELETE`, `TRUNCATE`, `DROP`, OR DESTRUCTIVE MIGRATION EXECUTED)  
**Date:** 2026-12-25

---

## 1. Exact Scope & Verified Dependency Inventory (`VERIFIED`)

Project Owner (`bacpn5 — CTO`) noted that from a business standpoint, existing **Control Families (CF)** and **Security Controls (SC)** may be rebuilt from scratch under the new `CF-001` and `{TEAM_PREFIX}-SC-001` code standards. Below is the exact verified dependency map in `mbriskdata`:

| Dependency Area | Verified Live Count | Impact if CF (25 rows) & SC (288 rows) Are Rebuilt |
|---|---:|---|
| **Control Families (`cm_control_families`)** | 25 (`ENT-CF-001`..`025`: 21 active, 4 archived) | Target of rebuild (`CF-001`..). |
| **Security Controls (`ce_control_library`, `control_entity_type='SECURITY_CONTROL'`)** | 288 (`SC-000001`..`SC-000380`: 285 active, 3 historical) | Target of rebuild (`{TEAM_PREFIX}-SC-001`..). |
| **Enterprise Controls (`ce_control_library`, `control_entity_type='ENTERPRISE_CONTROL'`)** | **44** (`ISO27001-A.5.*`) | **MUST NOT BE DELETED.** Referenced by all 4 `cm_control_implementations`, both `cm_risk_control_mappings`, and 4 `cm_legacy_enterprise_map` rows. |
| **Control Measure — Legacy (`framework_controls` + `cm_legacy_control_registry` + `cm_measure_source_map` + `cm_measure_catalog` `LEGACY_CONTROL`)** | 3,068 `framework_controls` (1,815 active non-bridge), 3,064 registry, 12 bound `LEG-MSR-*` | **ZERO impact on Legacy source records or provenance.** Only `cm_control_measure_map` edges (62 SC-to-Measure links) and 1 historical row in `cm_control_family_framework_map` touch CF/SC. |
| **Control Measure — Catalog (`cm_measure_catalog`, `CATALOG`)** | 40 (35 `MSR-*`, 5 `CM-A51x-M0x`) | **Preserved 100%.** Only their 62 mapping edges in `cm_control_measure_map` pointing to old SCs are affected; the 5 edges pointing to `ENTERPRISE_CONTROL` remain untouched. |
| **Risk Mappings (`cm_risk_control_mappings` & `ce_risk_controls`)** | **0** linked to SC (`2` in `cm_risk_control_mappings` link to EC `ISO27001-A.5.1`; `2` in `ce_risk_controls` link to `A.8.16`/`A.5.1`) | **ZERO Risk references broken** — provided `ENTERPRISE_CONTROL` rows (44) are strictly excluded from rebuild! |
| **Implementations & Assessments (`cm_control_implementations`, `cm_control_assessments`, `cm_measure_assessments`, `cm_risk_control_assessments`)** | 4 implementations (ALL on `ENTERPRISE_CONTROL`); **0** assessments | **ZERO active implementations or assessments lost** if `ENTERPRISE_CONTROL` rows are preserved. |
| **Team Ownership (`cm_control_team_owners`)** | 289 rows (285 active PRIMARY, 3 active SUPPORTING, 1 ENDED) | **Blocked by `fk_cto_control` on hard delete.** Must be archived/ended or rebuilt alongside new SCs. |
| **Family Memberships (`cm_control_family_map`, `cm_control_family_enterprise_archive`, `cm_control_family_framework_map`)** | 114 + 38 + 1 rows | **Blocked by FKs (`fk_cfm_family`, `fk_cfm_control`, `fk_cfea_family`, `fk_cfea_map`, `fk_cffm_family`) on hard delete.** |
| **Audit History (`cm_audit_log`)** | 939 rows (no FK to entity tables) | **Preserved** on soft archival; if hard-deleted, `entity_id` references in `cm_audit_log` become dangling historical pointers. |

---

## 2. Rebuild Strategy Options Comparison

| Dimension | Option 1: Clean Hard-Delete Rebuild | Option 2: Controlled Archival & Rebuild (**RECOMMENDED**) | Option 3: In-Place Migration Preserving Historical IDs |
|---|---|---|---|
| **Mechanism** | Backup DB → `DELETE` 288 SCs, 25 CFs, and dependent child map rows (`cm_control_family_map`, `cm_control_family_enterprise_archive`, `cm_control_family_framework_map`, `cm_control_team_owners`, SC rows in `cm_control_measure_map`) → reset new sequences `CF-001` & `{TEAM_PREFIX}-SC-001`. | Backup DB → **Soft-archive** all 25 old CFs (`lifecycle_status = 'archived'`) and all 288 old SCs (`status = 'inactive'`, `approval_status = 'deprecated'`, `is_historical = 1`), soft-end their active memberships (`REMOVED`/`ENDED`), deactivate legacy `ENT-CF` & `SC` sequences → activate new `CF-001` & `{TEAM_PREFIX}-SC-001` sequences cleanly from `001`. | Keep existing `id` PKs for 25 CFs & 288 SCs, rewrite `family_code` (`ENT-CF-001` → `CF-001`) and `control_id` (`SC-000001` → `{TEAM_PREFIX}-SC-001`) in place. |
| **FK & Referential Integrity** | High risk — requires deleting across 6 FK-constrained tables; breaks `cm_audit_log` `entity_id` traceability. | **100% intact.** Zero FK drops, zero deleted rows, zero dangling `cm_audit_log` references. | Intact, but violates `control_id` immutability invariant (`CmControlOwnershipService`). |
| **CM Legacy & CM New Safety** | Safe if `WHERE control_entity_type = 'SECURITY_CONTROL'` is exact, but mistake risks wiping EC or Measure links. | **Maximum safety.** Zero `DELETE` statements executed on production/local tables. | Safe for CM, but mixes old test/draft CFs (e.g., `ENT-CF-004 "bắc control123"`, duplicate `PERSONNEL SECURITY` `018`/`019`) into clean catalog. |
| **Risk Management Impact** | Zero *only if* 44 `ENTERPRISE_CONTROL` rows are untouched. | **Zero.** 44 `ENTERPRISE_CONTROL` rows + 2 `cm_risk_control_mappings` + 4 `cm_control_implementations` remain untouched. | Zero. |
| **Clean Starting Codes (`CF-001`, `CLOUD-SC-001`)** | Yes (`CF-001`, `CLOUD-SC-001`). | **Yes!** Old codes are `ENT-CF-*` and `SC-NNNNNN` — **zero namespace overlap** with `CF-001` and `{TEAM_PREFIX}-SC-001`! | Partial — carries over dirty draft CFs/SCs and requires renaming existing codes. |
| **Rollback Simplicity** | Requires full SQL dump restore. | **Trivial reversible SQL** (re-activate archived rows) + full backup snapshot. | Requires full backup restore to undo code rewrites. |

---

## 3. Recommended Strategy (`RECOMMENDATION` — `DEC-CODE-05`)

**Adopt Option 2 — Controlled Archival & Rebuild**:
1. **Why it wins**: Because old codes use `ENT-CF-NNN` and `SC-NNNNNN`, archiving them leaves the new `CF-001` and `{TEAM_PREFIX}-SC-001` namespaces **100% clean from `001`**, with **zero `DELETE` statements**, **zero FK risk**, **zero loss of `cm_audit_log` history**, and **zero impact on the 44 `ENTERPRISE_CONTROL` rows, 4 Implementations, 2 Risk Mappings, and 1,815 Legacy Controls**.
2. **Pre-Rebuild Mandatory Backup & Rollback Plan**:
   - Full `mariadb-dump --single-transaction --routines --triggers mbriskdata` + SHA-256 checksum verified before any migration.
   - Archive operation runs inside a single transaction recording one correlated `operation_id` in `cm_audit_log` so every archived row can be audited or restored deterministically.
   - UI default views already filter out `lifecycle_status = 'archived'` (CF) and `is_historical = 1` / `deprecated` (SC), so users see a completely clean slate ready for `CF-001` and `{TEAM_PREFIX}-SC-001`.
