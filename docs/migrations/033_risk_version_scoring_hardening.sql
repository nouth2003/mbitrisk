-- Versioned scoring contract hardening (20260730-001).
-- Applied idempotently via includes/upgrade.php (upgrade_from_20260729001).

ALTER TABLE risk_versions ADD COLUMN scoring_mode VARCHAR(50) NULL DEFAULT NULL;
ALTER TABLE risk_versions ADD COLUMN scoring_source VARCHAR(50) NULL DEFAULT 'SYSTEM';
ALTER TABLE risk_versions ADD COLUMN requires_ce_rebuild TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE risk_versions ADD COLUMN initial_likelihood TINYINT UNSIGNED NULL;
ALTER TABLE risk_versions ADD COLUMN initial_impact TINYINT UNSIGNED NULL;
ALTER TABLE risk_versions ADD COLUMN residual_likelihood TINYINT UNSIGNED NULL;
ALTER TABLE risk_versions ADD COLUMN residual_impact TINYINT UNSIGNED NULL;
