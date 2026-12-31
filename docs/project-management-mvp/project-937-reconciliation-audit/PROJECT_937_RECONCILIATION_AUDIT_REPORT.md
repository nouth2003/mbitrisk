# Project 937 — Data Reconciliation Audit Report

**Audit Date:** 2026-12-17  
**Repository:** `/Users/code_prj/mbrisk/code-mbrisk`  
**Environment:** Docker `mbrisk-db` (MariaDB 10.11.16), database `mbriskdata` (read-only session)  
**Final Verdict:** **`AUDIT COMPLETE — NO VALID RISK FOUND`**

---

## 1. Executive Summary

Project `937` (`project new for bacpn5`) displays `No valid linked risks.` on `/projects/mvp/detail.php?id=937` because **all 9 risks ever created for Project 937 (`2733`–`2739`, `2996`, `2997`) were explicitly deleted by `admin` (`user_id = 9`) on `2026-12-02`**. Two of those risks (`2739` and `2997`) were still linked in `project_risks` (`id = 28` and `id = 44`) at the time of deletion; because `project_risks` lacks a foreign key to `risks(id)` and the deletion predated `includes/risk_delete_integrity.php` (`2026-12-12`), those 2 rows remained orphaned.

No existing risk among the `598` rows in `mbriskdata.risks` has valid evidence of belonging to Project 937. The MVP behaves strictly as designed by filtering dangling rows via `INNER JOIN risks` and refusing to auto-repair them.

---

## 2. Scope & Environment

- Read-only inspection of `mbriskdata` (`SET SESSION TRANSACTION READ ONLY;`).
- Read-only code audit of `projects/mvp/`, `projects/detail.php`, `includes/project_risk.php`, `includes/permissions.php`, `includes/risk_delete_integrity.php`, and `api/v2/includes/project_risks.php`.
- Zero database writes, zero schema changes, zero source code changes, zero test resets.

---

## 3. Actual Data State

See [PROJECT_937_CURRENT_DATA_STATE.md](PROJECT_937_CURRENT_DATA_STATE.md).
- `projects`: 1 row (`value = 937`, `name = 'project new for bacpn5'`, `lifecycle_stage = 'draft'`, `team_id = 2`, `center_id = 1`, `project_owner = 101`).
- `project_risks`: 2 rows (`id = 28 → risk_id 2739`, `id = 44 → risk_id 2997`), **0 valid**, **2 dangling**.
- `risks`: 598 rows (`id` `1000`–`2999`); `id IN (2739, 2997)` = **0 rows**; `project_id = 937` = **0 rows**; `project_id > 0` = **0 rows**.

---

## 4. Forensic Findings

See [PROJECT_937_DANGLING_RISK_FORENSICS.md](PROJECT_937_DANGLING_RISK_FORENSICS.md).
- `2739` (`TTQTCNTT-2739`, `'risk bắc'` → `'risk bắc for project'`, `PRJ-937-c03e86`) created `2026-10-06 13:42:29`, deleted by `admin` on **`2026-12-02 19:49:10`**.
- `2997` (`TTQTCNTT-2997`, `'risk fpr project bacpn5'`, `PRJ-937-f219d3`) created `2026-11-01 10:18:31`, deleted by `admin` on **`2026-12-02 19:36:39`**.
- `2733`–`2738` and `2996` were previously unlinked and also deleted by `admin` on **`2026-12-02 19:36:49`–`19:48:42`**.
- Orphaned history/audit records for `2739`/`2997` remain in `risk_versions` (1), `risk_control_effectiveness` (2), `risk_approvals` (2), `approval_instances` (6), `current_risk_scoring_history` (2), `target_risk_scoring_history` (1), and CE/target audit tables.

---

## 5. Candidate Risks

See [PROJECT_937_RISK_CANDIDATES.md](PROJECT_937_RISK_CANDIDATES.md).
- **Confirmed:** 0 | **Strong Candidate:** 0 | **Weak Candidate:** 0 | **Unrelated:** 598 | **Unknown:** 0.

---

## 6. Code Findings

See [PROJECT_937_CODE_PATH_AUDIT.md](PROJECT_937_CODE_PATH_AUDIT.md).
- `project_risk_list()` (`INNER JOIN risks`) filters `2739`/`2997` as designed.
- All Project–Risk creation/linking APIs (`/api/v2/projects/{id}/risks*` and `projects/detail.php`) validate `project.update`, project scope, and risk existence via `user_can_access_risk_in_scope()`.
- Future risk deletions are protected by `includes/risk_delete_integrity.php` (`project_risks` in delete policy).
- Minor UX gap: `projects/mvp/detail.php` does not currently display separate counts for valid risks vs. hidden dangling links.

---

## 7. Business Impact & Reconciliation Options

See [PROJECT_937_RECONCILIATION_OPTIONS.md](PROJECT_937_RECONCILIATION_OPTIONS.md).
- **Business Impact:** Project 937 cannot be used to demonstrate or manage Risk → Control → Measure on `mbriskdata` until valid risks are created or linked.
- **Recommended Option:** **Option D** (treat "0 valid risks" as the legitimate current business state; create new real risks or link vetted existing risks via the standard authorized workflow) + optional, separately approved administrative cleanup of the 2 dangling rows `project_risks.id IN (28, 44)` after archival.

---

## 8. Required Approvals

1. **Project Owner (`bacpn5`) / Risk Manager:** Confirm whether Project 937 (`project new for bacpn5`) is a real active project requiring new/linked risks (Option D / Option C) or a test project that should remain empty (Option A).
2. **System Admin / Data Owner (separate approval):** Approve archival & removal of dangling `project_risks` rows `id IN (28, 44)` if orphan cleanup is desired.
3. **Product / Engineering Owner (optional):** Approve the read-only UX observability enhancement (showing valid vs. hidden dangling link counts on `projects/mvp/detail.php`).

---

## 9. Limitations & Final Verdict

- `audit_log` records the actor (`admin`) and exact deletion timestamps on `2026-12-02`, but not the business reason for deleting the 9 risks.
- No external SQL backup files were restored or modified.
- **Confirmed:** Zero source code, schema, or database data modifications occurred during this audit.
- **Final Verdict:** **`AUDIT COMPLETE — NO VALID RISK FOUND`**
