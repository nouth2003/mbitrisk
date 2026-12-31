-- Risk Approval Workflow Engine (instances, steps, SLA, audit)
-- Applied via includes/upgrade.php (upgrade_from_20260717001 → 20260718-001)

ALTER TABLE risks
    MODIFY COLUMN approval_status VARCHAR(20) NOT NULL DEFAULT 'PENDING';

ALTER TABLE risks
    ADD COLUMN IF NOT EXISTS approval_required TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS last_approval_at DATETIME NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS approval_instances (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    risk_id INT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
    created_at DATETIME NOT NULL,
    completed_at DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_approval_instances_risk (risk_id),
    KEY idx_approval_instances_risk_status (risk_id, status),
    KEY idx_approval_instances_version (risk_id, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS approval_steps (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    approval_instance_id INT UNSIGNED NOT NULL,
    approver_user_id INT UNSIGNED NOT NULL,
    step_order TINYINT UNSIGNED NOT NULL DEFAULT 1,
    status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
    due_date DATETIME NULL DEFAULT NULL,
    approved_at DATETIME NULL DEFAULT NULL,
    escalated_to INT UNSIGNED NULL DEFAULT NULL,
    escalation_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
    comments TEXT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_approval_steps_instance (approval_instance_id),
    KEY idx_approval_steps_approver_status (approver_user_id, status),
    KEY idx_approval_steps_due (status, due_date),
    CONSTRAINT fk_approval_steps_instance
        FOREIGN KEY (approval_instance_id) REFERENCES approval_instances(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS approval_logs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    risk_id INT UNSIGNED NOT NULL,
    approval_instance_id INT UNSIGNED NULL DEFAULT NULL,
    approval_step_id INT UNSIGNED NULL DEFAULT NULL,
    action VARCHAR(30) NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    comment TEXT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_approval_logs_risk (risk_id),
    KEY idx_approval_logs_created (created_at),
    KEY idx_approval_logs_action (action)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
