# Phase 0 — Current Database Audit

**Audit Date:** 2026-12-16
**Database:** MariaDB 10.11.16 `mbriskdata` (Docker `mbrisk-db`), user `mbriskuser`
**Mode:** Read-only (`SELECT`/`SHOW`/`DESCRIBE` only). No writes, DDL, migrations, or repairs.

---

## 1. Live Snapshot (verified 2026-12-16)

| Object | Count | Query |
|---|---:|---|
| `projects` | 1 | `SELECT COUNT(*) FROM projects` |
| `risks` | 598 | `SELECT COUNT(*) FROM risks` |
| `risks` with `project_id > 0` | 0 | `… WHERE project_id IS NOT NULL AND project_id <> 0` |
| `project_risks` | 2 | `SELECT COUNT(*) FROM project_risks` |
| `project_risks` dangling | 2 | `LEFT JOIN risks r ON r.id=pr.risk_id WHERE r.id IS NULL` |
| `project_security_assessments` | 0 | |
| `project_findings` / remediations / retests | 0 / 0 / 0 | |
| `compliance_assignments` | 0 | |
| `finding_risk_reconciliations` | 0 | |
| `security_gates` / evaluations / conditions | 0 / 0 / 0 | |
| `security_monitoring` / snapshots / reassessments | 0 / 0 / 0 | |
| `project_security_profiles` | 6 | WEB-INTERNET, MOBILE, API, DATA-SENSITIVE, AI, THIRD-PARTY |
| `project_assessment_templates` / items | 1 / 10 | WEB_BASELINE |
| `security_gate_policies` / criteria | 1 / 9 | DEFAULT |
| `security_monitoring_policies` / triggers | 1 / 10 | DEFAULT |
| `audit_log` | (unchanged; see §8) | |

**Conclusion:** identical to the 2026-12-15 snapshot. Project↔Risk live data remains **100% dangling** (2/2 rows reference non-existent risks 2739, 2997).

---

## 2. Control Domain — Live Counts (NEW in this audit)

| Table | Count | Purpose |
|---|---:|---|
| `ce_control_library` | 37 | Curated ISO/IEC 27001:2022 control master (Vietnamese titles) |
| `ce_control_library_translations` | 148 | title/description per control |
| `ce_control_library_class` | 3 | preventive/detective/corrective (mislabeled "class") |
| `control_catalog` | 50 | CE-scoring catalog (ISO27001 + NIST800-53), has `base_ce_l/base_ce_i/confidence` |
| `control_class` | 4 | "KS về công nghệ / tổ chức-vận hành / vật lý / con người" (ISO 2022 themes) |
| `control_type` | 4 | Standalone / Project / Enterprise / Implicit |
| `control_definitions` | 1802 | Legacy per-risk control definitions (`[SYN] Imported …`) |
| `framework_controls` | 3051 | Framework control instances (`control_owner`, `control_maturity`, `ce_design_percent`) |
| `control_framework_map` | 0 | empty |
| `risk_controls` | 200 | risk↔control link (varchar `control_id`) |
| `ce_risk_controls` | 2 | minimal risk↔control link |
| `risk_control_effectiveness` | 1328 | **per-risk OCE (CE input)** — `effectiveness_likelihood/impact`, `ce_*`, `status current/planned`, `lifecycle_status draft/…/finalized`, `ce_source`, `ce_confidence` |
| `control_global_effectiveness` | (n/a) | control_id → ce_l/ce_i/version |
| `control_maturity` | (n/a) | maturity lookup |
| `control_actions` | (n/a) | risk-level control action tracker (planned→in_progress→implemented→verified) |
| `team` | 57 | Phòng ban (has `center_id` → `centers.id`) |
| `centers` | 16 | Trung tâm / Khối (BLOCK/CENTER hierarchy) |
| `center` (legacy) | 9 | unused |
| `user_business_roles` | 9 | "Vai trò" (business roles) |
| `business_roles` (legacy) | 0 | **empty/unused** |
| `user_business_role_team_assignments` | (n/a) | user + business_role + team + position |

---

## 3. Control Domain Schemas (verified)

### 3.1 `ce_control_library` (37 rows)
`id, control_id varchar(64) UNIQUE, title, domain, control_class, status enum(active,inactive), description, framework (default 'ISO 27001'), category, confidentiality/integrity/availability_impact, tags, threats, use_cases, implementation_guidance, ai_summary, ai_keywords, is_custom, control_type enum(preventive,detective,corrective), csf_function, operational_capability, security_domain, threat_ids, ai_context`

**NO ownership/team/measure/assignment columns.**

### 3.2 `control_catalog` (50 rows)
`id, external_id varchar(64) UNIQUE, name, framework, domain, nist_domain, description, control_type, base_ce_l decimal, base_ce_i decimal, confidence decimal, nist_mapping, tags, implementation_cost, automation_level, explanation, status, deprecated_source, applicable_asset_types, applicable_threats, industry, cost_min/max, implementation_complexity`

**NO ownership/team/measure/assignment columns.**

### 3.3 `risk_control_effectiveness` (1328 rows) — the CE input table
`id, risk_id, control_id int, effectiveness_likelihood decimal(5,4), effectiveness_impact decimal(5,4), ce_likelihood, ce_impact, ce_operating_percent, ce_target_percent, ce_level_l/i, ce_source_l/i, ce_justification_l/i, ce_deviation_l/i, ce_governance_l/i, status enum(current,planned), lifecycle_status enum(draft,under_review,approved,finalized), source_proposal_id, ce_source enum(manual,maturity,inferred,manual_percent,mapped_from_level,calculated,inherited), inferred_from_maturity, ce_confidence, last_assessed_by, last_assessed_at, control_origin`

Sample rows show `effectiveness_likelihood = effectiveness_impact = ce_likelihood = ce_impact` (e.g., 0.5/0.5, 0.1428/0.1428), `status=current`, `lifecycle_status=draft`, `ce_source=manual`.

### 3.4 Org model (corrected — canonical tables)
- **`centers` (plural, 16 rows)** is the canonical Center/Khối table: `id, name, unit_type enum('BLOCK','CENTER'), parent_center_id (self-FK), prefix`. 13 CENTER rows ("Trung tâm …") + 3 BLOCK rows ("Khối CNTT" id=12, "Khối Dữ liệu" id=11, "Khối Vận hành").
- **`team` (57 rows)** = "Phòng ban": `value, name, center_id (FK → centers.id, ON DELETE SET NULL), team_leader_user_id`. Names are "Phòng …".
- **`user_business_roles` (9 rows)** = "Vai trò": ROLE_ADMIN, RISK_OWNER, RISK_TEAM, AUDITOR, MANAGEMENT, ASSET_OWNER, STANDARD_USER, Risk Reviewer Level 1, Risk Approver Level 2.
- **Legacy/unused:** `center` (singular, 9 rows: CIO/BA/ĐBCL/…) and `business_roles` (empty) are NOT the canonical tables; `team.center_id` does not reference them.

---

## 4. Foreign Key Map (Project domain — re-verified)

| Table | Column | Constraint | References | ON DELETE |
|---|---|---|---|---|
| `compliance_assignments` | `assessment_id` | fk_ca_assessment | project_security_assessments | SET NULL |
| `compliance_assignments` | `project_id` | fk_ca_project | projects | CASCADE |
| `finding_risk_reconciliations` | `finding_id` | fk_rec_finding | project_findings | CASCADE |
| `project_findings` | `project_id` | fk_finding_project | projects | CASCADE |
| `project_finding_remediations` | `finding_id` | fk_finding_rem_finding | project_findings | CASCADE |
| `project_finding_retests` | `finding_id` | fk_finding_retest_finding | project_findings | CASCADE |
| `project_risks` | `project_id` | fk_pr_project | projects | CASCADE |
| `project_security_assessments` | `project_id` | fk_psa_project | projects | CASCADE |
| `security_gates` | `policy_id` | fk_sg_policy | security_gate_policies | RESTRICT |
| `security_gates` | `project_id` | fk_sg_project | projects | CASCADE |
| `security_gate_conditions` | `gate_id` | fk_sgcond_gate | security_gates | CASCADE |
| `security_gate_criteria` | `policy_id` | fk_sgc_policy | security_gate_policies | CASCADE |
| `security_gate_evaluations` | `gate_id` | fk_sge_gate | security_gates | CASCADE |
| `security_monitoring` | `policy_id` | fk_smon_policy | security_monitoring_policies | RESTRICT |
| `security_monitoring` | `project_id` | fk_smon_project | projects | CASCADE |
| `security_monitoring_triggers` | `policy_id` | fk_smt_policy | security_monitoring_policies | CASCADE |
| `security_posture_snapshots` | `monitoring_id` | fk_sps_monitoring | security_monitoring | CASCADE |
| `security_reassessment_requests` | `monitoring_id` | fk_srr_monitoring | security_monitoring | CASCADE |
| `security_reassessment_triggers` | `monitoring_id` | fk_srt_monitoring | security_monitoring | CASCADE |
| `security_reassessment_triggers` | `reassessment_request_id` | fk_srt_request | security_reassessment_requests | SET NULL |

**No FK:** `project_security_profile_links`, `project_assessment_to_risks`, assessment templates/items, `project_risks.risk_id` (by design), `risks.project_id`, findings/reconciliation reference columns.

**Control domain FKs:** `risk_control_effectiveness` has only indexes (`risk_id` MUL) — no FK to `risks.id` or a control table observed; `control_id` is an int without a verified FK target across the six representations.

---

## 5. Integrity Findings (verified queries)

| Check | Result |
|---|---|
| `project_risks` dangling | **2/2** (ids 28→2739, 44→2997 both missing) |
| `risks.project_id > 0` | **0** |
| `security_gate_criteria` orphan | 0 (all owned by DEFAULT policy) |
| `control_catalog` vs `ce_control_library` identity | **no join key** — `control_catalog.external_id` (`ISO_A.9.2.1`) vs `ce_control_library.control_id` (`ISO27001-A.5.1`) use different schemes |
| `ce_control_library_translations.control_id` (`A.5.1`) vs `ce_control_library.control_id` (`ISO27001-A.5.1`) | **prefix inconsistency** |
| `business_roles` | **0 rows** — role dimension undefined |
| `risk_control_effectiveness.control_id` target | int; not verifiably FK-bound to a single control table |

---

## 6. Current ERD (Project + Control + CE)

```mermaid
erDiagram
    CENTER ||--o{ TEAM : "center_id"
    PROJECTS ||--o{ PROJECT_RISKS : "project_id FK CASCADE"
    PROJECTS ||--o{ PROJECT_SECURITY_ASSESSMENTS : "project_id FK CASCADE"
    PROJECTS ||--o{ PROJECT_FINDINGS : "project_id FK CASCADE"
    PROJECTS ||--o{ COMPLIANCE_ASSIGNMENTS : "project_id FK CASCADE"
    PROJECTS ||--o{ SECURITY_GATES : "project_id FK CASCADE unique"
    PROJECTS ||--o{ SECURITY_MONITORING : "project_id FK CASCADE unique"
    PROJECTS ||--o{ PROJECT_SECURITY_PROFILE_LINKS : "project_id (NO FK)"

    RISKS ||--o{ PROJECT_RISKS : "risk_id (NO FK)"
    RISKS ||--o{ PROJECT_ASSESSMENT_TO_RISKS : "risk_id (NO FK)"
    RISKS ||--o{ PROJECT_FINDINGS : "risk_id (NO FK)"
    RISKS ||--o{ FINDING_RISK_RECONCILIATIONS : "risk_id (NO FK)"
    RISKS ||--o{ RISK_CONTROL_EFFECTIVENESS : "risk_id (index only)"
    RISKS ||--o{ RISK_CONTROLS : "risk_id"
    RISKS ||--o{ CE_RISK_CONTROLS : "risk_id"

    PROJECT_SECURITY_ASSESSMENTS ||--o{ PROJECT_ASSESSMENT_TO_RISKS : "assessment_id (NO FK)"
    PROJECT_ASSESSMENT_TEMPLATES ||--o{ PROJECT_ASSESSMENT_TEMPLATE_ITEMS : "template_id (NO FK)"

    PROJECT_FINDINGS ||--o{ PROJECT_FINDING_REMEDIATIONS : "finding_id FK CASCADE"
    PROJECT_FINDINGS ||--o{ PROJECT_FINDING_RETESTS : "finding_id FK CASCADE"
    PROJECT_FINDINGS ||--o{ FINDING_RISK_RECONCILIATIONS : "finding_id FK CASCADE"

    CE_CONTROL_LIBRARY ||--o{ CE_CONTROL_LIBRARY_TRANSLATIONS : "control_id (string, prefix-inconsistent)"
    CONTROL_CATALOG ||--o{ FRAMEWORK_CONTROLS : "control_catalog_id"
    FRAMEWORK_CONTROLS ||--o{ RISK_CONTROL_EFFECTIVENESS : "control_id int (no FK)"

    SECURITY_GATE_POLICIES ||--o{ SECURITY_GATE_CRITERIA : "policy_id FK CASCADE"
    SECURITY_GATES ||--o{ SECURITY_GATE_EVALUATIONS : "gate_id FK CASCADE"
    SECURITY_GATES ||--o{ SECURITY_GATE_CONDITIONS : "gate_id FK CASCADE"
    SECURITY_MONITORING ||--o{ SECURITY_POSTURE_SNAPSHOTS : "monitoring_id FK CASCADE"
    SECURITY_MONITORING ||--o{ SECURITY_REASSESSMENT_REQUESTS : "monitoring_id FK CASCADE"
```

> **Key structural gap:** there is no entity connecting a `project` to a shared `ce_control_library` control, no control→team assignment, and no measure sub-entity. This is the greenfield target (see `TARGET_DATA_MODEL.md`).

---

## 7. Audit Log State

`audit_log` has no `object_id` column (columns: `timestamp, risk_id, user_id, message, ip_address, user_agent, log_type, operation_id, field_name, old_value, new_value, lifecycle_stage`). Project audit uses synthetic `risk_id = project_id + 2000`; findings +3000; compliance +4000; reconciliation +5000; gates +6000; monitoring by id. Total rows ~277,615 (unchanged). This convention must be respected (and long-term replaced) for the new Control/Measure audit.

---

## 8. Read-Only Confirmation

No write was performed. All interactions were `SELECT`/`SHOW`/`DESCRIBE` through the `mbriskuser` account. Counts are point-in-time (2026-12-16). No schema/data was changed.
