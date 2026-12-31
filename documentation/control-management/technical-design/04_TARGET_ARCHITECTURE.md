# 04 — Target Architecture: Enterprise Control Management

## 1. Conceptual End-to-End Flow

```text
[1] Control Catalog (ce_control_library — EXTENDED)
        │  M:N (weights_L/I, mandatory, criticality, effective dates)
        ▼
[2] Control Measure Catalog (cm_measure_catalog — NEW)
        │
        ▼  Scoped Deployment (ORGANIZATION | CENTER | TEAM | SYSTEM | APPLICATION)
[3] Control Implementation (cm_control_implementations — NEW)
        │  Option C Primary Team Inheritance + Supporting Teams
        ▼
[4] Implementation Measures (cm_implementation_measures — NEW)
        │  Immutable Period Assessments (DE, OCE_L, OCE_I, Evidence, Approval)
        ▼
[5] Measure Assessment → Control Assessment (Weighted OCE + Critical Measure Gate)
        │
        ▼  Risk-Specific Scope (Current vs Target, Applicability, Coverage_L/I)
[6] Risk–Control Mapping & Risk–Control Assessment (cm_risk_control_* — NEW)
        │  Transactional, Idempotent Sync (Approved Only)
        ▼
[7] Existing risk_control_effectiveness (REUSED) → Existing compute_ce_pipeline() (NO CHANGE)
```

---

## 2. Core Architectural Principles

1. **Single CE Engine (Decision 7):** `compute_ce_pipeline()` (`phase4_unified`) and `risk_control_effectiveness` remain the sole Risk CE calculation engine. The new Control Management domain produces **validated, approved Risk-level OCE inputs** and synchronizes them idempotently into `risk_control_effectiveness`.
2. **Strict Separation of Concerns:**
   - **Catalog Layer** (`ce_control_library`, `cm_measure_catalog`, `cm_control_measure_map`): Enterprise-standard definitions, independent of any Risk or Organizational unit.
   - **Implementation Layer** (`cm_control_implementations`, `cm_implementation_measures`): Where a Control is actually deployed (`ORGANIZATION`, `CENTER`, `TEAM`, `SYSTEM`/`ASSET`, `APPLICATION`) and which Teams own it (Option C inheritance).
   - **Assessment Layer** (`cm_measure_assessments`, `cm_control_assessments`): Append-only period assessments with Maker–Checker approval and Critical Measure Gate evaluation.
   - **Risk Integration Layer** (`cm_risk_control_mappings`, `cm_risk_control_assessments`): Binds an Implementation to a Risk with explicit `stage` (`current` | `target`), `applicability`, and `coverage_l`/`coverage_i`.
3. **Current vs. Target Isolation (Decision 6):**
   - `current` Risk–Control sync accepts **only** Measures with implementation status `implemented`/`validated` and **approved** assessments. `planned` measures never alter Current Risk.
   - `target` Risk–Control sync feeds `risk_control_effectiveness.status = 'planned'` (respecting DB treatment-strategy triggers `rce_treatment_guard_planned_insert/update`), preserving existing `compute_ce_pipeline_stages()` future-state merge and empty-planned fallback.
4. **Team Inheritance (Decision 2 — Option C):**
   - Each `cm_control_implementations` has 1 Primary Team + 0..N Supporting Teams.
   - Each `cm_implementation_measures` defaults to `primary_team_mode = 'INHERITED'` and may be `OVERRIDDEN`.
   - Updating the Implementation's Primary Team atomically updates only `INHERITED` measures inside one transaction and writes audit records for each changed measure; `OVERRIDDEN` measures and Supporting Teams remain independent.
