# MBITRisk — Phase 5A: Compliance Data Model Assessment

Read-only assessment. No schema changes.

---

## 1. Decision matrix — where Project/Assessment context belongs

| Table | Semantic type | Project context? | Assessment context? | Reason |
|---|---|---|---|---|
| `framework_control_tests` | DEFINITION | NO | NO | reusable definition; binding belongs in assignment |
| `framework_control_test_audits` | EXECUTION | YES (indirect) | YES (indirect) | execution instance; can reach project/assessment through a new assignment link rather than duplicating columns |
| `framework_control_test_results` | RESULT | indirect (via audit) | indirect (via audit) | belongs to execution |
| `framework_control_test_comments` | EXECUTION | indirect | indirect | child of audit |
| `framework_control_test_results_to_risks` | RESULT→RISK | no new | no new | link by result |
| `compliance_files` | EVIDENCE | indirect via parent | indirect via parent | ref_id already polymorphic; SEC-2 resolves parent scope |
| `test_status` / `test_results` | CONFIGURATION | NO | NO | global lookups |
| `items_to_teams` | ASSIGNMENT-ish | no change | no change | team scope carrier |
| `project_security_assessments` (Phase 1) | ASSESSMENT | YES (exists) | self | existing |

**DECISION = NEEDS DOMAIN DECISION (see target doc):** whether project/assessment context is carried by a new **Assignment** object that both `framework_control_tests` and `framework_control_test_audits` reference, versus adding columns to the execution table. The recommended, least-invasive approach is an **Assignment** object; do not add `project_id` to `framework_control_tests` (definitions are reusable) and avoid duplicating columns across execution/result/evidence.

## 2. Table-by-table disposition (Phase 5 conceptual)

| Table | Disposition | Notes |
|---|---|---|
| `framework_control_tests` | **KEEP / DO NOT CHANGE** (definition) | no project_id; binding via assignment |
| `framework_control_test_audits` | **EXTEND (conceptual)** | optional assignment_id link; keep snapshot semantics |
| `framework_control_test_results` | **KEEP / DO NOT CHANGE** (or EXTEND for finding trigger fields) | add UNIQUE(test_audit_id) as a hardening item |
| `framework_control_test_comments` | **KEEP** | |
| `framework_control_test_results_to_risks` | **KEEP** | |
| `compliance_files` | **KEEP / REUSE** | evidence for Phase 5 reuse; no new store |
| `test_status` / `test_results` | **KEEP** | may need a 'Reviewed/Approved' status (conceptual) |
| `items_to_teams` | **KEEP** | |
| NEW `compliance_assignments` | **NEW (proposed)** | Project+Assessment+TestDefinition+assignee+reviewer+status |
| `project_findings` (Phase 4) | **REUSE** (findings) | no new compliance-finding table |

## 3. FK / index / integrity findings

| Table.column | References | FK? | Nullable? | Delete behavior | Risk |
|---|---|---|---|---|---|
| tests.framework_control_id | framework_controls.id | no | no | — | orphan test if control deleted |
| audits.test_id | tests.id | no | no | hard delete of test leaves audits | snapshot keeps meaning |
| audits.framework_control_id | framework_controls.id | no | no | — | |
| results.test_audit_id | audits.id | no | no | delete_audit removes results | missing UNIQUE (SEC-10) |
| results_to_risks.risk_id | risks.id | no | yes | — | orphan links |
| results_to_risks.test_results_id | results.id | no | yes | delete_audit removes links | |
| compliance_files.ref_id/ref_type | polymorphic | no | yes | delete_audit leaves files (SEC-9) | orphan evidence |
| items_to_teams.item_id/team_id | polymorphic/team | no | yes | — | |

Missing indexes: audits.test_id, results.test_audit_id (only PKs exist). These are hardening items, not Phase 5 schema (documented).

## 4. Historical compatibility

- 4 tests / 2 audits / 0 results / 0 team links / 4 document files. All tests/audits lack project/assessment context → introducing an **additive** assignment model cannot make history ambiguous. Backfill of assignment for legacy audits would require a domain decision (unassigned bucket vs per-project reassignment). No existing record needs rewriting; legacy audits remain valid snapshots.

## 5. Migration strategy (conceptual — NOT implemented)

- New tables `compliance_assignments` (and optional link column on `framework_control_test_audits`) are additive; idempotent `CREATE TABLE IF NOT EXISTS`; nullable link column (no backfill required for empty production data); FK sequencing after table creation; rollback = drop new tables/columns; no destructive rewrite of existing compliance rows.
- Add `UNIQUE(test_audit_id)` on results + `compliance_files` cleanup behavior only as a separately-approved hardening item, not part of the binding feature.

## 6. Performance (read-only review)

- `get_framework_control_test_audits`: fetch-all + PHP filter/sort (no SQL LIMIT); N+1 in `getDefineTestsResponse` (per-control `get_framework_control_tests_by_control_id` + `get_mapping_control_frameworks`); `get_audit_tests` correlated subquery for last result; no FK indexes on audits.test_id / results.test_audit_id. Remediation (Phase 9 / hardening): SQL-side paging, index-only datatables, add indexes.