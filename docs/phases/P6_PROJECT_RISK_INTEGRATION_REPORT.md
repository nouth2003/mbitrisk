# P6 — COMPLETE CE/RISK INTEGRATION FOR PROJECT MANAGEMENT

**Status:** PASS

## 1. Files changed
- `database/migrations/134_project_risks.sql` (new) — `project_risks` junction.
- `scripts/apply_migration_134.php` (new) — idempotent apply.
- `includes/project_risk.php` (new) — relationship service (create/link/unlink/list/search + audit).
- `api/v2/includes/project_risks.php` (new) — API handlers.
- `api/v2/index.php` — project-risks routes.
- `projects/detail.php` — Security Risks UI section + Add Security Risk modal + unlink.
- `includes/security_reporting.php` — project-risk aggregation via `project_risks` (structured, no heuristics).
- `tests/project_risk_integration_test.php` (new) — 33 assertions.
- Docs: `docs/architecture/project_risk_integration.md`.

## 2. Migration
`134_project_risks.sql` — additive, idempotent (re-run verified), non-destructive; backfills existing
`risks.project_id` links. No existing risk/score/CE data modified.

## 3. Tables / indexes
`project_risks`: PK `id`, `UNIQUE(project_id, risk_id)`, `idx_pr_risk(risk_id)`, FK `project_id → projects(value) CASCADE`, no FK to `risks` (legacy convention).

## 4. APIs
`GET/POST /projects/{id}/risks`, `GET /projects/{id}/risks/search`, `GET /projects/{id}/risks/{risk_id}`, `POST /projects/{id}/risks/link`, `DELETE /projects/{id}/risks/{risk_id}`.

## 5. UI
Project Detail → "Security Risks" (list, Create New / Link Existing, inline controls/CE/treatment, View →
Risk Management, Unlink). No Delete Risk.

## 6. RBAC
`project.view` (read) / `project.update` (mutate) + `project_in_user_scope` + `user_can_access_risk_in_scope`
for links. No `$_SESSION['admin']` / `permission_to_user`.

## 7. CE integration
Project reads canonical stored CE (`risks.ce_total_l/i`, `risk_scoring.product_l/i`, `ce_l_target/ce_i_target`).
No `compute_ce_pipeline()` / `get_risk_scores()` in the project layer (verified by static scan + tests). No
second CE engine.

## 8. Control integration
Controls read from canonical `risk_control_effectiveness` (batched); same controls as Risk Management.

## 9. Treatment integration
Treatment read from canonical `mitigations` (strategy/status/owner/due date); updates reflect immediately.

## 10. Audit trail
Canonical `audit_log` (project object id, log_type `project`) — "Project risk created/linked/unlinked".

## 11. Tests
`project_risk_integration_test` 33/33 PASS (P6-01..P6-11 + integrity + no-N+1 + performance); repeatable.

## 12. Regression results
Phase 1–9, hardening, CE, reporting, project UI tests — **all PASS**. Baseline restored (users=33, risks=598,
projects=1 = user project 937, project_risks=0, files=4).

## 13. Performance observations
`project_risk_list` is batched (2 queries + 1 main); measured ~0.002s on small fixtures; no per-risk loops.

## 14. Remaining findings
- Non-blocking: `risks.subject` is encrypted — Link/search is by Risk ID (encrypted subjects cannot be
  LIKE-matched). Documented.
- Non-blocking: `project_risks` intentionally has no FK to `risks` (legacy risk-table convention), so risk
  hard-deletion is handled by the Risk Management lifecycle; no orphans remain while risks exist.

## 15. Bug fix — inherent-risk edit on a project-created risk did not persist
Reported against risk 2739 (project 937). Root cause: `update_risk_scoring()` classic branch used a plain
`UPDATE risk_scoring`, so a risk **without** an initialized `risk_scoring` row silently updated 0 rows
(P6/Phase-3-style risks created via `submit_risk` may not have a scoring row).

Fixes applied (verified, full regression PASS):
- `includes/functions.php` — `update_risk_scoring()` classic branch is now an **upsert**
  (`INSERT ... ON DUPLICATE KEY UPDATE`), so an inherent L/I edit creates the missing `risk_scoring` row and
  persists `CLASSIC_likelihood`/`CLASSIC_impact`/`calculated_risk`. Backward compatible when the row exists.
- `includes/project_risk.php` — `project_risk_submit_new()` now initializes the canonical classic scoring row
  at creation (matching the Phase 3 generator), preventing the missing-row state for new project risks.

Verified end-to-end on a throwaway risk without a scoring row: after `update_risk_scoring(id,1,L=7,I=9)`,
`risk_scoring` row created with `CLASSIC_likelihood=7, CLASSIC_impact=9, calculated_risk=25`. Risk 2739's own
data was left untouched; the user's next Save Details persists the edit.

## 16. Bug fix — current/target risk did not recalc on the mitigation tab
Reported against project-created risks (e.g. risk 2739): after adding a control with CE percentages in the
mitigation tab, current risk / target risk were not recomputed.

Root cause: `ce_recalculate_risk_from_controls()` (the canonical control-save recalc) resolves scores via
`get_risk_scores()` → the v1 LI scorer, which only computes for `risk_mode='RISK_BASED'` risks **with an
initialized LI context** (current/target likelihood/impact). P6-created risks used `risk_mode='CONTROL_BASED'`
(no LI route) and had no LI context → `get_risk_scores()` returned false → scores never recomputed.

Fixes (verified, full regression PASS):
- `includes/project_risk.php` — `project_risk_submit_new()` now creates risks with **`risk_mode='RISK_BASED'`**
  + `calculation_method='LI_BASED'` and initializes the canonical LI context
  (`current_likelihood/current_impact/target_likelihood/target_impact` from the classic inherent) at creation.
- `includes/project_risk.php` — new `project_risk_repair_ce_context($user_id,$project_id)` upgrades existing
  project-linked risks to the same canonical context (creates the classic scoring row when missing, sets
  `risk_mode='RISK_BASED'`, seeds L/I from stored CLASSIC/baseline). Applied to project 937 (risk 2739 now
  `RISK_BASED`, L/I 5/5, current/target persisted).
- Verified on a CONTROL_BASED risk: after repair + a current control, `ce_recalculate_risk_from_controls(...)`
  returned `ok=true` with `ce_current_l` aggregated and current/target risk persisted in `risk_scoring`.

No second CE engine and no CE formula introduced — project risks now use the standard `RISK_BASED`/`LI_BASED`
mode so the existing canonical CE pipeline recomputes them (matching production risks).

## 17. Bug fix — current/target risk still not recalculated on the mitigation tab
Follow-up: after the repair (section 16), `get_risk_scores()` returned scores but **without applying the control CE**
(`current.CE_L=CE_I=0`), so current/target risk stayed at the stored-LI product (inherent 5×5 = 25) even after
adding OCE 50%/10%.

Root cause: for these fresh project risks the score path is the "stored-LI/imported" v1 builder, which returns
`current_risk = stored_L × stored_I` and ignores the control CE; the full `compute_ce_pipeline` declines for them.

Fix (`includes/ce_risk_calculator.php`):
- `ce_recalculate_risk_from_controls()` (the function the mitigation tab calls) now detects the case
  "controls exist but the score path reports CE=0 (or scores_unavailable)" and recomputes the current/target
  legs with the **canonical** `ce_risk_compute_current_and_target()` (→ `compute_ce_pipeline_stages()` +
  `ce_build_leg()`), then persists the canonical score/CE columns
  (`risk_scoring.current/target_risk, current/target_likelihood/impact, product_l/i, ce_l/i_target`;
  `risks.risk_score_current/target, ce_total_l/i`).
- Guarded strictly to the broken case; production risks (CE already applied) are untouched.

Verified against risk 2739 (project 937): after the control with OCE L=50%/I=10%,
`ce_recalculate_risk_from_controls(2739, true)` → `ok=true, compat_ce_applied=true, CE current 0.35/0.07,
current_risk 25→15, target_risk 25→16`, persisted to `risk_scoring` + `risks` caches. Full Phase 1–9 + CE
regression PASS.