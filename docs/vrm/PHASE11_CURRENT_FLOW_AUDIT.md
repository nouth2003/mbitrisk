# Phase 11 — Current VRM Workflow Audit (Discovery)

| Field | Value |
|---|---|
| Repo | `/Users/code_prj/mbrisk/code-mbrisk` |
| Baseline | Phase 9 + Phase 10 (`APP_VERSION` **20260772-001**) |
| Mode | **Discovery only** — no code changes in this step |
| Next | Wait for confirmation before **Phase 11.1** |

---

## 1. Current status lifecycle

Source of truth: `vrm/includes/vrm_assessment_lifecycle.php`

### Canonical statuses (ENUM on `vendor_risk_assessments.status`)

| Status | Constant | Role in flow |
|---|---|---|
| `Draft` | `VRM_STATUS_DRAFT` | Owner edits / creates; assign TL/Reviewer allowed |
| `Assigned` | `VRM_STATUS_ASSIGNED` | After TL or Reviewer assignment |
| `Under_Review` | `VRM_STATUS_UNDER_REVIEW` | Reviewer started review |
| `Review_Completed` | `VRM_STATUS_REVIEW_COMPLETED` | Reviewer completed review |
| `Pending_Approval` | `VRM_STATUS_PENDING_APPROVAL` | Sent for approval; steps seeded |
| `Submitted` | `VRM_STATUS_SUBMITTED` | **Legacy synonym** of pending approval |
| `Approved` | `VRM_STATUS_APPROVED` | Final approval (unsigned) |
| `Rejected` | `VRM_STATUS_REJECTED` | Rejected in approval |
| `Signed` | `VRM_STATUS_SIGNED` | Locked; signed document bound |

### Documented canonical path (today)

```
Draft
  → Assigned          (TL and/or Reviewer assigned)
  → Under_Review      (reviewer starts)
  → Review_Completed  (reviewer completes)
  → Pending_Approval  (TL "Send for Approval")
  → Approved          (approval step(s) approve)
  → Signed            (signed document)
```

Reject path: `Pending_Approval` / `Submitted` → `Rejected` (reopen → `Draft`).

### Lifecycle hooks (`vrm_lifecycle_on_assignment_change`)

| Event | Typical new status | Guard |
|---|---|---|
| `team_leader_assigned` / `reviewer_assigned` | `Assigned` | Not locked / approved / rejected / pending |
| `review_started` | `Under_Review` | From Draft/Assigned/Under_Review/Review_Completed |
| `review_completed` | `Review_Completed` | From Under_Review/Assigned/Review_Completed |
| `review_returned` | `Assigned` | From Under_Review/Review_Completed/Assigned |

Item edit allowed when status ∈ `{Draft, Assigned, Under_Review}` (`vrm_assessment_status_allows_item_edit`).

### Phase 11 target statuses (not present yet)

| Proposed | Current closest |
|---|---|
| `ASSIGNED_TO_TEAM_LEADER` | `Assigned` (ambiguous — also used after reviewer assign) |
| `IN_REVIEW` | `Under_Review` |
| `PENDING_TEAM_LEADER_APPROVAL` | `Pending_Approval` / `Review_Completed` |
| `FINAL_APPROVED` | `Approved` |

---

## 2. Current approval / assignment transitions

### 2.1 End-to-end as implemented

```
Assessment Owner (requested_by)
        |
        | Assign Team Leader          → vrm_assign_team_leader()
        |   status → Assigned
        |
        | [Often same actor / admin] Assign Reviewer
        |   → vrm_assign_reviewer()   → status stays/becomes Assigned
        |
        v
Reviewer
        | Start Review                → Under_Review
        | Edit risk items             → versions / change history
        | Submit Review (complete)    → Review_Completed + version snapshot
        |
        v
Team Leader
        | Send for Approval           → vrm_submit_for_approval()
        |   status → Pending_Approval
        |   seeds vrm_approval_steps (default: TEAM_LEAD only)
        |   completes active TL assignment row
        |
        v
Approver (role on step — usually TEAM_LEAD / any scoped TL / admin / tprm)
        | Approve / Reject via approval_api / vrm_apply_approval_step_decision
        |   → Approved or Rejected
        |
        v
Signed document (optional) → Signed
```

### 2.2 Key service functions

| Action | Function | File |
|---|---|---|
| Assign TL | `vrm_assign_team_leader` | `vrm_assignment_workflow.php` |
| Assign Reviewer | `vrm_assign_reviewer` | same |
| Start review | `vrm_start_review` | same |
| Complete / submit review | `vrm_complete_review` | same → `submit_review.php` |
| Return review | `vrm_return_review` | same |
| Send for approval | `vrm_submit_for_approval` | same → `send_for_approval.php` |
| Mark pending | `vrm_mark_assessment_submitted` | `vrm_assessment_approval.php` |
| Seed steps | `vrm_seed_approval_steps` | `vrm_approval_steps.php` |
| Approve/reject step | `vrm_apply_approval_step_decision` | `vrm_approval_steps.php` |
| Legacy TL decide | `vrm_apply_team_lead_approval_decision` | `vrm_assessment_approval.php` |

### 2.3 Approval step seeding

- Triggered when entering pending approval (`vrm_mark_assessment_submitted` / `vrm_submit_for_approval`).
- Template (`vrm_approval_step_template`):
  - Default `vrm_approval_chain_mode=team_lead_only` → one step `TEAM_LEAD`
  - `extended` → TEAM_LEAD → CENTER_DIRECTOR → GLOBAL_ADMIN
- Steps are **not** created when reviewer submits today; they are created at **Send for Approval**.

### 2.4 Versioning touchpoints (keep in Phase 11)

| Event | Behavior |
|---|---|
| Reviewer edit | Snapshot (`REVIEWER_EDIT`) via versioning hooks |
| Review completed | Snapshot (`REVIEW_COMPLETED`) |
| Approved / Signed / Reopen | Snapshots + immutability / hash (Phase 10.3) |

---

## 3. Who can perform each action (today)

| Action | Allowed actors (effective) | Gate |
|---|---|---|
| Assign Team Leader | Global/TPRM/admin; COORDINATOR on teams; **assessment creator** with create/submit perm + team scope | `rbac_can_assign_vrm_team_leader` |
| Assign Reviewer | Global/TPRM/admin; **active TEAM_LEADER assignment** on assessment | `rbac_can_assign_vrm_reviewer` |
| Start / Submit Review | **Active REVIEWER** on assessment (or global assignment admin) | `rbac_can_review_vrm_assessment` |
| Return Review | Active reviewer **or** active TL (or assign-reviewer capable) | `vrm_return_review` |
| Send for Approval | Active TL (or submit_review perm + TL assignment); admin/TPRM | `rbac_can_submit_vrm_assessment_review` |
| Approve / Reject | Pending step role match / explicit user / admin / TPRM | `rbac_can_approve_vrm` / `vrm_user_can_approve_step` |
| Edit risk items | Draft: creator/coordinator/edit perm; Assigned/Under_Review: **assigned reviewer** | `rbac_can_edit_vrm_assessment` |
| Reopen | Admin/TPRM/creator/assign-TL capable; not Signed | `vrm_reopen_assessment` |

### Owner vs Team Leader (practical)

- **Owner** (`requested_by`) can typically **Assign Team Leader** (creator path).
- **Owner cannot Assign Reviewer** unless they are also the active TL, or hold global/TPRM admin.
- **Send for Approval** is a **Team Leader** action today, not Owner.
- UI still presents a single “Assignment Workflow” panel with TL + Reviewer + Send Approval controls based on capability flags — not a strict Owner → TL → Reviewer → TL stage machine.

---

## 4. Current RBAC permissions

Defined in `vrm/includes/vrm_rbac.php`:

| Key | Used for |
|---|---|
| `vrm.assessment.create` | Create |
| `vrm.assessment.view` | View (scoped) |
| `vrm.assessment.edit` | Edit |
| `vrm.assessment.submit` | Draft submit |
| `vrm.assessment.assign_team_leader` | Assign TL |
| `vrm.assessment.assign_reviewer` | Assign Reviewer |
| `vrm.assessment.review` | Review actions |
| `vrm.assessment.submit_review` | Send for approval (TL) |
| `vrm.assessment.approve_l1` / `approve_l2` | Approval levels |
| `vrm.assessment.reject` | Reject |
| `tprm_access` | Broad VRM ops bypass |

### Missing vs Phase 11 target permission model

| Phase 11 intent | Current state |
|---|---|
| `vrm.assessment.send_to_team_leader` | **Does not exist** |
| `vrm.assessment.review_approval` (TL approve/return) | **Does not exist** — uses approve_l* / step RBAC / `submit_review` overlap |
| Owner denied `assign_reviewer` | Mostly true for pure owners; **admin/TPRM bypass still can** |
| Owner denied approve | Pure owner without TEAM_LEAD role/scope → denied; admin/TPRM can approve |
| Dedicated `vrm_can_assign_reviewer()` helper | Soft equivalent: `rbac_can_assign_vrm_reviewer` + `vrm_actor_can_assign_reviewer` |

---

## 5. API surface (current)

### Assignment APIs — `api/vrm/`

| Endpoint | Auth | Capability |
|---|---|---|
| `assign_team_leader.php` | `api_secure_init` | `rbac_can_assign_vrm_team_leader` |
| `assign_reviewer.php` | `api_secure_init` | `rbac_can_assign_vrm_reviewer` |
| `start_review.php` | `api_secure_init` | `rbac_can_review_vrm_assessment` |
| `submit_review.php` | `api_secure_init` | `rbac_can_review_vrm_assessment` → complete |
| `return_review.php` | `api_secure_init` | assign-reviewer **or** review |
| `send_for_approval.php` | `api_secure_init` | `rbac_can_submit_vrm_assessment_review` |
| `get_assignment.php` / `list_team_users.php` | `api_secure_init` | view |
| `reopen_assessment.php` | `api_secure_init` | admin/creator/assign-TL (Phase 10.7) |

**Not present yet:** `send_to_team_leader.php`, dedicated `approve.php` for TL final approval (approval today is `vrm/api/approval_api.php`).

### Module APIs — `vrm/api/`

| Endpoint | Notes |
|---|---|
| `approval_api.php` | `process_approval` → step decision; bootstrap + view + approve/reject RBAC |
| `assessments_api.php` | CRUD/submit Draft; `vrm_mark_assessment_submitted` path for classic submit |
| `risk_items_api.php` | Edit gated by assessment access/edit |

---

## 6. UI surface (current)

### `vrm/risk_assessment.php` — Assignment Workflow panel

Capability flags (simplified):

| Flag | Condition |
|---|---|
| `canAssignTeamLeader` | `rbac_can_assign_vrm_team_leader` && not locked/pending |
| `canAssignReviewer` | `rbac_can_assign_vrm_reviewer` && not locked/pending |
| `canStartReview` / `canCompleteReview` | Active reviewer statuses |
| `canSendApproval` | TL submit_review + status in Draft/Assigned/Under_Review/Review_Completed + reviewer done/absent |
| `canReturnReview` | Assign-reviewer or review + reviewer in progress/completed |

JS (`js/simplerisk/vrm_assignment_workflow_ui.js`) wires:

- Assign TL / Assign Reviewer modals  
- Start Review / Submit Review  
- **Send for Approval** → `send_for_approval.php`  
- Return Review / Reopen  

### `vrm/approval_workflow.php`

Separate approval queue UI for pending assessments (step/role based), not the Owner→TL handoff panel.

### Gap vs Phase 11 UI

| Phase 11 UI | Current UI |
|---|---|
| Owner: Assign TL + **Send To Team Leader** | Owner: Assign TL; no “Send To TL”; **Send Approval** is TL |
| Owner: hide Assign Reviewer / Approve | Assign Reviewer shown if actor is TL/admin; Approve via approval pages |
| TL: Assign Reviewer + Approve/Return after review | TL: Assign Reviewer + Send Approval (+ Return); final approve often on approval UI |
| Reviewer: edit + Submit Review | Present |
| Remove generic Send Approval | **Still present** |

---

## 7. Audit trail (current)

| Action type | When |
|---|---|
| `VRM_TEAM_LEADER_ASSIGNED` / `REASSIGNED` | TL assign/reassign |
| `VRM_REVIEWER_ASSIGNED` / `REASSIGNED` | Reviewer assign/reassign |
| `VRM_ASSIGNMENT_REASSIGN_DENIED` | Failed reassign |
| `VRM_REVIEW_STARTED` / `COMPLETED` / `RETURNED` | Review transitions |
| `VRM_SENT_FOR_APPROVAL` | Send for approval |
| `VRM_ASSESSMENT_VERSION_CREATED` | Snapshots |
| `VRM_VERSION_INTEGRITY_FAILURE` | Tamper |
| `VRM_RISK_ITEM_CHANGED` | Field history |

### Phase 11 audit names not present yet

- `VRM_SENT_TO_TEAM_LEADER`
- `VRM_REVIEW_SUBMITTED` (today: `VRM_REVIEW_COMPLETED`)
- `VRM_TEAM_LEADER_APPROVED` / `VRM_ASSESSMENT_FINALIZED`
- `VRM_ASSIGN_REVIEWER_DENIED` (today: security log + reassign denied variants)
- `VRM_SECURITY_DENIED` (generic)

---

## 8. Security gaps / mismatches for Phase 11 goal

These are **product/workflow gaps**, not necessarily Phase 10 security regressions.

### G1 — Owner → TL handoff missing

There is no `send_to_team_leader()` / `ASSIGNED_TO_TEAM_LEADER`.  
Owner assigns TL, but assessment does not enter an exclusive “with Team Leader” state before reviewer work. Approval steps are created only at **Send for Approval**, after review.

### G2 — Stages collapsed into one panel

UI does not enforce actor stage machine (Owner vs TL vs Reviewer). Capabilities overlap when one user holds multiple roles (common for admin/TPRM/TL+owner).

### G3 — “Send for Approval” vs “TL final approval after review”

Today:

1. Reviewer completes → `Review_Completed`  
2. TL sends for approval → `Pending_Approval` + seed steps  
3. Approver (often any scoped TEAM_LEAD / admin) approves → `Approved`

Phase 11 wants:

1. Owner sends to TL → `ASSIGNED_TO_TEAM_LEADER` (no steps yet)  
2. TL assigns reviewer → review → reviewer submits → `PENDING_TEAM_LEADER_APPROVAL` + step  
3. **Same** Team Leader approves/returns → `FINAL_APPROVED`

So approval is **too early** relative to the new model (seeded at send-for-approval), and final state name differs (`Approved` vs `FINAL_APPROVED`).

### G4 — Admin / `tprm_access` bypass breadth

Global assignment admin and `tprm_access` can assign reviewers and approve without being the assessment’s active Team Leader. Phase 11 rules emphasize **current TEAM_LEADER**; bypass policy must be decided explicitly (keep admin bypass vs strict TL-only even for admins).

### G5 — Permission vocabulary incomplete

No `send_to_team_leader` / `review_approval` keys. TL “approve after review” is entangled with generic approval-matrix permissions and `submit_review`.

### G6 — Return semantics

`vrm_return_review` sets assignment `RETURNED` and assessment status often back to `Assigned`, not a dedicated `IN_REVIEW` re-open under the same reviewer cycle as Phase 11.5 describes.

### G7 — Dual submit paths

- Assignment path: `send_for_approval.php` → `vrm_submit_for_approval`  
- Classic path: `assessments_api.php` submit / `vrm_mark_assessment_submitted`  

Both can enter pending approval; Phase 11 should collapse ownership of “enter TL approval” to the new flow.

### G8 — Status naming / backward compatibility

Existing rows use `Assigned`, `Under_Review`, `Pending_Approval`, `Approved`. Phase 11.1 must **add** new ENUM values without breaking Draft/Submitted/Approved/Signed (explicit requirement).

---

## 9. What to reuse (do not rewrite)

| Asset | Reuse |
|---|---|
| `vrm_assessment_assignments` | TL/Reviewer active rows |
| `vrm_assessment_assignment_history` | Reassignment audit |
| `vrm_approval_steps` | TL approval step after review submit |
| `vrm_assessment_versions` + hash | Snapshots / immutability |
| `audit_logs` / `vrm_audit.php` | Immutable trail |
| `vrm_rbac.php` helpers | No `check_admin` / session ACL |
| Lifecycle engine | Extend statuses + transitions |
| APIs under `api/vrm` + `vrm/api` | Harden / add endpoints; don’t create a new module |

---

## 10. Mapping: current → Phase 11

| Phase 11 step | Current analogue | Work type |
|---|---|---|
| 11.1 New statuses | ENUM + lifecycle constants | Migration + lifecycle |
| 11.2 Only TL assigns reviewer | Mostly enforced; tighten + deny audit | RBAC / workflow |
| 11.3 `send_to_team_leader` | Missing (replace conceptual use of early approval send) | New service + API |
| 11.4 Reviewer submit → pending TL approval + step + version | Partial (`complete_review` + later `send_for_approval`) | Move step seed + status |
| 11.5 TL Approve / Return | `approval_api` + `return_review` | Wire to FINAL_APPROVED / IN_REVIEW |
| 11.6 Actor-based UI | Single panel flags | UI refactor |
| 11.7 API hardening | Mostly present; add new endpoints + deny audit | Security |
| 11.8 Security matrix | Phase 9/10 scripts | New Phase 11 matrix |

---

## 11. Discovery conclusion

Current VRM workflow is a **TL/Reviewer assignment pipeline that ends in a generic approval-step engine**, with Owner mainly responsible for assigning the Team Leader. It is **not** yet the Phase 11 machine:

`Owner → Assign TL → Send To TL → TL Assigns Reviewer → Reviewer Submits → TL Final Approve`.

Main design deltas for implementation:

1. Explicit statuses for TL ownership and TL final approval.  
2. New Owner action `send_to_team_leader` (no approval steps yet).  
3. Move approval-step creation to **reviewer submit**.  
4. Replace generic “Send Approval” with TL Approve/Return on pending TL approval.  
5. Actor-staged UI + permission keys; keep RBAC helpers and audit/versioning.

---

## STOP

**Discovery complete.** No Phase 11.1+ implementation in this step.

Await confirmation to proceed with **Phase 11.1 — Database lifecycle update**.
