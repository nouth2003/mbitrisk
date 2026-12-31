# Phase 0 — Architecture Decision Register

**Status:** PROPOSED. None of these decisions is approved; each requires business approval where marked.

**Legend:** Decision ID / Topic / Context / Options / Pros-cons / Recommended / Reasoning / Dependencies / Business approval required / Status.

---

## Decisions (minimum required set)

### D-01 — Extend existing Control Library vs new unified Control Catalog
- **Context:** Six fragmented control representations exist (`ce_control_library`, `control_catalog`, `framework_controls`, `control_definitions`, `risk_controls`/`ce_risk_controls`, `risk_control_effectiveness`).
- **Options:** A) Extend `ce_control_library` as unified master; B) new project-only catalog referencing existing; C) unified master + separate assignment/implementation layers.
- **Pros/cons:** A = least duplication but risk of overloading; B = avoids touching existing but duplicates master; C = clean layering, single master, backward-compatible.
- **Recommended:** **C** (unified Control master = extend `ce_control_library`; separate `control_assignment`/`control_measure` and `project_control`/`project_measure` layers).
- **Reasoning:** Reuses the curated ISO 27001:2022 library (no duplicate master), keeps CE `control_catalog` as scoring reference, isolates assignment/implementation.
- **Business approval required:** YES. **Status:** PROPOSED.

### D-02 — Separate tables for Control Catalog vs Project Control
- **Recommended:** YES — separate tables (`ce_control_library` shared vs `project_control` instance). **Approval:** YES.

### D-03 — Immutable snapshots for Control/Measure versions
- **Recommended:** YES — append-only `control_catalog_version` + project adoption snapshot (Scenario 6). **Approval:** YES.

### D-04 — Control Supporting Teams inherited by Measures?
- **Recommended:** NO by default (measure supporting teams independent); explicit opt-in inheritance if approved (Q-06). **Approval:** YES.

### D-05 — Project assignments override Catalog assignments?
- **Recommended:** YES — project-level override allowed; never mutates catalog or other projects (Scenario 5). **Approval:** YES.

### D-06 — How Project Control applicability is determined
- **Recommended:** context-based recommendation (center/team/profiles/classification) + manual selection + manual add + N/A with justification. **Approval:** YES.

### D-07 — How Not Applicable decisions are approved
- **Recommended:** mandatory justification + separate approver (SoD). **Approval:** YES.

### D-08 — How project-specific CE is represented
- **Recommended:** CE stays per-Risk (canonical `compute_ce_pipeline()`); project implementation → per-risk OCE in `risk_control_effectiveness`; add `ce_control_library.control_id ↔ framework_controls.id` mapping. **Approval:** YES.

### D-09 — One Risk shared across multiple Projects?
- **Recommended:** TBD — default NO (each Risk belongs to one Project); if sharing is required, define explicit shared-risk semantics. **Approval:** YES (Q-07).

### D-10 — Project closure transfers residual Risks
- **Recommended:** explicit transfer-to-operational-owner + residual-risk acceptance record at closure. **Approval:** YES.

### D-11 — Lifecycle transitions enforced
- **Recommended:** all transitions through a permissioned, transactional gate state machine; remove direct `lifecycle_stage` writes (fix C-02). **Approval:** YES.

### D-12 — Historical Team assignments preserved
- **Recommended:** append-only assignment tables with `version` + team name/center snapshot; deactivated teams remain readable. **Approval:** YES.

### D-13 — Excel import: one-time vs recurring
- **Recommended:** recurring, versioned, idempotent import (upsert, never delete). **Approval:** YES.

---

## Open Business Questions (unresolved — require business input)

| ID | Question | Impact |
|---|---|---|
| Q-01 | Exact Control Code format in the Excel vs `ce_control_library.control_id` (`ISO27001-A.5.x`)? | import join key |
| Q-02 | How is Primary vs Supporting Team distinguished in the Excel (single Primary per Control row, or multiple rows with an explicit role/flag)? | assignment model |
| Q-03 | Does "Control Family" map to a new field or to existing `domain`/`control_class`? | catalog schema |
| Q-04 | Are the Excel Controls ISO 27001:2022 (matching `ce_control_library`) or a different framework/code set? | master-data reconciliation |
| Q-05 | Does "Vai trò" map to `user_business_roles` (RISK_OWNER, RISK_TEAM, …) or a new control-assignment role taxonomy? | role dimension |
| Q-06 | Should Control Supporting Teams ever be inherited by Measures (opt-in)? | inheritance rule |
| Q-07 | May one Risk be shared across multiple Projects? | CE + risk-scope authorization |
| Q-08 | What is the approved lifecycle stage set and gate milestones (the six proposed gates)? | gate state machine |

---

## Decision Summary Table

| ID | Recommended option | Approval required | Status |
|---|---|---|---|
| D-01 | C (unified master + layered assignment/implementation) | YES | PROPOSED |
| D-02 | separate tables | YES | PROPOSED |
| D-03 | immutable snapshots | YES | PROPOSED |
| D-04 | no inheritance of supporting teams | YES | PROPOSED |
| D-05 | project override allowed | YES | PROPOSED |
| D-06 | context-based recommendation + manual | YES | PROPOSED |
| D-07 | N/A justification + SoD approval | YES | PROPOSED |
| D-08 | CE per-risk + OCE mapping | YES | PROPOSED |
| D-09 | TBD (default: one risk per project) | YES | PROPOSED |
| D-10 | explicit closure transfer | YES | PROPOSED |
| D-11 | gate-authoritative transitions | YES | PROPOSED |
| D-12 | append-only assignment history | YES | PROPOSED |
| D-13 | recurring idempotent import | YES | PROPOSED |

> **Recommendations are NOT approved decisions.** Phase 1 implementation must not begin until these decisions are explicitly approved by the business.
