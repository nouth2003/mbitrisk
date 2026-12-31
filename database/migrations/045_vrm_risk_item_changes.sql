-- VRM risk item field-level change history
-- Applied via includes/upgrade.php (upgrade_from_20260768001 → 20260769-001)

CREATE TABLE IF NOT EXISTS vrm_risk_item_changes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id INT NOT NULL,
    risk_item_id INT NOT NULL,
    field_name VARCHAR(64) NOT NULL,
    old_value LONGTEXT NULL,
    new_value LONGTEXT NULL,
    changed_by INT NOT NULL,
    change_reason TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_vrm_ric_assessment_id (assessment_id),
    KEY idx_vrm_ric_risk_item_id (risk_item_id),
    KEY idx_vrm_ric_field_name (field_name),
    KEY idx_vrm_ric_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
