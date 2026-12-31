# 05 — TARGET ENTITY-RELATIONSHIP DIAGRAM (ERD)

**Ngày lập:** 2026-12-17  
**Phạm vi:** Biểu diễn toàn bộ 12 bảng `cm_*` mục tiêu, 2 bảng hiện hữu mở rộng có kiểm soát (`ce_control_library`, `risk_control_effectiveness`), các bảng lõi tái sử dụng (`framework_controls`, `risks`, `team`, `document_exceptions`), và ranh giới cô lập của Project MVP (`mvp_project_*`).

---

## 1. Enterprise Control Management & CE Pipeline Integration ERD

```mermaid
erDiagram
    ce_control_library {
        int id PK
        varchar control_id UK
        varchar title
        text control_objective "ADDED"
        int version "ADDED"
        date effective_from "ADDED"
        enum approval_status "ADDED"
        int approved_by "ADDED"
        int row_version "ADDED"
    }

    cm_measure_catalog {
        int id PK
        varchar measure_code UK
        varchar measure_name
        enum measure_type
        enum default_criticality
        int version
        date effective_from
        enum lifecycle_status
        int created_by
        int approved_by
        int row_version
    }

    cm_control_measure_map {
        int id PK
        int library_control_id FK
        int measure_id FK
        tinyint is_mandatory
        enum criticality
        decimal weight_l
        decimal weight_i
        decimal gate_cap_override_l
        decimal gate_cap_override_i
        int version
        date effective_from
        date effective_to
    }

    cm_gate_policy_rules {
        int id PK
        varchar policy_version
        enum criticality
        enum assessment_state
        decimal cap_l "PENDING BLK-03A/B"
        decimal cap_i "PENDING BLK-03A/B"
        date effective_from
    }

    cm_control_implementations {
        int id PK
        int library_control_id FK
        int library_version
        enum scope_type "ORG/CENTER/TEAM/SYS/APP"
        int scope_id
        int primary_team_id
        int framework_control_id "Bridge CC-01"
        enum status
        enum assessment_cycle
        int row_version
    }

    cm_implementation_teams {
        int id PK
        int implementation_id FK
        int team_id
        enum assignment_type "PRIMARY/SUPPORTING"
    }

    cm_implementation_measures {
        int id PK
        int implementation_id FK
        int measure_id FK
        enum applicability
        int owner_team_id
        enum primary_team_mode "INHERITED/OVERRIDDEN"
        enum implementation_status "NOT_IMPL/IN_PROG/IMPL/NA"
        date planned_date
        date actual_date
        int exception_id "Optional -> document_exceptions"
        date exception_expires_at
        int row_version
    }

    cm_measure_assessments {
        int id PK
        int implementation_measure_id FK
        varchar assessment_period
        decimal de_percent "Informational only"
        decimal oce_l
        decimal oce_i
        enum assessment_state "VALIDATED/FAILED/..."
        enum validation_status
        enum workflow_status
        int assessor_id
        int approver_id "SoD != assessor_id"
        int row_version
    }

    cm_evidence_attachments {
        int id PK
        enum entity_type "MEASURE/RISK/EXCEPTION"
        int entity_id
        varchar file_name
        char sha256_checksum
        enum validation_state
        int uploaded_by
        tinyint is_archived
    }

    cm_control_assessments {
        int id PK
        int implementation_id FK
        varchar assessment_period
        decimal weighted_oce_l
        decimal weighted_oce_i
        decimal gate_l
        decimal gate_i
        decimal final_oce_l
        decimal final_oce_i
        enum workflow_status
        varchar formula_version
        date valid_until
        int approved_by
        int row_version
    }

    cm_risk_control_mappings {
        int id PK
        int risk_id "Validated -> risks.id"
        int library_control_id FK
        int implementation_id FK
        enum stage "current/target"
        enum applicability
        decimal coverage_l "PENDING BLK-03C"
        decimal coverage_i "PENDING BLK-03C"
        enum workflow_status
        int row_version
    }

    cm_risk_control_assessments {
        int id PK
        int risk_control_mapping_id FK
        int control_assessment_id FK
        decimal impl_oce_l
        decimal impl_oce_i
        decimal coverage_l
        decimal coverage_i
        decimal applied_oce_l
        decimal applied_oce_i
        enum workflow_status
        char sync_hash
        int synced_rce_id "Trace -> rce.id"
        int row_version
    }

    cm_audit_log {
        bigint id PK
        char operation_id
        varchar object_type
        bigint object_id
        varchar action
        int actor_user_id
        json before_json
        json after_json
        datetime created_at
    }

    framework_controls {
        int id PK
        tinyint is_implicit
        tinyint deleted
    }

    risks {
        int id PK
        varchar risk_code
    }

    risk_control_effectiveness {
        int id PK
        int risk_id
        int control_id "-> framework_controls.id"
        enum status "current/planned"
        int cm_risk_control_assessment_id "ADDED nullable"
        char sync_hash "ADDED nullable"
    }

    document_exceptions {
        int id PK
        varchar name
    }

    ce_control_library ||--o{ cm_control_measure_map : "defines measures"
    cm_measure_catalog ||--o{ cm_control_measure_map : "reused in controls"
    ce_control_library ||--o{ cm_control_implementations : "deployed as"
    cm_control_implementations ||--o{ cm_implementation_teams : "primary & supporting"
    cm_control_implementations ||--o{ cm_implementation_measures : "instantiates"
    cm_measure_catalog ||--o{ cm_implementation_measures : "instantiated from"
    document_exceptions |o--o{ cm_implementation_measures : "optional exception"
    cm_implementation_measures ||--o{ cm_measure_assessments : "assessed per period"
    cm_measure_assessments ||--o{ cm_evidence_attachments : "evidenced by"
    cm_control_implementations ||--o{ cm_control_assessments : "aggregated OCE"
    cm_gate_policy_rules }o..o{ cm_control_assessments : "applies gate caps"
    cm_control_implementations ||--o{ cm_risk_control_mappings : "mitigates risks"
    risks ||--o{ cm_risk_control_mappings : "mapped via service"
    cm_risk_control_mappings ||--o{ cm_risk_control_assessments : "applied OCE"
    cm_control_assessments ||--o{ cm_risk_control_assessments : "sources impl OCE"
    cm_risk_control_assessments |o--o| risk_control_effectiveness : "approved adapter sync"
    framework_controls |o--o{ cm_control_implementations : "1:1 bridge CC-01"
    framework_controls ||--o{ risk_control_effectiveness : "existing CE key"
```

---

## 2. Ranh giới cô lập của Project MVP (`database/migrations/142_mvp_project_controls.sql`)

```mermaid
erDiagram
    ce_control_library {
        int id PK
        varchar control_id UK
        enum status
    }

    mvp_project_risk_controls {
        int id PK
        int project_id
        int risk_id
        enum control_source "LIBRARY/PROJECT_LOCAL"
        varchar library_control_id "Read-only ref"
        varchar control_code
        text snapshot_json
    }

    mvp_project_control_teams {
        int id PK
        int project_risk_control_id FK
        int team_id
        enum assignment_type "PRIMARY/SUPPORTING"
    }

    mvp_project_control_measures {
        int id PK
        int project_risk_control_id FK
        varchar measure_name
        enum primary_team_mode "INHERITED/OVERRIDDEN"
        varchar status
    }

    mvp_project_measure_teams {
        int id PK
        int project_control_measure_id FK
        int team_id
        enum assignment_type "PRIMARY/SUPPORTING"
    }

    mvp_project_control_audit {
        int id PK
        int project_id
        varchar object_type
        varchar action
        text before_state
        text after_state
    }

    ce_control_library |o..o{ mvp_project_risk_controls : "read-only snapshot"
    mvp_project_risk_controls ||--o{ mvp_project_control_teams : "teams"
    mvp_project_risk_controls ||--o{ mvp_project_control_measures : "measures"
    mvp_project_control_measures ||--o{ mvp_project_measure_teams : "Option C teams"
```

---

## 3. Các ràng buộc toàn vẹn trọng yếu (Summary)

1. **Không trùng lặp Measure trong cùng phiên bản Control:** `uq_cm_cmm (library_control_id, measure_id, version)`.
2. **Không trùng lặp Implementation trên cùng phạm vi:** `uq_cm_impl_scope (library_control_id, scope_type, scope_id)`.
3. **Không trùng lặp Primary/Supporting Team:** `uq_cm_it (implementation_id, team_id)` + tối đa 1 `PRIMARY` kiểm soát trong transaction.
4. **Tách biệt Current/Target trên cùng Risk–Implementation:** `uq_cm_rcm (risk_id, implementation_id, stage)`.
5. **Bất biến Audit:** Trigger `BEFORE UPDATE` & `BEFORE DELETE` trên `cm_audit_log` trả `SQLSTATE '45000'`.
6. **Không phá vỡ Legacy/Orphan:** Không tạo FK trực tiếp lên `risk_control_effectiveness.risk_id`, `ce_control_library_translations.control_id`, `risk_controls.risk_id`, `project_risks.risk_id`.
