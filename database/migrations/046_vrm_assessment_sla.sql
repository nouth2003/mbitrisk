-- VRM assessment SLA tracking
-- Applied via includes/upgrade.php (upgrade_from_20260769001 → 20260770-001)
--
-- Spec fields: assessment_id, assignment_due_date, review_due_date,
--              approval_due_date, completed_at
-- Duration columns store calculated review/approval processing time.

CREATE TABLE IF NOT EXISTS vrm_assessment_sla (
    assessment_id INT NOT NULL,
    assignment_due_date DATETIME NULL DEFAULT NULL,
    review_due_date DATETIME NULL DEFAULT NULL,
    approval_due_date DATETIME NULL DEFAULT NULL,
    completed_at DATETIME NULL DEFAULT NULL,
    review_duration_seconds INT UNSIGNED NULL DEFAULT NULL,
    approval_duration_seconds INT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (assessment_id),
    KEY idx_vrm_sla_review_due (review_due_date),
    KEY idx_vrm_sla_approval_due (approval_due_date),
    KEY idx_vrm_sla_completed (completed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
