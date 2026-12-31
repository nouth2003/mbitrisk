-- Phase 3.1 — control interaction model schema

ALTER TABLE framework_controls
    ADD COLUMN IF NOT EXISTS requires_control_id INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS excludes_control_id INT DEFAULT NULL;

CREATE TABLE IF NOT EXISTS control_interactions (
    risk_id INT NOT NULL,
    control_id_a INT NOT NULL,
    control_id_b INT NOT NULL,
    interaction_score FLOAT NOT NULL DEFAULT 0,
    interaction_norm FLOAT DEFAULT NULL,
    interaction_type VARCHAR(16) DEFAULT 'independent',
    computed_at DATETIME DEFAULT NULL,
    PRIMARY KEY (risk_id, control_id_a, control_id_b),
    KEY idx_ci_risk (risk_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
