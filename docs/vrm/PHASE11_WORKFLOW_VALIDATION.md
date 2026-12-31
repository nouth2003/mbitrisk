# Phase 11 Workflow Validation Report

**Date:** 2026-07-17  
**App version:** `20260788-001`  
**Harness:** `scripts/vrm_workflow_validation.php` — **36/36 PASS**  
**Final verdict:** **SAFE**

---

## 1. Workflow compliance table

| Step | Expected | Actual (before fix) | Actual (after fix) | Status |
|------|----------|---------------------|--------------------|--------|
| 1. Assign TL | `Draft` → `ASSIGNED_TO_TEAM_LEADER` | → `Assigned` | → `ASSIGNED_TO_TEAM_LEADER` | **PASS** |
| 2. Send to TL | → `IN_REVIEW` | → `ASSIGNED_TO_TEAM_LEADER` | → `IN_REVIEW` | **PASS** |
| 3. Assign reviewer | → `REVIEW_IN_PROGRESS` | status unchanged / `IN_REVIEW` on start | → `REVIEW_IN_PROGRESS` | **PASS** |
| 4. Submit review | → `PENDING_TEAM_LEADER_APPROVAL` | OK (from `IN_REVIEW`) | OK (from `REVIEW_IN_PROGRESS`) | **PASS** |
| 5. TL approve | → `FINAL_APPROVED` | OK | OK | **PASS** |
| 6. TL reopen | → `REVIEW_IN_PROGRESS`, keep assignments | → `ASSIGNED_TO_TEAM_LEADER`, closed reviewer | → `REVIEW_IN_PROGRESS`, TL+Reviewer reactivated | **PASS** |

DB value for draft remains `Draft` (MySQL ENUM), equivalent to spec “DRAFT”.

---

## 2. Security issues found (and fixed)

| Issue | Location | Fix |
|-------|----------|-----|
| Owner/admin/TPRM could reopen | `api/vrm/reopen_assessment.php`, `vrm_reopen_assessment()` | `rbac_can_reopen_vrm_assessment()` — **TL of record only** |
| Owner approve returned 400 (status) instead of 403 | `vrm_team_leader_final_approve()` | RBAC check **before** status check |
| Assign reviewer allowed on wrong statuses | `api/vrm/assign_reviewer.php` | Require `IN_REVIEW` / `REVIEW_IN_PROGRESS` |
| Submit lacked status gate at API | `api/vrm/submit_review.php` | Require review-phase statuses |
| Missing `REVIEW_IN_PROGRESS` ENUM | DB + lifecycle | Migration `041_vrm_review_in_progress_status.sql` |

---

## 3. Broken transitions (pre-fix → fixed)

| Transition | Pre-fix file/function | Fix |
|------------|--------------------------|-----|
| Assign TL → `Assigned` | `vrm_lifecycle_on_assignment_change` `team_leader_assigned` | → `ASSIGNED_TO_TEAM_LEADER` |
| Send → `ASSIGNED_TO_TEAM_LEADER` | `vrm_send_to_team_leader()` | → `IN_REVIEW` |
| Assign reviewer no status advance | lifecycle `reviewer_assigned` | → `REVIEW_IN_PROGRESS` |
| Reopen → `ASSIGNED_TO_TEAM_LEADER` + reset reviewer | `vrm_reopen_assessment()` | → `REVIEW_IN_PROGRESS` + reactivate both assignments |

---

## 4. Missing RBAC checks (pre-fix → fixed)

| Actor | Action | Rule | Enforcement |
|-------|--------|------|-------------|
| Owner | assign TL / send | ✅ | `rbac_can_assign_vrm_team_leader` / `rbac_can_send_to_vrm_team_leader` |
| Owner | assign reviewer | ❌ | `rbac_can_assign_vrm_reviewer` (active TL only) |
| Owner | approve | ❌ | `rbac_can_vrm_review_approval` first |
| Owner | reopen | ❌ | `rbac_can_reopen_vrm_assessment` |
| TL | assign reviewer / approve / reopen | ✅ | active TL / TL of record |
| Reviewer | submit | ✅ | active REVIEWER |
| Reviewer | approve / assign | ❌ | 403 |

UI (`risk_assessment.php`) aligned: Assign Reviewer only on `IN_REVIEW`/`REVIEW_IN_PROGRESS`; Re-open only when `rbac_can_reopen_vrm_assessment`.

---

## 5. Fix recommendations (code-level) — applied

1. **ENUM:** `database/migrations/041_vrm_review_in_progress_status.sql` + `vrm_assessment_lifecycle_status_enum_ddl()`
2. **Lifecycle:** `vrm/includes/vrm_assessment_lifecycle.php` — distinct meanings:
   - `ASSIGNED_TO_TEAM_LEADER` = TL assigned, awaiting send
   - `IN_REVIEW` = sent to TL, awaiting reviewer assign
   - `REVIEW_IN_PROGRESS` = reviewer working
3. **Send:** `vrm_send_to_team_leader()` → `IN_REVIEW`
4. **Reopen:** `vrm_reopen_assessment()` → `REVIEW_IN_PROGRESS`; keep TL+Reviewer
5. **RBAC:** `rbac_can_reopen_vrm_assessment()` in `vrm_rbac.php`
6. **Audit aliases:** `VRM_TEAM_LEADER_APPROVED`, `VRM_ASSESSMENT_FINALIZED`, `VRM_ASSESSMENT_REOPENED`
7. **Harness:** `scripts/vrm_workflow_validation.php`

---

## 6. Audit validation

| Event | Present | Emitter |
|-------|---------|---------|
| `VRM_TEAM_LEADER_ASSIGNED` | ✅ | `vrm_assign_team_leader` |
| `VRM_SENT_TO_TEAM_LEADER` | ✅ | `vrm_send_to_team_leader` |
| `VRM_REVIEWER_ASSIGNED` | ✅ | `vrm_assign_reviewer` |
| `VRM_REVIEW_SUBMITTED` | ✅ | `vrm_complete_review` |
| `VRM_TEAM_LEADER_APPROVED` | ✅ | `vrm_team_leader_final_approve` (alias) |
| `VRM_ASSESSMENT_FINALIZED` | ✅ | `vrm_team_leader_final_approve` (alias) |
| `VRM_FINAL_APPROVED` | ✅ | `vrm_team_leader_final_approve` (canonical) |
| `VRM_ASSESSMENT_REOPENED` | ✅ | `vrm_reopen_assessment` |

---

## 7. Regression harness results

```text
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_workflow_validation.php
Result: 36 passed, 0 failed
```

| # | Case | Result |
|---|------|--------|
| 1 | Owner assign TL | PASS |
| 2 | Owner assign reviewer → 403 | PASS |
| 3 | Owner approve → 403 | PASS |
| 4 | TL assign reviewer | PASS |
| 5 | Reviewer submit | PASS |
| 6 | Reviewer approve → 403 | PASS |
| 7 | TL approve | PASS |
| 8 | TL reopen | PASS |
| 9 | Reviewer edit after reopen | PASS |
| 10 | Edit after FINAL without reopen → BLOCK | PASS |

---

## 8. Final verdict

**SAFE**

All required transitions match the Owner → TL → Reviewer → TL Approval → Reopen cycle; RBAC denies unauthorized actors at service + API; reopen is TL-only into `REVIEW_IN_PROGRESS` with assignments retained; UI gates match RBAC; audit events are complete; harness is green.
