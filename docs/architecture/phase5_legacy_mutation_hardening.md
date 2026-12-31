# MBITRisk — Phase 5: Legacy Compliance Mutation Hardening

**Date:** 2026-10-01
**Scope:** Targeted hardening of legacy Compliance mutation paths so a FINALIZED Phase 5 Assignment's execution cannot be modified/reopened/deleted through legacy paths.

---

## 1. Original blocker

The Phase 5 post-implementation audit (PHASE_5_POST_IMPLEMENTATION_AUDIT_REPORT.md) found one blocking issue for the Phase 6 gate: legacy Compliance mutation paths could modify, reopen, or delete a Compliance execution/result belonging to a FINALIZED Phase 5 Assignment without requiring the Assignment reopen workflow.

## 2. Vulnerable paths

- `compliance/testing.php` (submit) → `submit_test_result` → `save_test_result` (`includes/compliance.php`) — no assignment-state check.
- `reopen_test_audit` — could reopen a finalized managed execution.
- `delete_test_audit` — could delete a finalized managed execution (and its result), leaving the Finding's `source_id` dangling.

## 3. Root cause

These legacy functions authorized mutation via the `modify_audits`/`reopen_audits`/`delete_audits` RBAC permissions but never consulted the Phase 5 Assignment state.

## 4. Hardening design

A single authoritative guard was added to `includes/compliance.php`:

```php
compliance_execution_mutation_allowed($audit_id, $action /* 'mutate' | 'delete' */)
```

- `assignment_id IS NULL` → `allowed` (legacy/unassigned execution; behavior preserved).
- assignment missing (orphan `assignment_id`) → `denied` (`assignment_missing`).
- `assignment.status == 'finalized'` → `denied` (`assignment_finalized`) for all actions.
- `action == 'delete'` and managed → `denied` (`managed_execution`) — an Assignment owns the lifecycle of every attached execution.

The guard is applied at the top of `save_test_result`, `submit_test_result` (before any evidence/result write), `reopen_test_audit`, and `delete_test_audit`. The API handlers `deleteTestAuditResponse`/`reopenTestAuditResponse` now return a 400 on denial. `display_testing` hides the submit button for finalized managed executions (UI convenience only; server-side guard is authoritative).

## 5. Assignment state semantics

- FINALIZED → all legacy mutation denied. The only supported path is the Phase 5 Assignment reopen workflow (`FINALIZED → IN_PROGRESS → correct → submit → review → finalize`).
- Non-finalized managed executions → legacy mutation allowed (the Assignment state is authoritative; `in_progress` is the editing/submitting state).
- Unassigned (`assignment_id IS NULL`) → legacy behavior preserved.

## 6. Legacy NULL-assignment behavior

`assignment_id IS NULL` executions are treated as legacy/unassigned and are unaffected by the Assignment state machine (verified: legacy save/reopen/delete still work).

## 7. RBAC interaction

The guard is **additive** to RBAC: `RBAC permission AND assignment-state allows action`. It never bypasses RBAC or object scope; it only adds a state check on top of the existing `modify_audits`/`reopen_audits`/`delete_audits` gates.

## 8. Finding consistency

Because legacy mutation of a finalized managed execution is denied, a Finding's `source_type='compliance'`/`source_id` cannot be invalidated by flipping a result or deleting its execution. No Finding cleanup/deletion was introduced.

## 9. Tests

`tests/phase5_legacy_mutation_hardening_test.php` — Tests A–L: finalized save/submit/reopen/delete denied (result unchanged, finding intact, assignment finalized); explicit assignment reopen re-enables; legacy unassigned unaffected; non-finalized managed works; guard state-only (no scope/permission bypass); cross-scope denial intact; finding source preserved; Risk/CE immutability; repeatable (two consecutive runs restore baseline). Exact-ID cleanup only.

## 10. Regression

Phase 1/2/3/4, hardening, readiness, Phase 5, hardening, and CE suites all PASS; baseline preserved (users=33, risks=598, projects=0, findings=0, audits=2, results=0, assignments=0, files=4).

## 11. Risk/CE safety

No changes to `risk_scoring`, `risk_control_effectiveness`, OCE, CE, or `compute_ce_pipeline()` (static diff scan confirms).