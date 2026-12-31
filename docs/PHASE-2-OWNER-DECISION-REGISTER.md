# PHASE 2 — OWNER DECISION REGISTER

**Project:** MBIT Risk Management System — Control Management  
**Project Owner:** `bacpn5 — CTO`  
**Date:** 2026-12-25  
**Mode:** Audit & Design Complete — **Awaiting Owner Decisions on PENDING items before any Phase 2 Implementation is authorized.**

---

## Decision Register (`DEC-CODE-01` .. `DEC-CODE-08`)

| Decision ID | Topic | Owner Decision / Technical Proposal | Status |
|---|---|---|---|
| **DEC-CODE-01** | **Control Family (CF) Code Format** | `CF-001` — fixed prefix `CF-`, 3-digit sequence starting from `001`, independent of Team Prefix and Center Prefix, immutable after creation. | **CONFIRMED** |
| **DEC-CODE-02** | **Security Control (SC) Code Format** | `{TEAM_PREFIX}-SC-001` (e.g., `CLOUD-SC-001`) — 3-digit sequence, Team Prefix used for Control Management ONLY, no Center Prefix, no Risk Code, independent of Team Name, immutable after creation (never mutated on Team rename, Center move, or Primary Team Owner reassignment). | **CONFIRMED** |
| **DEC-CODE-03** | **Control Measure — Legacy Preservation** | Preserve original Legacy Control codes & provenance (`framework_controls`, `cm_legacy_control_registry`, `cm_measure_source_map`); never rename/delete/duplicate; retain `DEC-ARCH-02 Option B` (display all 1,803 baseline + 12 active business = 1,815 active non-bridge records with classification/status badges; archived placeholders visible but non-importable by default). | **CONFIRMED** |
| **DEC-CODE-04** | **Control Measure — New Sequence & Collision Handling** | `CM-0001` — fixed prefix `CM-`, 4-digit sequence starting from `0001` in a new independent namespace; check collisions against ALL Legacy Controls (`framework_controls.control_number`, `cm_measure_source_map.source_control_number`) and ALL existing Control Measures (`cm_measure_catalog.measure_code`, `cm_issued_code_registry.code`), auto-skipping occupied numbers (`CM-0001` → `CM-0002`); no Team Prefix; never reuse issued codes. | **CONFIRMED** |
| **DEC-CODE-05** | **CF & SC Rebuild Strategy** | **Technical Recommendation: Option 2 — Controlled Archival & Rebuild.** Soft-archive all 25 old CFs (`ENT-CF-*`) and 288 old SCs (`SC-NNNNNN`), preserve all 44 `ENTERPRISE_CONTROL` rows (`ISO27001-*`), 4 Implementations, 2 Risk Mappings, 1,815 Legacy Controls, and 939 `cm_audit_log` rows; start new `CF-001` and `{TEAM_PREFIX}-SC-001` cleanly from `001` with zero `DELETE` statements. *(Alternative: Option 1 Clean Hard-Delete Rebuild).* | **PENDING OWNER DECISION** |
| **DEC-CODE-06** | **Sequence Storage & Concurrency (incl. SC Sequence Scope)** | **Technical Recommendation:** Extend existing `cm_code_sequences` (`FOR UPDATE` row locking) + add permanent `cm_issued_code_registry` ledger. **Sub-decision required for SC 3-digit sequence scope:** **(A) Per-Team Sequence** (`CLOUD-SC-001`, `SOC-SC-001` — each Team starts at `001`, 999 codes per Team, fits 3 digits cleanly) vs **(B) Global Sequence** (`CLOUD-SC-001`, `SOC-SC-002` — shared 3-digit counter across all 57 Teams, overflows 3 digits after 999 total SCs). **Recommended: (A) Per-Team Sequence** (`SC_TEAM:{TEAM_PREFIX}`) because 3 digits (`001`–`999`) is sized for per-Team capacity while 57 Teams sharing one 3-digit counter would overflow `999` quickly. | **PENDING OWNER DECISION** |
| **DEC-CODE-07** | **Team Prefix Lifecycle & Backfill Gate** | **Technical Recommendation:** (1) Require `team.prefix IS NOT NULL` (fail-closed) before creating any new Security Control; (2) Add `team.status ENUM('ACTIVE','INACTIVE')` in Phase 2 migration if inactive-Team blocking is required; (3) Sign off all 57 rows in `TEAM-PREFIX-MASTER.md` (specifically resolving `RISK`, `PMOTKTN`, `INBTEST`, `BIZSOL`, `IMPSOL`, and Teams `51` & `65`) before running controlled backfill. | **PENDING OWNER DECISION** |
| **DEC-CODE-08** | **Risk Management Isolation** | Team Prefix, `CF-001`, `{TEAM_PREFIX}-SC-001`, and `CM-0001` are strictly isolated to Control Management; Risk Code (`{CENTER_PREFIX}-{RISK_ID}`), Risk ownership, RBAC, and CE/OCE engines remain 100% untouched. | **CONFIRMED** |

---

*End of Phase 2 Audit & Design Deliverables. No Phase 2 implementation, data deletion, or production deployment has been executed. Awaiting Project Owner (`bacpn5 — CTO`) decisions on `DEC-CODE-05`, `DEC-CODE-06`, and `DEC-CODE-07`.*
