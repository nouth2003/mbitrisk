# Phase 0 — Target Architecture

**Status:** PROPOSED. Diagrams A–F below. Service boundaries in §7.

---

## Diagram A — Target Logical Architecture

```mermaid
flowchart TB
    subgraph UI["Presentation (UI)"]
        PM["projects/management.php"]
        PD["projects/detail.php"]
        PC["project controls/measures UI (NEW)"]
        RP["reports/security_*.php"]
    end

    subgraph API["API v2"]
        PROJ["/projects"]
        PRA["/projects/{id}/risks"]
        PCTL["/projects/{id}/controls (NEW)"]
        PMEA["/projects/{id}/measures (NEW)"]
        GATE["/projects/{id}/security-gate"]
        MON["/projects/{id}/security-monitoring"]
    end

    subgraph SERVICES["Domain Services"]
        PS["project_security.php"]
        PR["project_risk.php"]
        PA["project_assessment.php"]
        PCsvc["project_control_service (NEW)"]
        PMsvc["project_measure_service (NEW)"]
        CCSvc["control_catalog_service (NEW)"]
        SG["security_gate.php"]
        SM["security_monitoring.php"]
        SR["security_reporting.php"]
    end

    subgraph CE["Canonical CE Engine (REUSE ONLY)"]
        CEP["ce_pipeline.php: compute_ce_pipeline()"]
        RCE["risk_control_effectiveness (OCE SSOT)"]
    end

    subgraph DB["MariaDB mbriskdata"]
        PROJDB["projects, project_risks, project_security_*"]
        CTLDB["ce_control_library + control_assignment + control_measure (NEW)"]
        PCDB["project_control + project_measure + evidence + validation (NEW)"]
        RISKDB["risks, risk_scoring, risk_control_effectiveness"]
    end

    UI --> API
    API --> SERVICES
    PCsvc --> CCSvc
    PMsvc --> CCSvc
    PCsvc --> CE
    PMsvc --> CE
    SERVICES --> DB
    CCSvc --> CTLDB
    PCsvc --> PCDB
    PMsvc --> PCDB
    CE --> RISKDB
```

---

## Diagram B — Control Catalog Data Model

```mermaid
erDiagram
    CE_CONTROL_LIBRARY {
        varchar control_id PK
        varchar title
        varchar control_family
        varchar framework
    }
    CONTROL_ASSIGNMENT {
        bigint id PK
        varchar control_id FK
        int primary_team_id FK
        int primary_center_id FK
        enum assignment_source
    }
    CONTROL_SUPPORTING_TEAM {
        bigint control_assignment_id PK
        int team_id FK
    }
    CONTROL_MEASURE {
        bigint id PK
        varchar control_id FK
        varchar code
        varchar name
        text description
    }
    MEASURE_ASSIGNMENT {
        bigint id PK
        bigint measure_id FK
        int primary_team_id FK
        enum assignment_source
    }
    MEASURE_SUPPORTING_TEAM {
        bigint measure_assignment_id PK
        int team_id FK
    }
    TEAM { int value PK }
    CENTERS { int id PK }

    CE_CONTROL_LIBRARY ||--o{ CONTROL_ASSIGNMENT : "1..N assignment"
    CE_CONTROL_LIBRARY ||--o{ CONTROL_MEASURE : "1..N measures"
    CONTROL_ASSIGNMENT ||--o{ CONTROL_SUPPORTING_TEAM : "0..N"
    CONTROL_MEASURE ||--o{ MEASURE_ASSIGNMENT : "1..N"
    MEASURE_ASSIGNMENT ||--o{ MEASURE_SUPPORTING_TEAM : "0..N"
    TEAM ||--o{ CONTROL_ASSIGNMENT : "primary"
    TEAM ||--o{ MEASURE_ASSIGNMENT : "primary"
```

> Inheritance: `MEASURE_ASSIGNMENT.assignment_source ∈ {inherited, overridden}`. Inherited rows point to the parent Control's team and are recomputed when the Control primary team changes; overridden rows are immutable.

---

## Diagram C — Project Control Data Model

```mermaid
erDiagram
    PROJECTS ||--o{ PROJECT_CONTROL : "project_id CASCADE"
    PROJECTS ||--o{ PROJECT_MEASURE : "project_id CASCADE"
    PROJECT_CONTROL ||--o{ PROJECT_MEASURE : "project_control_id"
    CONTROL_MEASURE ||--o{ PROJECT_MEASURE : "control_measure_id (nullable)"

    PROJECT_CONTROL {
        bigint id PK
        int project_id FK
        varchar control_id FK
        enum applicability
        enum assignment_source
        int catalog_version
    }
    PROJECT_MEASURE {
        bigint id PK
        int project_id FK
        bigint project_control_id FK
        bigint control_measure_id FK
        int primary_team_id
        enum assignment_source
        enum status
    }
    PROJECT_MEASURE_SUPPORTING_TEAM {
        bigint project_measure_id PK
        int team_id FK
    }
    PROJECT_MEASURE_EVIDENCE {
        bigint id PK
        bigint project_measure_id FK
        int file_id FK
    }
    PROJECT_MEASURE_VALIDATION {
        bigint id PK
        bigint project_measure_id FK
        enum result
        int validator_user_id
    }
    PROJECT_FINDINGS ||--o{ PROJECT_MEASURE_VALIDATION : "source_type=control_measure_validation"

    PROJECT_MEASURE ||--o{ PROJECT_MEASURE_SUPPORTING_TEAM : "0..N"
    PROJECT_MEASURE ||--o{ PROJECT_MEASURE_EVIDENCE : "0..N"
    PROJECT_MEASURE ||--o{ PROJECT_MEASURE_VALIDATION : "0..N"
```

---

## Diagram D — Project Risk–Control Relationship

```mermaid
erDiagram
    PROJECTS ||--o{ PROJECT_RISKS : "project_id"
    PROJECTS ||--o{ PROJECT_CONTROL : "project_id"
    RISKS ||--o{ PROJECT_RISKS : "risk_id (ADD FK)"
    RISKS ||--o{ RISK_CONTROL_EFFECTIVENESS : "risk_id"
    PROJECT_CONTROL ||--o{ RISK_CONTROL_EFFECTIVENESS : "control identity (via framework_controls mapping)"
    PROJECT_CONTROL ||--o{ PROJECT_MEASURE : ""
    PROJECT_MEASURE ||--o{ PROJECT_MEASURE_VALIDATION : "produces OCE evidence"

    PROJECT_RISKS {
        int project_id
        int risk_id
        enum relationship_type
    }
    RISK_CONTROL_EFFECTIVENESS {
        int risk_id
        int control_id
        decimal effectiveness_likelihood
        decimal effectiveness_impact
        enum status
    }

    RISK_CONTROL_EFFECTIVENESS }o--|| CE_PIPELINE : "compute_ce_pipeline() (compute-only)"
```

> **CE is always per-Risk.** Project-specific implementation (measures → validation → evidence) produces per-risk OCE values in `risk_control_effectiveness`, which flow into the single `compute_ce_pipeline()`. No project-level CE is stored.

---

## Diagram E — Project Security Lifecycle

```mermaid
stateDiagram-v2
    [*] --> Draft
    Draft --> Initiation: Gate: Initiation
    Initiation --> Assessment: Gate: Assessment
    Assessment --> Design_Implementation: Gate: Design & Implementation
    Design_Implementation --> Security_Testing: Gate: Security Testing
    Security_Testing --> Security_Approval: Gate: Security Approval
    Security_Approval --> Operation: (operational)
    Operation --> Closure: Gate: Operation & Closure
    Closure --> [*]

    state "Rejection / exception path" as R
    Assessment --> R: reject
    Design_Implementation --> R: reject
    Security_Testing --> R: reject
    R --> Assessment: remediate & re-evaluate
```

> Every transition passes through the Security Gate (fixing C-02). Override requires rationale + SoD (no owner override) + audit. Monitoring/reassessment may force re-entry at any stage.

---

## Diagram F — Control Assignment Inheritance Workflow

```mermaid
flowchart TD
    subgraph CREATE["1. Measure created"]
        C["Control AC-01 primary=TeamA"]
        M1["Measure 1 created"]
        C -->|inherit| M1
        M1 --> A1["assignment_source=INHERITED, team=TeamA"]
    end

    subgraph OVERRIDE["2. Measure override"]
        M2["Measure 2 override to TeamB"]
        M2 --> A2["assignment_source=OVERRIDDEN, team=TeamB"]
        C -.->|parent unchanged| C
    end

    subgraph PARENTCHANGE["3. Parent primary team changes"]
        C2["AC-01 primary changes TeamA → TeamC"]
        C2 -->|update inherited only| M1
        M1 --> B1["Measure 1 → TeamC (inherited)"]
        C2 -.->|leave| M2
        M2 --> B2["Measure 2 stays TeamB (overridden)"]
    end

    subgraph SUPPORTCHANGE["4. Supporting teams change"]
        C3["Control supporting teams change"]
        C3 -.->|NOT propagated| M1
        M1 --> C1["Measure supporting teams independent"]
    end

    subgraph ADOPT["5. Project adopts control"]
        P["Project 937 adopts AC-01"]
        P --> PC["project_control snapshot(catalog_version) + project assignment"]
        PC -.->|isolated from| OTHER["Project 938 / shared Catalog"]
    end
```

---

## 7. Service Boundaries

| Service | Responsibility | Reuse / New |
|---|---|---|
| `control_catalog_service` | Control master CRUD, versioning, assignment (primary/supporting), measure CRUD, inheritance propagation | NEW (wraps `ce_control_library_db.php`) |
| `project_control_service` | Applicable controls, recommendation, N/A, approval, project assignment | NEW |
| `project_measure_service` | Project measures, progress, evidence, validation, finding hook | NEW |
| `project_security.php` | Project CRUD/lifecycle (must be hardened per C-02/H-01) | REUSE (refactor lifecycle) |
| `project_risk.php` | Project↔Risk (must be made transactional, FK, error-propagating) | REUSE (refactor) |
| `project_assessment.php` | Assessment + risk generation (transactional, canonical mode) | REUSE (refactor) |
| `security_gate.php` | Gate state machine (authoritative lifecycle) | REUSE (refactor) |
| `security_monitoring.php` | Monitoring/reassessment (schedule wiring) | REUSE (refactor) |
| `ce_pipeline.php` | CE computation | **REUSE ONLY — never modify** |
| `security_reporting.php` | Read-only reporting | REUSE (extend) |

**Boundary rule:** project/measure/validation services produce OCE *inputs*; only the canonical CE engine computes CE. No new service may compute or store CE.
