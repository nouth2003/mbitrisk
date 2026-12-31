# MBITRisk — Phase 6: Risk/CE Reconciliation — Discovery

**Status:** Documentation only. No schema, code, or data changes.

---

## 1. Current linkage (Phase 5 baseline)

```
Compliance Result (framework_control_test_results)
   → (FAIL + FINALIZED) → project_findings (source_type='compliance', source_id=result_id)
        ├── project_id        (assignment → project)
        ├── assessment_id     (assignment → assessment)
        ├── control_id        (audit → framework_control_id)
        ├── risk_id           (only if a manual risk link existed: framework_control_test_results_to_risks)
        └── description       (provenance JSON: assignment/audit/result/test/control/finalized_by)
```

## 2. Missing linkage (for reconciliation)

- No **explicit Reconciliation object/state** (`reconciliation_required/reviewed/accepted/risk_change_required/closed`) exists.
- `project_findings.risk_id` is often NULL — compliance does not create risks; risk linkage is manual/optional.
- No link from a Compliance result/finding to a **specific Risk** unless the executor manually associated one via the legacy result→risk link.
- CE/OCE (`risk_control_effectiveness`) is deliberately unreachable from Compliance.

## 3. Required future objects (documented only — NOT created)

- `compliance_reconciliations` (or reuse of a reconciliation state on the Finding):
  - id, finding_id, risk_id?, status ENUM(reconciliation_required, in_review, accepted_no_change, risk_change_required, applied, closed), reviewer_id, decision, comment, created/updated.
  - One reconciliation per (finding, risk) — idempotent via UNIQUE(finding_id, risk_id).

## 4. Required future state machine

```
reconciliation_required
   → in_review
       → accepted_no_change (closed)
       → risk_change_required
           → applied (Risk/OCE change via canonical Risk engine)
           → closed
```

## 5. Required RBAC (conceptual, minimum)

`risk.reconciliation.view/create/review/approve/apply` — reuse existing risk permissions where possible; do not duplicate.

## 6. Required audit

Every reconciliation transition written to the canonical `audit_log` (new log_type `compliance_reconciliation`).

## 7. Required approvals

Risk/OCE changes must require explicit Security/Risk Review approval (reuse the risk approval workflow); no automatic mutation.

## 8. Required idempotency / rollback

- Idempotent apply: UNIQUE(finding_id, risk_id) + explicit applied-state guard.
- Rollback/reopen: reconciliation can be reopened to reverse an applied change (documented; requires audited inverse operation).

## 9. Canonical functions Phase 6 should call (do not call now)

- Risk update: `update_risk` / `submit_risk_scoring` (Risk module).
- Control effectiveness: `ce_upsert_control_effectiveness` (authoritative OCE writer).
- CE recomputation: `compute_ce_pipeline()` (canonical CE engine) — only after an approved Risk/OCE change.

## 10. Decision questions (answered without implementation)

1. Reconciliation attached to **Finding** (canonical) with optional risk link — recommended; Compliance Result is the source, Finding is the reconciliation subject.
2. One Compliance Finding may affect multiple Risks → allowed (N reconciliations per finding).
3. One Risk may receive multiple Findings → allowed.
4. Decider: Security/Risk reviewer (not the compliance executor; SoD).
5. Current/Target Risk/OCE modification: Risk module/CE owner roles with approval.
6. Compliance PASS → Risk reduction: only via explicit reconciliation decision; **no automatic mapping**.
7. Compliance FAIL → Risk increase: **no automatic mapping**.
8. OCE change → `compute_ce_pipeline()` invoked by the Risk module after the approved change.
9. Historical failures: reconcile only via explicit manual reconciliation (no backfill).
10. Reopen: explicit reconciliation reopen with audit.