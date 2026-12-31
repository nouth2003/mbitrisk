# 07 — Entity-Relationship Diagrams (ERD)

**Legend:**
- `[EXISTING]` — Existing table in `mbriskdata`, untouched.
- `[EXTENDED]` — Existing table in `mbriskdata` with additive columns only.
- `[REUSED]` — Existing table in `mbriskdata` reused as-is.
- `[NEW]` — Proposed additive `cm_*` table (not yet created).

---

## ERD 1 — Control Management (Catalog → Measures → Implementation → Assessment → Evidence)

```mermaid
erDiagram
    ce_control_library["ce_control_library [EXTENDED]"] {
        int id PK
        varchar control_id UK
        varchar title
        varchar framework
        int version
        enum status
    }
    ce_control_library_translations["ce_control_library_translations [REUSED]"] {
        int id PK
        varchar control_id
        varchar field_name
        varchar language
        text content
    }
    cm_measure_catalog["cm_measure_catalog [NEW]"] {
        int id PK
        varchar measure_code UK
        varchar measure_name
        enum measure_type
        int version
        enum status
    }
    cm_control_measure_map["cm_control_measure_map [NEW]"] {
        int id PK
        int library_control_id FK
        int measure_id FK
        tinyint is_mandatory
        enum criticality
        decimal weight_l
        decimal weight_i
        date effective_from
        int version
    }
    cm_control_implementations["cm_control_implementations [NEW]"] {
        int id PK
        int library_control_id FK
        enum scope_type
        int scope_id
        int primary_team_id
        int framework_control_id
        enum status
        int version
    }
    cm_implementation_measures["cm_implementation_measures [NEW]"] {
        int id PK
        int implementation_id FK
        int measure_id FK
        enum applicability
        int owner_team_id
        enum primary_team_mode
        enum implementation_status
    }
    cm_measure_assessments["cm_measure_assessments [NEW]"] {
        int id PK
        int implementation_measure_id FK
        varchar assessment_period
        decimal de_percent
        decimal oce_l
        decimal oce_i
        enum assessment_state
        enum workflow_status
    }
    cm_control_assessments["cm_control_assessments [NEW]"] {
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
    }
    ce_control_evidence["ce_control_evidence [REUSED]"] {
        int id PK
        int risk_id
        int control_id
    }

    ce_control_library ||--o{ ce_control_library_translations : "has translations"
    ce_control_library ||--o{ cm_control_measure_map : "defines"
    cm_measure_catalog ||--o{ cm_control_measure_map : "mapped to many controls"
    ce_control_library ||--o{ cm_control_implementations : "deployed as"
    cm_control_implementations ||--o{ cm_implementation_measures : "instantiates"
    cm_measure_catalog ||--o{ cm_implementation_measures : "referenced by"
    cm_implementation_measures ||--o{ cm_measure_assessments : "assessed per period"
    cm_control_implementations ||--o{ cm_control_assessments : "aggregated per period"
    cm_measure_assessments ||--o{ ce_control_evidence : "evidenced by"
```

---

## ERD 2 — Risk Integration & Existing CE Pipeline

```mermaid
erDiagram
    risks["risks [EXISTING]"] {
        int id PK
        varchar risk_code UK
        varchar status
        int team_id
        int center_id
    }
    cm_control_implementations["cm_control_implementations [NEW]"] {
        int id PK
        int library_control_id FK
        enum scope_type
        int scope_id
        int framework_control_id
    }
    cm_control_assessments["cm_control_assessments [NEW]"] {
        int id PK
        int implementation_id FK
        varchar assessment_period
        decimal final_oce_l
        decimal final_oce_i
        enum workflow_status
    }
    cm_risk_control_mappings["cm_risk_control_mappings [NEW]"] {
        int id PK
        int risk_id
        int library_control_id FK
        int implementation_id FK
        enum stage
        enum applicability
        decimal coverage_l
        decimal coverage_i
        enum workflow_status
    }
    cm_risk_control_assessments["cm_risk_control_assessments [NEW]"] {
        int id PK
        int risk_control_mapping_id FK
        int control_assessment_id FK
        decimal applied_oce_l
        decimal applied_oce_i
        enum workflow_status
        int synced_rce_id
    }
    risk_control_effectiveness["risk_control_effectiveness [EXTENDED]"] {
        int id PK
        int risk_id
        int control_id
        enum status
        decimal effectiveness_likelihood
        decimal effectiveness_impact
        int cm_risk_control_assessment_id
    }
    risk_scoring["risk_scoring [EXISTING]"] {
        int id PK
        float calculated_risk
        float current_risk
        float target_risk
    }

    risks ||--o{ cm_risk_control_mappings : "mapped to"
    cm_control_implementations ||--o{ cm_risk_control_mappings : "serves many risks"
    cm_risk_control_mappings ||--o{ cm_risk_control_assessments : "evaluated per period"
    cm_control_assessments ||--o{ cm_risk_control_assessments : "supplies impl OCE"
    cm_risk_control_assessments ||--o| risk_control_effectiveness : "approved sync (idempotent)"
    risks ||--o{ risk_control_effectiveness : "CE pipeline input"
    risks ||--|| risk_scoring : "compute_ce_pipeline() output"
```
