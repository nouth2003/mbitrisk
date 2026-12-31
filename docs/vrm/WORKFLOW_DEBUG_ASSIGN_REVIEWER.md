# VRM Workflow Debug — Missing “Assign Reviewer”

**Date:** 2026-07-18  
**App version:** `20260788-001`  
**Harness:** `scripts/vrm_workflow_validation.php` — **36/36 PASS**  
**Verdict:** Workflow **MATCHES** expected flow. Missing button is **status-gated by design**, not an `IN_REVIEW` vs `REVIEW_IN_PROGRESS` mismatch.

---

## 1. Expected workflow

```text
Draft
  → ASSIGNED_TO_TEAM_LEADER     (Owner assigns Team Leader)
  → IN_REVIEW                   (Owner sends to Team Leader)
  → REVIEW_IN_PROGRESS          (TL assigns Reviewer)
  → PENDING_TEAM_LEADER_APPROVAL (Reviewer submits)
  → FINAL_APPROVED              (TL final approve)
  → REOPEN → REVIEW_IN_PROGRESS (TL reopen; keep/reactivate TL + Reviewer)
```

| Status | Assign Reviewer (expected) |
|--------|----------------------------|
| `ASSIGNED_TO_TEAM_LEADER` | ❌ |
| `IN_REVIEW` | ✅ (active TL) |
| `REVIEW_IN_PROGRESS` | ✅ (active TL; reassign allowed) |
| `PENDING_TEAM_LEADER_APPROVAL` / `FINAL_APPROVED` | ❌ |

---

## 2. Actual workflow

| Trigger | Function | Status |
|---------|----------|--------|
| Assign TL | `vrm_assign_team_leader` → lifecycle `team_leader_assigned` | → `ASSIGNED_TO_TEAM_LEADER` |
| Send to TL | `vrm_send_to_team_leader()` | → `IN_REVIEW` |
| Assign reviewer | `vrm_assign_reviewer` → lifecycle `reviewer_assigned` | → `REVIEW_IN_PROGRESS` |
| Submit review | `vrm_complete_review` | → `PENDING_TEAM_LEADER_APPROVAL` |
| TL approve | `vrm_team_leader_final_approve()` | → `FINAL_APPROVED` |
| Reopen | `vrm_reopen_assessment()` | → `REVIEW_IN_PROGRESS` |

**REAL FLOW vs EXPECTED FLOW:** **MATCH** (harness 36/36).

- `REVIEW_IN_PROGRESS` is reached on assign reviewer.
- `IN_REVIEW` means “sent to TL, awaiting / managing reviewer,” not “reviewer already working.”
- Transition `IN_REVIEW` → `REVIEW_IN_PROGRESS` exists in `vrm_lifecycle_on_assignment_change` (`reviewer_assigned`).

---

## 3. Missing UI actions

### Assign Reviewer surface

| Layer | Location |
|-------|----------|
| UI button | `vrm/risk_assessment.php` ~376–379 (`#vrm-btn-assign-reviewer`) |
| UI capability flag | `vrm/risk_assessment.php` **150–152** |
| JS POST | `js/simplerisk/vrm_assignment_workflow_ui.js` → `assign_reviewer.php` |
| API | `api/vrm/assign_reviewer.php` |
| Service | `vrm_assign_reviewer()` in `vrm/includes/vrm_assignment_workflow.php` |
| RBAC | `rbac_can_assign_vrm_reviewer()` in `vrm/includes/vrm_rbac.php` **1081–1104** |

### Runtime fixtures (2026-07-18)

| Assessment | Status | Active TL | Active Reviewer | TL UI Assign Reviewer |
|------------|--------|-----------|-----------------|------------------------|
| **#53** | `ASSIGNED_TO_TEAM_LEADER` | 109 `ASSIGNED` | none | **HIDE** |
| **#50** | `IN_REVIEW` | 109 `ASSIGNED` | 101 `IN_PROGRESS` | **SHOW** (reassign) |

Simulated capability matrix:

```text
#53 TL 109: rbac=Y statusOk=N → HIDE   ← smoking gun for “button missing”
#53 Owner 9: rbac=N statusOk=N → HIDE
#50 TL 109: rbac=Y statusOk=Y → SHOW
#50 Owner 9: rbac=N statusOk=Y → HIDE
```

---

## 4. Root cause

### Primary (most common)

**Status mismatch with user expectation, not with product rules.**

User (or TL) opens an assessment that is still `ASSIGNED_TO_TEAM_LEADER` (Owner assigned TL but has **not** clicked **Send To Team Leader**).

- RBAC for TL **passes** (`active TEAM_LEADER` assignment exists).
- UI status gate **fails** → button hidden.
- Owner-only action **Send To Team Leader** is what advances to `IN_REVIEW`.

This matches the Step 4 table (`ASSIGNED_TO_TEAM_LEADER` → ❌). It feels like a bug if “Assign TL” is treated as “ready for reviewer.”

### Exact condition hiding the button

```php
// vrm/risk_assessment.php:150-152
$vrm_can_assign_reviewer = rbac_can_assign_vrm_reviewer($vrm_current_user_id, $assessment)
    && !$vrm_assign_blocked
    && in_array($vrm_assessment_status, ['IN_REVIEW', 'REVIEW_IN_PROGRESS'], true);
```

For assessment **#53** as TL **109**:

| Check | Result | Why |
|-------|--------|-----|
| `rbac_can_assign_vrm_reviewer` | ✅ true | Active `TEAM_LEADER` row |
| `!$vrm_assign_blocked` | ✅ true | Not pending/approved/rejected |
| `status ∈ {IN_REVIEW, REVIEW_IN_PROGRESS}` | ❌ **false** | Status = `ASSIGNED_TO_TEAM_LEADER` |

**Failing clause:** status not in `['IN_REVIEW', 'REVIEW_IN_PROGRESS']`  
**File + lines:** `vrm/risk_assessment.php` **150–152** (render gate); button at **376–379**.

### Not the root cause

| Hypothesis | Result |
|------------|--------|
| UI only allows `IN_REVIEW`, ignores `REVIEW_IN_PROGRESS` | **False** — both allowed |
| RBAC silently blocks TL | **False** — TL rbac=Y on #53/#50 |
| No active TEAM_LEADER assignment | **False** on #53 (`109:ASSIGNED`) |
| Permission key `vrm.assessment.assign_reviewer` misread in UI | **N/A** — assign-reviewer UI uses active TL assignment, not that permission key |

### Secondary (if status already `IN_REVIEW` and button still missing)

1. Logged-in user is **Owner / Reviewer / non-TL** → `rbac_can_assign_vrm_reviewer` false (`not_active_team_leader`).
2. Status is `PENDING_TEAM_LEADER_APPROVAL` / approved → `$vrm_assign_blocked`.
3. Wrong assessment / stale page cache (hard refresh after Send).

---

## 5. Exact file + line causing issue

| Concern | File | Lines |
|---------|------|-------|
| **UI hide (primary)** | `vrm/risk_assessment.php` | **150–152**, render **376–379** |
| API status gate (aligned with UI) | `api/vrm/assign_reviewer.php` | **29–37** |
| RBAC (active TL only) | `vrm/includes/vrm_rbac.php` | **1081–1104** |
| Lifecycle → `REVIEW_IN_PROGRESS` | `vrm/includes/vrm_assessment_lifecycle.php` | **344–360** (`reviewer_assigned`) |
| Send → `IN_REVIEW` | `vrm/includes/vrm_assignment_workflow.php` | **790–797** |
| Reopen → `REVIEW_IN_PROGRESS` | `vrm/includes/vrm_assessment_versioning.php` | **779** |

### Frontend vs backend

| Case | Behavior |
|------|----------|
| #53 TL, status `ASSIGNED_TO_TEAM_LEADER` | UI **hides**; API status check → **400** (“only … IN_REVIEW”); `vrm_can_assign_reviewer()` alone returns success (status not checked there) |
| #50 TL, status `IN_REVIEW` | UI **shows**; API RBAC + status OK for reassign |
| Owner on #50 | UI **hides**; API → **403** `not_active_team_leader` |

So: **UI and API status gates agree.** The service helper `vrm_can_assign_reviewer()` is looser (no status) — defense-in-depth gap only if callers skip the API.

---

## 6. RBAC validation

| Rule | Actual |
|------|--------|
| Team Leader can assign reviewer | ✅ via **active** `TEAM_LEADER` assignment (`ASSIGNED` / `ACCEPTED` / `IN_PROGRESS`) |
| Owner / admin bypass | ❌ intentionally blocked |
| Permission `vrm.assessment.assign_reviewer` | Defined in upgrade / `VRM_PERM_ASSIGN_REVIEWER`; **not** required by `rbac_can_assign_vrm_reviewer` (assignment role is the gate) |
| API validates TL + assignee eligibility | ✅ `vrm_can_assign_reviewer()` + status gate |

Assignment table column is `assigned_role` (not `assignment_type`). Active uniqueness uses `active_role_key`.

---

## 7. Reopen flow

| Check | Result |
|-------|--------|
| After reopen status | `REVIEW_IN_PROGRESS` |
| Assign Reviewer UI | Allowed for active TL (`REVIEW_IN_PROGRESS` in status list) |
| Assignments | TL + Reviewer reactivated (harness PASS) |

No reopen lock that permanently hides Assign Reviewer for TL.

---

## 8. Fix recommendations (code-level) — **DO NOT APPLY until confirmed**

### A. Recommended UX (no workflow change)

Keep status rules; reduce confusion at `ASSIGNED_TO_TEAM_LEADER`:

1. For active TL when status is `ASSIGNED_TO_TEAM_LEADER`, show muted helper:  
   *“Waiting for Owner to send this assessment to you before you can assign a reviewer.”*
2. Ensure Owner sees **Send To Team Leader** clearly after Assign TL (`$vrm_can_send_to_team_leader` already covers this status).

### B. Optional product change (changes flow)

Only if product wants TL to assign before Send:

```php
// risk_assessment.php + assign_reviewer.php
in_array($status, ['ASSIGNED_TO_TEAM_LEADER', 'IN_REVIEW', 'REVIEW_IN_PROGRESS'], true)
```

**Not recommended** without updating the canonical workflow doc — it collapses the meaning of `IN_REVIEW`.

### C. Defense in depth

Align `vrm_can_assign_reviewer()` with API/UI status list so scripts cannot skip `IN_REVIEW`.

### D. Copy cleanup

- `assign_reviewer.php` error text still says “IN_REVIEW” only; should mention `REVIEW_IN_PROGRESS`.
- Stale comment on `vrm_send_to_team_leader()` still says Draft→`ASSIGNED_TO_TEAM_LEADER`; code correctly goes → `IN_REVIEW`.

---

## 9. How to unblock right now (ops)

On assessment stuck at `ASSIGNED_TO_TEAM_LEADER` (e.g. **#53**):

1. Log in as **Owner** (requested_by).
2. Click **Send To Team Leader** → status becomes `IN_REVIEW`.
3. Log in as **Team Leader** (assigned user).
4. **Assign Reviewer** appears → assign → status `REVIEW_IN_PROGRESS`.

---

## 10. Stop condition checklist

| Criterion | Result |
|-----------|--------|
| Workflow matches required flow | ✅ PASS (36/36) |
| Assign Reviewer visible for TL in `IN_REVIEW` / `REVIEW_IN_PROGRESS` | ✅ (verified #50) |
| Hidden at `ASSIGNED_TO_TEAM_LEADER` | ✅ intentional |
| API allows correct execution | ✅ with status + TL gates |
| Unauthorized roles blocked | ✅ Owner/Reviewer 403 |
| Mark overall “button bug” as code defect | ❌ **FAIL as defect** — root cause is **pre-Send status** / actor role, not wrong status enum in UI |

**Next step:** Confirm whether the missing button was observed on an assessment still at `ASSIGNED_TO_TEAM_LEADER`. If yes, no code fix required for visibility rules; optional UX helper (A) only after user confirm. If observed on `IN_REVIEW` as TL 109 and still hidden, re-check session user id and report back.
