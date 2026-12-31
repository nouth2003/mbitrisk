-- Migration 139: preserve historical Risk Review snapshots when a Risk is deleted (V-04).
--
-- Additive only. No existing snapshot, Risk, or operational row is changed.
--
-- The archive table intentionally uses `original_risk_id` (not `risk_id`) so the
-- Risk deletion dependency scanner does not treat archived history as a live
-- relationship.

CREATE TABLE IF NOT EXISTS risk_review_snapshot_archive (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    original_snapshot_id INT NOT NULL,
    review_cycle_id INT NOT NULL,
    original_risk_id INT NOT NULL,
    risk_code VARCHAR(50) NULL,
    prefix_code VARCHAR(20) NULL,
    risk_name VARCHAR(255) NOT NULL,
    risk_category VARCHAR(100) NULL,
    risk_assessment TEXT NULL,
    cia_confidentiality DECIMAL(5,2) NULL,
    cia_integrity DECIMAL(5,2) NULL,
    cia_availability DECIMAL(5,2) NULL,
    inherent_likelihood DECIMAL(5,2) NULL,
    inherent_impact DECIMAL(5,2) NULL,
    inherent_risk_score DECIMAL(10,2) NULL,
    current_likelihood DECIMAL(5,2) NULL,
    current_impact DECIMAL(5,2) NULL,
    current_risk_score DECIMAL(10,2) NULL,
    current_solution TEXT NULL,
    target_likelihood DECIMAL(5,2) NULL,
    target_impact DECIMAL(5,2) NULL,
    target_risk_score DECIMAL(10,2) NULL,
    security_requirements TEXT NULL,
    current_controls_summary TEXT NULL,
    target_strategy TEXT NULL,
    target_controls_summary TEXT NULL,
    snapshot_timestamp DATETIME NULL,
    created_at DATETIME NOT NULL,
    created_by_user_id INT NOT NULL,
    archived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    archived_by INT NOT NULL DEFAULT 0,
    operation_id VARCHAR(64) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_rrsa_original (original_snapshot_id),
    KEY idx_rrsa_risk (original_risk_id, archived_at),
    KEY idx_rrsa_cycle (review_cycle_id, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Copy snapshots before the Risk delete cascades them away. The trigger body is
-- a single INSERT ... SELECT, so it can be created without DELIMITER blocks.
CREATE TRIGGER trg_risks_archive_review_snapshots
BEFORE DELETE ON risks
FOR EACH ROW
INSERT INTO risk_review_snapshot_archive
    (original_snapshot_id, review_cycle_id, original_risk_id,
     risk_code, prefix_code, risk_name, risk_category, risk_assessment,
     cia_confidentiality, cia_integrity, cia_availability,
     inherent_likelihood, inherent_impact, inherent_risk_score,
     current_likelihood, current_impact, current_risk_score, current_solution,
     target_likelihood, target_impact, target_risk_score, security_requirements,
     current_controls_summary, target_strategy, target_controls_summary,
     snapshot_timestamp, created_at, created_by_user_id,
     archived_at, archived_by, operation_id)
SELECT s.id, s.review_cycle_id, OLD.id,
       s.risk_code, s.prefix_code, s.risk_name, s.risk_category, s.risk_assessment,
       s.cia_confidentiality, s.cia_integrity, s.cia_availability,
       s.inherent_likelihood, s.inherent_impact, s.inherent_risk_score,
       s.current_likelihood, s.current_impact, s.current_risk_score, s.current_solution,
       s.target_likelihood, s.target_impact, s.target_risk_score, s.security_requirements,
       s.current_controls_summary, s.target_strategy, s.target_controls_summary,
       s.snapshot_timestamp, s.created_at, s.created_by_user_id,
       NOW(), 0, 'trigger'
FROM risk_review_snapshots s
WHERE s.risk_id = OLD.id
ON DUPLICATE KEY UPDATE original_snapshot_id = original_snapshot_id;
