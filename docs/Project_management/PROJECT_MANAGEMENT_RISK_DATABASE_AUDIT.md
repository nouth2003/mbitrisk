# Project Management Risk Module — Database Audit

**Audit Date:** 2026-12-15
**Database:** MySQL `mbriskdata` accessed read-only via `docker exec mbrisk-db mysql -umbriskuser -p... mbriskdata`
**Mode:** Read-only. Only `SELECT`, `SHOW`, and `DESCRIBE` statements were executed. No writes, DDL, migrations, or data repairs were performed.

---

## 1. Executive Summary

Read-only inspection of the live schema and data shows:

- **1 project** exists (`projects.value = 937`, `team_id = 2`, `center_id = 1`, `lifecycle_stage = draft`).
- **598 risks** exist; **0** have `project_id > 0`; none point to project 937.
- **`project_risks` contains 2 rows, both dangling**: they reference risk ids 2739 and 2997, neither of which exists in `risks`. `project_risks` has **no foreign key on `risk_id`** by explicit migration design, and the application’s link path can swallow insert errors.
- All workflow tables are empty: assessments, findings, remediations, retests, compliance assignments, reconciliations, gates, gate evaluations/conditions, monitoring, snapshots, and reassessment requests/triggers are all **0 rows**. Only seed/configuration tables are populated (6 security profiles, 1 assessment template with 10 items, 1 gate policy with 9 criteria, 1 monitoring policy with 10 triggers), plus 27 `project.*` permissions and role grants.
- **Missing foreign keys** exist on `project_security_profile_links`, `project_assessment_to_risks`, and assessment templates/items; finding/reconciliation reference columns are also unconstrained.
- **Cascading deletion risk:** six tables have `ON DELETE CASCADE` to `projects`; deleting a project erases all security artifacts in those tables, while FK-less tables can leave orphans.
- **Audit log:** 277,615 total rows; `log_type='project'` = 6,299; project audit uses synthetic `risk_id = project_id + 2000` (e.g., `risk_id=2937` has 26 project rows for project 937). `audit_log` has no `object_id` column.

---

## 2. Schema Conventions and Key Observations

- `projects` primary key is `value` (not `id`): `projects(value, name, status, center_id, team_id, lifecycle_stage, security_classification, classification_points, classification_calculated, status, planned_go_live, project_owner, technical_owner, business_owner, consultant, ...)`. Project names are stored encrypted (display decoded as “project new for bacpn5”).
- No `project_manager` or `created_by` column exists on `projects`; ownership fields are `project_owner`, `technical_owner`, `business_owner`, `consultant`.
- Lifecycle enum: `draft`, `active`, `completed`, `closed`; live project 937 is `draft`.
- Many project/security tables use `ON DELETE CASCADE` to `projects(value)`; only selected relation columns have FKs; several mapping tables have no FK constraints at all.
- Migrations 126–134 define the project security foundation/assessment/findings/compliance/reconciliation/gate/monitoring/project-risks schema; 135–141 add org hierarchy, risk deletion integrity, retention/audit/RBAC scope.
- Migration `134_project_risks.sql` explicitly documents that `project_risks.risk_id` has **no FK** (“legacy risk-table convention; index only”), with only `fk_pr_project` on `project_id`.

---

## 3. Live Row Counts (Read-Only Snapshot)

Queries executed against `mbriskdata` at audit time:

| Table | Row Count | Notes |
|---|---:|---|
| `projects` | 1 | id/value 937, `draft`, center 1, team 2 |
| `project_risks` | 2 | ids 28 and 44; **both dangling** (`risk_id` 2739, 2997 absent) |
| `project_security_assessments` | 0 | — |
| `project_security_profiles` | 6 | Seeded lookup rows |
| `project_security_profile_links` | 0 | No FK to projects |
| `project_assessment_templates` | 1 | `WEB_BASELINE` “Web Application Security Baseline”, enabled, version 1 |
| `project_assessment_template_items` | 10 | 6 `risk` items + 4 `requirement` items for template 1 |
| `project_assessment_to_risks` | 0 | No FK constraints |
| `project_findings` | 0 | — |
| `project_finding_remediations` | 0 | — |
| `project_finding_retests` | 0 | — |
| `compliance_assignments` | 0 | — |
| `finding_risk_reconciliations` | 0 | — |
| `security_gate_policies` | 1 | `DEFAULT` “Default Security Gate Policy”, active |
| `security_gate_criteria` | 9 | All valid (0 orphan criteria; join to policies succeeds) |
| `security_gates` | 0 | — |
| `security_gate_evaluations` | 0 | — |
| `security_gate_conditions` | 0 | — |
| `security_monitoring_policies` | 1 | `DEFAULT` “Default Security Monitoring Policy”, active |
| `security_monitoring_triggers` | 10 | Seeded trigger configuration |
| `security_monitoring` | 0 | — |
| `security_posture_snapshots` | 0 | — |
| `security_reassessment_requests` | 0 | — |
| `security_reassessment_triggers` | 0 | — |
| `risks` | 598 | 0 rows with `project_id > 0`; 0 for project 937 |
| `audit_log` | 277,615 | See audit section |

Additional verified counts:
- `SELECT COUNT(*) FROM risks WHERE project_id = 937;` → **0**
- `SELECT COUNT(*) FROM risks WHERE project_id IS NOT NULL AND project_id <> 0;` → **0**
- `SELECT COUNT(*) FROM project_risks pr LEFT JOIN risks r ON r.id = pr.risk_id WHERE r.id IS NULL;` → **2** (dangling)
- `SELECT COUNT(*) FROM security_gate_criteria gc LEFT JOIN security_gate_policies gp ON gp.id = gc.policy_id WHERE gp.id IS NULL;` → **0** (criteria are owned by the default policy).
- `SELECT COUNT(*) FROM permissions;` → **150**; `project.*` permissions = **27**.

---

## 4. Live Project and Project→Risk Data

### 4.1 Project row (single live project)
| Column | Value |
|---|---|
| `value` | 937 |
| `name` | encrypted at rest; displayed as `project new for bacpn5` |
| `lifecycle_stage` | `draft` |
| `center_id` / `team_id` | 1 / 2 |
| `status` | 1 |
| `security_classification` | `medium` (classification_points 7; calculated `medium`; no override observed in prior inspection) |
| `planned_go_live` | 2026-10-31 |
| `project_owner` / `technical_owner` / `business_owner` / `consultant` | 101 / 9 / 0 / 0 |

Note: schema has no `project_manager`/`created_by`; queries against `projects.id` error (`Unknown column 'id'`), confirming PK is `value`.

### 4.2 `project_risks` rows and dangling join
| id | project_id | risk_id | relationship_type | is_primary | created_by | created_at | Referenced risk exists? |
|---:|---:|---:|---|---:|---:|---|---|
| 28 | 937 | 2739 | `project_specific` | 0 | 9 | 2026-10-06 06:42:29 | **No (0)** |
| 44 | 937 | 2997 | `project_specific` | 0 | 9 | 2026-11-01 03:18:32 | **No (0)** |

Findings:
- 2/2 live relationship rows are orphaned; `project_risk_list()` inner-joins `risks`, so Project Detail displays no linked risks despite these rows.
- `project_risks.risk_id` index exists (`idx_pr_risk`), but no FK to `risks.id`.
- Migration 134 backfill would only have seeded links existing at migration time from `risks.project_id > 0`; risks 2739/2997 were subsequently removed/absent without relationship cleanup (or were never valid). `risk_delete_integrity.php` lists `project_risks` under delete, so these orphans indicate either pre-integrity deletions or a bypass/cleanup gap; either way no DB constraint prevents them.
- `risks.project_id` has no FK to `projects.value`; 0 risks currently point to projects, but future deletions could leave dangling pointers.

### 4.3 Risk mode / scoring context relevance
- Assessment-generated risks use `CONTROL_BASED` (`includes/project_assessment.php:390`), while project-created risks use `RISK_BASED`/`LI_BASED` (`includes/project_risk.php:91-92`). Both write canonical `risks`/`risk_scoring`; generated risks also write `project_assessment_to_risks`, not `project_risks`. No rows currently exist in these tables (assessment/finding tables empty), so no live divergent rows were observed, but the schema/application contract is fragmented.

---

## 5. Foreign Key Map (information_schema)

Query: `KEY_COLUMN_USAGE` joined to `REFERENTIAL_CONSTRAINTS` for project/security/reconciliation/monitoring tables, ordered by table/constraint.

| Table | Column | Constraint | References | ON DELETE |
|---|---|---|---|---|
| `compliance_assignments` | `assessment_id` | `fk_ca_assessment` | `project_security_assessments` | SET NULL |
| `compliance_assignments` | `project_id` | `fk_ca_project` | `projects` | CASCADE |
| `finding_risk_reconciliations` | `finding_id` | `fk_rec_finding` | `project_findings` | CASCADE |
| `project_findings` | `project_id` | `fk_finding_project` | `projects` | CASCADE |
| `project_finding_remediations` | `finding_id` | `fk_finding_rem_finding` | `project_findings` | CASCADE |
| `project_finding_retests` | `finding_id` | `fk_finding_retest_finding` | `project_findings` | CASCADE |
| `project_risks` | `project_id` | `fk_pr_project` | `projects` | CASCADE |
| `project_security_assessments` | `project_id` | `fk_psa_project` | `projects` | CASCADE |
| `security_gates` | `policy_id` | `fk_sg_policy` | `security_gate_policies` | RESTRICT |
| `security_gates` | `project_id` | `fk_sg_project` | `projects` | CASCADE |
| `security_gate_conditions` | `gate_id` | `fk_sgcond_gate` | `security_gates` | CASCADE |
| `security_gate_criteria` | `policy_id` | `fk_sgc_policy` | `security_gate_policies` | CASCADE |
| `security_gate_evaluations` | `gate_id` | `fk_sge_gate` | `security_gates` | CASCADE |
| `security_monitoring` | `policy_id` | `fk_smon_policy` | `security_monitoring_policies` | RESTRICT |
| `security_monitoring` | `project_id` | `fk_smon_project` | `projects` | CASCADE |
| `security_monitoring_triggers` | `policy_id` | `fk_smt_policy` | `security_monitoring_policies` | CASCADE |
| `security_posture_snapshots` | `monitoring_id` | `fk_sps_monitoring` | `security_monitoring` | CASCADE |
| `security_reassessment_requests` | `monitoring_id` | `fk_srr_monitoring` | `security_monitoring` | CASCADE |
| `security_reassessment_triggers` | `monitoring_id` | `fk_srt_monitoring` | `security_monitoring` | CASCADE |
| `security_reassessment_triggers` | `reassessment_request_id` | `fk_srt_request` | `security_reassessment_requests` | SET NULL |

### 5.1 Tables/columns with **no FK constraints** (confirmed by absence in information_schema result and DESCRIBE)
- `project_security_profile_links` (`project_id`, `profile_code`, composite PK; no FKs). Described columns: `project_id int NOT NULL PRI`, `profile_code varchar(40) NOT NULL PRI`; no project/profile FK.
- `project_assessment_to_risks` (PK `assessment_id, template_item_id`, index `idx_patr_risk` on `risk_id`; **no FK** to assessments, risks, template items, or controls).
- `project_assessment_templates` and `project_assessment_template_items` (no FK constraints returned).
- `project_findings` columns beyond `project_id` (`risk_id`, `assessment_id`, `source_id`, `owner_id`, `control_id`, etc.) unconstrained.
- `finding_risk_reconciliations` columns beyond `finding_id` (`risk_id`, `project_id`, reviewer fields) unconstrained; unique `uq_rec_finding_risk (finding_id, risk_id)`.
- `compliance_assignments` columns `test_id`, `assignee_id`, `reviewer_id` etc. not returned as FK columns (only assessment and project FKs exist).
- `project_risks.risk_id` intentionally no FK per migration 134; `risks.project_id` no FK to `projects.value`.

### 5.2 Cascade impact of project deletion
A hard `DELETE FROM projects WHERE value = <id>` (`includes/project_security.php:423-447`) triggers DB cascades to:
- `project_risks` (rows removed; risks themselves untouched; `risks.project_id` left pointing to deleted project if ever set),
- `project_security_assessments` (cascades? `project_assessment_to_risks` has no FK, so mapping rows orphaned; `compliance_assignments.assessment_id` SET NULL but assignments also cascade by `project_id`),
- `project_findings` → cascades `project_finding_remediations`, `project_finding_retests`, `finding_risk_reconciliations`,
- `compliance_assignments`,
- `security_gates` → cascades `security_gate_evaluations`, `security_gate_conditions`,
- `security_monitoring` → cascades `security_posture_snapshots`, `security_reassessment_requests`, `security_reassessment_triggers`.
Rows in FK-less `project_security_profile_links` would remain orphaned after project deletion. No archive/retention mechanism is implemented in the schema for these cascade-deleted artifacts.

---

## 6. Indexes and Constraints Inventory (Verified)

From `SHOW`/information_schema/DDL review:
- `project_risks`: PK `id`; unique `uq_project_risk (project_id, risk_id)`; index `idx_pr_risk (risk_id)`; FK `fk_pr_project`.
- `project_security_assessments`: PK `id`; indexes `idx_psa_project_id (project_id)`, `idx_psa_status (status)`; FK `fk_psa_project`.
- `project_security_profile_links`: PK `(project_id, profile_code)` only; no FK/index beyond PK.
- `project_assessment_to_risks`: PK `(assessment_id, template_item_id)`; index `idx_patr_risk (risk_id)`; no FKs.
- `project_findings`: PK `id`; FK `fk_finding_project`; indexes on project/status etc. per migration 129 (information_schema index query returned project/parent indexes; not all index names enumerated due query truncation).
- `project_finding_remediations`, `project_finding_retests`: PK `id`; FKs to `project_findings` CASCADE.
- `compliance_assignments`: PK `id`; indexes `idx_ca_assessment`, `idx_ca_assignee`, `idx_ca_project`, `idx_ca_reviewer`, `idx_ca_status`, `idx_ca_test`; FKs `fk_ca_assessment` SET NULL, `fk_ca_project` CASCADE.
- `finding_risk_reconciliations`: PK `id`; unique `uq_rec_finding_risk (finding_id, risk_id)`; indexes `idx_rec_reviewer`, `idx_rec_risk`, `idx_rec_state`; FK `fk_rec_finding` CASCADE.
- `security_gate_policies`: PK `id`; unique `uq_sgp_code (code)`; active policy query by `active=1`.
- `security_gate_criteria`: PK `id`; unique `uq_sgc_policy_key (policy_id, criterion_key)`; FK `fk_sgc_policy` CASCADE.
- `security_gates`: PK `id`; unique `uq_sg_project (project_id)` (one gate per project); FKs `fk_sg_project` CASCADE, `fk_sg_policy` RESTRICT.
- `security_gate_evaluations`, `security_gate_conditions`: PK `id`; FK `gate_id` CASCADE.
- `security_monitoring_policies`: PK `id`; unique `uq_smp_code (code)`.
- `security_monitoring_triggers`: PK `id`; unique `uq_smt_policy_type (policy_id, trigger_type)`; FK policy CASCADE.
- `security_monitoring`: PK `id`; unique `uq_smon_project (project_id)`; FKs project CASCADE, policy RESTRICT.
- `security_posture_snapshots`, `security_reassessment_requests`, `security_reassessment_triggers`: PK `id`; FKs per table above; triggers unique dedup `uq_srt_dedup (monitoring_id, trigger_type, trigger_source, trigger_source_id, trigger_fingerprint)`.

---

## 7. Seeded Config and RBAC Data (Live)

### 7.1 Policies / criteria / triggers
- **Assessment template:** id 1, code `WEB_BASELINE`, name “Web Application Security Baseline”, enabled 1, version 1; items: 6 `risk` type, 4 `requirement` type.
- **Security gate:** policy id 1 `DEFAULT` (“Default Security Gate Policy”, active 1); 9 criteria (all required=1; `applies_to`: `all` except `controls_assigned` and `compliance_finalized` apply to `high,critical`):
  - `assessment_approved` config `{"min_approved":1}`
  - `risks_generated` config `{"min_risks":1}`
  - `risk_level_within_threshold` threshold mapping low/medium/high/critical
  - `controls_assigned`
  - `ce_current`
  - `compliance_finalized`
  - `findings_resolved` config `{"block_severities":["critical","high"]}`
  - `reconciliations_complete`
  - `exceptions_valid`
- **Security monitoring:** policy id 1 `DEFAULT` (“Default Security Monitoring Policy”, active 1), config `{"review_interval_days":{"low":365,"medium":180,"high":90,"critical":60}}`; 10 triggers seeded (e.g., `classification_change` high requires reassessment+gate; `profile_change`, `exposure_change` medium; `new_critical_finding` critical requires reassessment+gate; etc.).
- **Security profiles:** 6 seeded lookup rows.

### 7.2 Roles, role_scopes, permissions (live)
Roles: 44 `GLOBAL_ADMIN` (`is_system_admin=1`, 118 `role_permissions` rows; system-admin bypass returns all permission keys via `rbac_unified_permission_set`), 45 `RISK_MANAGER` (59 role permissions, all 27 `project.*`), 47 `AUDITOR` (11 role permissions, 7 `project.*`: `project.view`, `project.assessment.view`, `project.finding.view`, `project.monitoring.view`, `project.reconciliation.view`, `project.security_gate.evaluate`, `project.security_gate.view`), 48 `USER`, 49 `TEAM_LEAD`, 50 `CENTER_DIRECTOR`, 51 `ASSET_OWNER`, 52 `RISK_TEAM` (112 role permissions, all 27 `project.*`), 54 `RISK_OWNER`, 56/57 reviewers. Total permissions 150; `project.*` = 27.
- Live user `value=9`, username `admin` (legacy `role_id=1`): `role_scopes` row 40 → role 44 `GLOBAL_ADMIN`, scope `GLOBAL`; other scoped roles also exist (e.g., TEAM/CENTER entries). Effective project access: system admin all permission keys + GLOBAL scope.
- Live user `value=101`, username `bacpn5` (legacy `role_id=21`): 46 `role_scopes` rows: role 45 `RISK_MANAGER` `GLOBAL`; role 52 `RISK_TEAM` `GLOBAL` plus TEAM scopes including center 1/team 1, center 1/team 2, etc. Project 937 is center 1/team 2, so user 101 is in scope and owns project 937 (`project_owner=101`).
- Permission keys implemented as 27 `project.*`: project CRUD (view/create/update/delete); assessment (view/create/update/submit); finding (view/create/update/assign/close/retest); security_gate (view/evaluate/review/approve/override); reconciliation (view/review/apply); monitoring (view/manage/configure/review/reassess).

---

## 8. Audit Log State and Object-ID Convention

`DESCRIBE audit_log` columns: `timestamp`, `risk_id` (int NOT NULL, indexed), `user_id`, `message`, `ip_address`, `user_agent`, `log_type`, `operation_id` (indexed), `field_name`, `old_value`, `new_value`, `lifecycle_stage` enum. **No `object_id` column exists.**

Live counts:
- Total `audit_log`: **277,615**.
- By `log_type` among project/security types:
  - `project`: **6,299**
  - `finding`: **947**
  - `compliance_assignment`: **1,160**
  - `finding_reconciliation`: **594**
  - `security_gate`: **1,645**
  - `security_monitoring`: **2,276**
- Project audit convention: synthetic object ID in `risk_id` = `project_id + 2000`; verified `SELECT COUNT(*) ... WHERE log_type='project' AND risk_id=2937` → **26** (project 937). `SELECT ... risk_id IN (2937,3937,4937,5937,6937,7937)` returned only 2937 (26), since only project 937 exists and only project-type rows were queried.
- Other offsets referenced in source: findings +3000, compliance assignments +4000, reconciliations +5000, gates +6000, monitoring by id. Risk: synthetic IDs share column with real risk IDs; queries must filter `log_type` (see L-03).

---

## 9. Entity-Relationship Overview (Mermaid)

```mermaid
erDiagram
    PROJECTS ||--o{ PROJECT_RISKS : "project_id FK CASCADE"
    PROJECTS ||--o{ PROJECT_SECURITY_ASSESSMENTS : "project_id FK CASCADE"
    PROJECTS ||--o{ PROJECT_FINDINGS : "project_id FK CASCADE"
    PROJECTS ||--o{ COMPLIANCE_ASSIGNMENTS : "project_id FK CASCADE"
    PROJECTS ||--o{ SECURITY_GATES : "project_id FK CASCADE unique/project"
    PROJECTS ||--o{ SECURITY_MONITORING : "project_id FK CASCADE unique/project"
    PROJECTS ||--o{ PROJECT_SECURITY_PROFILE_LINKS : "project_id (NO FK)"

    RISKS ||--o{ PROJECT_RISKS : "risk_id (NO FK, index only)"
    RISKS ||--o{ PROJECT_ASSESSMENT_TO_RISKS : "risk_id (NO FK)"
    RISKS ||--o{ PROJECT_FINDINGS : "risk_id (NO FK)"
    RISKS ||--o{ FINDING_RISK_RECONCILIATIONS : "risk_id (NO FK)"

    PROJECT_SECURITY_ASSESSMENTS ||--o{ PROJECT_ASSESSMENT_TO_RISKS : "assessment_id (NO FK)"
    PROJECT_SECURITY_ASSESSMENTS ||--o{ COMPLIANCE_ASSIGNMENTS : "assessment_id FK SET NULL"
    PROJECT_ASSESSMENT_TEMPLATES ||--o{ PROJECT_ASSESSMENT_TEMPLATE_ITEMS : "template_id (NO FK listed)"
    PROJECT_ASSESSMENT_TEMPLATES ||--o{ PROJECT_ASSESSMENT_TO_RISKS : "template_item_id (NO FK)"

    PROJECT_FINDINGS ||--o{ PROJECT_FINDING_REMEDIATIONS : "finding_id FK CASCADE"
    PROJECT_FINDINGS ||--o{ PROJECT_FINDING_RETESTS : "finding_id FK CASCADE"
    PROJECT_FINDINGS ||--o{ FINDING_RISK_RECONCILIATIONS : "finding_id FK CASCADE"

    SECURITY_GATE_POLICIES ||--o{ SECURITY_GATE_CRITERIA : "policy_id FK CASCADE"
    SECURITY_GATE_POLICIES ||--o{ SECURITY_GATES : "policy_id FK RESTRICT"
    SECURITY_GATES ||--o{ SECURITY_GATE_EVALUATIONS : "gate_id FK CASCADE"
    SECURITY_GATES ||--o{ SECURITY_GATE_CONDITIONS : "gate_id FK CASCADE"

    SECURITY_MONITORING_POLICIES ||--o{ SECURITY_MONITORING_TRIGGERS : "policy_id FK CASCADE"
    SECURITY_MONITORING_POLICIES ||--o{ SECURITY_MONITORING : "policy_id FK RESTRICT"
    SECURITY_MONITORING ||--o{ SECURITY_POSTURE_SNAPSHOTS : "monitoring_id FK CASCADE"
    SECURITY_MONITORING ||--o{ SECURITY_REASSESSMENT_REQUESTS : "monitoring_id FK CASCADE"
    SECURITY_MONITORING ||--o{ SECURITY_REASSESSMENT_TRIGGERS : "monitoring_id FK CASCADE"
    SECURITY_REASSESSMENT_REQUESTS ||--o{ SECURITY_REASSESSMENT_TRIGGERS : "request_id FK SET NULL"
```

---

## 10. Database Findings Mapping

| Finding | Database evidence |
|---|---|
| **C-01 (Critical)** Project↔Risk integrity | Live `project_risks` 2/2 dangling to risks 2739/2997; `risk_id` no FK; migration 134 documents omission; `risk_delete_integrity` delete list not reflected in live cleanup; 0 risks with project_id; `project_risk_list` INNER JOIN hides orphans. |
| **H-01 (High)** Destructive delete cascade | 6 `ON DELETE CASCADE` FKs to `projects`; FK-less mapping tables orphan on delete; no archive/retention; findings/reconciliations/gates/monitoring all cascade-deleted; `project_delete` hard `DELETE` no lifecycle check. |
| **H-02 (High)** Missing FKs | No FKs for `project_security_profile_links`, `project_assessment_to_risks`, templates/items; limited FKs on findings/reconciliation/compliance reference columns; risk_id FKs absent from project_risks/assessment_to_risks. |
| **H-03 (High)** Assessment generation | No live assessment rows but schema supports fragmented mapping: only `project_assessment_to_risks` mapping (no FK) plus `risks.project_id`; no `project_risks` link by generation code. |
| **H-04 (High)** Gate/monitoring unexercised | policies/criteria/triggers seeded (1/9/1/10) but gates/evals/monitoring/snapshots/reassessments all 0; default policy active; gateway service exists but no scheduled invocation. |
| **L-03 (Low)** Audit convention | `audit_log` has no `object_id`; project audit stored at `risk_id=2937` (project 937+2000), 26 rows; total 277,615 audit rows; counts by log_type listed above. |

---

## 11. Read-Only Confirmation and Unverifiable DB Areas

- **No writes:** All DB interactions were `SELECT`, `SHOW`, or `DESCRIBE`. No row/schema/permission/config was changed. No migration or apply script was executed.
- **Unverifiable without controlled test/staging:** Runtime FK error behavior on writes, real deletion cascade behavior, transactional rollback semantics under failures, orphan cleanup history for risks 2739/2997 (requires audit/backup investigation), and any data in other databases/environments (only `mbriskdata` inspected).
- **Snapshot caveat:** Live row counts are point-in-time at audit run. Earlier summary context mentioned different seed counts (e.g., templates/policies) than the final verified snapshot; the final verified queries above are authoritative for this report (templates 1/10 items, gate policy 1/9 criteria, monitoring policy 1/10 triggers).
- **Recommended non-executed DB follow-ups (for separate approval):** investigate missing risks 2739/2997 via risk archive/audit history; design orphan reconciliation for `project_risks`; add FKs per retention policy; verify cascade/orphan behavior in an isolated test database; add orphan-integrity checks (scheduled SQL/report) and pre/post-delete archive strategy.
