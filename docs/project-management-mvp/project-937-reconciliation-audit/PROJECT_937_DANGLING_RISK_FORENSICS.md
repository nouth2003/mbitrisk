# Project 937 — Dangling Risk Forensics (Risk IDs `2739` & `2997`)

**Mode:** Read-Only Forensic Audit against `mbriskdata`.

---

## 1. Executive Conclusion

**Both Risk ID `2739` and Risk ID `2997` DEFINITELY EXISTED as Project-specific Risks of Project 937, and BOTH WERE EXPLICITLY DELETED by `admin` (`user_id = 9`) on `2026-12-02`.**

All 7 other historical risks ever created/linked to Project 937 (`2733`, `2734`, `2735`, `2736`, `2737`, `2738`, `2996`) were previously unlinked and were also deleted by `admin` (`user_id = 9`) on `2026-12-02`.

---

## 2. Reconstructed Chronological Timeline (Evidence from `audit_log`)

Note: Project-level events in `audit_log` use `log_type = 'project'` and `risk_id = project_audit_log_object_id(937) = 937 + 2000 = 2937`. Prior non-project events on IDs `2739`/`2997` in Feb/Aug 2026 (including `log_type = 'control'` and earlier test risks deleted on `2026-08-27`) are distinct historical objects and are NOT conflated with Project 937.

| Timestamp | `audit_log.risk_id` | Actor | `log_type` | Event Summary |
|---|---|---|---|---|
| `2026-10-06 10:04:34` | `2937` | `9` (`admin`) | `project` | Project `"project new for bacpn5"` created. |
| `2026-10-06 13:42:00`–`13:42:04` | `2733`–`2738`, `2937` | `9` (`admin`) | `risk` / `project` | Risks `2733`–`2738` (`TTQTCNTT-2733`..`2738`, `reference_id = PRJ-937-*`, subject `'new risk'`) created & linked to Project 937. |
| `2026-10-06 13:42:29` | `2739`, `2937` | `9` (`admin`) | `risk` / `project` | **Risk `2739` (`TTQTCNTT-2739`, subject `'risk bắc'`, `reference_id = 'PRJ-937-c03e86'`, `project_id = 937`, `assessment = 'Project Security Risk (project #937)'`) created & linked to Project 937** (`project_risks.id = 28`). |
| `2026-10-06 13:43:21` | `2739` | `9` (`admin`) | `risk` | Risk `2739` updated (`risk_versions.id = 17938`, description `'risk bắc for project'`). |
| `2026-10-08 09:51:56`–`09:52:24` | `2937` | `9` (`admin`) | `project` | Risks `2733`–`2738` unlinked from Project 937. |
| `2026-11-01 10:17:00` | `2996`, `2937` | `9` (`admin`) | `risk` / `project` | Risk `2996` (`TTQTCNTT-2996`, subject `'risk for projetc 2'`, `reference_id = 'PRJ-937-16cf08'`) created & linked to Project 937. |
| `2026-11-01 10:17:45` | `2937` | `9` (`admin`) | `project` | Risk `2996` unlinked from Project 937. |
| `2026-11-01 10:18:31`–`10:18:32` | `2997`, `2937` | `9` (`admin`) | `risk` / `project` | **Risk `2997` (`TTQTCNTT-2997`, subject `'risk fpr project bacpn5'`, `reference_id = 'PRJ-937-f219d3'`, `project_id = 937`, `assessment = 'Project Security Risk (project #937)'`) created & linked to Project 937** (`project_risks.id = 44`). |
| `2026-12-02 19:36:39` | `2997` | `9` (`admin`) | `risk` | **`Risk ID "2997" was DELETED by username "admin".`** |
| `2026-12-02 19:36:49` | `2996` | `9` (`admin`) | `risk` | `Risk ID "2996" was DELETED by username "admin".` |
| `2026-12-02 19:47:53`–`19:48:42` | `2733`–`2738` | `9` (`admin`) | `risk` | `Risk ID "2733"`..`"2738"` DELETED by username `"admin"`. |
| `2026-12-02 19:49:10` | `2739` | `9` (`admin`) | `risk` | **`Risk ID "2739" was DELETED by username "admin".`** |

---

## 3. Root Cause of Dangling Rows in `project_risks`

1. `project_risks` does **not** define a foreign key to `risks(id)`.
2. The deletions occurred on **`2026-12-02`**, which predates migration `136_risk_deletion_integrity.sql` and `includes/risk_delete_integrity.php` (`2026-12-12`) that added explicit `project_risks` cleanup to risk deletion.
3. Consequently, deleting `2739` and `2997` removed their rows from `risks`, `risk_scoring`, `mitigations`, `risk_to_team`, etc., while leaving behind:
   - `project_risks`: 2 dangling rows (`id = 28` for `2739`, `id = 44` for `2997`).
   - Retained/orphaned auxiliary records:

| Table | Count for `2739` / `2997` | Notes |
|---|---|---|
| `risk_versions` | `1` (`id = 17938`, `risk_id = 2739`) | `description = 'risk bắc for project'`, `approval_status = 'DRAFT'` |
| `risk_control_effectiveness` | `2` (`id = 5039, 5105`, `risk_id = 2739`) | `control_id = 8674` (`current`), `10475` (`planned`) |
| `risk_approvals` | `2` (`id = 16013` for `2739`, `16271` for `2997`) | Both `status = 'pending'`, `approver_id = 109` |
| `risk_approval_history` | `2` | Retained history |
| `approval_instances` | `6` | Retained approval workflow instances |
| `current_risk_scoring_history` | `2` (`id = 7224, 7225`, `risk_id = 2739`) | Scores `25` and `15` on `2026-10-08` |
| `target_risk_scoring_history` | `1` (`id = 7213`, `risk_id = 2739`) | Score `25` on `2026-10-08` |
| `target_risk_audit_log` | `64` | Retained audit log |
| `ce_effectiveness_audit_log` | `6` | Retained audit log |
| `ce_change_log` | `9` | Retained audit log |
| `risk_li_audit_log` | `5` | Retained audit log |
| `risk_scoring`, `mitigations`, `mgmt_reviews`, `comments`, `files`, `closures`, `risk_to_team`, `review_cycle_risks`, `risk_review_snapshots`, `risk_review_snapshot_archive`, `risk_deletion_jobs` | `0` | None present |

---

## 4. Evidence Limitations

- `audit_log` confirms **who** (`admin`, uid `9`) and **when** (`2026-12-02 19:36:39` and `19:49:10`) deleted `2997` and `2739`, but does **not** record a business deletion reason (`operation_id` is `NULL`, `risk_deletion_jobs` is empty).
- No SQL backup restoration was performed or attempted (strict read-only audit).
