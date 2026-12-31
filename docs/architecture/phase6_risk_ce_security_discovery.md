# MBITRisk — Phase 6: Risk/CE Security Discovery

**Status:** Documentation only. No implementation.

---

## 1. Threat model

Reconciliation introduces the only sanctioned Compliance→Risk/CE path. Security must ensure it cannot be abused to mutate Risk or CE outside the approved workflow.

## 2. Actors & authorization

| Action | Actor | Requirement |
|---|---|---|
| Initiate reconciliation | Security/Risk reviewer | `risk.reconciliation.create` + finding scope |
| Review | Security/Risk reviewer | `risk.reconciliation.review` |
| Approve Risk/OCE change | Risk approver (SoD: ≠ executor/reviewer who submitted the finding) | `risk.reconciliation.approve` |
| Apply (invoke Risk engine / CE) | System/approved role | `risk.reconciliation.apply`; calls only canonical `submit_risk_scoring` / `ce_upsert_control_effectiveness` / `compute_ce_pipeline` |

## 3. SoD

- The compliance **executor** and **finding submitter** must not approve the resulting Risk/OCE change.
- The reconciliation **reviewer** must differ from the **approver** (two-person rule) for any Risk/OCE mutation.

## 4. Scope / isolation

- Reconciliation inherits the finding's project scope (GLOBAL/CENTER/TEAM); cross-center/cross-team denied unless the scope explicitly permits.
- Unscoped objects follow hardened semantics (deny for non-GLOBAL).

## 5. Authorized mutation boundaries

Phase 6 may ONLY invoke:
- `submit_risk_scoring()` (canonical risk scoring),
- `ce_upsert_control_effectiveness()` (canonical OCE writer),
- `compute_ce_pipeline()` (canonical CE engine).
No direct `UPDATE risk_scoring` / `UPDATE risk_control_effectiveness` outside these.

## 6. Replay / idempotency

- One (finding, risk) reconciliation → at most one applied change (UNIQUE + applied-state guard).
- Approval/apply retried → no double mutation.

## 7. Audit

- Every transition (create/review/approve/apply/close/reopen) → canonical `audit_log` (log_type `compliance_reconciliation`), with actor, before/after (risk score, OCE), timestamp.

## 8. Direct API manipulation

- Reconciliation APIs must validate: permission + scope + state + SoD + finding↔risk relationship; IDs not trusted alone.
- No endpoint may mutate Risk/CE except the single authorized `apply` path.

## 9. Non-goals (Phase 5 boundary preserved)

- No Compliance→Risk/OCE/CE automation; no PASS/FAIL→score mapping; no second CE engine; no direct SQL mutation of `risk_scoring`/`risk_control_effectiveness`.