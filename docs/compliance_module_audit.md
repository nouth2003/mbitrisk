# COMPLIANCE MODULE — END-TO-END FLOW & BUSINESS FIT AUDIT

**Project:** `/Users/code_prj/mbrisk/code-mbrisk`
**Scope:** Compliance module vs. the current MBITRisk Governance / Control / Risk / CE / RBAC architecture.
**Method:** Read-only code inspection (no production code, no SQL, no configuration, no data was modified).
**Date:** 2026-10-01

---

## 1. Executive Summary

### Overall assessment: **PARTIALLY FIT**

The Compliance module works as a self-contained, functionally correct copy of the *vanilla SimpleRisk* "Test / Audit / Evidence" capability (`framework_control_tests` → `framework_control_test_audits` → `framework_control_test_results`). Within its own boundaries it is coherent, audited, and free of data-corrupting logic. It is **not** however integrated with — and in several places contradicts — the current MBITRisk architecture that surrounds it.

The reasons for **PARTIALLY FIT** (not FIT, not MAJOR REWORK REQUIRED) are concrete and evidence-backed:

1. **The CE engine does not read Compliance results at all.** A compliance test can report PASS while the risk/CE engine considers the same control ineffective — and vice versa. There is *zero* code coupling `framework_control_test_results` with `risk_control_effectiveness` / `risk_scoring` (see §6). The two systems share only the `framework_controls.id` catalog key. For an organization whose entire scoring model is CE-driven, this makes Compliance a "reporting island".
2. **Compliance ignores the organizational scope model (GLOBAL / CENTER / TEAM).** Every compliance query has **no** `center_id`/`team_id` filter. The only team filtering is the legacy `team_separation_extra()` path, and the `extras/` directory that would provide it is **empty** (not installed). Any user holding the `compliance` permission can currently see every center's and team's tests, audits, and evidence. The rest of the platform (risks, review cycles, VRM) is scoped by `role_scopes`.
3. **Compliance pages still enforce legacy `$_SESSION[...]` permission flags as the authoritative check** on 4 write paths (`compliance/index.php:21,91,192`; `compliance/testing.php:35`; `save_test_comment()` `includes/compliance.php:1245`). The API endpoints were hardened to `api_rbac_require()` (unified RBAC) but the classic POST handlers were not, and the datatable endpoints render buttons off stale session snapshots.
4. **Framework and Control editing is duplicated.** `compliance/audit_initiation.php` (lines 42–86, 115–141) re-implements update-framework and update-control edit capabilities that already exist natively in `governance/index.php` and `/api/governance/*`. Framework/control ownership should be Governance's; Compliance currently treats them as its own editable objects.
5. **Exception management does not exist inside Compliance.** Exceptions live in Governance (`document_exceptions`). Compliance has no finding → exception → approval flow; a failed test's only "finding" is an optional, manual risk association (§10).
6. **There is no approval workflow, no versioning of tests/audits, and no overdue-audit automation** — all of which the current Governance/CE model (review cycles, 2-level approval, snapshots) already provides for risks.

**Bottom line:** the module is functionally sound but **architecturally detached**. It neither feeds the CE/risk engine nor inherits the org/RBAC model. It should be consolidated into the Governance/CE pipeline rather than maintained as a parallel concept.

---

## 2. Current Compliance Architecture

### 2.1 Pages & routing

```
Compliance (sidebar → can_show_sidebar_menu('compliance',...))
├── Define Tests            ../compliance/index.php            (check_compliance)
│     └── Datatable via POST /api/compliance/define_tests
│     └── Edit test via GET  /api/compliance/test?id=
│     └── Add/Edit/Delete test POST handlers (legacy $_SESSION checks)
├── Initiate Audits         ../compliance/audit_initiation.php (check_compliance)
│     └── Treegrid via GET  /api/compliance/initiate_audits
│     └── Initiate via POST /api/compliance/audit_initiation/initiate
│     └── Update framework  POST update_framework (has_permission('modify_frameworks'))
│     └── Update control    POST update_control   (legacy $_SESSION['modify_controls'])
│     └── Update test       POST update_test      (NO permission check — see §7/§17)
├── Active Audits           ../compliance/active_audits.php    (check_compliance)
│     └── Datatable via POST /api/compliance/active_audits
│     └── Delete via POST    /api/compliance/delete_audit
├── Past Audits             ../compliance/past_audits.php      (check_compliance)
│     └── Datatable via POST /api/compliance/past_audits
│     └── Reopen via POST    /api/compliance/reopen_audit
├── Testing (view audit)    ../compliance/testing.php?id=      (check_compliance)
│     └── Submit result     POST test_result (legacy $_SESSION["modify_audits"])
│     └── Comment via POST  /api/compliance/save_audit_comment
│     └── Risk association  JS → POST ../management/index.php (associate_test=1) → POST testing.php
├── (broken) view_test.php  referenced by api.php:7241 — file does NOT exist
└── Evidence download       ../compliance/download.php?id=unique_name (check_compliance only, no per-file authz)
```

UI elements on `index.php`: framework/family/name filter bar, per-control block with test table, Add/Edit/Delete test modals. `audit_initiation.php`: easyui treegrid (framework → control → test), framework/control/test edit modals, "Add tags to audit" modal. `active_audits.php`/`past_audits.php`: datatables + column-selection widget.

### 2.2 Data flow per object

```
UI (compliance/*.php, js/simplerisk/pages/compliance.js)
   ↓  (POST / GET, JSON, CSRF-magic token)
PHP controller (includes/api.php handlers 6599–7487; v2 api/v2/includes/compliance.php)
   ↓  (api_rbac_require('compliance') [+ sub-permission on mutation endpoints])
Business logic (includes/compliance.php — 3052 lines)
   ↓  (PDO prepared statements, try_encrypt on text)
Database (framework_control_tests / _test_audits / _test_results / _comments / _results_to_risks / compliance_files / test_status / test_results / tags / items_to_teams / audit_log)
```

### 2.3 Module inventory

| File | Purpose | Guard |
|---|---|---|
| `compliance/index.php` | Define tests | `check_compliance` page gate; legacy session on POSTs |
| `compliance/audit_initiation.php` | Initiate audits tree + inline governance edits | `check_compliance`; mixed legacy/unified |
| `compliance/active_audits.php` | Active audit list | `check_compliance` |
| `compliance/past_audits.php` | Past audit list + reopen | `check_compliance` |
| `compliance/testing.php` | Execute an audit / submit result / evidence / risks | `check_compliance`; legacy `modify_audits`; team sep. |
| `compliance/download.php` | Evidence download | `check_compliance` only |
| `includes/compliance.php` | All business logic | mixed |
| `includes/api.php:6599–7487` | Compliance API v1 handlers | `api_rbac_require` (unified) |
| `api/v2/includes/compliance.php` | Compliance API v2 (tests, associations, tags) | `api_rbac_require('compliance')` |

---

## 3. Current End-to-End Workflow (as implemented)

```
Framework (frameworks, status=1)
   │  mapped via framework_control_mappings
   ↓
Control (framework_controls, deleted=0)
   │  Control owner = user.value; control_class/phase/priority/family/maturity; ce_design_percent (DE)
   ↓
Test (framework_control_tests)  ← created in Compliance > Define Tests
   │  tester, test_frequency, last_date/next_date, teams(items_to_teams), tags(tags_taggees)
   ↓  "Initiate" (initiate_framework_control_tests / initiate_test_audit)
Audit snapshot (framework_control_test_audits)  ← INSERT...SELECT copy of the test row
   │  + blank result row (framework_control_test_results)
   │  + prior non-Pass risk links copied forward (compliance.php:844-858)
   ↓  tester submits via testing.php
Result (framework_control_test_results: Pass / Inconclusive / Fail / '' )
   │  status ∈ test_status {1 Pending Evidence from CO, 2 Evidence Submitted, 3 Passed Internal QA, 4 Remediation Required, 5 Closed}
   │  status 5 ⇒ last_date/next_date rolled forward on test AND audit (compliance.php:1874-1876, 1927-1961)
   ↓  (if riskmanagement permission)
Risk association (framework_control_test_results_to_risks)  ← manual, optional
   │  close_risks_by_test_result_id() may close linked risks
   ↓
Evidence (compliance_files ref_type='test_audit')  ← uploaded on submit
   ↓
Reporting (Active/Past Audits datatables, Audit Timeline, Dynamic Audit Report)
```

Transitions answered (§3 of the brief):

| # | Question | Answer |
|---|---|---|
| 1 | Who performs test creation? | Any user with `compliance` module + session flag `define_tests` (`index.php:21`) |
| 2 | Permission required | `compliance` (page) + legacy `define_tests`/`edit_tests`/`delete_tests` |
| 3 | DB state change | INSERT/UPDATE/DELETE `framework_control_tests`, teams, tags |
| 4 | Validation | name required; last_date not future; frequency ≥ 0; next_date ≥ last_date |
| 5 | Audit trail | `write_log(test_id+1000, uid, msg, 'test')` — **written at +1000 offset** |
| 6 | Reversible? | Delete is hard DELETE (no restore); audit cannot be un-submitted, only reopened (status→0) |
| 7 | Repeatable? | Yes: same test can be initiated repeatedly, producing new audit rows |
| 8 | On failure | `set_alert(bad)`; no transaction rollback in `submit_test_result()` (files+result+risk-links not atomic) |
| 9 | Versioned? | Audits snapshot the test at initiation; test row itself is NOT versioned; evidence has a `version` column but it is unused for `test_audit` uploads |
| 10 | Approval workflow | **None.** Status moves are manual by the submitter (`modify_audits`); no second-party approval |

---

## 4. Entity / Data Model

### 4.1 Tables (all created imperatively in `includes/upgrade.php`, no standalone compliance migration files)

| Entity | Table | Purpose | Created By | Updated By | Used By |
|---|---|---|---|---|---|
| Framework | `frameworks` (upgrade.php:8538) | Framework tree (parent, status, desired_frequency, last/next_audit_date) | Governance `add_framework` | `update_framework` | Governance + Compliance tree |
| Control | `framework_controls` (upgrade.php:8590) | Org control catalog (owner, class, phase, priority, family, maturity, DE, lifecycle, deleted) | Governance `add_framework_control` | `update_framework_control` | Governance, CE, Risk, Compliance |
| Control↔Framework | `framework_control_mappings` (upgrade.php:11057) | N:M control→framework with reference_name | Governance | Governance | Compliance filtering |
| Test | `framework_control_tests` (upgrade.php:8700) | Test definition (tester, frequency, dates, steps, expected results) | Compliance `add_framework_control_test` | `update_framework_control_test` | Compliance |
| Audit | `framework_control_test_audits` (upgrade.php:8770) | Snapshot of test at initiation + status | Compliance `initiate_test_audit` | `save_test_result` / `update_test_audit_status` | Compliance |
| Result | `framework_control_test_results` (upgrade.php:8793) | PASS/FAIL/Inconclusive, summary, dates | Compliance `save_test_result` | Compliance | Compliance + reporting |
| Comment | `framework_control_test_comments` (upgrade.php:8826) | Free-form comments | `save_test_comment` | — | Compliance |
| Result↔Risk | `framework_control_test_results_to_risks` (upgrade.php:12645) | N:M result→risk link | `save_test_result_to_risk` | `delete_test_result_to_risk` | Compliance + Risk |
| Evidence | `compliance_files` (upgrade.php:8808) | BLOB files; ref_type test_audit/documents/exceptions; version col (unused for audits) | `upload_compliance_files` | delete only | Compliance + Governance docs/exceptions |
| Status lookup | `test_status` (upgrade.php:8972) | 1..5 workflow statuses | seed | admin | Compliance |
| Result lookup | `test_results` (upgrade.php:9978) | Pass / Inconclusive / Fail (+background_class) | seed | — | Compliance + reporting |
| Test teams | `items_to_teams` (upgrade.php:10296) | test/audit→team junction | `updateTeamsOfItem` | — | Compliance (dead without team separation extra) |
| Tags | `tags`, `tags_taggees` (upgrade.php:9996/10008) | tags for test/test_audit | `updateTagsOfType` | — | Compliance + v2 API |
| Audit log | `audit_log` | risk_id = **object_id + 1000**; log_type test/test_audit | `write_log` | — | Compliance trail (mismatched read, see §17) |

### 4.2 Cardinality (verified from schema)

```
Framework 1 ─── N── Control (via framework_control_mappings; a control maps to MANY frameworks)
Control    1 ─── N── Test (framework_control_tests.framework_control_id)
Test       1 ─── N── Audit (framework_control_test_audits.test_id)
Audit      1 ─── 1── Result (framework_control_test_results.test_audit_id; 1:1 by construction)
Result     1 ─── N── Risk (framework_control_test_results_to_risks)
Audit      1 ─── N── Evidence (compliance_files ref_type='test_audit')
```

**One organizational control CAN support multiple frameworks** (ISO / SWIFT / PCI) without duplicating operational data — the junction `framework_control_mappings` handles it. Compliance consumes that correctly (`get_framework_control_test_audit_by_id` joins frameworks through the mapping). **However** `framework_controls.framework_ids` was a legacy denormalized CSV that was dropped (upgrade.php:10508) and later re-added as a JSON cache `framework_mapping` (upgrade.php:2026) — a redundant cache that can drift.

### 4.3 Lookup values

- `test_status`: 1 Pending Evidence from Control Owner, 2 Evidence Submitted / Pending Review, 3 Passed Internal QA, 4 Remediation Required, **5 Closed** (setting `closed_audit_status=5`). `initiated_audit_status` is admin-configurable, default 0.
- `test_results`: **Pass** (green), **Inconclusive** (white), **Fail** (red). There is **no "Not Reviewed"** value; an un-reviewed audit has `test_result=''`.

---

## 5. Governance Integration

### 5.1 Framework ownership
- Authoritative owner: **Governance** — `add_framework` (governance.php:1138), `update_framework` (:1239), `delete_frameworks` (:1356), status cascade (:194). Permissions: `add_new_frameworks` / `modify_frameworks` / `delete_frameworks`.
- Compliance **also** edits frameworks: `compliance/audit_initiation.php:15-39` (`update_framework` POST, guarded by `has_permission('modify_frameworks')` — unified but in the wrong module) and re-parents via `/api/governance/selected_parent_frameworks_dropdown` (audit_initiation.php:166). **Duplicated surface.**
- Recommendation: Framework CRUD belongs exclusively to Governance; Compliance should treat frameworks as read-only filters.

### 5.2 Control ownership
- Authoritative owner: **Governance** — `add_framework_control` (governance.php:1462), `update_framework_control` (:1585), soft-delete (:1720). Permission: `add_new_controls` / `modify_controls` / `delete_controls`.
- Compliance **duplicates control editing**: `compliance/audit_initiation.php:42-86` (`update_control` POST, guarded by legacy `$_SESSION['modify_controls']`) and a full control-edit modal (control--update). **This is a parallel maintenance path for the same table** with a *weaker* (legacy) guard.
- **Bug:** the `update_test` POST handler in `audit_initiation.php:89-113` performs an UPDATE of `framework_control_tests` **with no permission check at all** (unlike `index.php:91`). Any user with `compliance` page access can edit any test through this handler. Severity: HIGH (see §17).

### 5.3 Organization Controls
- "Organization controls" is **not a separate table**; it is `framework_controls WHERE deleted=0` (`get_all_organization_controls`, governance.php:592). CE reads the same table. So there is **no duplication of the org-control concept** — good.

### 5.4 Review Cycle / Snapshot / Approval
- These belong to the **risk** review-cycle module (`includes/review_cycles.php`): center+year cycles, Team-Lead (L1) → Center-Director (L2) approval, immutable `risk_review_snapshots` and per-control `risk_control_snapshot`.
- Compliance has **no equivalent** review/approval cycle for tests. Audit statuses are self-served by the submitter.

### 5.5 Documents / Exceptions
- Documents (governance.php:2403) and exceptions (governance.php:3143, approval :3389) are Governance-owned. Compliance never references `document_exceptions`. A test failure cannot raise an exception, and an exception does not exempt a control from a test.

---

## 6. Risk Integration

### 6.1 Direction of relationship (what actually exists)
```
Risk ──(mitigations + mitigation_to_controls)──▶ Control      [Risk side, CE engine]
Compliance Test Result ──(framework_control_test_results_to_risks)──▶ Risk   [manual, optional]
```
Both exist, but the Compliance→Risk link is **manual, optional, and score-neutral**:
- `submit_test_result()` (compliance.php:1982-2065) only links risks when the user picks them via modals (`associate_new_risk_id`, `associate_exist_risk_ids`).
- `save_test_result_to_risk()` (compliance.php:2950) just inserts the junction row — **it does not create a risk automatically on FAIL, and it does not update CE or risk scores.**
- `close_risks_by_test_result_id()` (compliance.php:3026) can close linked risks when the result flips to Pass — again **without recomputing CE.**

### 6.2 Question A — Does Compliance evaluate control effectiveness?
**No.** Compliance stores only PASS/FAIL. It has no effectiveness scoring, no DE/OCE logic. The CE engine (`ce_risk_scoring.php`, `ce_pipeline.php`) computes effectiveness from `risk_control_effectiveness` OCE rows only. There is **no duplicate effectiveness concept in Compliance** — but there is also **no integration** (Compliance never writes `risk_control_effectiveness`).

### 6.3 Question B — Does an audit/test result affect OCE / CE / Current / Target risk?
**No.** `save_test_result()` touches only `framework_control_test_*` tables. The CE engine reads only `risk_control_effectiveness` + `framework_controls`. Grep for `framework_control_test_results` across all `ce_*.php` files returns **zero** hits. A FAIL that the user does not manually link to a risk has **zero** effect on any risk or CE figure.

### 6.4 Question C — Can Compliance report PASS while CE considers control ineffective?
**Yes, and that is a model inconsistency, not an intended design.** PASS/FAIL is entered by the tester manually (`testing.php`); CE values are independent, typically maintained on the risk's mitigation/CE screen. Nothing reconciles them. Two users can record PASS while the CE panel shows the control at 20% operating effectiveness.

### 6.5 Question D — Does a failed test auto-create/update a risk?
**No.** Verified in `submit_test_result()` (compliance.php:2037-2057): risks are only created if the tester chooses "New Risk" in the modal (which then runs `management/index.php` risk submission with `associate_test=1`, risk.js:628-634). There is no automatic risk creation, no automatic CE update, and no automatic mitigation.

### 6.6 CE model summary (authoritative)
- **OCE_L / OCE_I** = stored per-risk×control operating effectiveness (`risk_control_effectiveness.effectiveness_likelihood/impact`, aliases `ce_likelihood/ce_impact`) — `ce_likelihood_impact.php:166-187`.
- **DE** = design metadata on `framework_controls` (`ce_design_percent` / `de_l` / `de_i`), **informational only** after the "Phase 2C semantic lock" (`ce_risk_mode.php:84-94`, `ce_pipeline.php:11-13`) — DE never modifies scores.
- **Aggregation** CE = `1 − Π(1 − CE_i)` per axis with safeguards (`ce_aggregation_safeguards.php:233-365`); scores `L₀(1−CE_L)`, `I₀(1−CE_I)` → `risk_scoring.current_risk/target_risk`.
- The only Compliance↔CE bridge is **read-only and CE→Compliance**: `ce_compliance_intelligence.php` builds SoA / gap analysis from CE data for the CE UI panels.

---

## 7. RBAC Assessment

### 7.1 Unified model (source of truth)
`includes/rbac_unified.php`: `rbac_unified_permission_set()` (280-322) reads `role_scopes → roles → role_permissions → permissions`; `rbac_can()` (402-441); `rbac_authorize()` (563-586) adds scope checks; `api_rbac_require()` (api_rbac.php:111) is the terminating API gate. Session flags in `$_SESSION[...]` are a **login-time snapshot** derived from the same set (authenticate.php:484-494) and can go stale.

### 7.2 Compliance permission keys
`compliance`, `comment_compliance`, `define_tests`, `edit_tests`, `delete_tests`, `initiate_audits`, `modify_audits`, `reopen_audits`, `delete_audits` (seeded in upgrade.php:11386-11437). Governance keys used by compliance pages: `modify_frameworks`, `modify_controls`.

### 7.3 Permission matrix (actual behavior)

| Function | UI Guard | API Guard | Business Guard | Scope Check | Status |
|---|---|---|---|---|---|
| Define tests page | `compliance` (check_compliance) | — | — | none | CORRECT (module-level) |
| Add test (index.php:21) | `compliance` | — | `$_SESSION["define_tests"]` | team sep (dead) | **LEGACY** |
| Edit test (index.php:91) | `compliance` | — | `$_SESSION["edit_tests"]` | team sep (dead) | **LEGACY** |
| Delete test (index.php:192) | `compliance` | — | `$_SESSION["delete_tests"]` | team sep (dead) | **LEGACY** |
| Edit test (audit_initiation.php:89) | `compliance` | — | **NONE** | none | **BYPASS** (HIGH) |
| Update framework (audit_initiation.php:23) | `compliance` | — | `has_permission('modify_frameworks')` | none | CORRECT but wrong module |
| Update control (audit_initiation.php:47) | `compliance` | — | `$_SESSION['modify_controls']` | none | **LEGACY** |
| Define tests datatable (api.php:6781) | `compliance` | `api_rbac_require('compliance')` | session bits for buttons | none | **INCONSISTENT** (button gating vs live RBAC) |
| Initiate audit (api.php:6599) | `compliance` | `compliance` + `initiate_audits` | — | team sep (dead) | CORRECT |
| Initiate tree (api.php:6990) | `compliance` | `compliance` | `$_SESSION["initiate_audits"]` for buttons | team sep (dead) | **INCONSISTENT** |
| Active audits datatable (api.php:7264) | `compliance` | `compliance` | `$_SESSION["delete_audits"]` buttons | team sep (dead) | **INCONSISTENT** |
| Past audits datatable (api.php:7165) | `compliance` | `compliance` | `$_SESSION["modify_audits"]` buttons | team sep (dead) | **INCONSISTENT** |
| Delete audit (api.php:7428) | `compliance` | `compliance` + `delete_audits` | — | team sep (dead) | CORRECT |
| Reopen audit (api.php:7458) | `compliance` | `compliance` + `reopen_audits` | — | team sep (dead) | CORRECT |
| Submit result (testing.php:35) | `compliance` | — | `$_SESSION["modify_audits"]` | team sep (dead) | **LEGACY** |
| Comment (compliance.php:1245 / api.php:7391) | `compliance` | `compliance` | `$_SESSION["comment_compliance"]` | team sep (dead) | **LEGACY** (API claims compliance only) |
| Download evidence (download.php) | `compliance` | — | — | **none** | **MISSING** per-file authz |
| v2 tests/associations/tags (api/v2) | `compliance` | `api_rbac_require('compliance')` | — | team sep (dead) | CORRECT (coarse) |

### 7.4 Findings
1. **Mutation endpoints are hardened (good)** — `initiate_audits`, `delete_audits`, `reopen_audits` are re-checked with the exact key.
2. **Classic page POST handlers still use stale session flags as the authoritative gate** — a permission revoked mid-session remains effective until re-login; conversely a session snapshot can deny what live RBAC now allows.
3. **BYPASS:** `audit_initiation.php` `update_test` handler has no permission check (compare `index.php` which checks `edit_tests`). 
4. **No GLOBAL/CENTER/TEAM scope on any compliance SQL.** The unified `rbac_authorize()` scope step (`rbac_can_access_scope`) is only exercised for risks/VRM resources; compliance endpoints never pass a resource into `rbac_authorize`.
5. **Sidebar is unified** (`sidebar_visibility.php:107-116` gates all 4 compliance submenus on the single `compliance` key, plus an unconditional hide for `RISK_SUPERVISOR`). Fine-grained keys (`define_tests` etc.) do not drive menu visibility.

---

## 8. Organization Scope Assessment (GLOBAL / CENTER / TEAM / USER)

| Object | Global? | Center? | Team? | Individual? | Evidence |
|---|---|---|---|---|---|
| Framework | Yes | No | No | No | `frameworks` has no center/team column |
| Control | Yes | No | No | Owner | `framework_controls.control_owner` only; no center/team |
| Test | Yes | No | Team via `items_to_teams` (**dead** — team sep. extra not installed) | Tester | compliance.php:186 |
| Audit | Yes | No | Team via `items_to_teams` (**dead**) | Tester/Submitter | compliance.php:860 |
| Result | Yes | No | No | Submitted_by | compliance.php:1830 |
| Evidence | Yes | No | No | Uploader | compliance_files.user |
| Exception | Governance-owned | No | No | Owner/Approver | document_exceptions |

Answers to the brief's questions:
- **Can a Compliance owner belong to a team?** A test can carry team ids (dead), but there is no "compliance owner" role and no team ownership semantics.
- **Can a Center Director review/approve?** **No.** There is no approval step and no center scoping in Compliance. (The Center Director model exists only in risk review cycles, review_cycles.php:2219.)
- **Can a Team Leader review?** **No** — same reason.
- **Can auditors have read-only access?** Only by granting `compliance` and withholding `modify_audits`; there is no dedicated read-only audit scope and no scope-by-org-unit.
- **Can evidence be scoped?** No (see §8 row).
- **Can tests/audits be separated by org unit?** Only via the legacy team-separation extra which is **not installed** (`extras/` empty). No center separation at all.
- **Does Compliance respect the same RBAC scope as Risk/Governance?** **No.** Risks are scoped by `role_scopes` GLOBAL/CENTER/TEAM (`rbac_scope.php:672-798`, `get_risk_scope_filter`); Compliance queries have no such filter.

**Assessment:** Compliance is effectively **GLOBAL-only**. This is the single biggest mismatch with the Khối → Trung tâm → Phòng operating model.

---

## 9. Workflow / State Assessment

### 9.1 Test → Audit state machine (actual)

```
framework_control_tests (definition)          framework_control_test_audits (execution)
  [static; no lifecycle state]                  status ∈ test_status
                                                    0 (sentinel, if a status row was deleted)
  1 Pending Evidence from Control Owner  ─────────────┐
  2 Evidence Submitted / Pending Review              │ submit (modify_audits)
  3 Passed Internal QA                               │
  4 Remediation Required                             │
  5 Closed ───────── reopen (reopen_audits) ─────────┘  → status 0
                                                    │ when entering 5: last_date/next_date advanced
```

- Who can enter/leave: the submitter (with `modify_audits`) sets status directly in `testing.php` via the dropdown (`create_dropdown("test_status", ...)`, display.php/testing flow). **Any status can be set at any time — including jumping 1→5 or 5→1 — no transition validation.**
- Reopen: `reopen_test_audit()` (compliance.php:2406) just sets status=0; result row is **not** cleared — the previous PASS/FAIL remains visible on a reopened audit.
- Reopening does **not** invalidate any approval (there is none) and does **not** alter evidence.
- Historical evidence: preserved (compliance_files are only removed explicitly).
- Transitions audited: yes — `AuditLog_TestAuditClosed/Updated/Reopen` messages (compliance.php:1881-1888, 2412), **but the trail read path is broken** (§17).
- Control lifecycle (draft→active→deprecated) exists **only** in Governance (`control_lifecycle.php`); Compliance is unaware of it.

### 9.2 Missing lifecycle concepts vs. Governance
Governance/risk review cycles have `Draft → Submitted → L1 Reviewing → Waiting L2 → Approved/Rejected` with immutable snapshots and locking. Compliance has **no equivalent** — no draft/approval, no snapshot, no lock. Evidence can be changed after "closed" simply by reopening and resubmitting.

---

## 10. Exception Management

- **Compliance has no exception concept.** No table, no flow, no UI. The brief's `Exception → Reason → Risk → Compensating Control → Approval → Expiry → Review` chain does not exist in the Compliance module.
- Governance owns `document_exceptions` (policy vs. control exceptions, `policy_document_id`/`control_framework_id`, `approved`, `approval_date`, `approver`, `next_review_date` = creation + review_frequency, `associated_risks` CSV). Approval API: `POST /api/exceptions/approve` → `approve_exception_api` (api.php:11197), guarded by `governance` + `approve_exception`.
- Gaps vs. a proper exception model:
  - No link from a **compliance test** to an exception.
  - No link from a **compliance test result** to an exception.
  - No compensating-control linkage (only a single `control_framework_id`).
  - Expiry is passive (next_review_date); no enforcement that an exception expires or re-approves.
  - `approve_exception()` (governance.php:3389) does not re-open on modification: `update_exception()` (governance.php:3242) does not reset `approved=0`. **A user can approve an exception, then edit its justification, and it stays approved** (approval-reset-after-modification is missing).
- Recommendation: keep exceptions in Governance (correct ownership) but wire compliance tests → exceptions and implement approval reset + expiry enforcement.

---

## 11. Audit / Test / Evidence Model

### 11.1 Test definition
- Created in `index.php` by `define_tests` users; attached to **one** control (`framework_control_id`). A test applies to a control, and through `framework_control_mappings` that control can belong to multiple frameworks — so **one test effectively covers multiple frameworks** via the control.
- Reuse: tests are per-control; no test template/library. Frequency (`test_frequency` days), expected results, tester, teams, tags all stored.
- **Bug/copy artifact:** `framework_control_tests.desired_frequency` duplicates `test_frequency` (backfilled upgrade.php:12833); both are copied into the audit row.

### 11.2 Audit execution
- Who initiates: `initiate_audits` permission (`initiate_framework_control_tests`, compliance.php:715) — framework/control/test level, with optional tags.
- Who executes/submits: `modify_audits` (testing.php:35). Reviewer = submitter (self-service); there is no reviewer/approver separation.
- Reopen: allowed via `reopen_audits`; result not cleared; evidence not frozen.
- Evidence change after completion: allowed (reopen → resubmit). No immutability.

### 11.3 Evidence
- Storage: BLOB in `compliance_files` (content LONGBLOB); `unique_name` = 30-char random token (functions.php:20865).
- Metadata: name, unique_name, type, size, timestamp, user, version (version unused for `test_audit`).
- Uploader/timestamp: yes (user, timestamp).
- Version/hash: **no hash**; version column unused for audits.
- Access control: none per-file (only module-level `compliance`); download via `download_compliance_file` (compliance.php:2103) does **no** team/center/owner check.
- Deletion: `delete_compliance_file` (compliance.php:1966); `submit_test_result` deletes any existing file whose `unique_name` is not in the submitted list (compliance.php:2012-2017) — **a tester can silently delete previously-uploaded evidence by simply omitting it**; deletion is NOT audited at the file level.
- Retention: none configured.

### 11.4 Results & consequences
| Value | Stored | Consequence |
|---|---|---|
| `Pass` | `framework_control_test_results.test_result='Pass'` | green; on close, dates roll forward; linked risks may be closed manually |
| `Inconclusive` | `'Inconclusive'` | white; no special handling |
| `Fail` | `'Fail'` | red; **only** if the tester chooses, prompts risk association modal |
| `''` (unreviewed) | empty string | treated as no result; filters handle `t5.test_result=''` |

No result value feeds CE, creates a finding, raises an exception, or triggers remediation tracking.

---

## 12. Framework / Control / Test Relationship

- `framework_control_mappings` makes **Control 1 ─── N Frameworks** real and correct. ISO / SWIFT / PCI can share one control with per-framework `reference_name`.
- **Problem:** the Compliance initiation tree (`get_initiate_controls_by_filter`, compliance.php:2552) renders a control **per framework node** using `control_name` etc. — a control mapped to 3 frameworks appears 3 times, each time duplicating the same test rows in the tree (`get_initiate_tests_by_filter` filters by `control_id` only). This is display duplication, not data duplication, but it makes the tree confusing for multi-framework controls.
- `framework_controls.framework_mapping` (JSON cache, upgrade.php:2026) duplicates the canonical junction — a consistency risk if updated out of band.

---

## 13. Business Model Fit

**Intended model:**
```
Governance (frameworks, controls, policies, standards, procedures, exceptions, review cycles)
   → Organization Controls (framework_controls)
   → Control Effectiveness (CE / OCE / DE)
   → Risk Management ←→ Compliance
   → Reporting
```

### 13.1 Missing capabilities
1. **CE feedback** — compliance results never update CE/risk (see §6). The single most important missing capability.
2. **Org-scoped compliance** — no GLOBAL/CENTER/TEAM scoping of tests/audits/evidence.
3. **Approval / review workflow** for audit results (no second-party review, no sign-off).
4. **Exception linkage** — failed test → exception flow absent.
5. **Remediation tracking** — `test_status=4 (Remediation Required)` exists but has no owner/target-date/verification workflow; no action list.
6. **Overdue-audit automation** — no cron/notification for `next_date` overdue (cron/cron.php has no compliance hooks; notification extra not installed).
7. **Finding concept** — no persistent finding entity; a FAIL is just a result row.
8. **Evidence immutability / hash / retention.**
9. **Versioned test definitions** (test row edits are not versioned; only audits snapshot).
10. **Reconciliation between test frequency and CE review cycles** — two independent cadence systems.

### 13.2 Redundant capabilities
1. **Control & framework editing inside Compliance** duplicates Governance (audit_initiation.php).
2. **Audit-date/frequency triple** duplicated across `frameworks`, `framework_controls`, `framework_control_tests` (upgrade.php:8731-8760).
3. **Two reporting stacks** for the same objects (§14).
4. **`desired_frequency` column** duplicates `test_frequency`.

### 13.3 Wrong ownership
- Test/audit workflow ownership sits in a standalone Compliance module instead of being a phase of the Governance control lifecycle (which already models `draft/active/deprecated` and review cycles).

### 13.4 Legacy functionality
- `team_separation_extra()` dead-code paths throughout compliance.php (`extras/` empty). If the `team_separation` setting were ever enabled, `require_once(.../extras/separation/index.php)` would **fatal-error** because the file does not exist.
- `framework_control_to_framework` legacy table (superseded).
- `display copy.php` (stray duplicate of display.php, referenced only by a script that flags it — dead file, 14k+ lines).
- `view_test.php` dangling link (api.php:7241) — 404.

### 13.5 Conflicting concepts
- **PASS vs. CE ineffective** can coexist silently (§6.4).
- `framework_controls.control_status` (Pass/Fail, upgrade.php:12522) vs `framework_control_test_results.test_result` — two "control pass" notions, unrelated.

### 13.6 Workflow gaps
- No auto-risk on FAIL; no remediation loop; no approval; no exception routing; no overdue escalation.

### 13.7 RBAC gaps
- §7.4 findings 2–5.

### 13.8 Reporting gaps
- §14.

---

## 14. Reporting Assessment

### 14.1 Compliance reports
| Report | Source | Scope | Calculation | Permissions |
|---|---|---|---|---|
| Define Tests grid | `getDefineTestsResponse` (api.php:6781) | compliance data | list of controls+tests | `compliance` (+session bits) |
| Initiate Audits tree | `getInitiateTestAuditsResponse` (api.php:6990) | compliance data | tree by framework/control | `compliance` |
| Active Audits | `getActiveTestAuditsResponse` (api.php:7264) | compliance data | status<>closed, next_date background | `compliance` |
| Past Audits | `getPastTestAuditsResponse` (api.php:7165) | compliance data | status=closed | `compliance` |
| Audit Timeline | `auditTimelineResponse` (api.php:6632) | compliance data (`get_audit_tests`) | last test result per test | `compliance` |
| Dynamic Audit Report | v2 datatable view `dynamic_audit_report` (functions.php:2073) | compliance data | same objects, more columns | `compliance` |
| Control Gap Analysis | `display_control_gap_analysis` (display.php:12869) | **governance data** (maturity vs desired) | framework gap | `governance` |
| Risks and Controls | `risks_and_control_table` (reporting.php:9246) | **risk + mitigation data** | risk↔control matrix | reporting |

### 14.2 Duplicate / inconsistent calculations
1. **Two parallel datatable stacks for the same objects:** legacy `/api/compliance/{active,past,define_tests,initiate_audits,audit_timeline}` handlers vs. generic v2 `/api/v2/get/datatable?view=...`. Both compute "active/past audits" from `framework_control_test_audits` with the same `status<>closed` rule but through different code paths (`get_framework_control_test_audits` vs. `get_dynamic_datatable`), so filters/columns can diverge.
2. **"Last test result"** is computed differently: `get_audit_tests()` uses a correlated subquery `ORDER BY tr.last_updated DESC LIMIT 1` (compliance.php:2854-2858), while Past Audits lists every result row. No shared aggregation.
3. **Control PASS/FAIL vs test PASS/FAIL:** `framework_controls.control_status` and `test_results.test_result` are unrelated (no report reconciles them).
4. No compliance report reads CE, and no CE report reads test results — "compliance status" and "control effectiveness" are two disconnected numbers for the same control.

### 14.3 Performance
- `get_framework_control_test_audits()` (compliance.php:879-1236) pulls **all** rows then filters/orders/paginates **in PHP** (`$filtered_test_audits`), including the expensive `GROUP_CONCAT(DISTINCT ...)` joins over `framework_control_mappings` twice (m, m_1). `getDefineTestsResponse` performs **N+1** queries (`get_framework_control_tests_by_control_id` + `get_mapping_control_frameworks` per control). These are known performance-sensitive paths.

---

## 15. Database Consistency

- **Obsolete tables:** `framework_control_to_framework` (superseded by `framework_control_mappings`, upgrade.php:11057-11066) — keep for history, no active writers.
- **Legacy/duplicate columns:** `framework_control_tests.desired_frequency` (dup of `test_frequency`); `compliance_files.version` unused for audits; `frameworks/framework_controls` last/next_audit_date + desired_frequency triples; `framework_controls.framework_mapping` JSON cache (drift risk vs junction).
- **No foreign keys** anywhere in the compliance schema — orphan risk: `delete_test_audit()` (compliance.php:2367) removes audit/comments/result-to-risk links but **leaves `compliance_files` rows orphaned** (evidence persists with a dangling `ref_id`).
- `delete_framework_control_test()` hard-deletes the test; existing audits remain (they are snapshots) but `items_to_teams`/tags are cleaned. A hard-deleted test's audit rows still reference `test_id` with no FK — orphan relationship.
- **Nullable misuse:** `framework_control_test_results.test_result` / `summary` are `NOT NULL` yet initialized empty and never enforced as valid enum-ish values; `test_result` stores the lookup **name string** (`'Pass'`) not the `test_results.value` id — inconsistent with `test_status` which stores the id (`status` int). Two different idioms for the same kind of lookup.
- **Sentinel status 0** (`framework_control_test_audits.status=0`) is created implicitly when a `test_status` row is deleted (functions.php:6172) — undocumented state.
- **Naming:** mixed int id (`status`→test_status.value) vs string (`test_result`→test_results.name); `last_date/next_date` vs `last_audit_date/next_audit_date` vs `test_date` — three date vocabularies.
- **`audit_log` offset scheme:** all compliance logs are written at `object_id + 1000` (compliance.php:191,252,281,871,1882,1888,2398,2413) while the trail reader queries the raw id (§17.3). Inconsistent.

---

## 16. Code Quality / Architecture

- **SQL in presentation logic:** `display_framework_controls_in_compliance()` embeds the DataTable ajax config but queries live in `api.php`; more importantly `get_framework_control_test_audits` mixes filter-building, SQL string assembly, PHP-side filtering, and HTML-friendly formatting in one 350-line function.
- **Repeated permission logic:** the `team_separation_extra()` + `require_once(extras/separation)` + `is_user_allowed_to_access()` block is copy-pasted in ~10 places (compliance.php:101,202,718,1172,2899; api.php:6795,6964,7006,7399,7438,7468; api/v2…). All dead (extra not installed).
- **Repeated date/frequency calc:** next-date roll-forward logic exists in `add_framework_control_test`, `update_last_and_next_auditdate`, and `initiate_test_audit`.
- **Hidden side effects:** `initiate_test_audit()` copies forward prior non-Pass risk links (compliance.php:844-858) — surprising behavior not surfaced in UI; `submit_test_result()` deletes evidence files not re-posted (2012-2017).
- **No transactions:** `submit_test_result()` spans file delete, file upload, result save, status update, team/tag update, risk-link rewrite — no DB transaction; partial failure leaves inconsistent state.
- **Inconsistent error handling:** page handlers use `set_alert` + `refresh()`; API handlers mix `json_response` and raw `echo json_encode(...); exit;`.
- **API/UI differences:** API mutation endpoints use unified RBAC; page POST handlers use legacy session flags (same logical action, different guards).
- **N+1 / expensive queries:** `getDefineTestsResponse` N+1; active/past datatables fetch-all-then-filter; `GROUP_CONCAT` over mappings duplicated.
- **Dead code:** `display copy.php` (~14k lines duplicate), `view_test.php` link, `get_framework_control_test_ids()` (compliance.php:289) unused, commented-out filter blocks in `get_initiate_frameworks_by_filter`.
- **`audit_initiation.php` update_test missing permission check** (HIGH).

---

## 17. Security Findings

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| SEC-1 | **HIGH** | **Bypass:** `update_test` handler in `compliance/audit_initiation.php:89-113` updates `framework_control_tests` with no permission check. Any user who can open the Compliance page can edit/redirect any test (including changing frequency/dates to evade audit). | audit_initiation.php:89-113 vs index.php:91 |
| SEC-2 | **HIGH** | **Missing object-level authorization on evidence:** `compliance/download.php` + `download_compliance_file()` (compliance.php:2103) only require module-level `compliance`; no team/center/owner check. `unique_name` is a 30-char random token (mitigates brute force) but the endpoint is un-scoped if a token leaks (e.g. from an `items_to_teams`-less audit a user legitimately sees in the global list). | download.php:19-23; compliance.php:2103-2135 |
| SEC-3 | **HIGH** | **Scope-model bypass for all compliance data:** no GLOBAL/CENTER/TEAM filter on any compliance query, so a user with `compliance` (even a team-level risk user) sees all org tests/audits/evidence — inconsistent with risk/VRM scoping. Not a classical IDOR, but an authorization-scope gap. | compliance.php:879-1236, 2421-2547; functions.php:28055 |
| SEC-4 | **MEDIUM** | **Stale session-bit gating:** authoritative page handlers rely on `$_SESSION` snapshots from login; revoked permissions persist mid-session; datatable endpoints render actions off stale bits while mutation endpoints re-check — UI/authorization drift. | authenticate.php:484-494; api.php:6871,6912,6915,7045,7227,7349 |
| SEC-5 | **MEDIUM** | **Audit-trail read mismatch:** logs written at `id+1000` (write_log), read at raw id (`get_audit_trail_html(risk_get_display_id($test_audit_id),...)`). The compliance audit trail panel therefore cannot find its own logs, and — worse — could render the trail of an unrelated risk whose id equals the raw audit id. | write: compliance.php:1882,2398; read: compliance.php:1517 |
| SEC-6 | **MEDIUM** | **Silent evidence deletion:** `submit_test_result()` deletes any stored evidence whose unique_name is not re-posted (compliance.php:2012-2017). No file-level audit log entry. | compliance.php:2012-2017 |
| SEC-7 | **MEDIUM** | **No re-open invalidation / no result freeze:** reopened audits keep the old result and allow re-submission with a new result; history is only the generic audit_log, no per-result immutable version. | reopen_test_audit compliance.php:2406; save_test_result :1826 |
| SEC-8 | **LOW** | **Content-type reflected from stored value:** `download_compliance_file` echoes stored `type` in `Content-Type` (compliance.php:2130) — potential HTML/SVG content-type confusion if a whitelisted type is stored; mitigated by `file_types` whitelist at upload. | compliance.php:2130; functions.php:20806-20826 |
| SEC-9 | **LOW** | **`delete_test_audit` orphans evidence rows** (compliance_files not removed) — data hygiene / retention. | compliance.php:2367-2401 |
| SEC-10 | **LOW** | **Duplicate result rows possible by design?** `get_framework_control_test_audit_by_id` joins results 1:1 but there is no unique key on `test_audit_id` in `framework_control_test_results` — concurrent submits could create two result rows for one audit. | upgrade.php:8793 (no unique on test_audit_id) |

**IDOR check summary:** all mutating handlers cast ids with `(int)` and use prepared statements; `delete_audit`/`reopen_audit`/`initiate` re-check the specific RBAC key. The main IDOR-adjacent gap is the **absence of object-scope checks** (SEC-2, SEC-3) rather than SQL injection or unchecked id typecasting.

---

## 18. Actual User Journeys

### Scenario A — Compliance Officer
- Create/maintain framework → **DOES NOT WORK within Compliance** (must use Governance; Compliance only *edits* via a weaker duplicate path).
- Review controls → **PARTIALLY WORKS** (read-only blocks + mapped-framework tables).
- Define tests → **WORKS** (Define Tests page).
- Schedule audit → **WORKS** (Initiate Audits tree, per test/control/framework).
- Collect evidence → **WORKS** (upload on testing.php) but **no immutability/retention**.
- Evaluate → **PARTIALLY WORKS** (manual status + PASS/FAIL; no reviewer separation).
- Report → **WORKS** (active/past/timeline/dynamic reports) but **no CE/risk impact and no org scope**.

### Scenario B — Control Owner
- Receive assigned control → **PARTIALLY WORKS** (control_owner field exists; no notification/assignment inbox; notification extra not installed).
- Provide evidence → **WORKS** only if the owner also holds `modify_audits` (there is no "control owner submits evidence, auditor reviews" split — the tester does everything).
- Respond to test → **DOES NOT WORK** (no per-owner response workflow; only tester submit).
- Remediate failure → **DOES NOT WORK** (no remediation tracking beyond a status value).

### Scenario C — Auditor
- View assigned scope → **DOES NOT WORK** (no audit-scope concept; a `compliance` user sees everything, global).
- Inspect controls/evidence/history → **PARTIALLY WORKS** (detail page exists) but audit trail panel is broken (SEC-5).
- Record result → **WORKS** (with `modify_audits`).
- Generate report → **PARTIALLY WORKS** (reports exist but ignore CE and are not scoped).

### Scenario D — Management
- View compliance posture → **PARTIALLY WORKS** (active/past dashboards) but **no center/team rollup**.
- Identify failed controls → **WORKS** (red background on Fail).
- Identify overdue tests → **PARTIALLY WORKS** (next_date red background in Active Audits; **no automation/notification**).
- Understand risk impact → **DOES NOT WORK** (FAIL → risk is manual; no CE linkage).
- Monitor remediation → **DOES NOT WORK** (no remediation list).

---

## 19. Business Fit Findings (Summary)

| Finding ID | Area | Current Behavior | Expected Behavior | Gap | Impact | Recommendation | Priority |
|---|---|---|---|---|---|---|---|
| BF-1 | Org scope | Compliance data is global; no center/team filter | Respect Khối/Trung tâm/Phòng via `role_scopes` GLOBAL/CENTER/TEAM | No scope on tests/audits/evidence | Cross-org data exposure; cannot run per-unit compliance | Add `center_id`/`team_id` to compliance objects and reuse `rbac_scope_*` filters | **CRITICAL** |
| BF-2 | CE integration | PASS/FAIL never touches CE/risk | Test results feed OCE or at least a compliance-status layer that CE/reporting consumes | No feedback loop | Compliance and risk disagree silently | Wire `save_test_result` to CE evidence / effectiveness overrides (Phase 4) | **HIGH** |
| BF-3 | RBAC | Legacy session flags authoritative on pages; bypass in audit_initiation update_test | All paths via `rbac_authorize()`; no unguarded mutation | Stale/absent checks | Permission drift; unauthorized test edits | Harden pages + close bypass (Phase 5) | **HIGH** |
| BF-4 | Ownership | Compliance edits frameworks/controls (duplicate) | Governance owns; Compliance read-only | Duplicate maintenance + weaker guard | Inconsistent control data | Remove edit UI from compliance module (Phase 3) | **HIGH** |
| BF-5 | Approval | Self-service submit; no review/approval | Reviewer/approver separation like risk review cycles | No oversight | Single-person controls audit | Add approval state to audit statuses (Phase 3/4) | **HIGH** |
| BF-6 | Exceptions | No compliance→exception flow | FAIL can raise exception; exception exempts/excuses test | Missing linkage | Exceptions bypass compliance | Wire exceptions into compliance (Phase 3) | MEDIUM |
| BF-7 | Remediation | status=4 only | Tracked remediation with owner/dates | No workflow | Failures never closed out | Add remediation task model (Phase 3) | MEDIUM |
| BF-8 | Automation | No overdue cron/notification | Escalate overdue tests | No hooks in cron; notification extra absent | Silent non-compliance | Cron + notification on next_date (Phase 1/2) | MEDIUM |
| BF-9 | Reporting | Two datatable stacks; no CE link | One reporting pipeline; compliance status + CE reconciled | Duplicate/inconsistent metrics | Conflicting management numbers | Unify on v2 datatable; shared aggregation (Phase 6) | MEDIUM |
| BF-10 | Evidence integrity | No hash/version/retention; silent deletion | Immutable evidence, hash, retention, audited delete | Weak evidence chain | Audit defensibility | Harden evidence (Phase 2) | MEDIUM |
| BF-11 | Dangling artifacts | `view_test.php` 404; `display copy.php` dead; team-separation dead code | No dead/broken paths | Broken links, dead code | Confusion, maintenance cost | Remove/repair (Phase 1) | LOW |
| BF-12 | Audit trail | +1000 offset mismatch breaks panel | Trail shows own logs | Broken reader | No visible audit history on audits | Fix read/write offset (Phase 1/2) | HIGH |

---

## 20. Legacy / Redundant Functionality

| Item | Decision | Evidence |
|---|---|---|
| `compliance/audit_initiation.php` framework/control **edit** UI + POSTs | **REMOVE** (Governance owns) | audit_initiation.php:15-86 |
| `framework_control_to_framework` table | **DEPRECATE** | upgrade.php:10481,11065 |
| `framework_control_tests.desired_frequency` (+ audit copy) | **CONSOLIDATE** into `test_frequency` | upgrade.php:12833; compliance.php:823-825 |
| `frameworks`/`framework_controls` last/next_audit_date + desired_frequency triples | **CONSOLIDATE** (single source = test dates) | upgrade.php:8731-8760 |
| `framework_controls.framework_mapping` JSON cache | **KEEP** but refresh transactionally or **DEPRECATE** | upgrade.php:2026 |
| `team_separation_extra()` blocks in compliance.php/api.php | **REFACTOR** to unified scope filters or **REMOVE** | compliance.php:101,202,718,1172,2899 |
| `compliance_files.version` for `test_audit` | **CONSOLIDATE** (use for all evidence) | upgrade.php:9327 |
| Legacy `/api/compliance/*` datatables | **CONSOLIDATE** onto v2 datatable views | api.php:7165,7264,6781,6990 |
| `view_test.php` dangling link | **REPAIR or REMOVE** | api.php:7241 |
| `includes/display copy.php` (~14k-line duplicate) | **REMOVE** | repo root |
| `framework_controls.control_status` (Pass/Fail) vs test results | **CONSOLIDATE** (define single source) | upgrade.php:12522 |
| Status sentinel `0` | **KEEP** but document; guard transitions | functions.php:6172 |

---

## 21. Target Architecture

Minimize rewrites — reuse existing MBITRisk building blocks:

```
┌─────────────────────────────── GOVERNANCE (owner) ───────────────────────────────┐
│ frameworks  ·  framework_controls (org controls)  ·  documents  ·  exceptions   │
│  └─ control lifecycle (draft/active/deprecated) + DE (ce_design_percent)        │
└───────────────────────────────┬─────────────────────────────────────────────────┘
                                │ framework_control_mappings
┌───────────────────────────────▼─────────────────────────────────────────────────┐
│ ORGANIZATION CONTROLS = framework_controls (deleted=0)                          │
│   + center/team scoping (new columns / role_scopes reuse)                        │
│   + compliance plan: test cadence (frequency, last/next_date) on the control     │
└───────────┬──────────────────────────────┬──────────────────────────────────────┘
            │ mitigation_to_controls        │ framework_control_tests
            ▼                               ▼
┌──────────────────────────┐   ┌──────────────────────────┐
│ RISK ─ risk_control_     │   │ COMPLIANCE PLAN/TEST     │
│ effectiveness (OCE)      │   │  Test definition          │
│ └─ CE engine (Current/   │   │  Audit (snapshot+status)  │
│    Target, DE info only) │   │  Result Pass/Fail/Inc     │
│ └─ review cycle approval │   │  Evidence (immutable)     │
│    + risk_control_snap-  │   │  Exception link           │
│    shot                  │   └────────────┬─────────────┘
└───────────┬──────────────┘                │
            │                               │ result → OCE/evidence feed
            │                               ▼
            └──────────► CE reconcile / compliance status layer ◄────────┐
                                  │                                      │
                                  ▼                                      │
                    UNIFIED REPORTING (v2 datatable, CE + compliance +   │
                    risk + governance metrics, single aggregation)  ◄────┘
```

Design principles:
1. **Governance owns** frameworks, controls, documents, exceptions (as today — keep).
2. **Compliance owns** the test/audit/evidence execution layer only, and **consumes** controls/frameworks read-only.
3. **CE owns** effectiveness; compliance results become an **evidence/input** to a compliance-status layer that is reconciled with OCE rather than replacing it.
4. **RBAC unified everywhere** (`rbac_authorize` + scope) — no session-flag checks, no unguarded handlers.
5. **One reporting pipeline** (v2 datatable) with shared aggregations.
6. Reuse `items_to_teams`/`role_scopes` for org scoping instead of the dead separation extra.

---

## 22. Recommended Future Workflow (derived from the audit)

```
Governance
   ├─ Framework (ISO / SWIFT / PCI / …) ─┐ framework_control_mappings
   ├─ Control catalog (org-wide) ────────┘  (control can serve multiple frameworks)
   └─ Exception (approved, expiry tracked) ─┐
                                           ▼
Organization Control (framework_controls, center/team scoped)
   │  carries: DE, control_owner, compliance cadence (frequency, last/next)
   ├───────────────────────────────┐
   ▼                               ▼
Risk (mitigation_to_controls)   Compliance Test (per control, reusable, versioned)
   │  OCE (risk_control_effectiveness)   │
   ▼                                    ▼ Initiate (scheduled / manual)
Risk review cycle                   Audit (snapshot, status workflow w/ approval)
   │  approval + snapshot                │ Execute + evidence (immutable, hashed)
   ▼                                    ▼ Evaluate
CE engine (Current/Target)          Result (Pass / Fail / Inconclusive)
   │                                    │
   ├─────────────◄── reconcile ─────────┤ FAIL → Finding
   ▼                                    │      ├─ link/create Risk (auto-suggest)
Reporting (unified)                     │      ├─ create Exception (if justified)
   └─ compliance posture, CE status,    │      └─ start Remediation (owner, due date)
       overdue tests, evidence chain    ▼
                                   Review / re-test → close → roll dates forward
```

This keeps the existing CE engine, RBAC, Governance, and Risk model as the source of truth and adds only the missing compliance wiring (scope, approval, exception/remediation links, CE feedback, unified reporting).

---

## 23. Implementation Roadmap

### Phase 1 — No-risk cleanup
- Remove/repair `view_test.php` link (api.php:7241).
- Delete `includes/display copy.php`.
- Fix audit-trail +1000 read/write offset (compliance.php:1517 vs write_log callers) — HIGH value, low risk.
- Remove/consolidate dead `team_separation_extra()` code paths (or restore the extra).
- Document sentinel status 0 and unreviewed `''` result.
- Rename/clarify `last_date/next_date/test_date` vocabulary in UI only.

### Phase 2 — Logic consolidation
- Drop `desired_frequency` duplicates; make test dates the single cadence source.
- Remove silent evidence deletion in `submit_test_result()`; add file-level audit + immutability/hash/retention.
- Wrap `submit_test_result()` in a transaction.
- Consolidate the two datatable stacks onto v2 views; fix N+1 in `getDefineTestsResponse`.

### Phase 3 — Governance/Compliance integration
- Remove framework/control edit surfaces from `compliance/audit_initiation.php` (read-only in Compliance).
- Add approval state + reviewer/approver to audit statuses (reuse review-cycle approval pattern).
- Add FAIL → exception link and exception exemption logic.
- Add remediation task model (owner, due date, verification).
- Scope compliance objects by center/team using `role_scopes`/`items_to_teams`.

### Phase 4 — CE integration (justified)
- Define how a compliance result updates compliance status and optionally OCE (evidence-driven OCE override, audited, reversible) so PASS/FAIL and CE can no longer contradict silently.
- Add reconciliation report (control PASS vs CE effectiveness).

### Phase 5 — RBAC hardening
- Replace every legacy `$_SESSION[...]` authoritative check in compliance pages with `rbac_authorize()`/`check_permission()`.
- Fix the unguarded `update_test` handler (audit_initiation.php:89).
- Add scope enforcement to `download.php` evidence access.

### Phase 6 — Reporting
- Unify active/past/dynamic/timeline reports on the v2 datatable; single aggregation for "last result".
- Add org-scoped compliance posture report and overdue-test report; wire CE + compliance status into one compliance dashboard.

---

## 24. Final Decision Matrix

| Area | Current State | Target State | Gap | Priority |
|---|---|---|---|---|
| Framework | Governance-owned; Compliance duplicates edit UI | Governance-only, Compliance read-only | Duplicate + weaker guard | HIGH |
| Control | Governance-owned catalog; Compliance duplicates edit UI | Governance-only; control lifecycle + DE | Duplicate maintenance | HIGH |
| Organization Control | `framework_controls` (deleted=0) — correct | Same, plus center/team scope | No org scope | CRITICAL |
| Test | Per-control definition; freq/dates | Versioned, reusable, org-scoped | No version/scope; dup `desired_frequency` | MEDIUM |
| Audit | Snapshot row + status; self-service | Approved workflow, reviewer/approver, immutable result | No approval/immutability | HIGH |
| Evidence | BLOB, token download, no authz/hash/retention | Immutable, hashed, scoped, retained, audited delete | Missing integrity + authz | MEDIUM |
| Exception | Governance `document_exceptions`; no compliance link | Compliance→exception wiring; approval reset on edit | Missing linkage | MEDIUM |
| Finding | None (FAIL = result row only) | Persistent finding → risk/exception/remediation | Missing entity | HIGH |
| Risk | Manual optional link; FAIL does not auto-create | Auto-suggest risk; linked results affect compliance status | No automation | HIGH |
| CE | OCE/DE engine; **never reads compliance results** | Compliance results feed compliance status + optional OCE | **No integration** | CRITICAL |
| RBAC | API hardened; pages legacy session; 1 bypass; no scope | Unified `rbac_authorize` everywhere; scope checks | Legacy/bypass/scope gaps | HIGH |
| Reporting | Two datatable stacks; no CE link; N+1 | One pipeline; CE+compliance reconciled | Duplication + inconsistency | MEDIUM |

---

## 25. Evidence Index (key file:line references)

- Compliance business logic: `includes/compliance.php` (3052 lines) — test CRUD 146-284; audits 378-509, 715-874, 879-1236; result save 1826-1892; submit 1982-2065; risk links 2950-3051; evidence 1286-1302, 1479-1499, 1966-1977, 2103-2135.
- API handlers: `includes/api.php` 6599 (initiate), 6632 (timeline), 6781 (define_tests), 6990 (initiate tree), 7165 (past), 7264 (active), 7391 (comment), 7428 (delete), 7458 (reopen). v2: `api/v2/includes/compliance.php`.
- Routes: `api/index.php:362-371`; `api/v2/index.php:84-86,286-295`.
- Schema: `includes/upgrade.php` 8538 (frameworks), 8590 (controls), 8700 (tests), 8770 (audits), 8793 (results), 8808 (compliance_files), 8826 (comments), 8972 (test_status), 9978 (test_results), 11057 (mappings), 12645 (results_to_risks); `migrations/20260743_control_lifecycle.sql`.
- Governance: `includes/governance.php` 25/1138/1239/1356 (frameworks), 1462/1585/1720 (controls), 592 (org controls), 2403/3143/3389 (documents/exceptions); `includes/review_cycles.php` (risk cycles, approvals).
- CE: `includes/ce_risk_scoring.php`, `ce_pipeline.php`, `ce_aggregation_safeguards.php`, `ce_de_model.php`, `ce_risk_control_snapshot.php`, `ce_compliance_intelligence.php`.
- RBAC: `includes/rbac_unified.php` 280-322/402-441/563-586; `includes/api_rbac.php` 111; `includes/sidebar_visibility.php` 107-116; `includes/authenticate.php` 484-494, 1166-1169; `includes/permissions.php` 79-101.
- Scope: `includes/rbac_scope.php` 672-798; `includes/functions.php` 28055 (compliance view team filter only).
- Permissions seeds: `includes/upgrade.php` 11386-11437; data `database/backup_legacy_125_before.sql`.
- Dangling/dead: `api.php:7241` (view_test.php), `includes/display copy.php`, empty `extras/`.

---

## 26. Final Output

```
COMPLIANCE MODULE AUDIT COMPLETE

Overall assessment:
PARTIALLY FIT

Critical findings:
1
  (BF-1 / SEC-3: Compliance ignores the GLOBAL/CENTER/TEAM org scope — global visibility across all org units)
  (BF-2 / Q.C: Compliance results never feed the CE/risk engine — PASS and ineffective-CE can coexist silently)

High findings:
7
  (SEC-1 unguarded update_test; SEC-2 evidence download no object authz; SEC-5 audit-trail offset mismatch;
   BF-3 legacy session RBAC on pages; BF-4 duplicated framework/control editing; BF-5 no approval workflow;
   BF-12 broken audit trail panel)

Medium findings:
10
  (SEC-4 stale session gating; SEC-6 silent evidence deletion; SEC-7 reopen no invalidation; SEC-9 orphaned
   evidence; BF-6 no exception linkage; BF-7 no remediation; BF-8 no overdue automation; BF-9 duplicate
   reporting stacks; BF-10 evidence integrity; Phase-15 schema duplicates)

Low findings:
4
  (SEC-8 content-type reflection; SEC-10 no unique key on result; BF-11 dangling artifacts; legacy
   framework_control_to_framework / control_status dup)

Main architectural issue:
Compliance is an isolated vanilla-SimpleRisk test/audit island: it shares only the framework_controls
catalog with the rest of the platform and is wired into neither the CE engine nor the unified RBAC
scope model, so its results are invisible to risk scoring and its data is visible to everyone with the
compliance permission.

Main business-model issue:
Compliance and Risk/CE can report contradictory status for the same control (PASS vs. ineffective), and
a failed test does not automatically create a risk, exception, or remediation — so compliance failures
have no governed downstream effect, undermining the Khối → Trung tâm → Phòng control posture.

Main RBAC issue:
Mutation API endpoints were hardened to api_rbac_require(), but the classic page POST handlers still
enforce legacy login-time $_SESSION flags as the authoritative gate, one update_test handler has no
permission check at all, and no compliance resource is ever passed through rbac_authorize() scope
checks (GLOBAL/CENTER/TEAM).

Main Governance integration issue:
Framework and Control editing is duplicated inside the Compliance module with weaker guards, while
test cadence data (frequency, last/next dates) is triplicated across frameworks, controls, and tests;
the review-cycle/approval/snapshot model that Governance already provides is not reused by Compliance.

Main Risk/CE integration issue:
framework_control_test_results is never read by the CE engine (zero references in ce_*.php). FAIL →
risk is a manual, optional junction row; PASS/FAIL never updates risk_control_effectiveness or
risk_scoring, so compliance and CE measure the same control through disconnected pipelines.

Recommended next phase:
Phase 1 (no-risk cleanup) + Phase 5 (RBAC hardening): fix the audit-trail offset bug, close the
unguarded update_test handler, remove dead team-separation and dangling-link code, and migrate the
compliance page handlers to unified rbac_authorize() — then proceed to Phase 3/4 (Governance/CE
integration) which carries the main business value.

Report:
docs/compliance_module_audit.md
```