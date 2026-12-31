-- =============================================================================
-- Project 937 — Data Reconciliation Audit (READ-ONLY SQL Evidence)
-- Database: mbriskdata (MariaDB 10.11.16)
-- All statements are strictly READ-ONLY (SELECT / SHOW). Zero write statements.
-- =============================================================================

SET SESSION TRANSACTION READ ONLY;

-- -----------------------------------------------------------------------------
-- Workstream A: Current Data State
-- -----------------------------------------------------------------------------

-- A1. Inspect Project 937
SELECT * FROM projects WHERE value = 937;

-- A2. Inspect Project 937 Owner, Technical Owner, Team, Center
SELECT u.value, u.username, u.name FROM `user` u WHERE u.value IN (9, 101);
SELECT t.value, t.name, t.center_id, c.name AS center_name
FROM team t
LEFT JOIN centers c ON c.id = t.center_id
WHERE t.value = 2;

-- A3. Inspect all project_risks rows for Project 937
SELECT * FROM project_risks WHERE project_id = 937;

-- A4. Inspect project_risks schema & foreign keys
SHOW CREATE TABLE project_risks;

-- A5. Direct verification of Risk IDs 2739 and 2997 in risks
SELECT id, status, subject, project_id, team_id, center_id, owner, risk_code, submission_date, last_update
FROM risks
WHERE id IN (2739, 2997);

-- A6. Aggregate counts
SELECT
  (SELECT COUNT(*) FROM projects) AS total_projects,
  (SELECT COUNT(*) FROM project_risks) AS total_project_risks,
  (SELECT COUNT(*) FROM project_risks pr INNER JOIN risks r ON r.id = pr.risk_id) AS valid_project_risks,
  (SELECT COUNT(*) FROM project_risks pr LEFT JOIN risks r ON r.id = pr.risk_id WHERE r.id IS NULL) AS dangling_project_risks,
  (SELECT COUNT(*) FROM risks) AS total_risks,
  (SELECT COUNT(*) FROM risks WHERE project_id = 937) AS risks_project_id_937,
  (SELECT COUNT(*) FROM risks WHERE project_id > 0) AS risks_project_id_gt_0,
  (SELECT MIN(id) FROM risks) AS min_risk_id,
  (SELECT MAX(id) FROM risks) AS max_risk_id;

-- A7. Check other project-related tables
SELECT * FROM project_security_assessments WHERE project_id = 937;
SELECT * FROM project_assessment_to_risks;
SELECT id, project_id, assessment_id, risk_id, control_id, title, severity, status, created_at
FROM project_findings
WHERE project_id = 937 OR risk_id IN (2739, 2997);
SELECT COUNT(*) AS backup_risks_total,
       SUM(CASE WHEN id IN (2739, 2997) THEN 1 ELSE 0 END) AS has_2739_2997,
       SUM(CASE WHEN project_id = 937 THEN 1 ELSE 0 END) AS has_proj_937
FROM backup_risks;
SELECT COUNT(*) AS ca_cnt FROM compliance_assignments WHERE project_id = 937;
SELECT COUNT(*) AS sg_cnt FROM security_gates WHERE project_id = 937;
SELECT COUNT(*) AS sm_cnt FROM security_monitoring WHERE project_id = 937;
SELECT * FROM project_scope_backfill_report_126 WHERE project_id = 937;

-- -----------------------------------------------------------------------------
-- Workstream B: Dangling Risk Forensics (2739, 2997, and historical Project 937)
-- -----------------------------------------------------------------------------

-- B1. Complete Project 937 lifecycle in audit_log (project_audit_log_object_id(937) = 2937)
SELECT timestamp, risk_id, user_id, log_type, message
FROM audit_log
WHERE risk_id = 2937 AND log_type = 'project'
ORDER BY timestamp ASC;

-- B2. Creation and deletion events for 2739, 2997, 2996
SELECT timestamp, risk_id, user_id, log_type, LEFT(message, 400) AS msg
FROM audit_log
WHERE risk_id IN (2739, 2997, 2996)
  AND (message LIKE 'A new risk ID%' OR message LIKE '%DELETED%' OR message LIKE '%deleted%')
ORDER BY timestamp ASC;

-- B3. Creation and deletion events for 2733..2738
SELECT timestamp, risk_id, user_id, log_type, LEFT(message, 200) AS msg
FROM audit_log
WHERE risk_id IN (2733, 2734, 2735, 2736, 2737, 2738)
  AND (message LIKE '%DELETED%' OR message LIKE 'A new risk ID%PRJ-937%')
ORDER BY timestamp ASC;

-- B4. Presence of 2739 and 2997 across risk-related history/audit tables
SELECT 'risk_versions' AS tbl, COUNT(*) AS cnt FROM risk_versions WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_scoring', COUNT(*) FROM risk_scoring WHERE id IN (2739, 2997)
UNION ALL SELECT 'risk_scoring_history', COUNT(*) FROM risk_scoring_history WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'current_risk_scoring_history', COUNT(*) FROM current_risk_scoring_history WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'residual_risk_scoring_history', COUNT(*) FROM residual_risk_scoring_history WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'target_risk_scoring_history', COUNT(*) FROM target_risk_scoring_history WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_control_effectiveness', COUNT(*) FROM risk_control_effectiveness WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'ce_risk_controls', COUNT(*) FROM ce_risk_controls WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'mitigations', COUNT(*) FROM mitigations WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'mgmt_reviews', COUNT(*) FROM mgmt_reviews WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'comments', COUNT(*) FROM comments WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'files', COUNT(*) FROM files WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'closures', COUNT(*) FROM closures WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_to_team', COUNT(*) FROM risk_to_team WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_team_relations', COUNT(*) FROM risk_team_relations WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_approvals', COUNT(*) FROM risk_approvals WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_approval_history', COUNT(*) FROM risk_approval_history WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'approval_instances', COUNT(*) FROM approval_instances WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'review_cycle_risks', COUNT(*) FROM review_cycle_risks WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_review_snapshots', COUNT(*) FROM risk_review_snapshots WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_review_snapshot_archive', COUNT(*) FROM risk_review_snapshot_archive WHERE original_risk_id IN (2739, 2997)
UNION ALL SELECT 'target_risk_audit_log', COUNT(*) FROM target_risk_audit_log WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'ce_effectiveness_audit_log', COUNT(*) FROM ce_effectiveness_audit_log WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'ce_change_log', COUNT(*) FROM ce_change_log WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'ce_snapshot', COUNT(*) FROM ce_snapshot WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_li_audit_log', COUNT(*) FROM risk_li_audit_log WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_to_additional_stakeholder', COUNT(*) FROM risk_to_additional_stakeholder WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_to_location', COUNT(*) FROM risk_to_location WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risk_to_technology', COUNT(*) FROM risk_to_technology WHERE risk_id IN (2739, 2997)
UNION ALL SELECT 'risks_to_assets', COUNT(*) FROM risks_to_assets WHERE risk_id IN (2739, 2997);

-- B5. Detail of surviving orphan history rows for 2739 and 2997
SELECT id, risk_id, version_no, is_active, is_latest, LEFT(description, 120) AS descr, approval_status, created_by, created_at, change_reason, source
FROM risk_versions WHERE risk_id IN (2739, 2997);

SELECT id, risk_id, control_id, status, lifecycle_status, ce_operating_percent, ce_target_percent, created_at
FROM risk_control_effectiveness WHERE risk_id IN (2739, 2997);

SELECT * FROM risk_approvals WHERE risk_id IN (2739, 2997);
SELECT * FROM current_risk_scoring_history WHERE risk_id IN (2739, 2997);
SELECT * FROM target_risk_scoring_history WHERE risk_id IN (2739, 2997);
SELECT * FROM risk_deletion_jobs ORDER BY id DESC LIMIT 20;

-- -----------------------------------------------------------------------------
-- Workstream C: Candidate Risk Search
-- -----------------------------------------------------------------------------

-- C1. Check if any of the 9 historical Project 937 risks still exist
SELECT id, status, subject, reference_id, risk_code, project_id, team_id, center_id, owner, submission_date
FROM risks
WHERE id IN (2733, 2734, 2735, 2736, 2737, 2738, 2739, 2996, 2997);

-- C2. Search existing risks for any direct reference to Project 937 or PRJ- prefix
SELECT id, risk_code, status, LEFT(subject, 80) AS subj, reference_id, project_id, team_id, center_id, owner, submission_date, last_update
FROM risks
WHERE project_id = 937
   OR reference_id LIKE '%937%'
   OR reference_id LIKE 'PRJ-%'
   OR subject LIKE '%937%'
   OR subject LIKE '%bacpn5%'
   OR subject LIKE '%project%'
   OR assessment LIKE '%937%'
   OR notes LIKE '%937%';

-- C3. Check all audit_log entries mentioning project #937 or PRJ-937
SELECT timestamp, risk_id, user_id, log_type, LEFT(message, 250) AS msg
FROM audit_log
WHERE message LIKE '%project #937%' OR message LIKE '%PRJ-937%'
ORDER BY timestamp ASC;

-- C4. Context check (Unrelated by itself): counts for same team/center/owner
SELECT COUNT(*) AS cnt_team2 FROM risks WHERE team_id = 2;
SELECT COUNT(*) AS cnt_owner101 FROM risks WHERE owner = 101;
SELECT COUNT(*) AS cnt_center1 FROM risks WHERE center_id = 1;
