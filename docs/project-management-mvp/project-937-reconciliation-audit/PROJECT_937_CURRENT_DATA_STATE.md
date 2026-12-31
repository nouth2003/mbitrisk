# Project 937 — Current Data State (Read-Only Audit)

**Audit Timestamp:** 2026-12-17  
**Database:** `mbriskdata` on Docker container `mbrisk-db` (MariaDB 10.11.16)  
**Mode:** `SET SESSION TRANSACTION READ ONLY;` — zero writes executed.

---

## 1. Project 937 Record (`projects`)

| Field | Actual Value |
|---|---|
| `value` (Project ID) | `937` |
| `name` | `project new for bacpn5` |
| `status` | `1` |
| `lifecycle_stage` | `draft` |
| `project_type` | `integration` |
| `planned_go_live` | `2026-10-31` |
| `due_date` | `NULL` |
| `project_owner` | `101` (`bacpn5` — `phạm ngọc bắc`) |
| `technical_owner` | `9` (`admin` — `Admin ngocbac`) |
| `business_owner` | `0` |
| `team_id` | `2` (`Phòng Quản lý RR&TT`) |
| `center_id` | `1` (`Trung tâm Quản trị CNTT - Khối CNTT`) |
| `security_classification` | `medium` (`7` points) |
| `created_at` / `updated_at` | Columns do not exist on `projects` table; creation recorded in `audit_log` at `2026-10-06 10:04:34` (`risk_id=2937`, `log_type='project'`, `user_id=9`) |

---

## 2. `project_risks` Records for Project 937

| `id` | `project_id` | `risk_id` | `relationship_type` | `is_primary` | `created_by` | `created_at` | `updated_at` |
|---|---|---|---|---|---|---|---|
| `28` | `937` | `2739` | `project_specific` | `0` | `9` | `2026-10-06 06:42:29` | `2026-10-06 06:42:29` |
| `44` | `937` | `2997` | `project_specific` | `0` | `9` | `2026-11-01 03:18:32` | `2026-11-01 03:18:32` |

Schema inspection (`SHOW CREATE TABLE project_risks`) confirms:
- Has `CONSTRAINT fk_pr_project FOREIGN KEY (project_id) REFERENCES projects (value) ON DELETE CASCADE`.
- Has `KEY idx_pr_risk (risk_id)` only — **no foreign key referencing `risks(id)`**.

---

## 3. Direct Verification of Risk IDs `2739` and `2997` in `risks`

Query:
```sql
SELECT id, status, subject, project_id, team_id, center_id, owner, risk_code, submission_date, last_update
FROM risks
WHERE id IN (2739, 2997);
```
Result: **0 rows returned.** Neither `2739` nor `2997` exists in `risks`.

---

## 4. Aggregate Counts (`mbriskdata`)

| Metric | Actual Count |
|---|---|
| Total rows in `projects` | `1` |
| Total rows in `project_risks` | `2` |
| Valid `project_risks` (`INNER JOIN risks`) | `0` |
| Dangling `project_risks` (`LEFT JOIN risks WHERE r.id IS NULL`) | `2` |
| Total rows in `risks` | `598` (`MIN(id) = 1000`, `MAX(id) = 2999`) |
| `risks` with `project_id = 937` | `0` |
| `risks` with `project_id > 0` | `0` |

---

## 5. Other Project–Risk Relationship Tables Checked

| Table | Rows for Project 937 / Risk 2739 / 2997 |
|---|---|
| `project_security_assessments` | `0` |
| `project_assessment_to_risks` | `0` (table empty) |
| `project_findings` | `0` |
| `compliance_assignments` (`project_id = 937`) | `0` |
| `security_gates` (`project_id = 937`) | `0` |
| `security_monitoring` (`project_id = 937`) | `0` |
| `project_scope_backfill_report_126` (`project_id = 937`) | `0` |
| `backup_risks` (`id IN (2739, 2997)` or `project_id = 937`) | `0` (5 rows total, unrelated) |
| `mvp_project_risk_controls` | `0` |
