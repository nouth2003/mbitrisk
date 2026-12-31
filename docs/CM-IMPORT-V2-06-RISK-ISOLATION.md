# CM-IMPORT-V2-06 — RISK MANAGEMENT & CE/OCE ISOLATION REPORT

**Audit ID:** `CM-IMPORT-V2-INTEGRATION-AUDIT-01`  
**Project Owner:** `bacpn5 — CTO`  
**Audit Date:** 2026-12-25  
**Verdict:** **ISOLATION CONFIRMED** (with 1 legacy risk identified and remediated in target design)

---

## 1. Current & Target Dependency Audit (`VERIFIED`)

| Protected Domain | Current `/governance/import_controls.php` | Target V2 Import Design | Isolation Status |
|---|---|---|---|
| **Risk Code (`risks.risk_code`)** | Does not touch `risks` or `generate_risk_code()`. | Zero reads/writes to `risks` or `generate_risk_code()`. | **ISOLATED** |
| **Risk Ownership & Team Assignment (`risks.team_id`, `risks.center_id`, `user_to_team`, `role_scopes`)** | Does not touch `risks`, `team`, `centers`, or `role_scopes`. | Read-only lookup on `team (value, name, prefix, status)`. Never mutates `team`, `centers`, `risks`, or `role_scopes`. | **ISOLATED** |
| **Center Prefix (`centers.prefix`)** | Does not read or write `centers`. | Never reads or writes `centers.prefix`. | **ISOLATED** |
| **Risk Scoring & CE/OCE Engine (`ce_pipeline.php`, `CmOceEngine.php`, `ce_aggregation_safeguards.php`, `risk_scoring`)** | **Indirect Legacy Risk**: Writing unreviewed rows into `framework_controls` while `gov_legacy_readonly_enabled = 0` expands the legacy control pool visible to legacy risk/mitigation dropdowns. | **Eliminates legacy risk** by freezing `framework_controls` (`gov_legacy_readonly_enabled = 1`) and writing exclusively to CM V2 catalog tables (`cm_control_families`, `ce_control_library` [`SECURITY_CONTROL`], `cm_measure_catalog`). Zero changes to CE/OCE code, formulas, or `risk_scoring`. | **ISOLATED** |
| **Risk-to-Control References (`cm_risk_control_mappings` [2 rows], `ce_risk_controls` [2 rows])** | Does not delete or modify Risk-Control mappings. | Additive-only import (`CREATE` / `ASSOCIATE`); never deletes or modifies `ENTERPRISE_CONTROL` rows (`44`), `cm_control_implementations` (`4`), `cm_risk_control_mappings` (`2`), or `ce_risk_controls` (`2`). | **ISOLATED** |

---

## 2. Mandatory Guardrails for Implementation

1. Import endpoints MUST NEVER accept or modify `ENTERPRISE_CONTROL` rows (`control_entity_type = 'ENTERPRISE_CONTROL'`).
2. Import endpoints MUST NEVER write to `risks`, `risk_scoring`, `centers`, `team`, `role_scopes`, `user_to_team`, `cm_risk_control_mappings`, or `ce_risk_controls`.
3. Import endpoints MUST NEVER execute `DELETE` or `UPDATE` on `framework_controls` (strictly read-only provenance source for Legacy Measures).
4. Post-implementation acceptance MUST re-verify SHA-256 hashes of `ce_pipeline.php`, `CmOceEngine.php`, and `ce_aggregation_safeguards.php`, plus pass all CE/OCE and Risk isolation test suites.
