# PROJECT MANAGEMENT UI FIX REPORT

**Scope:** fix Project Detail data binding + Security Posture navigation/view; integrate existing Phase 1–9 canonical APIs. No architecture redesign.

---

## Root causes

1. **Blank Project Detail:** `projects/management.php` read its row payload with jQuery `$(btn).data('json')`. jQuery auto-parses a `data-json` value starting with `{` into an object, so `JSON.parse("[object Object]")` threw inside the view-modal click handler → the detail body never populated (blank).
2. **Broken Security Posture button:** the same thrown handler aborted before `#viewPostureLink` was assigned its `href`, so the button did nothing. Posture data existed (Phase 9 `security_report_project_posture`) but there was no working page/route wired to it.

## Files changed

| File | Change |
|---|---|
| `projects/management.php` | `rowOf()` now uses `.attr('data-json')`; View action is a link to `../projects/detail.php?id=`; obsolete blank view modal + its JS removed. |
| `projects/detail.php` (new) | Project Detail hub: overview + classification (incl. source/override/fingerprint) + read-only security summary + navigation. |
| `reports/security_posture.php` (new) | Dedicated posture page (`?project_id=N`), project-scoped RBAC, canonical posture + gate failed criteria. |
| `tests/project_management_ui_integration_test.php` (new) | Detail/posture, id propagation, scope, boundaries. |

## Routes added/fixed

- `projects/detail.php?id=N` (new)
- `reports/security_posture.php?project_id=N` (new)
- `projects/management.php` View → detail (fixed), detail → posture/portfolio (fixed)

## APIs reused (no new endpoints)

`project_get`, `project_in_user_scope`, `rbac_can`, `security_report_project_posture`, `security_gate_get_by_project`, `security_gate_latest_evaluation`, `get_name_by_value`.

## RBAC / scope

- `project.view` gate + object scope (`project_in_user_scope`) on detail/posture; out-of-scope/unknown → redirect with message. GLOBAL/CENTER/TEAM + cross-scope denial tested.

## Tests / regression

- `project_management_ui_integration_test`: 30/30 PASS (repeatable).
- `project_management_page_test`: 43/43 PASS.
- Phase 1–9 + CE + reporting regression: all PASS. Baseline restored (users=33, risks=598, projects=0, findings=0, audits=2, results=0, assignments=0, reconciliations=0, gates=0, monitoring=0, files=4).

## Data safety

No destructive SQL; exact-ID cleanup only (one stale test artifact project id 855 removed by primary key). Risk/CE/Compliance/Finding/Reconciliation/Gate/Monitoring/Project row counts unchanged by the UI (before/after snapshots in tests).

## Remaining findings

- Non-blocking: pages are `project.view`-gated (consistent with the Phase 9 report gate); deeper per-domain navigation (assessment/findings/gate/monitoring) is aggregated in the Posture page — no separate per-domain UI pages exist yet.

## Decision

**PASS** — Project Management, Project Detail, Security Posture, navigation, RBAC/scope, and Phase 1–9 integration all verified.