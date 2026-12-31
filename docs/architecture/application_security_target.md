# Application / Project Security — Target Architecture

**Status:** Proposed target (Phase 0 deliverable). Nothing implemented.
**Principle:** Reuse the existing MBITRisk Governance, Risk, CE, Compliance, RBAC, Reporting, VRM capabilities. Do not create parallel risk/control/CE/compliance models.

---

## 1. Conceptual Model

```
                    PROJECT / APPLICATION   (projects — extended: scope, lifecycle, security state)
                       │
                       ▼
             SECURITY ASSESSMENT   (project_security_assessments — thin wrapper, NOT a risk/CE model)
                       │
          ┌────────────┼────────────┐
          ▼            ▼            ▼
        RISKS       CONTROLS      FINDINGS
        (risks.     (framework_    (findings — owner/due/
         project_id) controls)      retest/reviewer/status)
          │            │
          │            ▼
          │           CE  (compute_ce_pipeline() — authoritative)
          │            │
          └───────┬────┘
                  ▼
            RISK STATUS (current vs target, per project roll-up)
                  │
                  ▼
          PERIODIC REVIEW  (reuse risk_review_cycles + mgmt_reviews)
                  │
                  ▼
        SECURITY REPORTING  (v2 datatable; GLOBAL/CENTER/TEAM/PROJECT)
                  │
                  ▼
         PROJECT COMPLETION (final assessment + closure gate)
```

## 2. Ownership & Authority (must not change)

| Capability | Authoritative owner | Entry point |
|---|---|---|
| Frameworks / Controls / DE / mappings / lifecycle | Governance | `governance.php`; `framework_controls` |
| Risk / Inherent / Current / Target / treatment | Risk | `risks`, `risk_scoring`, `risk_approval*` |
| OCE / CE | CE engine | `risk_control_effectiveness`; **`compute_ce_pipeline()`** (ce_pipeline.php:50) |
| Compliance execution | Compliance | `framework_control_tests/audits/results/evidence` |
| RBAC | Unified | `rbac_can()`, `rbac_authorize()`, `api_rbac_require()`, `role_scopes` |
| Findings & remediation | New `findings` (or reuse risks where sufficient) | — |
| Security Gate | New gate service (configurable policy) | — |

## 3. New Entities (justified, minimal)

| Entity | Justification | Anti-duplicate |
|---|---|---|
| `projects` extended (`center_id`, `team_id`, `lifecycle_stage`, security fields) | org scope + lifecycle needed; table exists | — |
| `project_security_assessments` | no object represents "an approved, dated, reviewed security assessment of a project" | not a risk/CE model |
| `findings` | lightweight, auditable action items bound to project/risk/control/test/exception | not a duplicate issue model if risks are insufficient |
| `compliance_result_reconciliations` | auditable bridge from compliance result → review → optional OCE change | not a second CE engine |
| `security_gate_policies` + `security_gate_decisions` | configurable gate + immutable decision log | not hardcoded rules |

## 4. Compliance → OCE Rule (explicit)

- Compliance Result → **Reconciliation Required** → Risk/Security Review → decision → optional OCE update **through the authoritative Risk workflow** (`ce_upsert_control_effectiveness`).
- **Never**: PASS → OCE 100%, FAIL → OCE 0%.
- Every OCE change: auditable (`ce_effectiveness_audit_log` / `reconciliation_log`) and reversible.

## 5. RBAC Model (unchanged core)

- Permission = WHAT (`permissions`/`role_permissions`).
- Scope = WHERE (`role_scopes` GLOBAL/CENTER/TEAM → extended to PROJECT).
- Role = WHO (`roles`, `user.role_id`, `user_business_roles`).
- Scope hierarchy: Khối (GLOBAL) → Trung tâm (CENTER) → Phòng (TEAM) → Project/Application (PROJECT).
- No `$_SESSION['admin']` as authority; no `permission_to_user` reintroduction.

## 6. Security Requirements (every phase)

Authentication, authorization, object-level authorization, scope isolation, IDOR, CSRF, XSS, SQLi, file access, upload/download authz, mass assignment, privilege escalation, audit integrity, concurrency, state-transition abuse. All enforced server-side.

## 7. Reporting Target

Portfolio / Risk / Control / Finding / Remediation / Exception / Security Gate reports.
SQL-side filtering and sorting; org scope GLOBAL/CENTER/TEAM/PROJECT; unified on the v2 datatable engine; no PHP-side full-table pagination.

## 8. Migration & Test Rules (per phase)

- Idempotent, backward-aware migrations preserving valid data; verification SQL.
- Unit/integration/RBAC/negative/workflow/regression/migration/performance/security tests.
- Phase gate PASS required before next phase; `docs/phases/PHASE_<N>_COMPLETION_REPORT.md` per phase.

## 9. Explicitly Out of Scope / Forbidden

- Second control library, second CE engine, second risk model, second RBAC model, duplicate incident/vulnerability modules.
- Direct PASS/FAIL → OCE writes.
- Broad refactors while implementing features.
- Destructive data cleanup to make tests pass.