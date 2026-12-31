# PHASE 2 — CONTROL CODE V2 IMPLEMENTATION & TEST REPORT

**Project:** MBIT Risk Management System — Control Management  
**Project Owner:** `bacpn5 — CTO`  
**Execution Date:** 2026-12-25  
**Scope:** Local implementation of Owner-approved Phase 2 Control Code V2 (`DEC-CODE-01` .. `DEC-CODE-08`). No production deployment, no Git push, no CE/OCE changes, no Legacy Control deletions.

---

## 1. Pre-Migration Backup Evidence

- **Backup Path:** `/Users/code_prj/mbrisk/backups/local_pre_phase2_code_v2_20261225/mbriskdata_pre_150.sql` (200 MB)
- **SHA-256:** `de89a26c57dc1157dea6f92af6134037fc9d4874e27a367f205b84ae4d03f409`

---

## 2. Files Created & Modified

| File | Action | Summary |
|---|---|---|
| `code-mbrisk/database/migrations/150_control_code_v2_and_archive.sql` | **Created** | Adds `team.status ENUM('ACTIVE','INACTIVE')`, `cm_issued_code_registry` permanent ledger, `framework_controls.idx_fc_control_number`, seeds `CONTROL_FAMILY_V2` (`CF`, pad 3) & `MEASURE_V2` (`CM`, pad 4), deactivates legacy sequences, and performs **Option 2 Controlled Archival** (zero `DELETE` statements) on legacy 25 `ENT-CF-*` Families and 288 `SC-*` Security Controls while preserving 100% of 44 `ENTERPRISE_CONTROL` rows, 4 Implementations, 2 Risk Mappings, and 1,815 active non-bridge Legacy Controls. |
| `code-mbrisk/database/migrations/150_control_code_v2_and_archive_rollback.sql` | **Created** | Rollback script for Migration 150 schema & sequence metadata. |
| `code-mbrisk/includes/cm/CmCodeGeneratorService.php` | **Updated** | Implemented V2 transaction-safe generator (`CF-001`, per-Team `{TEAM_PREFIX}-SC-001`, and `CM-0001` with 4-table Legacy/Catalog collision-skip), InnoDB `FOR UPDATE` locking, deadlock retry (3x), fail-closed validation on missing `team.prefix` or `team.status = 'INACTIVE'`, and `cm_issued_code_registry` permanent reservation. |
| `code-mbrisk/includes/cm/CmCatalogService.php` | **Updated** | Wired `createControl()` to `nextSecurityControlCode($db, $primaryTeamId, $actorUserId)` and `createMeasure()` to `nextMeasureCode($db, $actorUserId)`, plus `bindIssuedCodeEntity()` on persisted IDs. |
| `code-mbrisk/includes/cm/CmControlFamilyService.php` | **Updated** | Wired `createFamily()` to `nextControlFamilyCode($db, $actorUserId)` + `bindIssuedCodeEntity()`. |
| `code-mbrisk/tests/phase2_control_code_test.php` | **Created** | Automated acceptance & 10-way concurrency test suite against isolated `mbrisk_test123`. |

---

## 3. Post-Migration Local Database Verification (`mbriskdata`)

| Check | Verified Value | Expected | Status |
|---|---|---|---|
| `cm_code_sequences` active V2 rows | `CONTROL_FAMILY_V2` (`CF`, pad 3, `last_value=0`), `MEASURE_V2` (`CM`, pad 4, `last_value=0`) | Active & at `0` | **PASS** |
| Legacy `cm_code_sequences` rows | `CONTROL_FAMILY`, `MEASURE`, `SECURITY_CONTROL` (`is_active = 0`) | Preserved & inactive | **PASS** |
| `cm_control_families` | 25 `archived` (0 deleted) | Clean slate for `CF-001` | **PASS** |
| `ce_control_library` (`ENTERPRISE_CONTROL`) | **44** `active` / `approved` / `is_historical = 0` | 100% untouched | **PASS** |
| `ce_control_library` (`SECURITY_CONTROL`) | **288** `inactive` / `deprecated` / `is_historical = 1` (0 deleted) | Clean slate for `{TEAM_PREFIX}-SC-001` | **PASS** |
| `cm_issued_code_registry` | 25 CF + 288 SC + 52 MEASURE permanently locked | Zero historical code reuse | **PASS** |
| `cm_control_implementations` / `cm_risk_control_mappings` | 4 / 2 (100% intact) | Zero broken links | **PASS** |
| `framework_controls` active non-bridge | **1,815** (1,803 baseline + 12 active business) | 100% untouched | **PASS** |
| `cm_measure_catalog` / `cm_measure_source_map` | 52 / 12 | 100% untouched | **PASS** |
| `risks` | 598 (0 missing `risk_code`) | 100% untouched | **PASS** |

---

## 4. Automated Test Results (Isolated `mbrisk_test123`)

- **PHP Syntax Lint (`php -l`)**: 4/4 files PASS (0 errors).
- **Phase 2 Control Code Suite (`tests/phase2_control_code_test.php`)**: **8 / 8 PASSED, 0 FAILED**
  - `P2-CF01`: Control Family allocates `CF-001`, `CF-002` (3-digit, independent of Team Prefix).
  - `P2-SC01`: Security Control allocates per-Team `TPCLOUD-SC-001`, `TPCLOUD-SC-002`, `TPSOC-SC-001`.
  - `P2-SC02`: Fail-closed rejection when `team.prefix IS NULL` or `team.status = 'INACTIVE'`.
  - `P2-SC03`: `TPCLOUD-SC-001` stays immutable across Team rename, Center move, and `CmControlOwnershipService::reassignPrimaryTeam()`.
  - `P2-CM01`: CM New allocates `CM-0001`, skips Legacy `CM-0002` in `framework_controls`, allocates `CM-0003` without altering Legacy Control.
  - `P2-CONC-CM`: 10 parallel processes allocate exact unique `CM-0004`..`CM-0013` (0 duplicates, 0 deadlocks).
  - `P2-CONC-SC`: 10 parallel processes allocate exact unique `TPCLOUD-SC-003`..`TPCLOUD-SC-012` (0 duplicates, 0 deadlocks).
  - `P2-ISO`: Risk Code uses Center Prefix ONLY (`P2CB-1`), strictly isolated from Team Prefix & CF/SC/CM V2.
- **Phase 1 Team Prefix Regression (`tests/phase1_team_prefix_test.php`)**: **24 / 24 PASSED, 0 FAILED**.

---

## 5. Next Action Pending Project Owner Sign-Off

- Sign off [TEAM-PREFIX-MASTER.md](file:///Users/code_prj/mbrisk/TEAM-PREFIX-MASTER.md) (57 Teams, specifically resolving `RISK`, `PMOTKTN`, `INBTEST`, `BIZSOL`, `IMPSOL`, and Teams `51` & `65`) to authorize controlled backfill of `team.prefix` on existing Teams so they can begin creating `{TEAM_PREFIX}-SC-001` Security Controls.
