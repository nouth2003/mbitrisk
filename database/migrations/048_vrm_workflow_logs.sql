-- VRM workflow state-machine audit log (Phase 12.1)
-- Applied via includes/upgrade.php and/or VrmWorkflowService::ensureLogsTable()

CREATE TABLE IF NOT EXISTS vrm_workflow_logs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id INT NOT NULL,
    action VARCHAR(64) NOT NULL,
    from_status VARCHAR(64) NULL DEFAULT NULL,
    to_status VARCHAR(64) NULL DEFAULT NULL,
    user_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_vrm_wf_logs_assessment_id (assessment_id),
    KEY idx_vrm_wf_logs_created_at (created_at),
    KEY idx_vrm_wf_logs_action (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
