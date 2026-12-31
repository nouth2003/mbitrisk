# MBITRisk — Phase 7: Security Gate

**Status:** Implemented (see `docs/phases/PHASE_7_IMPLEMENTATION_REPORT.md`).

---

## 1. Gate purpose

The Security Gate answers a narrow question:

> Is this Project allowed to transition through the controlled security milestone (the release / go-live milestone, `active -> completed`) based on the configured security requirements and current evidence?

The Gate is the **consumer/orchestrator of security evidence**, not the owner of that evidence. It evaluates canonical domain state (Assessment, Classification, Risk, CE, Compliance, Finding, Reconciliation, Exception) and records an auditable, explainable decision.

## 2. Project lifecycle integration

The existing lifecycle `projects.lifecycle_stage` (`draft → active → completed → closed`, migration 126) is preserved — not redesigned. Phase 7A documented the gap: the lifecycle has no enforced milestone. The Gate enforces the controlled **`active → completed`** transition (the closest existing stage to release / go-live, given `planned_go_live`). On PASS/override the decision and the lifecycle transition are performed in the **same transaction** — the Gate never coexists with a pre-milestone project.

## 3. Gate states

Stored decision state machine:

```
not_ready → ready_for_review → in_review → passed | passed_with_conditions | blocked
terminal (passed | passed_with_conditions | blocked) → not_ready  (authorized reopen)
```

Derived status (computed, never stored as truth): `ready_for_review` when the current evaluation is PASS, and **`stale`** when a terminal decision's fingerprint no longer matches the current evidence.

## 4. Gate criteria (configurable policy)

Criteria are configured per policy (`security_gate_policies` + `security_gate_criteria`). The default `DEFAULT` policy defines explicit, auditable, classification-aware rules:

| Criterion | Required | Applies to | Evaluation |
|---|---|---|---|
| `assessment_approved` | yes | all | ≥1 `project_security_assessments` status=`approved` |
| `risks_generated` | yes | all | ≥ `min_risks` (1) project risks |
| `risk_level_within_threshold` | yes | all | every project risk's canonical level ≤ configured tier threshold (low→medium, medium→medium, high→high, critical→very_high) |
| `controls_assigned` | yes | high, critical | every project risk has ≥1 assigned control (current/planned) |
| `ce_current` | yes | all | every project risk has a canonical current operating CE (`risk_control_effectiveness` status=current, `ce_operating_percent` set) |
| `compliance_finalized` | yes | high, critical | all `compliance_assignments` finalized; **no assignments on a required tier = FAIL (never silent PASS)**; assignments on non-required tiers must still be finalized |
| `findings_resolved` | yes | all | no open critical/high finding without a valid exception |
| `reconciliations_complete` | yes | all | no reconciliation in a non-terminal state (`reconciliation_required`/`in_review`/`risk_change_required`) |
| `exceptions_valid` | yes | all | every exception referenced by a project finding is approved, active (Open), unexpired |

Thresholds use the canonical `risk_levels` thresholds and the canonical finding severity/status semantics — never hardcoded gate-specific definitions.

## 5. Criterion evaluation

Every criterion returns an explainable record: `criterion, label, status (pass|fail|warning|not_applicable), required, applies_to, actual_value, expected_value, source, source_id, reason, evaluated_at`. Overall = `pass` only when every applicable required criterion passes; a required `fail` (or missing required evidence) yields `fail` → the gate stays `not_ready`. There is **no silent PASS**: missing assessment/risk/compliance/reconciliation evidence fails rather than defaulting to PASS.

## 6. Risk integration (read-only)

The Gate reads `risks`, `risk_scoring` (canonical `calculated_risk`), and maps levels via the canonical `risk_levels` thresholds (`map_score_to_level`). It NEVER writes `risk_scoring` or `risks`. Verified by test Group V (row counts unchanged across evaluation + approval).

## 7. CE integration (read-only)

The Gate reads the canonical stored CE output (`risk_control_effectiveness` status=current with `ce_operating_percent`). It NEVER calls `compute_ce_pipeline()`, never computes CE, and never writes `risk_control_effectiveness`. Missing/stale CE is reported as a FAIL routed to the owning Risk workflow. Verified by test Group G/W.

## 8. Compliance integration (read-only)

The Gate reads `compliance_assignments` (and via execution `framework_control_test_audits`/`framework_control_test_results`). Only `finalized` satisfies a required compliance criterion. The Gate never writes any Compliance table. Verified by test Group H/X.

## 9. Finding integration (read-only)

The Gate consumes canonical `project_findings` severity/status. It never creates/closes/reopens findings or changes severity/status. Verified by test Group I/Y.

## 10. Reconciliation integration (read-only)

The Gate consumes `finding_risk_reconciliations`: `reconciliation_required`, `in_review`, `risk_change_required` block; only terminal `accepted_no_change`/`applied` satisfy the criterion. The Gate never modifies reconciliation state and never re-derives "finding severity → risk acceptable". Verified by test Group J.

## 11. Exception integration

The Gate validates `document_exceptions`: approved (`approved=1`), active (status=Open), unexpired (`next_review_date` ≥ today). A valid exception covers only the criterion it is attached to (the specific finding via `project_findings.exception_id`); a generic/expired exception cannot override unrelated criteria. Verified by test Group K.

## 12. RBAC

Unified RBAC only. New permissions in the **Project Security** group:

- `project.security_gate.view` — view gates/evaluations (AUDITOR + RISK_MANAGER)
- `project.security_gate.evaluate` — compute/persist evaluations (AUDITOR + RISK_MANAGER)
- `project.security_gate.review` — create, request review, start review, reopen (RISK_MANAGER)
- `project.security_gate.approve` — approve / conditional / block (RISK_MANAGER)
- `project.security_gate.override` — authorized override (RISK_MANAGER)

No `permission_to_user` / `$_SESSION['admin']` / `check_permission()` authority is used.

## 13. SoD

- The gate **requester** cannot be the **reviewer**.
- The **project owner / business owner** cannot approve or override their own project gate.
- Only the **assigned reviewer** can make the decision (concurrency guard).

## 14. Scope

The Gate is project-scoped via `project_scope_sql_filter` (SQL-side) and `project_in_user_scope` (object-level defense-in-depth). A user scoped to Project A cannot access Project B's gate. Cross-project tested (Group C). Unscoped objects follow hardened semantics (deny).

## 15. Audit

Canonical `audit_log`, object id offset **+6000**, log_type `security_gate`. Events: created, evaluation, submitted, review_started, decision:passed / passed_with_conditions / blocked, override, reopened, stale_marked. No parallel audit subsystem.

## 16. Stale decision handling

A deterministic **evaluation fingerprint** is computed from authoritative canonical inputs (classification, assessment statuses, profiles, risk state/scores, CE signatures, finding state, reconciliation state, compliance state, referenced exceptions, policy). Material evidence changes change the fingerprint. A terminal decision whose fingerprint no longer matches is derived **stale** (and flagged); an authorized reopen (reason-required) resets the gate to `not_ready` for re-evaluation. The gate never self-invalidates on its own lifecycle transition (lifecycle is excluded from the fingerprint).

## 17. Concurrency

Transitions use guarded `UPDATE ... WHERE state = :from` (optimistic lock) — only one valid terminal decision wins; a second reviewer's attempt is rejected. Transactions wrap decision + lifecycle transition. Tested (Group S).

## 18. Transaction boundaries

Decision operations (`passed`/`passed_with_conditions`/`blocked`/`override`) run inside a DB transaction: guarded state transition + condition inserts + (for pass/override) the lifecycle transition, then commit; rollback on any failure. Conditions are validated BEFORE any mutation. Tested (Group T).

## 19. API

`/api/v2/projects/{id}/security-gate` (project-scoped, Leaf router):

- `GET .../security-gate` — gate + derived status + latest evaluation + conditions
- `POST .../security-gate` — create gate (idempotent per project)
- `POST .../security-gate/evaluate` — compute/persist evaluation (no state change)
- `POST .../security-gate/submit` — request review (requires PASS evaluation)
- `POST .../security-gate/start-review` — assign reviewer (SoD)
- `POST .../security-gate/approve` — PASS + lifecycle transition
- `POST .../security-gate/conditional` — PASS with tracked conditions (no auto-transition)
- `POST .../security-gate/block` — BLOCK
- `POST .../security-gate/override` — authorized override (reason required)
- `POST .../security-gate/reopen` — terminal → not_ready (reason required)

Every endpoint authenticates, authorizes (RBAC + project scope), validates state, enforces SoD, and writes audit. The server computes authoritative criteria; the client can never submit `{"passed": true}` to force PASS.

## 20. UI

The server-authoritative JSON result (gate status, per-criterion PASS/FAIL with reasons and source objects, reviewer actions gated by state/permission) is the minimal UI contract, consistent with the API-first Phase 1–6 delivery. A frontend renders the evaluation; no client logic determines Gate PASS.

## 21. Security

- No client-trusted state; all criteria evaluated server-side.
- RBAC + scope + state + SoD on every operation.
- No domain mutation from the Gate (Risk/CE/Compliance/Finding/Reconciliation read-only).
- Override is explicit, authorized, reason-required, audited, scope-aware.
- Rationale required for every decision.

## 22. Performance

Criteria evaluation and the fingerprint use SQL-side aggregation and the canonical indexes; risks are not bulk-loaded into PHP to count them. The full Phase 7 suite (≈30 evaluations) completes in seconds.

## 23. Limitations

- Default policy thresholds are configurable; changing `risk_levels` thresholds or the policy criteria changes gate outcomes (documented, explicit — no silent defaults).
- Synthetic `submit_risk_scoring` risks in this environment score to a fixed Medium; the gate reads the canonical stored score, and tests simulate canonical high scores directly.
- The gate does not implement Phase 8 (post-production / continuous monitoring); it ends at the controlled lifecycle transition.