# VRM Phase 10 — Production Readiness Report

| Field | Value |
|---|---|
| Module | Vendor Risk Management (`/vrm`) |
| Scope | Phase 10 Enterprise Hardening & Governance (10.1–10.7) |
| Baseline | Phase 9 assignment workflow + RBAC + lifecycle + versioning + signed docs |
| Report version | `APP_VERSION` **20260772-001** (code at report time) |
| Verdict | **SAFE** |

---

## Executive summary

Phase 10 hardened VRM without rewriting the module. Assignment reassignment is append-only, approval is step-driven, versions are SHA-256 integrity-checked and immutable after write, risk-item edits are audited, SLA/dashboard metrics are RBAC-scoped, and a final API/RBAC audit closed remaining gates (notably reopen).

Security gates that block a SAFE verdict were re-checked against the Phase 10.7 audit and Phase 9 matrix:

| Blocker if true | Status |
|---|---|
| Endpoint without RBAC | **Clear** — `vrm/api/*` use `vrm_api_json_bootstrap` + `rbac_can_*` / `vrm_require_*`; `api/vrm/*` use `api_secure_init` + RBAC |
| Cross-team query leak | **Clear** — list/dashboard use `vrm_sql_assessment_visibility` (+ assignment OR); wrong-scope actors get 403 |
| Version not immutable | **Clear** — `is_immutable` + update denied; `hash_value` verified on read |
| Approval bypass | **Clear** — wrong-scope approve → 403 via `vrm_apply_approval_step_decision` |
| Audit missing | **Clear** — assignment, approval, version, integrity, risk-item change events logged |

**Final verdict: SAFE** for production deploy of Phase 10 hardening, subject to the rollback and ops checklist below.

---

## 1. Database migrations

Applied through `includes/upgrade.php` (preferred path). SQL sources under `database/migrations/`.

| Migration | Upgrade target | Purpose |
|---|---|---|
| `038_vrm_assessment_assignments.sql` | `20260761-001` | Assignment workflow table |
| `039_vrm_audit_logs.sql` | `20260763-001` | ISO-oriented `audit_logs` |
| `040_vrm_assessment_lifecycle_status.sql` | `20260764-001` | Controlled status ENUM |
| `041_vrm_assessment_versions.sql` | `20260765-001` | Version snapshots + signed-doc version link |
| `042_vrm_assessment_assignment_history.sql` | **`20260766-001`** (10.1) | Append-only reassignment history |
| `043_vrm_approval_steps.sql` | **`20260767-001`** (10.2) | Dynamic approval steps |
| `044_vrm_assessment_version_hash.sql` | **`20260768-001`** (10.3) | `hash_value` SHA-256 |
| `045_vrm_risk_item_changes.sql` | **`20260769-001`** (10.4) | Risk item field change history |
| `046_vrm_assessment_sla.sql` | **`20260770-001`** (10.5) | SLA due dates / durations |

No-schema Phase 10 releases:

| Version | Phase | Change |
|---|---|---|
| `20260771-001` | 10.6 | Dashboard (code only) |
| `20260772-001` | 10.7 | Final RBAC/API audit hardenings (code only) |

**Deploy order:** run normal app upgrade so `upgrade_from_*` functions apply sequentially from the environment’s current DB version through `20260772-001`.

---

## 2. New tables (and related columns)

### New tables

| Table | Introduced | Notes |
|---|---|---|
| `vrm_assessment_assignments` | Phase 9 / 038 | Active TL/Reviewer assignments; one ACTIVE per role |
| `audit_logs` | Phase 9 / 039 | Shared audit store used by VRM events |
| `vrm_assessment_versions` | Phase 9 / 041 | Append-only snapshots |
| `vrm_assessment_assignment_history` | **10.1 / 042** | Old → New user on reassignment |
| `vrm_approval_steps` | **10.2 / 043** | Per-assessment approval chain (source of truth) |
| `vrm_risk_item_changes` | **10.4 / 045** | Field-level change history |
| `vrm_assessment_sla` | **10.5 / 046** | Due dates + review/approval duration |

### Notable column changes

| Object | Change |
|---|---|
| `vendor_risk_assessments.status` | Lifecycle ENUM (Draft → … → Signed; legacy `Submitted` retained) |
| `vendor_risk_assessments.current_version_no` | Current version pointer |
| `vrm_assessment_versions.hash_value` | **10.3** — SHA-256 of `snapshot_json` |
| `vrm_signed_documents.assessment_version_id` / `_no` | Bind signed doc to snapshot |

---

## 3. RBAC permissions

Canonical keys (`vrm/includes/vrm_rbac.php`):

| Permission key | Use |
|---|---|
| `vrm.assessment.create` | Create assessments |
| `vrm.assessment.view` | View (with team/assignment scope) |
| `vrm.assessment.edit` | Edit Draft / reviewer edit when assigned |
| `vrm.assessment.submit` | Submit Draft |
| `vrm.assessment.approve_l1` / `approve_l2` | Approval levels (matrix / steps) |
| `vrm.assessment.reject` | Reject |
| `vrm.assessment.assign_team_leader` | Assign Team Leader |
| `vrm.assessment.assign_reviewer` | Assign Reviewer |
| `vrm.assessment.review` | Perform review |
| `vrm.assessment.submit_review` | Send for approval (TL) |
| `vrm.template.admin` | Template admin |
| `vrm.vendor.catalog_edit` | Vendor catalog |
| `tprm_access` | Grouped TPRM bypass (admin-equivalent for VRM ops) |
| `tprm_audit_log_view` | Audit UI/API |

Capability helpers (not session bits): `rbac_can_view_*`, `rbac_can_edit_*`, `rbac_can_assign_*`, `rbac_can_review_*`, `rbac_can_approve_vrm`, `rbac_can_admin_vrm`, `vrm_require_*`.

> **Cập nhật 2026-08-17 (VRM RBAC):**
> - `vrm_user_can_access_vrm_module()` chỉ mở menu/trang VRM khi user có quyền VRM thực sự hoặc role
>   VRM-capable (`RISK_COORDINATOR`/`COORDINATOR`, `TEAM_LEAD`, `CENTER_DIRECTOR`, `GLOBAL_ADMIN`);
>   scope "trần" (AUDITOR) không còn mở VRM.
> - `rbac_can_create_vrm_assessment()` không còn cho tạo chỉ vì mở được module — cần quyền/role tạo tường minh.
> - Risk ID dạng `TPR-YYMMDDHH-NN` (timestamp = `created_at` assessment, `NN` tuần tự toàn cục theo giờ).
> - Các quyền VRM/Third-Party/TPRM nằm trong permission group **"VRM / Third-Party"** (migration `120_vrm_permissions_group.sql`).
> Xem [CHANGELOG_2026-08-17_VRM_RBAC.md](../CHANGELOG_2026-08-17_VRM_RBAC.md).

Deprecated leftovers (RBAC-backed, not legacy session ACL): `vrm_user_is_admin`, `vrm_user_has_session_permission`.

**UI and API must use RBAC only** — Phase 10.7 scan found no `check_admin` / `check_permission` / `is_admin(` in `vrm/`.

---

## 4. API changes

### Assignment APIs (`api/vrm/*`)

All use `api_secure_init()` + assessment load + `rbac_can_*` (view gate via `vrm_assignment_api_require_assessment(..., $user_id)`).

| Endpoint | Action |
|---|---|
| `assign_team_leader.php` | Assign / reassign Team Leader (+ history 10.1) |
| `assign_reviewer.php` | Assign / reassign Reviewer (+ history 10.1) |
| `get_assignment.php` | Read assignment state |
| `list_team_users.php` | Team-scoped user picker |
| `start_review.php` / `submit_review.php` / `return_review.php` | Review lifecycle |
| `send_for_approval.php` | TL → Pending Approval (+ seed steps 10.2) |
| `reopen_assessment.php` | Reopen Rejected/Approved → Draft (**10.7** explicit RBAC gate) |
| `save_signed_document.php` | Signed document bind |

### Module JSON APIs (`vrm/api/*`)

All use `vrm_api_json_bootstrap()` (+ per-action `vrm_require_*` / `rbac_can_*`):

- `assessments_api.php`, `risk_items_api.php` (change history hooks **10.4**)
- `approval_api.php` (dynamic steps **10.2**)
- `audit_api.php`, `reporting_api.php`, `vendors_api.php`, template APIs

---

## 5. UI changes

| Surface | Change |
|---|---|
| `vrm/dashboard.php` | **10.6** — RBAC-scoped status, reviewer workload, SLA, cycle time |
| Sidebar | Vendor Risk Management → **Dashboard** (`vrm_dashboard`) |
| `vrm/risk_assessment.php` | Assignment workflow UI; risk-item change history panel (**10.4**); SLA panel (**10.5**) |
| `vrm/approval_workflow.php` | Approval chain / step-aware actions |
| JS | `js/simplerisk/vrm_assignment_workflow_ui.js` (+ related risk assessment scripts) |
| Lang | `languages/en|vi/lang.*.php` — dashboard / workflow strings |

---

## 6. Security tests

| Suite | Script | Last result |
|---|---|---|
| Phase 9 security matrix | `scripts/vrm_phase9_security_matrix.php` | **14/14 PASS** |
| Phase 10.1 assignment governance | `scripts/vrm_phase10_1_assignment_governance.php` | PASS (prior) |
| Phase 10.2 approval steps | `scripts/vrm_phase10_2_approval_steps.php` | PASS (prior) |
| Phase 10.3 version integrity | `scripts/vrm_phase10_3_version_integrity.php` | PASS (prior) |
| Phase 10.4 risk item changes | `scripts/vrm_phase10_4_risk_item_changes.php` | PASS (prior) |
| Phase 10.5 SLA | `scripts/vrm_phase10_5_assessment_sla.php` | PASS (prior) |
| Phase 10.6 dashboard scope | `scripts/vrm_phase10_6_dashboard.php` | **18/18 PASS** |
| Phase 10.7 final audit | `scripts/vrm_phase10_7_security_audit.php` | **12/12 PASS** |

### Phase 10.7 required cases

1. Reviewer → other assessment → **403**
2. Team leader → another team → **403**
3. Approver wrong scope → **403**
4. Viewer dashboard → **scoped data only**
5. Version tampering → **`VRM_VERSION_INTEGRITY_FAILURE` logged**

Run (Docker):

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_7_security_audit.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase9_security_matrix.php
```

---

## 7. Regression tests

Recommended pre-prod gate (in order):

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase9_security_matrix.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_1_assignment_governance.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_2_approval_steps.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_3_version_integrity.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_4_risk_item_changes.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_5_assessment_sla.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_6_dashboard.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase10_7_security_audit.php
```

Manual smoke (recommended):

1. Admin assigns Team Leader → Reviewer on a Draft assessment  
2. Reviewer edits items → version bump / change history rows  
3. Complete review → send for approval → step approve/reject  
4. Approve → Signed document path (version bind)  
5. Non-scoped user: dashboard totals &lt; admin; cross-assessment APIs → 403  

---

## 8. Rollback plan

### A. Code rollback (preferred first response)

1. Redeploy previous known-good release (pre-Phase 10 or last green tag).  
2. Leave new tables in place (additive; unused tables are safe).  
3. Confirm `APP_VERSION` / settings version match the rolled-back code’s upgrade expectations.

### B. Feature disable (no schema drop)

| Feature | Disable approach |
|---|---|
| Dashboard | Hide sidebar (`vrm_dashboard`) / stop linking `vrm/dashboard.php` |
| Extended approval chain | Ensure `vrm_approval_chain_mode` is default (TEAM_LEAD-only seed) |
| SLA UI | Remove/hide SLA panel includes (table can remain) |
| Risk item history UI | Hide panel; write hooks are harmless if table exists |

### C. Schema rollback (last resort — data loss risk)

Only if a migration must be undone. Prefer **forward fix**. If required:

1. Snapshot DB before any DROP.  
2. Drop Phase 10 tables in reverse order only if unused:  
   `vrm_assessment_sla` → `vrm_risk_item_changes` → drop `hash_value` column → `vrm_approval_steps` → `vrm_assessment_assignment_history`.  
3. Do **not** casually drop `vrm_assessment_versions` / `vrm_assessment_assignments` / lifecycle ENUM if Phase 9 production data depends on them.  
4. Reset `settings` app version to the matching pre-upgrade value via controlled upgrade tooling — do not hand-edit unless necessary.

### D. Integrity / security incident

If `VRM_VERSION_INTEGRITY_FAILURE` appears in production:

1. Treat snapshot as compromised; do not trust UI “current” view of that version.  
2. Block further edits on the assessment until investigated.  
3. Restore from backup or rebuild from last known-good immutable version + audit trail.

---

## Phase 10 delivery map

| Phase | Title | Version | Outcome |
|---|---|---|---|
| 10.1 | Assignment reassignment governance | `20260766-001` | PASS |
| 10.2 | Dynamic approval matrix / steps | `20260767-001` | PASS |
| 10.3 | Version integrity SHA-256 | `20260768-001` | PASS |
| 10.4 | Risk item change history | `20260769-001` | PASS |
| 10.5 | Assessment SLA | `20260770-001` | PASS |
| 10.6 | RBAC-scoped dashboard | `20260771-001` | PASS |
| 10.7 | Final RBAC/API security audit | `20260772-001` | PASS |
| 10.8 | Production readiness report | this document | — |

---

## Ops checklist before go-live

- [ ] DB upgraded through **`20260772-001`**
- [ ] Phase 9 + Phase 10.7 scripts green on target environment  
- [ ] Confirm `tprm_access` holders are intentional (broad VRM bypass)  
- [ ] Confirm approval chain mode setting for prod (`default` vs `extended`)  
- [ ] Backup taken immediately before upgrade  
- [ ] Rollback owner + contact identified  

---

## Final verdict

### SAFE

Phase 10 enterprise hardening is production-ready: RBAC-only APIs/UI, scoped queries, immutable hashed versions, step-gated approval, and audit coverage validated by automated security and regression suites.
