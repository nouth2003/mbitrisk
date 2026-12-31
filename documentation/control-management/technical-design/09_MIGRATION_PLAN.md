# 09 — Phased Migration Plan (Design Only — No SQL Executed)

**Strict Policy:** Zero migration files are created or run during this audit/design phase. Every phase requires explicit sign-off and a verified rollback path.

---

## Migration 0 — Baseline & Quarantine Prep
- **Preconditions:** Full `mariadb-dump` backup of `mbriskdata`; schema snapshot; record baseline `current_risk` / `target_risk` for all `598` risks.
- **Data Baseline Verification:** Confirm exact counts (`risks=598`, `risk_scoring=598`, `ce_control_library=37`, `rce_live=12`, `rce_orphan=1,316`, `rc_orphan=200`).
- **Separate Governance Decision:** Obtain Data Owner approval to archive (into `*_archive` dump) the `1,316` orphan `rce` rows and `200` orphan `risk_controls` rows — **never delete without explicit archive approval**.
- **Rollback:** Restore from pre-migration backup.

## Migration 1 — Control Catalog & Measure Catalog
- **Preconditions:** Migration 0 baseline signed off; business approval on initial Measure Catalog & weights.
- **SQL Outline (Conceptual):** Additive `ALTER TABLE ce_control_library ADD COLUMN ...`; `CREATE TABLE cm_measure_catalog`, `cm_control_measure_map`.
- **Transformation:** Preserve all 37 `ce_control_library.id` / `control_id` values unchanged; seed approved Measure Catalog and M:N mappings.
- **Validation:** `COUNT(ce_control_library) = 37`, zero broken `ce_control_library_translations` joins for active controls.
- **Rollback:** Drop `cm_control_measure_map`, `cm_measure_catalog`; leave `ce_control_library` rows intact.

## Migration 2 — Control Implementations & Team Inheritance
- **Preconditions:** Migration 1 validated; scope mapping (`ORGANIZATION`/`CENTER`/`TEAM`/`SYSTEM`/`APPLICATION`) approved.
- **SQL Outline (Conceptual):** `CREATE TABLE cm_control_implementations`, `cm_implementation_measures`.
- **Transformation:** Create initial implementations referencing verified `team.value` / `centers.id` / `assets.id` / `projects.value`; instantiate default `INHERITED` measures.
- **Validation:** Zero invalid `primary_team_id` / `owner_team_id`; every `INHERITED` measure matches parent `primary_team_id`.
- **Rollback:** Drop `cm_implementation_measures`, `cm_control_implementations`.

## Migration 3 — Assessment Tables & Legacy DE/OCE Preservation
- **Preconditions:** Migration 2 validated.
- **SQL Outline (Conceptual):** `CREATE TABLE cm_measure_assessments`, `cm_control_assessments`.
- **Transformation:** Do **NOT** fabricate OCE values for unassessed measures; flag any legacy imported assessments without evidence as `Legacy/Unverified`; preserve all existing `ce_change_log`, `ce_effectiveness_audit_log`, and `framework_controls` DE values untouched.
- **Validation:** Zero overwritten historical assessments; `COUNT(ce_change_log)` unchanged (`>= 2,706`).
- **Rollback:** Drop `cm_control_assessments`, `cm_measure_assessments`.

## Migration 4 — Risk–Control Mapping & Assessment
- **Preconditions:** Migration 3 validated.
- **SQL Outline (Conceptual):** `CREATE TABLE cm_risk_control_mappings`, `cm_risk_control_assessments`; optional additive traceability columns on `risk_control_effectiveness`.
- **Transformation:** Map the `12` live `risk_control_effectiveness` rows (across 7 live risks) only where verified `ce_control_library` mapping exists; leave unmapped legacy `rce` rows untouched in legacy mode.
- **Validation:** `COUNT(live rce)` unchanged; zero orphan `risk_id` in `cm_risk_control_mappings`.
- **Rollback:** Drop `cm_risk_control_assessments`, `cm_risk_control_mappings`.

## Migration 5 — CE Pipeline Shadow Calculation & Controlled Cutover
- **Preconditions:** Migrations 1–4 validated on `mbrisk_test123`.
- **Shadow Mode:** Compute `cm_risk_control_assessments` in shadow mode and compare against baseline `risk_scoring.current_risk` / `target_risk` for all 598 risks; reconcile every delta with Risk Manager before enabling live sync into `risk_control_effectiveness`.
- **Acceptance Criteria:** 100% deterministic match on unchanged risks; idempotent re-sync produces zero duplicate rows; `compute_ce_pipeline()` unit/hardening tests pass 100%.
- **Rollback:** Disable sync feature flag; `risk_control_effectiveness` retains last known-good state.

## Migration 6 — Legacy Transition (Post-UAT Only)
- **Preconditions:** Formal UAT sign-off + business approval.
- **Action:** Mark legacy `risk_controls` / `ce_risk_controls` read-only/deprecated; **never** delete historical audit logs or `risk_scoring_history`.
