# MBITRisk — Phase 6: Risk/CE Reconciliation

**Status:** Implemented (see `docs/phases/PHASE_6_IMPLEMENTATION_REPORT.md`).

---

## 1. Problem

Compliance FAIL + FINALIZED produced a canonical Finding, but there was no sanctioned path for a Security/Risk reviewer to decide whether the finding requires a Risk assessment change, and no auditable record of that decision. Phase 6 adds the reconciliation domain and workflow.

## 2. Architecture

```
Compliance Result (FAIL + FINALIZED)
   ↓
project_findings (source_type='compliance', source_id=result_id)
   ↓
finding_risk_reconciliations (Finding ↔ Risk, many-to-many)
   ↓
reconciliation_required → in_review → accepted_no_change | risk_change_required → applied
   ↓
Canonical Risk module (reviewer change) → compute_ce_pipeline()
```

Compliance/Reconciliation code NEVER computes CE, NEVER mutates `risk_scoring` / `risk_control_effectiveness`, and NEVER calls `compute_ce_pipeline()` directly. CE recomputation is the canonical Risk module's responsibility when the reviewer changes the risk.

## 3. Data model

`finding_risk_reconciliations`:
- `id`, `finding_id` (FK → project_findings ON DELETE CASCADE), `risk_id` (index only; legacy risk-table no-FK convention), `state` ENUM(reconciliation_required, in_review, accepted_no_change, risk_change_required, applied), `reviewer_id`, `decision` ENUM(accepted_no_change, risk_change_required), `rationale`, `created_by`, `created_at`, `updated_at`, `reviewed_at`, `applied_at`.
- `UNIQUE(finding_id, risk_id)` — no duplicate concurrent reconciliations (idempotent create).
- Indexes: risk_id, state, reviewer_id.

## 4. State machine

```
reconciliation_required → in_review
in_review → accepted_no_change | risk_change_required
risk_change_required → applied
accepted_no_change, applied → (terminal)
```
Invalid transitions (required→applied, required→accepted_no_change, in_review→applied, terminal→anything) rejected server-side.

## 5. RBAC

`project.reconciliation.view/review/apply` (Project Security group). Grants: RISK_MANAGER (all 3), AUDITOR (view). GLOBAL_ADMIN covered by system-admin short-circuit.

## 6. SoD

The reconciliation reviewer must differ from the Finding creator (`project_findings.created_by` — the compliance finalizer for compliance-origin findings). Enforced server-side in `reconciliation_start`; the decision/apply are restricted to the assigned reviewer.

## 7. Finding relationship

Findings are canonical `project_findings`. Compliance origin preserved (`source_type='compliance'`, `source_id=result_id`). Explicit reviewer initiation (no automatic finding→risk linking — the affected risk is explicitly selected). Idempotent per (finding, risk).

## 8. Risk integration

The reviewer changes the risk through the canonical Risk module (e.g., `submit_risk_scoring`). The reconciliation records the decision and marks applied after verifying the risk is still valid/accessible. Cross-project Finding/Risk relationships are rejected.

## 9. CE integration

Only the canonical Risk module recomputes CE (`compute_ce_pipeline()`). Reconciliation code does not implement CE formulas.

## 10. Transaction boundaries

State transitions are single-statement updates (atomic). Apply verifies the risk is valid then transitions; failure leaves the reconciliation in `risk_change_required`.

## 11. Idempotency

`UNIQUE(finding_id, risk_id)` prevents duplicate reconciliations. Re-applying an `applied` reconciliation is rejected (terminal state). No duplicate risk changes or audit entries.

## 12. Concurrency

A single assigned reviewer; the state machine is the concurrency guard (a second reviewer cannot re-transition an already-transitioned state). Tested.

## 13. Audit

Canonical `audit_log`, object id offset +5000, log_type `finding_reconciliation`. Events: created, started, decision:accepted_no_change, decision:risk_change_required, applied.

## 14. Security

Authentication + RBAC permission + project scope (`rbac_authorize`) + named-role (reviewer) + SoD + state validation. No `permission_to_user`/`$_SESSION['admin']`/`check_permission()` authority.

## 15. Backward compatibility

Additive; no changes to Risk, CE, Compliance, Finding, Governance, or RBAC tables. Phase 5 hardened Compliance (`compliance_execution_mutation_allowed`) intact.

## 16. Limitations

- Positive apply (reaching `applied`) requires the reviewer to have performed the Risk change via the canonical Risk module; the reconciliation records completion and verifies the risk is valid — it does not itself execute the Risk change (per §17/§19 the Risk module owns that).
- Synthetic test risks created via bare `submit_risk` do not initialize the CE scoring pipeline in this environment; the Phase 6 tests therefore verify the reconciliation gate and the reviewer's canonical Risk-module change rather than a CE recomputation on a synthetic risk.

## 17. Phase 7 implications

Reconciliation provides structured data (which findings required reconciliation, decisions, applied risk changes) for the Phase 7 Security Gate.