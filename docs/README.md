# mbrisk Documentation

This directory contains all project documentation organized by category.

## Recent changes

- **2026-12-15 — G4-R Package 1 fail-closed DB config (Stage B): BLOCKED.** The approved source
  remediation could not be applied: `includes/config.php` and `includes/functions.php` trigger a PHP
  parse error on any code modification (unmodified files parse cleanly; root cause not isolatable —
  see implementation report). A complete fail-closed guard was written to
  `includes/mbrisk_db_guard.php` (valid, unwired). Production restored and unchanged (598/157,
  HTTP 200). D (production migration plan) and E (credential exposure) completed as design/assessment.
  **A7 PENDING; production NOT authorized.** See
  [closure report](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_CLOSURE_REPORT.md).
- **2026-12-15 — G4-R Package 1 fail-closed DB config (Stage A audit/design): STOP — awaiting
  approval.** Read-only audit confirmed `includes/config.php` hardcodes a fallback to production
  host/user/password/database (`getenv('DB_*') ?: <prod>`); the Docker entrypoint `SIMPLERISK_DB_*`
  injection is a silent no-op; the production password is hardcoded in 5 files. Remediation design
  (explicit fail-closed config + `MBRISK_ENV` allowlist) and an approval request produced. **No
  source modified.** See
  [approval request](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_2_APPROVAL_REQUEST.md).
- **2026-12-15 — G4-R Package 1 R1 (isolated HTTP test environment): BLOCKED.** Audit of the Docker
  architecture found `includes/config.php` hardcodes production DB fallback
  (`DB_DATABASE ?: 'mbriskdata'` + production host/user/password), so an isolated HTTP environment
  cannot be safely provisioned without an approved source change. Provisioning stopped at the gate;
  a fail-closed config change is proposed in
  [P1_HTTP_ENV_SOURCE_CHANGE_REQUEST.md](./go-live-closure/G4-R/Package-1/P1_HTTP_ENV_SOURCE_CHANGE_REQUEST.md).
  No application source/schema/config modified; production unchanged. R1 remains **BLOCKED**.
- **2026-12-15 — G4-R Package 1 residual closure: PASS WITH CONDITIONS.** Residual assessment and
  validation. R2 (157-snapshot scale & integrity) **PASS 26/26**; R5 (audit-log 277,613→277,615)
  **EXPLAINED** (two normal admin events, not validation); R3 (deadlock retry) **DESIGN COMPLETE —
  NOT AUTHORIZED**; R4 (CLI guard) **fail-closed confirmed, fail-early not implemented**; R1
  (HTTP-session RBAC/CSRF) **BLOCKED** — the only HTTP entry point serves production `mbriskdata`
  (no isolated test HTTP environment). No application source/schema/config modified. **A7 PENDING;
  production NOT authorized; G4 NOT CLOSED.** See
  [residual closure report](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_CLOSURE_REPORT.md).
- **2026-12-15 — G4-R Package 1 runtime validation & migration rehearsal: PASS WITH CONDITIONS.**
  Executed on the isolated clone `mbrisk_test123` (Docker PHP 8.3.30 / MariaDB 10.11.16). Existing
  retention suite 24/24 PASS; migration 141 rollback/reapply rehearsal 29/29 PASS; D2 snapshot
  preservation verified byte-for-byte with atomic audit; lock-contention/deadlock fail closed with
  no partial state; RBAC/CSRF/direct-bypass and CLI/seed guards verified. Production `mbriskdata`
  unchanged (598/57/16/5/157/347/165/277,615). Residuals (non-blocking): deadlock auto-retry not
  implemented; HTTP-session security coverage gap; 157-snapshot scale simulation not run. **A7 not
  recommended; no production deployment.** See
  [consolidated report](./go-live-closure/G4-R/Package-1/P1_RUNTIME_VALIDATION_AND_MIGRATION_REHEARSAL_REPORT.md).
- **2026-12-15 — G4-R Package 1 Stage 1: PASS WITH CONDITIONS (implementation complete).**
  Approvals A1–A6 and decisions D2/D6/D7 granted (2026-12-15); D1/D3/D4 remain pending as
  constraints; D8 deferred. Centralized retention service (`includes/review_cycle_retention.php`)
  archives before every destructive Review Cycle deletion; D2 preserves live snapshots with an
  atomic audit event; CSRF on all destructive forms; bulk delete requires `system_admin`; CLI/seed
  scripts enforce a test-DB guard; migration 141 (additive) + rollback written. Runtime test
  execution, migration rehearsal, and live-baseline re-verification are pending the isolated
  `mbrisk_test123` clone. **No production deployment (A7 separate).** G4 remains **FAIL**. See
  [Stage 1 report](./go-live-closure/G4-R/Package-1/P1_STAGE_1_IMPLEMENTATION_REPORT.md).
- **2026-12-15 — G4-R Package 1 Stage 0 (design only): D2 APPROVED; remaining decisions pending.**
  Full F-G4-01 deletion-path/schema audit completed; four direct destructive paths plus
  cascade/CLI bypasses, missing CSRF, and pending business decisions documented. **D2 approved —
  preserve live snapshots on Approved → Draft with atomic audit event (implementation NOT
  implemented).** No source, schema, configuration, or business data changed; Stage 1 is **NOT
  authorized**; G4 remains **FAIL** and production **NO-GO**. See
  [Package 1 Stage 0 report](./go-live-closure/G4-R/Package-1/P1_STAGE_0_AUDIT_AND_APPROVAL_REPORT.md).
- **2026-12-15 — G4-R Phase 0 (design only): PASS WITH CONDITIONS.** Read-only audit and
  remediation design for F-G4-01 (snapshot retention), F-G4-02 (CE queue), F-G4-03 (control
  references), F-G4-04 (approval integrity). No source, schema, configuration, or business data
  changed; implementation is **NOT authorized**; G4 remains **FAIL** and production **NO-GO**.
  See [G4-R Phase 0 design & approval report](./go-live-closure/G4-R/G4R_PHASE_0_DESIGN_AND_APPROVAL_REPORT.md).
- **2026-12-15 — Go-Live Closure G4 FAIL:** orphan disposition/integrity review completed
  (16,137 delete-class / 656,101 total orphan rows; 70 tables scanned). High historical-retention
  defect F-G4-01: review-cycle deletion/admin override can delete approved snapshots without
  archiving. No cleanup or schema change executed. See
  [G4_DISPOSITION_CLOSURE_REPORT.md](./go-live-closure/G4/G4_DISPOSITION_CLOSURE_REPORT.md).
- **2026-12-14 — Remediation Phases 0–7 complete:** isolated test database/guard, Team/Risk concurrency
  locking, deletion audit idempotency + atomic job claim, Delete Risks table loading fix, Team 31
  semantic-only acceptance, Team CRUD audit, retention/orphan policy with review-snapshot archiving,
  RBAC revalidation before deletion, bounded pagination, authenticated admin UAT, RBAC scope audit,
  migration rehearsal/rollback, pending deletion-job monitoring, Team/RBAC restoration runbook,
  100k-Risk scale validation, production preflight, and a verified full backup. Production remains
  **NO-GO** until the staging conditions are closed. See
  [Remediation Program (Phase 0-7)](#remediation-program-phase-0-7).
- **2026-12-13 — Target Risk non-degradation (current ∪ planned merge):**
  `ce_merge_controls_for_target_future_state()` now keeps the current per-axis CE when a weaker
  planned row targets the same `control_id`, so Target can no longer regress above Current.
  `CE_EVENT_CACHE_HASH_VERSION` salts `risk_ce_state_cache` so stale target CE is recomputed.
  See [risk-management/CE_PIPELINE_PHASE4.md](./risk-management/CE_PIPELINE_PHASE4.md) and
  [risk-management/CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md](./risk-management/CE_RISK_SCORE_INHERENT_CURRENT_TARGET.md).
- [CHANGELOG_2026-08-25_CE_AUDIT_AND_NOTIFICATIONS.md](./CHANGELOG_2026-08-25_CE_AUDIT_AND_NOTIFICATIONS.md) —
  CE scoring `audit_log` flood fix (Pending Approvals `ERR_TOO_MANY_RETRIES` after risk import) and
  notification bell badge stuck-unread fix (`risk_approval` informational notifications).
- [CHANGELOG_2026-08-17_VRM_RBAC.md](./CHANGELOG_2026-08-17_VRM_RBAC.md) — VRM visibility/permissions (RISK_TEAM,
  menu/create hardening), Risk ID `TPR-YYMMDDHH-NN`, Risk Templates UI, Template Sets residual + Select All,
  clone residual, default coordinator team, "My Risks Open by Team" membership, VRM permission group,
  AUDITOR allowlist, TPRM SoD rule removal (migrations 120–121).

## Structure

- **import/** - Import-related documentation
  - RISK_IMPORT_DOCUMENTATION.md - Risk import feature documentation
  - import_risks_documentation.md - Detailed import risks documentation
  - IMPORT_README.md - Import feature README

- **risk-management/** - Risk and governance documentation
  - REPORTS_PERFORMANCE_PRECOMPUTED_SCORES.md - Reports perf: denormalized scores, migration 043, no runtime SSOT
  - MY_RISKS_REPORT_CHANGES_SUMMARY.md - My Risks report changes
  - RISK_MGMT_VIEWER_ROLE_IMPLEMENTATION.md - Risk management viewer role
  - TROUBLESHOOTING.md - Troubleshooting guide
  - review_cycles_documentation.md - Review cycles documentation
  - README_export_report_my_risks.md - Export report documentation

- **code-mbrisk/docs/** - Application-specific documentation
  - AI_MULTI_PROVIDER_REFACTOR.md - External LLM integration analysis & phased refactor plan
  - risk-management/AI_RISK_ASSISTANT.md - In-process P4 CE assistant
  - risk-management/ADVANCED_RISK_INTELLIGENCE.md - P3 overlap, simulation, appetite

- **deployment/** - Docker and deployment documentation (empty - to be populated)

- **engineering/** - Engineering standards
  - SAFE_TEST_DATA_CLEANUP.md - Safe test-data cleanup rules and the isolated test database guard
  - TEAM_RBAC_RESTORATION_RUNBOOK.md - Team/RBAC restoration, migration rehearsal, monitoring, Center 23

- **audit/** - Phase 0 read-only audits (pre-implementation baseline)
  - executive_summary.md - Executive summary of the MBITRisk security capability assessment
  - gap_analysis.md - Security capability gap analysis
  - implementation_roadmap.md - The phased implementation roadmap (Phases 1–9)
  - current_architecture.md, business_workflows.md, database_inventory.md, database_relationships.md,
    integration_map.md, legacy_inventory.md, performance_baseline.md
  - compliance_audit.md, governance_audit.md, rbac_audit.md, risk_ce_audit.md, security_audit.md, api_audit.md

- **architecture/** - MBITRisk Security lifecycle design, discovery and readiness audits (Phases 1–9)
  - phase1_foundation_design.md - Phase 1: Project/Application security foundation
  - phase4_findings_remediation_design.md, phase4_hardening_preflight.md - Phase 4 design
  - phase5a_compliance_discovery.md, phase5_compliance_*.md, phase5_legacy_mutation_hardening.md - Phase 5
  - phase6_risk_ce_reconciliation*.md, phase6_readiness_audit.md - Phase 6
  - phase7_discovery_report.md, phase7_security_gate.md, phase7_readiness_audit.md - Phase 7
  - phase8_discovery_report.md, phase8_post_production_monitoring.md, phase8_readiness_audit.md - Phase 8
  - phase9_discovery_report.md, phase9_reporting.md, phase9_readiness_audit.md - Phase 9
  - project_management_ui_integration.md - Project Management UI (detail + posture) integration
  - project_risk_integration.md - P6: Project ↔ Risk / CE / Control / Treatment integration
  - application_security_target.md - Target architecture for the security lifecycle

- **phases/** - Completion / implementation reports (Phases 1–9)
  - PHASE_1_COMPLETION_REPORT.md … PHASE_9_IMPLEMENTATION_REPORT.md
  - PRE_PHASE_5_READINESS_REPORT.md, PHASE_5_POST_IMPLEMENTATION_AUDIT_REPORT.md, PHASE_5_HARDENING_REPORT.md
  - PROJECT_MANAGEMENT_UI_FIX_REPORT.md - Project Management + Project Detail + Security Posture UI fix
  - P6_PROJECT_RISK_INTEGRATION_REPORT.md - P6: Complete CE/Risk integration for Project Management

- **Root docs** - General project documentation
  - README.md - This file
  - structure.md - Project structure documentation
  - USER_MANAGEMENT.md - User Management UI: Add Users, Manage Users table/actions, search/sort, RBAC notes
  - adr/ADR-001-risk-id-canonicalization.md - Risk ID 1:1 canonicalization (final)
  - CENTER_TEAM_UNIFICATION_PLAN.md - Center team unification plan
  - MULTI_TEAM_FIX_VI.md - Multi-team fix documentation
  - phase7_cleanup_documentation.md - Phase 7 cleanup documentation
  - rbac_audit.md - RBAC audit documentation

---

## Remediation Program (Phase 0-7)

The remediation program closed the findings in `POST_REMEDIATION_INDEPENDENT_VERIFICATION_REPORT.md`.
All phases below are **PASS**. Phase 4+ require explicit approval.

| Phase | Scope | Status | Evidence |
|---|---|---|---|
| 0 | Isolated test DB + safety guard; no real-record destructive tests | PASS | [PHASE_0_TEST_SAFETY_VERIFICATION_REPORT.md](../PHASE_0_TEST_SAFETY_VERIFICATION_REPORT.md) |
| 1 | Team/Risk concurrency locking + in-transaction revalidation | PASS | [PHASE_1_TEAM_RISK_CONCURRENCY_VERIFICATION_REPORT.md](../PHASE_1_TEAM_RISK_CONCURRENCY_VERIFICATION_REPORT.md) |
| 2 | Deletion audit idempotency + atomic job claim | PASS | Migration 137; `includes/risk_delete_integrity.php`; `tests/phase2_audit_idempotency_test.php` |
| 2.1 | Delete Risks table loading regression | PASS | [PHASE_2_1_RISK_TABLE_REGRESSION_FIX_REPORT.md](../PHASE_2_1_RISK_TABLE_REGRESSION_FIX_REPORT.md) |
| 3 | Team 31 semantic-only acceptance + Team CRUD audit | PASS | [PHASE_3_TEAM_RESTORATION_AND_AUDIT_REPORT.md](../PHASE_3_TEAM_RESTORATION_AND_AUDIT_REPORT.md); [TEAM_31_RESTORATION_ACCEPTANCE.md](../TEAM_31_RESTORATION_ACCEPTANCE.md) |
| 4 | Retention/orphan policy + review-snapshot archiving; existing orphans retained | PASS | [PHASE_4_RETENTION_AND_ORPHAN_POLICY_REPORT.md](../PHASE_4_RETENTION_AND_ORPHAN_POLICY_REPORT.md) |
| 5 | RBAC scope revalidation, bounded pagination, authenticated admin UAT | PASS (local) | [PHASE_5_RBAC_PERFORMANCE_UAT_REPORT.md](../PHASE_5_RBAC_PERFORMANCE_UAT_REPORT.md) |
| 6 | RBAC scope audit, migration rehearsal, deletion-job monitoring, manifest/Center 23, restoration runbook | PASS | [PHASE_6_STAGING_READINESS_REPORT.md](../PHASE_6_STAGING_READINESS_REPORT.md) |
| 7 | 100k-Risk scale validation, production preflight, verified backup, final readiness | PASS WITH CONDITIONS | [PHASE_7_PRODUCTION_READINESS_REPORT.md](../PHASE_7_PRODUCTION_READINESS_REPORT.md) |

**Operational references**

- `tests/test_db_bootstrap.php` — mutation-test guard/reset; requires `DB_DATABASE=mbrisk_test123`.
- `database/migrations/137_risk_deletion_idempotency.sql` — unique `(operation_id, risk_id)` audit key and atomic deletion-job claim.
- `database/migrations/138_team_audit_log.sql` — `team_audit_log`; `includes/team_audit.php`; `governance/team_audit.php`.
- `database/migrations/139_risk_review_snapshot_archive.sql` — review-snapshot archive table and `BEFORE DELETE` trigger.
- `includes/risk_review_archive.php` — archive readiness/read helpers; `scripts/audit_risk_orphans.php`; `scripts/cleanup_risk_orphans.php`.
- `tests/phase5_rbac_scope_test.php`, `tests/phase5_pagination_test.php` — RBAC revalidation and bounded pagination.
- `database/migrations/140_rbac_scope_audit.sql` — structured RBAC GRANT/UPDATE/REVOKE audit.
- `includes/rbac_scope_audit.php`; `admin/rbac_scope_audit.php`; `api/rbac_assignment.php`.
- `scripts/rehearse_migrations.php` — isolated 135–140 rollback/apply rehearsal.
- `scripts/load_test_delete_risks.php` — 100k synthetic scale test (test DB only).
- `scripts/production_preflight.php` — read-only production readiness preflight.
- `scripts/monitor_deletion_jobs.php`; `includes/risk_delete_monitor.php`; health-check integration.
- `docs/engineering/TEAM_RBAC_RESTORATION_RUNBOOK.md` — restoration procedure and Center 23 decision.
- `risk_delete_lock_user_scope()` / `risk_delete_revalidate_rbac_scope()` — lock and revalidate the actor scope.
- `get_delete_risk_table()` — bounded by `DELETE_RISKS_MAX_PAGE` (default 50 pages / 5,000 Risks).
- `admin/deletion_jobs.php` — Risk deletion recovery jobs.
- `tests/team_audit_test.php`, `tests/team31_acceptance_test.php` — Phase 3 audit and acceptance checks.

**Team 31:** exact recovery is impossible from the available data (no backup/binlog, no Team 31 rows in
the RBAC exports). The current semantic-only restoration is formally accepted in
`TEAM_31_RESTORATION_ACCEPTANCE.md`. No historical Team audit was fabricated.

**Retention decision:** existing orphan rows are retained by decision. Historical/audit rows are
`retain`; live/derived orphans are visible through `scripts/audit_risk_orphans.php` and can be cleaned
later with the guarded `scripts/cleanup_risk_orphans.php` after an approved backup. No orphan cleanup
was executed in Phase 4.

**Phase 5 conditions:** admin browser UAT passed. Production-scale load testing is still required for
staging, and a future non-admin page gate needs its own UAT. Bounded pagination limits deep access to
the first 5,000 filtered Risks; narrow the filter to reach older Risks.

**Phase 7 production gate:** the 100k-Risk scale validation, preflight, and verified backup are
complete. Production remains **NO-GO** until a production migration/restore drill, binlog/backup
retention approval, non-admin UAT, and formal acceptance of the retained orphans, Center 23, and
Team 31 decisions are completed.

**Test safety:** mutation tests must run against `mbrisk_test123`; `test_db_guard()` refuses
`mbriskdata`. Read-only tests (`org_scope_test.php`, `delete_risks_filter_test.php`,
`team31_acceptance_test.php`) may run against the shared DB.

---

## Production Go-Live Closure (G0–G7)

Controlled operational closure of the Phase 7 conditions. Reports are stored under
`docs/go-live-closure/`. Each phase requires explicit user authorization before the next begins.

| Phase | Scope | Status | Evidence |
|---|---|---|---|
| G0 | Baseline audit and safety verification | PASS | [GO_LIVE_G0_BASELINE_AUDIT.md](./go-live-closure/G0/GO_LIVE_G0_BASELINE_AUDIT.md) |
| G1 | Backup and production clone/restore drill | PASS WITH CONDITIONS | [GO_LIVE_G1_BACKUP_RESTORE_DRILL.md](./go-live-closure/G1/GO_LIVE_G1_BACKUP_RESTORE_DRILL.md) |
| G2 | Backup and binary log governance | PASS WITH CONDITIONS | [GO_LIVE_G2_BACKUP_BINLOG_GOVERNANCE.md](./go-live-closure/G2/GO_LIVE_G2_BACKUP_BINLOG_GOVERNANCE.md) |
| G3 | Non-admin authenticated UI UAT | PASS WITH CONDITIONS (F-G3-01 fixed 2026-12-15) | [GO_LIVE_G3_NON_ADMIN_UAT.md](./go-live-closure/G3/GO_LIVE_G3_NON_ADMIN_UAT.md) |
| G4 | Retained orphan data disposition | FAIL | [G4_DISPOSITION_CLOSURE_REPORT.md](./go-live-closure/G4/G4_DISPOSITION_CLOSURE_REPORT.md) |
| G5 | Organizational business sign-off | NOT STARTED | — |
| G6 | User Scope Management verification | NOT STARTED | — |
| G7 | Final production go-live assessment | NOT STARTED | — |

### G4-R — Retention & Integrity Remediation (Phase 0)

Phase 0 is a read-only audit and design package for the G4 findings. **Implementation is NOT
authorized; G4 remains FAIL and production remains NO-GO.** No source, schema, configuration, or
business data was modified.

| Phase 0 deliverable | Link |
|---|---|
| Repository audit | [G4R_0_1_REPOSITORY_AUDIT.md](./go-live-closure/G4-R/G4R_0_1_REPOSITORY_AUDIT.md) |
| Database audit | [G4R_0_2_DATABASE_AUDIT.md](./go-live-closure/G4-R/G4R_0_2_DATABASE_AUDIT.md) |
| Snapshot retention design (F-G4-01) | [G4R_0_3_SNAPSHOT_RETENTION_DESIGN.md](./go-live-closure/G4-R/G4R_0_3_SNAPSHOT_RETENTION_DESIGN.md) |
| CE queue design (F-G4-02) | [G4R_0_4_CE_QUEUE_DESIGN.md](./go-live-closure/G4-R/G4R_0_4_CE_QUEUE_DESIGN.md) |
| Control reference design (F-G4-03) | [G4R_0_5_CONTROL_REFERENCE_DESIGN.md](./go-live-closure/G4-R/G4R_0_5_CONTROL_REFERENCE_DESIGN.md) |
| Approval integrity design (F-G4-04) | [G4R_0_6_APPROVAL_INTEGRITY_DESIGN.md](./go-live-closure/G4-R/G4R_0_6_APPROVAL_INTEGRITY_DESIGN.md) |
| Remediation roadmap | [G4R_0_7_REMEDIATION_ROADMAP.md](./go-live-closure/G4-R/G4R_0_7_REMEDIATION_ROADMAP.md) |
| Phase 0 design & approval report | [G4R_PHASE_0_DESIGN_AND_APPROVAL_REPORT.md](./go-live-closure/G4-R/G4R_PHASE_0_DESIGN_AND_APPROVAL_REPORT.md) |

### G4-R Package 1 — F-G4-01 Snapshot Retention (Stage 0 → Stage 1)

**Stage 0 audit + Stage 1 implementation (PASS WITH CONDITIONS).** Approvals A1–A6 and decisions
D2/D6/D7 granted (2026-12-15); D1/D3/D4 remain pending (honored as constraints); D8 deferred. The
centralized retention service protects every destructive Review Cycle path; D2 preserves live
snapshots with an atomic audit event; CSRF + `system_admin` bulk delete + CLI/seed test-DB guards
implemented; migration 141 (additive) + rollback written. Runtime validation (isolated
`mbrisk_test123` clone) is a pending condition; production deployment (A7) is separate. G4 remains
FAIL.

| Stage 0 deliverable | Link |
|---|---|
| Complete deletion-path audit | [P1_0_1_COMPLETE_DELETION_PATH_AUDIT.md](./go-live-closure/G4-R/Package-1/P1_0_1_COMPLETE_DELETION_PATH_AUDIT.md) |
| Database/FK audit | [P1_0_2_DATABASE_AND_FK_AUDIT.md](./go-live-closure/G4-R/Package-1/P1_0_2_DATABASE_AND_FK_AUDIT.md) |
| Archival service design | [P1_0_3_ARCHIVAL_SERVICE_IMPLEMENTATION_DESIGN.md](./go-live-closure/G4-R/Package-1/P1_0_3_ARCHIVAL_SERVICE_IMPLEMENTATION_DESIGN.md) |
| Migration/rollback plan | [P1_0_4_MIGRATION_AND_ROLLBACK_PLAN.md](./go-live-closure/G4-R/Package-1/P1_0_4_MIGRATION_AND_ROLLBACK_PLAN.md) |
| Test/acceptance plan | [P1_0_5_TEST_AND_ACCEPTANCE_PLAN.md](./go-live-closure/G4-R/Package-1/P1_0_5_TEST_AND_ACCEPTANCE_PLAN.md) |
| Business decisions/approvals | [P1_0_6_BUSINESS_DECISIONS_AND_APPROVALS.md](./go-live-closure/G4-R/Package-1/P1_0_6_BUSINESS_DECISIONS_AND_APPROVALS.md) |
| Stage 0 approval report | [P1_STAGE_0_AUDIT_AND_APPROVAL_REPORT.md](./go-live-closure/G4-R/Package-1/P1_STAGE_0_AUDIT_AND_APPROVAL_REPORT.md) |

| Stage 1 deliverable | Link |
|---|---|
| Implementation report | [P1_1_IMPLEMENTATION_REPORT.md](./go-live-closure/G4-R/Package-1/P1_1_IMPLEMENTATION_REPORT.md) |
| Migration validation report | [P1_2_MIGRATION_VALIDATION_REPORT.md](./go-live-closure/G4-R/Package-1/P1_2_MIGRATION_VALIDATION_REPORT.md) |
| Test results | [P1_3_TEST_RESULTS.md](./go-live-closure/G4-R/Package-1/P1_3_TEST_RESULTS.md) |
| Data integrity & regression report | [P1_4_DATA_INTEGRITY_AND_REGRESSION_REPORT.md](./go-live-closure/G4-R/Package-1/P1_4_DATA_INTEGRITY_AND_REGRESSION_REPORT.md) |
| Rollback & recovery validation | [P1_5_ROLLBACK_AND_RECOVERY_VALIDATION.md](./go-live-closure/G4-R/Package-1/P1_5_ROLLBACK_AND_RECOVERY_VALIDATION.md) |
| Stage 1 implementation report | [P1_STAGE_1_IMPLEMENTATION_REPORT.md](./go-live-closure/G4-R/Package-1/P1_STAGE_1_IMPLEMENTATION_REPORT.md) |
| Stage 1 approval-gap report (resolved) | [P1_STAGE_1_APPROVAL_GAP_REPORT.md](./go-live-closure/G4-R/Package-1/P1_STAGE_1_APPROVAL_GAP_REPORT.md) |

| Runtime validation deliverable | Link |
|---|---|
| Preflight report | [P1_RUNTIME_0_PREFLIGHT_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RUNTIME_0_PREFLIGHT_REPORT.md) |
| Baseline report | [P1_RUNTIME_1_BASELINE_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RUNTIME_1_BASELINE_REPORT.md) |
| Existing test suite results | [P1_RUNTIME_2_EXISTING_TEST_RESULTS.md](./go-live-closure/G4-R/Package-1/P1_RUNTIME_2_EXISTING_TEST_RESULTS.md) |
| Migration rehearsal report | [P1_RUNTIME_3_MIGRATION_REHEARSAL_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RUNTIME_3_MIGRATION_REHEARSAL_REPORT.md) |
| Functional & integrity report | [P1_RUNTIME_4_FUNCTIONAL_AND_INTEGRITY_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RUNTIME_4_FUNCTIONAL_AND_INTEGRITY_REPORT.md) |
| Security & bypass report | [P1_RUNTIME_5_SECURITY_AND_BYPASS_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RUNTIME_5_SECURITY_AND_BYPASS_REPORT.md) |
| Regression & coverage report | [P1_RUNTIME_6_REGRESSION_AND_TEST_COVERAGE_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RUNTIME_6_REGRESSION_AND_TEST_COVERAGE_REPORT.md) |
| Final integrity report | [P1_RUNTIME_7_FINAL_INTEGRITY_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RUNTIME_7_FINAL_INTEGRITY_REPORT.md) |
| Consolidated validation report | [P1_RUNTIME_VALIDATION_AND_MIGRATION_REHEARSAL_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RUNTIME_VALIDATION_AND_MIGRATION_REHEARSAL_REPORT.md) |

| Residual-closure deliverable | Link |
|---|---|
| Preflight & source audit | [P1_RESIDUAL_0_PREFLIGHT_AND_SOURCE_AUDIT.md](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_0_PREFLIGHT_AND_SOURCE_AUDIT.md) |
| HTTP security audit | [P1_RESIDUAL_1_HTTP_SECURITY_AUDIT.md](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_1_HTTP_SECURITY_AUDIT.md) |
| HTTP security test results | [P1_RESIDUAL_1_HTTP_SECURITY_TEST_RESULTS.md](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_1_HTTP_SECURITY_TEST_RESULTS.md) |
| Snapshot scale design | [P1_RESIDUAL_2_SNAPSHOT_SCALE_DESIGN.md](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_2_SNAPSHOT_SCALE_DESIGN.md) |
| Snapshot scale test results | [P1_RESIDUAL_2_SNAPSHOT_SCALE_TEST_RESULTS.md](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_2_SNAPSHOT_SCALE_TEST_RESULTS.md) |
| Deadlock retry design | [P1_RESIDUAL_3_DEADLOCK_RETRY_DESIGN_AND_APPROVAL.md](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_3_DEADLOCK_RETRY_DESIGN_AND_APPROVAL.md) |
| CLI guard assessment | [P1_RESIDUAL_4_CLI_GUARD_ASSESSMENT.md](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_4_CLI_GUARD_ASSESSMENT.md) |
| Audit-log discrepancy report | [P1_RESIDUAL_5_AUDIT_LOG_DISCREPANCY_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_5_AUDIT_LOG_DISCREPANCY_REPORT.md) |
| Residual closure report | [P1_RESIDUAL_CLOSURE_REPORT.md](./go-live-closure/G4-R/Package-1/P1_RESIDUAL_CLOSURE_REPORT.md) |

| R1 HTTP-env deliverable | Link |
|---|---|
| Existing environment audit | [P1_HTTP_ENV_0_EXISTING_ENVIRONMENT_AUDIT.md](./go-live-closure/G4-R/Package-1/P1_HTTP_ENV_0_EXISTING_ENVIRONMENT_AUDIT.md) |
| Source change request | [P1_HTTP_ENV_SOURCE_CHANGE_REQUEST.md](./go-live-closure/G4-R/Package-1/P1_HTTP_ENV_SOURCE_CHANGE_REQUEST.md) |
| R1 closure report | [P1_HTTP_ENV_CLOSURE_REPORT.md](./go-live-closure/G4-R/Package-1/P1_HTTP_ENV_CLOSURE_REPORT.md) |

| DB-config remediation (Stage A) | Link |
|---|---|
| Audit report | [P1_DB_CONFIG_0_AUDIT_REPORT.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_0_AUDIT_REPORT.md) |
| Remediation design | [P1_DB_CONFIG_1_REMEDIATION_DESIGN.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_1_REMEDIATION_DESIGN.md) |
| Approval request | [P1_DB_CONFIG_2_APPROVAL_REQUEST.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_2_APPROVAL_REQUEST.md) |

| DB-config remediation (Stage B) | Link |
|---|---|
| Implementation report | [P1_DB_CONFIG_3_IMPLEMENTATION_REPORT.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_3_IMPLEMENTATION_REPORT.md) |
| Automated test results | [P1_DB_CONFIG_4_AUTOMATED_TEST_RESULTS.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_4_AUTOMATED_TEST_RESULTS.md) |
| Docker validation report | [P1_DB_CONFIG_5_DOCKER_VALIDATION_REPORT.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_5_DOCKER_VALIDATION_REPORT.md) |
| Regression report | [P1_DB_CONFIG_6_REGRESSION_REPORT.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_6_REGRESSION_REPORT.md) |
| Rollback plan & verification | [P1_DB_CONFIG_7_ROLLBACK_PLAN_AND_VERIFICATION.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_7_ROLLBACK_PLAN_AND_VERIFICATION.md) |
| Production migration plan (design) | [P1_DB_CONFIG_D_PRODUCTION_MIGRATION_PLAN.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_D_PRODUCTION_MIGRATION_PLAN.md) |
| Credential exposure assessment | [P1_DB_CONFIG_E_CREDENTIAL_EXPOSURE_ASSESSMENT.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_E_CREDENTIAL_EXPOSURE_ASSESSMENT.md) |
| Closure report | [P1_DB_CONFIG_CLOSURE_REPORT.md](./go-live-closure/G4-R/Package-1/P1_DB_CONFIG_CLOSURE_REPORT.md) |
| HTTP env provisioning report | [P1_HTTP_ENV_1_PROVISIONING_REPORT.md](./go-live-closure/G4-R/Package-1/P1_HTTP_ENV_1_PROVISIONING_REPORT.md) |
| HTTP env isolation results | [P1_HTTP_ENV_1_ISOLATION_TEST_RESULTS.md](./go-live-closure/G4-R/Package-1/P1_HTTP_ENV_1_ISOLATION_TEST_RESULTS.md) |

---

## MBITRisk Security Lifecycle (Phases 1–9)

The MBITRisk platform implements a complete Project → Go-Live → Post-Production security lifecycle on the
SimpleRisk base. Each phase is implemented, migration-guarded (idempotent, non-destructive), test-covered
(`tests/phase*_test.php`), and documented under `architecture/` + `phases/`.

```
Project → Security Intake → Classification → Security Assessment → Security Profiles
   → Canonical Risks → Controls / CE → Compliance → Findings → Risk/CE Reconciliation
   → Security Gate → Go-Live → Post-Production Monitoring → Periodic Review / Material Trigger
   → Reassessment → Security Gate Re-evaluation → Portfolio & Security Reporting
```

| Phase | Capability | Migration |
|---|---|---|
| 1 | Project/Application security foundation + RBAC scope model + compliance hardening (SEC-1/2/4/5) | 126 |
| 2 | Security intake + deterministic classification engine (LOW/MEDIUM/HIGH/CRITICAL) | 127 |
| 3 | Security assessment templates + profiles (WEB-INTERNET/MOBILE/API/DATA-SENSITIVE/AI/THIRD-PARTY) → canonical risks/controls | 128 |
| 4 | Findings & remediation lifecycle | 129 |
| 5 | Compliance integration (project-scoped assignments, finalized semantics, SoD, hardened legacy mutation) | 130 |
| 6 | Risk/CE reconciliation (canonical finding ↔ risk review; never mutates Risk/CE) | 131 |
| 7 | Security Gate (configurable criteria, state machine, stale detection, controlled lifecycle milestone) | 132 |
| 8 | Post-production security monitoring & reassessment (periodic + material-change triggers, gate re-entry) | 133 |
| 9 | Portfolio & security reporting (read-only SQL-side projections; no new tables) | none |

**Architecture boundaries (Phases 1–9):** no parallel Risk/CE/Compliance/Finding/Reconciliation/Gate domains;
unified RBAC + project scope on every operation; canonical `audit_log` object-id offsets (+2000 projects,
+3000 findings, +4000 compliance assignments, +5000 reconciliations, +6000 security gates, +7000 monitoring);
no `permission_to_user` / `$_SESSION['admin']` / `check_permission()` authority; exact-ID test cleanup only.

---

## Project Management UI

The Project entity is managed through a dedicated UI layer over the canonical Phase 1–9 domains (no parallel
project domain):

| Page | URL | Project param |
|---|---|---|
| Project Management (list, create, edit, delete-draft) | `projects/management.php` | list (`page`,`sort`,`filters`) |
| Project Detail (hub: compact security dashboard + Security Risks) | `projects/detail.php` | `?id=N` |
| Security Posture (read-only Phase 9 projection) | `reports/security_posture.php` | `?project_id=N` |
| Portfolio | `reports/security_portfolio.php` | `?project_id=N` (optional) |

- Reuses the canonical Project API/service layer (`project_get/create/update/delete`, `project_scope_sql_filter`,
  `project_in_user_scope`) and the Phase 9 reporting projection (`security_report_project_posture`).
- RBAC: `project.view/create/update/delete`; GLOBAL/CENTER/TEAM object scope enforced server-side.
- Read-only boundaries: the UI never writes Risk/CE/Compliance/Finding/Reconciliation/Gate/Monitoring data and
  never calls `compute_ce_pipeline()` / `get_risk_scores()`.
- Project Detail uses a compact dashboard (header, Overview, Risk KPI strip, Security Posture grid, native
  disclosure details) scoped under `.project-security-dashboard`; the Security Risks section below is preserved
  unchanged. Verified at 1920×1080 and 1440×900 (fits above the fold, no horizontal overflow).
- Tests: `tests/project_management_page_test.php`, `tests/project_management_ui_integration_test.php`.
- Docs: `docs/architecture/project_management_ui_integration.md`, `docs/phases/PROJECT_MANAGEMENT_UI_FIX_REPORT.md`.

See `docs/audit/executive_summary.md` (Phase 0 baseline), `docs/architecture/application_security_target.md`
(target architecture), and `docs/phases/PHASE_9_IMPLEMENTATION_REPORT.md` (latest phase report).