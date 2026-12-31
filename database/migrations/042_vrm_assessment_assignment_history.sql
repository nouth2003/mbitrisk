-- VRM assignment reassignment history (append-only)
-- Applied via includes/upgrade.php (upgrade_from_20260765001 → 20260766-001)
--
-- Active assignment remains in vrm_assessment_assignments.
-- This table only records Old → New transitions (never overwrite history).

CREATE TABLE IF NOT EXISTS vrm_assessment_assignment_history (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id INT NOT NULL,
    assignment_type ENUM('TEAM_LEADER','REVIEWER') NOT NULL,
    old_user_id INT NULL DEFAULT NULL,
    new_user_id INT NOT NULL,
    changed_by INT NOT NULL,
    reason TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_vrm_aah_assessment_id (assessment_id),
    KEY idx_vrm_aah_assignment_type (assignment_type),
    KEY idx_vrm_aah_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
