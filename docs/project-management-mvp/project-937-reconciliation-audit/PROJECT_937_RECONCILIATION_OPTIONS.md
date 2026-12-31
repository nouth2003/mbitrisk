# Project 937 — Reconciliation Options & UX Observability Proposal

**Mode:** Analysis & Recommendation Only. No option has been executed.

---

## 1. Comparison of Reconciliation Options

| Dimension | Option A: Keep Data As-Is | Option B: Restore Links to Verified Existing Risks | Option C: Link Existing Approved Risks | Option D: Accept "No Risk Yet" & Use Standard Business Workflow |
|---|---|---|---|---|
| **Feasibility** | Immediately feasible (current state) | **Not feasible** — 0 Confirmed/Strong/Weak candidates exist in `mbriskdata.risks` | Feasible only if Project Owner identifies existing operational risks to link | **Feasible & accurate** — reflects actual DB state after `2026-12-02` deletions |
| **Data Integrity Impact** | Zero write risk; preserves forensic trace, but leaves 2 orphan rows (`project_risks.id = 28, 44`) causing `project_risk_integration_test.php` orphan check to fail | Would require fabricating or restoring deleted risks from external backup (out of scope, high risk of stale/test data reintroduction) | Safe if done via `projects/detail.php?id=937` or `/api/v2/projects/937/risks/link` (duplicate-proof, RBAC-checked); must verify target risk's existing project/team governance | Safe; new risks created via `projects/detail.php?id=937` (`project_risk_create()`) automatically get valid `risks` + `risk_scoring` + `project_risks` + `audit_log` |
| **Pros** | Zero mutation risk; zero downtime | N/A (no verified risk exists) | Reuses existing enterprise risks without duplication | Matches reality (`2739`/`2997` were test-named risks `'risk bắc'`, `'risk fpr project bacpn5'` deleted by `admin`); clean audit trail |
| **Cons / Risks** | Project 937 remains unusable for live MVP demonstration on `mbriskdata`; dangling rows persist | Not supported by evidence | Risk of linking unrelated operational risks if not carefully vetted by Project Owner & Risk Manager | Requires explicit business action to create/link real risks for Project 937; optional separate cleanup approval needed for dangling `project_risks` rows `28` & `44` |
| **Required Approval** | None (status quo) | Not recommended | Project Owner (`bacpn5`), Risk Owner, System Admin | Project Owner (`bacpn5`) / Risk Manager to create or link risks; System Admin + Data Owner (separate approval) if archiving & removing dangling `project_risks` rows `28, 44` |

---

## 2. Recommended Approach

1. **Primary Recommendation: Option D (Accept valid "No Risk" business state) + standard creation/linking workflow** — Do **not** attempt Option B (no verified existing risk exists). If Project 937 is an active project needing risk management, have the Project Owner (`bacpn5`) / Admin create real project risks (Option D) or explicitly link vetted existing risks (Option C) through the standard authorized UI (`projects/detail.php?id=937`).
2. **Optional Separate Cleanup Track (requires explicit approval):** Archive the 2 proven-dangling rows (`project_risks.id IN (28, 44)`, referencing risks `2739` and `2997` deleted on `2026-12-02`) and remove them via an audited change ticket so `project_risks` has 0 orphan rows. Keep historical `audit_log` and retained approval/version records untouched.

---

## 3. Workstream F — UX & Observability Proposal (Design Only, Not Implemented)

Current message on `projects/mvp/detail.php`:
> `No valid linked risks. (Any dangling Project–Risk rows are intentionally hidden and never auto-repaired.)`

**Proposed read-only UX improvement (for future approval):**
- Compute two read-only counts for the project:
  - `valid_risk_count` (`INNER JOIN risks`)
  - `dangling_link_count` (`LEFT JOIN risks WHERE r.id IS NULL`)
- Display distinct states without exposing deleted risk metadata or offering UI repair:
  1. `valid_risk_count > 0` and `dangling_link_count = 0`: Show valid risks table normally.
  2. `valid_risk_count = 0` and `dangling_link_count = 0`: *"This project currently has no linked risks."*
  3. `valid_risk_count = 0` and `dangling_link_count > 0`: *"This project has 0 valid linked risks (2 historical project–risk links point to deleted risks and are hidden). Contact an administrator or link a valid risk via Project Management."*
  4. `valid_risk_count > 0` and `dangling_link_count > 0`: Show valid risks table + non-blocking info banner noting `{N} invalid/deleted link(s) hidden`.
