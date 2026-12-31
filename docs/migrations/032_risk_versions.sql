-- Versioned risk architecture (immutable snapshots per risk).
-- Applied idempotently via includes/upgrade.php (upgrade_from_20260728001).

CREATE TABLE IF NOT EXISTS risk_versions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  risk_id INT UNSIGNED NOT NULL,
  version_no INT UNSIGNED NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  is_latest TINYINT(1) NOT NULL DEFAULT 0,
  description TEXT NULL,
  current_likelihood TINYINT UNSIGNED NULL,
  current_impact TINYINT UNSIGNED NULL,
  target_likelihood TINYINT UNSIGNED NULL,
  target_impact TINYINT UNSIGNED NULL,
  treatment_strategy VARCHAR(50) NULL,
  risk_mode VARCHAR(50) NULL,
  calculation_method VARCHAR(50) NULL,
  approval_status VARCHAR(50) NOT NULL DEFAULT 'DRAFT',
  approved_by INT UNSIGNED NULL,
  approved_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL,
  change_reason TEXT NULL,
  source VARCHAR(50) NOT NULL DEFAULT 'USER_EDIT',
  PRIMARY KEY (id),
  UNIQUE KEY uniq_risk_version_no (risk_id, version_no),
  KEY idx_risk_versions_risk_id (risk_id),
  KEY idx_risk_versions_active (risk_id, is_active),
  KEY idx_risk_versions_latest (risk_id, is_latest)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE risks ADD COLUMN current_version_id INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE risks ADD COLUMN risk_key VARCHAR(100) NULL DEFAULT NULL;
