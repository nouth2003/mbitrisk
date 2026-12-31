# Project 937 — Code Path & API Audit (Read-Only)

**Scope:** Read-only code inspection of MVP and core Project–Risk query, UI, and API paths. No code was modified.

---

## 1. Exact Code Path Leading to `No valid linked risks.`

1. **`projects/mvp/detail.php`** (lines 20–21, 56–60):
   - Calls `Mvp\requireProject($mvp_uid, $projectId)` → `project_get(937)` + `project_in_user_scope()`. Succeeds for authorized users.
   - Calls `Mvp\ProjectRiskService::list($mvp_uid, 937)`.
   - When `$risks` is empty, renders:
     `No valid linked risks. (Any dangling Project–Risk rows are intentionally hidden and never auto-repaired.)`
2. **`projects/mvp/services/MvpProjectRiskService.php`** (actual path — note prompt referenced `projects/mvp/includes/services/...`):
   - `list()` delegates directly to `\project_risk_list($uid, $projectId, [])` and enriches `risk_code` only for returned valid risk IDs.
   - `get()` delegates directly to `\project_risk_get($uid, $projectId, $riskId)`.
3. **`includes/project_risk.php`**:
   - `project_risk_list()` (lines 328–346) executes:
     ```sql
     FROM project_risks pr
     INNER JOIN risks r ON r.id = pr.risk_id
     WHERE pr.project_id = :pid
     ```
   - `project_risk_get()` (lines 450–459) filters the result of `project_risk_list()`.
   - Because `project_risks` has `risk_id IN (2739, 2997)` and `risks` has neither ID, the `INNER JOIN` returns **0 rows**.
4. **`projects/mvp/risks.php`**:
   - Calls `Mvp\requireRisk($mvp_uid, $projectId, $riskId)` → rejects `2739` and `2997` cleanly and redirects back to `detail.php?id=937`.

---

## 2. Verification of Audit Questions (Workstream D)

| # | Question | Finding |
|---|---|---|
| 1 | Why does Project 937 show no risks? | Both `project_risks` rows (`2739`, `2997`) point to risks deleted on `2026-12-02`; `project_risk_list()` uses `INNER JOIN risks`, returning 0 valid rows. |
| 2 | Is `INNER JOIN` filtering dangling records as designed? | **Yes.** It prevents phantom/broken risks from being displayed or receiving MVP controls. |
| 3 | Does the UI display the empty state accurately? | **Partially.** It accurately shows `No valid linked risks`, but uses the same message for both "0 rows in `project_risks`" and "dangling rows present". |
| 4 | Does the UI distinguish no linked risks vs. dangling vs. valid? | **No (UX gap noted in Workstream F).** `detail.php` does not currently query a read-only count of dangling rows to distinguish "no risks ever linked" from "dangling links hidden". |
| 5 | Is there any risk of side effects / auto-repair while viewing pages? | **No.** All GET paths in `projects/mvp/detail.php`, `risks.php`, and `project_risk_list()` are strictly read-only. |
| 6 | Does any API allow creating a Project–Risk link without auth/risk validation? | **No.** Checked `api/v2/includes/project_risks.php` (`POST /projects/{id}/risks`, `POST /projects/{id}/risks/link`, `DELETE /projects/{id}/risks/{risk_id}`) and `projects/detail.php` (`pr_create`, `pr_link`, `pr_unlink`): all enforce `project.update`, project scope (`rbac_authorize` / `project_in_user_scope`), and `project_risk_link()` calls `user_can_access_risk_in_scope()` (`includes/permissions.php:1854`), which runs `SELECT ... FROM risks WHERE id = :risk_id LIMIT 1` and returns `false` if the risk does not exist. |

---

## 3. Additional Legacy / Deletion Findings (Informational — No Code Changed)

- **Historical deletion gap (already fixed for future deletions):** On `2026-12-02` when `2739`/`2997` were deleted, `project_risks` was not cleaned up. As of `2026-12-12`, `includes/risk_delete_integrity.php` (line 50) includes `'project_risks'` in its `'delete'` dependency policy, preventing new dangling rows on future integrity-checked deletions.
- **Dual relationship check in reporting:** `includes/security_reporting.php` (line 160) queries `r.project_id = :pid OR r.id IN (SELECT pr.risk_id FROM project_risks pr WHERE pr.project_id = :pid)`. For Project 937, both clauses also return 0 valid risks.
- **Legacy helper:** `get_project_risks($project_id)` in `includes/functions.php:13787` queries `risks WHERE project_id = :pid` (also returns 0 for Project 937).
