-- Risk approval workflow (decoupled from technical status).
-- Applied idempotently via includes/upgrade.php (upgrade_from_20260711001).

ALTER TABLE risks ADD COLUMN approval_status VARCHAR(50) NULL DEFAULT 'draft';
ALTER TABLE risks ADD COLUMN approval_level TINYINT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE risks ADD COLUMN approved_by INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE risks ADD COLUMN approved_at DATETIME NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS risk_approval_history (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  risk_id INT UNSIGNED NOT NULL,
  action VARCHAR(50) NOT NULL,
  approval_level TINYINT UNSIGNED NOT NULL DEFAULT 0,
  from_approval_status VARCHAR(50) NULL,
  to_approval_status VARCHAR(50) NULL,
  from_status VARCHAR(50) NULL,
  to_status VARCHAR(50) NULL,
  actor_user_id INT UNSIGNED NOT NULL,
  comments TEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_risk_approval_history_risk_id (risk_id),
  KEY idx_risk_approval_history_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

UPDATE risks SET approval_status = 'draft', approval_level = 0 WHERE approval_status IS NULL;
