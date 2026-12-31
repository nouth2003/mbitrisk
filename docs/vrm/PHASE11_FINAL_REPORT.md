# VRM Phase 11 — Final Report

| Field | Value |
|---|---|
| Module | Vendor Risk Management (`/vrm`) |
| Scope | Phase 11 Owner → TL → Reviewer → TL Final Approval (11.1–11.8) |
| Baseline | Phase 9 assignment workflow + Phase 10 governance |
| Report version | `APP_VERSION` **20260780-001** (code at report time) |
| Verdict | **SAFE** |

---

## Executive summary

Phase 11 replaces the generic “send for approval” path with an actor-staged lifecycle:

```
Owner → Assign TL → Send To TL (ASSIGNED_TO_TEAM_LEADER)
  → TL Assigns Reviewer → Reviewer (IN_REVIEW) → Submit Review
  → PENDING_TEAM_LEADER_APPROVAL (+ TEAM_LEAD step)
  → TL Approve → FINAL_APPROVED  |  Return → IN_REVIEW
```

Legacy `Under_Review` → `Review_Completed` → `send_for_approval` → `Approved` remains for in-flight assessments. Phase 11 statuses reject that legacy submit path.

Security gates re-checked by Phase 11.7 API hardening and the Phase 11.8 end-to-end matrix:

| Blocker if true | Status |
|---|---|
| Non-TL assigns reviewer | **Clear** — active TEAM_LEADER only; `VRM_ASSIGN_REVIEWER_DENIED` |
| Approval before review submit | **Clear** — status gate + no steps until submit |
| Cross-assessment IDOR on review APIs | **Clear** — assignment + RBAC → 403 + `VRM_SECURITY_DENIED` |
| Admin/TPRM bypass of TL final approve | **Clear** — `rbac_can_vrm_review_approval` requires active TL |
| Generic Send Approval on Phase 11 UI | **Clear** — actor stages; legacy button only on `Review_Completed` |

**Final verdict: SAFE** for production deploy of Phase 11, subject to the rollback and ops checklist below.

---

## 1. Database migrations

| Migration | Upgrade target | Purpose |
|---|---|---|
| `047_vrm_owner_tl_reviewer_lifecycle.sql` | **`20260773-001`** (11.1) | Lifecycle ENUM: `ASSIGNED_TO_TEAM_LEADER`, `IN_REVIEW`, `PENDING_TEAM_LEADER_APPROVAL`, `FINAL_APPROVED` |

No-schema Phase 11 releases:

| Version | Phase | Change |
|---|---|---|
| `20260774-001` | 11.2 | Assign-reviewer ownership (active TL only) |
| `20260775-001` | 11.3 | `vrm_send_to_team_leader` + API |
| `20260776-001` | 11.4 | Reviewer submit → pending TL + seed step |
| `20260777-001` | 11.5 | TL final approve / return |
| `20260778-001` | 11.6 | Actor-staged UI |
| `20260779-001` | 11.7 | API security hardening + `VRM_SECURITY_DENIED` |
| `20260780-001` | 11.8 | Security matrix + this report |

**Deploy order:** run normal app upgrade through **`20260780-001`**.

---

## 2. Lifecycle statuses

Canonical constants: `vrm/includes/vrm_assessment_lifecycle.php`.

| Status | Meaning |
|---|---|
| `ASSIGNED_TO_TEAM_LEADER` | Owner sent to TL; TL may assign reviewer |
| `IN_REVIEW` | Active reviewer working (or returned from TL) |
| `PENDING_TEAM_LEADER_APPROVAL` | Review submitted; TL must approve or return |
| `FINAL_APPROVED` | TL final approval complete |

Legacy statuses (`Draft`, `Assigned`, `Under_Review`, `Review_Completed`, `Pending_Approval`, `Approved`, …) remain in the ENUM.

---

## 3. RBAC permissions (Phase 11 additions)

| Permission / helper | Rule |
|---|---|
| `vrm.assessment.send_to_team_leader` / `rbac_can_send_to_vrm_team_leader` | Owner (or privileged assigner) with active TL assignment |
| `rbac_can_assign_vrm_reviewer` | **Active TEAM_LEADER only** (no admin/tprm bypass) |
| `vrm.assessment.review_approval` / `rbac_can_vrm_review_approval` | **Active TEAM_LEADER only** |
| Review start/submit | Active REVIEWER assignment required at API + service layer |

---

## 4. API changes

All under `api/vrm/*` via `api_secure_init()` + assessment load + `rbac_can_*`. Deny paths emit `VRM_SECURITY_DENIED` (request-deduped).

| Endpoint | Action |
|---|---|
| `send_to_team_leader.php` | **11.3** Owner → `ASSIGNED_TO_TEAM_LEADER` |
| `assign_reviewer.php` | **11.2** Active TL only |
| `start_review.php` / `submit_review.php` | Active REVIEWER; submit → pending TL (**11.4**) |
| `approve_review.php` | **11.5** TL final approve → `FINAL_APPROVED` |
| `return_review.php` | **11.5** From pending → `IN_REVIEW` (TL return) |
| `send_for_approval.php` | Legacy only (`Review_Completed`); blocked on Phase 11 statuses |

---

## 5. UI changes

| Surface | Change |
|---|---|
| `vrm/risk_assessment.php` | Actor-staged workflow panel (Owner / TL / Reviewer / Final) |
| `js/simplerisk/vrm_assignment_workflow_ui.js` | Buttons for send-to-TL, assign reviewer, start/submit, approve/return |
| Lang `en` / `vi` | Phase 11 workflow strings |

Send Approval remains only when status is legacy `Review_Completed`.

---

## 6. Audit events

| Action | When |
|---|---|
| `VRM_SENT_TO_TEAM_LEADER` | Owner send to TL |
| `VRM_REVIEW_SUBMITTED` | Reviewer submit (Phase 11 path) |
| `VRM_FINAL_APPROVED` | TL final approve |
| `VRM_REVIEW_RETURNED` | TL return (and legacy return) |
| `VRM_ASSIGN_REVIEWER_DENIED` | Non-TL assign attempt |
| `VRM_SECURITY_DENIED` | API/service forbid (IDOR / wrong actor) |

---

## 7. Security tests

| Suite | Script | Expected |
|---|---|---|
| Phase 11.1 lifecycle | `scripts/vrm_phase11_1_lifecycle_test.php` | PASS |
| Phase 11.2 assign ownership | `scripts/vrm_phase11_2_assign_reviewer_ownership.php` | **12/12** |
| Phase 11.3 send to TL | `scripts/vrm_phase11_3_send_to_team_leader.php` | **14/14** |
| Phase 11.4 reviewer submit | `scripts/vrm_phase11_4_reviewer_submit.php` | **28/28** |
| Phase 11.5 TL approve/return | `scripts/vrm_phase11_5_tl_final_approve.php` | **25/25** |
| Phase 11.6 actor UI | `scripts/vrm_phase11_6_actor_ui.php` | **19/19** |
| Phase 11.7 API security | `scripts/vrm_phase11_7_api_security.php` | **17/17** |
| **Phase 11.8 E2E matrix** | `scripts/vrm_phase11_security_matrix.php` | **45/45 PASS** |
| Phase 9 regression | `scripts/vrm_phase9_security_matrix.php` | **14/14 PASS** |

### Phase 11.8 matrix coverage

1. Owner cannot assign reviewer  
2. Owner send → `ASSIGNED_TO_TEAM_LEADER` + audit; no approval steps yet  
3. Outsider denied send / approve  
4. TL assigns in-team reviewer; cross-team assignee denied  
5. TL cannot final-approve before submit; legacy send_for_approval blocked  
6. Reviewer start/submit; IDOR start on other assessment denied  
7. Edit allowed in `IN_REVIEW` for assigned reviewer; blocked when pending / final  
8. Return → `IN_REVIEW` + reopen reviewer; re-submit → TL approve → `FINAL_APPROVED`  
9. `VRM_SECURITY_DENIED` logged on forbidden approve  

Run (Docker):

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_security_matrix.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase9_security_matrix.php
```

---

## 8. Regression gate (recommended)

```bash
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_security_matrix.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_7_api_security.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase11_5_tl_final_approve.php
docker exec mbrisk-web php /var/www/simplerisk/scripts/vrm_phase9_security_matrix.php
```

Manual smoke:

1. Owner assigns TL → Send To TL  
2. TL assigns reviewer → reviewer Start → edit → Submit  
3. TL Return → reviewer re-submit → TL Approve → `FINAL_APPROVED`  
4. Non-scoped user: assign/approve/start APIs → 403  

---

## 9. Rollback plan

### A. Code rollback (preferred)

Redeploy previous known-good release (e.g. pre-Phase 11 / `20260772-001`). Leave ENUM values in place (additive; unused statuses are safe).

### B. Feature disable (no schema drop)

| Feature | Disable approach |
|---|---|
| Phase 11 UI stages | Hide new buttons; keep legacy panel for `Review_Completed` |
| Send to TL / approve APIs | Stop linking; endpoints remain RBAC-gated |

### C. Schema rollback (last resort)

Do **not** casually shrink the lifecycle ENUM if production rows use Phase 11 statuses. Prefer forward fix or map `FINAL_APPROVED` / pending rows to legacy `Approved` / `Pending_Approval` before any ENUM change.

---

## Phase 11 delivery map

| Phase | Title | Version | Outcome |
|---|---|---|---|
| 11.0 | Current flow audit | — | `PHASE11_CURRENT_FLOW_AUDIT.md` |
| 11.1 | Lifecycle ENUM + constants | `20260773-001` | PASS |
| 11.2 | Active TL assigns reviewer | `20260774-001` | PASS |
| 11.3 | Send to Team Leader | `20260775-001` | PASS |
| 11.4 | Reviewer submit → pending TL | `20260776-001` | PASS |
| 11.5 | TL approve / return | `20260777-001` | PASS |
| 11.6 | Actor-staged UI | `20260778-001` | PASS |
| 11.7 | API security hardening | `20260779-001` | PASS |
| 11.8 | Security matrix + final report | `20260780-001` | this document |

---

## Ops checklist before go-live

- [ ] DB upgraded through **`20260780-001`**
- [ ] Phase 11.8 matrix + Phase 9 matrix green on target environment  
- [ ] Confirm active TL users understand final-approve (no admin bypass)  
- [ ] Confirm in-flight legacy assessments still use Send Approval on `Review_Completed`  
- [ ] Backup taken immediately before upgrade  
- [ ] Rollback owner identified  

---

## Final verdict

### SAFE

Phase 11 actor-staged workflow is production-ready: RBAC-gated Owner → TL → Reviewer → TL final approval, dual-path legacy compatibility, deny auditing via `VRM_SECURITY_DENIED`, and end-to-end matrix coverage.
