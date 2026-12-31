-- VRM assessment assignment workflow (Team Leader / Reviewer)
-- Applied via includes/upgrade.php (upgrade_from_20260760001 → 20260761-001)
--
-- Rules:
--   - Multiple historical assignment rows are allowed
--   - At most one ACTIVE assignment per (assessment_id, assigned_role)
--     ACTIVE = status IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
--   - Does NOT modify approval tables or vendor_risk_assessments.status

CREATE TABLE IF NOT EXISTS vrm_assessment_assignments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id INT NOT NULL,
    assigned_role ENUM('TEAM_LEADER','REVIEWER') NOT NULL,
    assigned_user_id INT NOT NULL,
    assigned_by INT NOT NULL,
    status ENUM('ASSIGNED','ACCEPTED','IN_PROGRESS','COMPLETED','RETURNED') NOT NULL DEFAULT 'ASSIGNED',
    assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TIMESTAMP NULL DEFAULT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    active_role_key VARCHAR(64) AS (
        CASE
            WHEN `status` IN ('ASSIGNED','ACCEPTED','IN_PROGRESS')
            THEN CONCAT(`assessment_id`, ':', `assigned_role`)
            ELSE NULL
        END
    ) STORED,
    PRIMARY KEY (id),
    KEY idx_vrm_assessment_assignments_assessment_id (assessment_id),
    KEY idx_vrm_assessment_assignments_assigned_user_id (assigned_user_id),
    KEY idx_vrm_assessment_assignments_status (status),
    UNIQUE KEY uk_vrm_assessment_assignments_active_role (active_role_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
