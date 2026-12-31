-- VRM dynamic approval steps (per-assessment; source of truth for approval engine)
-- Applied via includes/upgrade.php (upgrade_from_20260766001 → 20260767-001)
--
-- Legacy columns on vendor_risk_assessments (approved_by_*, team_lead_approved_*)
-- remain for backward compatibility and are synced when matching steps complete.
-- They are NOT the source of truth.

CREATE TABLE IF NOT EXISTS vrm_approval_steps (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id INT NOT NULL,
    step_order INT UNSIGNED NOT NULL,
    approver_role VARCHAR(64) NOT NULL,
    approver_user_id INT NULL DEFAULT NULL,
    status ENUM('PENDING','APPROVED','REJECTED','SKIPPED') NOT NULL DEFAULT 'PENDING',
    approved_at TIMESTAMP NULL DEFAULT NULL,
    comment TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_vrm_approval_steps_assessment_order (assessment_id, step_order),
    KEY idx_vrm_approval_steps_assessment_id (assessment_id),
    KEY idx_vrm_approval_steps_status (status),
    KEY idx_vrm_approval_steps_role (approver_role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
