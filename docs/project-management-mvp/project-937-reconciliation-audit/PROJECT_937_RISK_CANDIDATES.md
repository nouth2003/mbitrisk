# Project 937 — Candidate Risk Assessment

**Mode:** Read-Only Audit against `mbriskdata` (`598` active rows in `risks`).  
**Rule:** Per §3.3, matching team, center, owner, creation date, or generic wording alone does NOT constitute proof of a Project 937 relationship.

---

## 1. Sources Inspected

| Source / Criterion | Query / Scope | Matches Found |
|---|---|---|
| `risks.project_id = 937` | Direct equality check | `0` |
| `risks.project_id > 0` | Any project-linked risk | `0` |
| `risks.reference_id` | `LIKE '%937%' OR LIKE 'PRJ-%'` | `0` |
| `risks.subject`, `assessment`, `notes` | `LIKE '%937%' OR '%bacpn5%' OR '%project%'` (plaintext verified) | `0` |
| `project_risks` (`INNER JOIN risks`) | Valid mappings for `project_id = 937` | `0` |
| `project_assessment_to_risks` | All rows | `0` |
| `project_findings` | `project_id = 937` | `0` |
| `backup_risks` | `project_id = 937` or `id IN (2739, 2997)` | `0` |
| Historical Project 937 risks from `audit_log` | `id IN (2733, 2734, 2735, 2736, 2737, 2738, 2739, 2996, 2997)` | `0` (all 9 deleted on `2026-12-02`) |

---

## 2. Classification Summary

| Category | Count | Details |
|---|---|---|
| **Confirmed** | `0` | No existing risk in `risks` has a valid direct link to Project 937. |
| **Strong Candidate** | `0` | No existing risk has multiple independent pieces of evidence tying it to Project 937. |
| **Weak Candidate** | `0` | No existing risk even references `937`, `PRJ-937`, or `project new for bacpn5`. |
| **Unrelated** | `598` | All 598 existing risks in `mbriskdata.risks` have `project_id = 0` and no reference to Project 937. (This includes 7 risks in `team_id = 2`, 28 in `center_id = 1`, and 162 with `owner = 101`, all of which are standard operational/Swift/QA risks created `2026-09-04` or `2026-12-02` with zero Project 937 evidence.) |
| **Unknown** | `0` | All relevant tables and plaintext columns were directly inspectable. |

---

## 3. Conclusion

**No existing Risk in `mbriskdata.risks` can be validly attributed to Project 937.** Any future Risk under Project 937 must be explicitly created or linked through an approved business workflow.
