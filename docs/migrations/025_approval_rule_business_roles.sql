-- Approval rules → business roles integration
-- Applied via includes/upgrade.php:
--   upgrade_from_20260713001  → 20260714-001 (approval_rule_levels + migrate legacy strings)
--   upgrade_from_20260714001  → 20260715-001 (drop legacy approver_level_* columns)

CREATE TABLE IF NOT EXISTS approval_rule_levels (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  rule_id INT UNSIGNED NOT NULL,
  level TINYINT UNSIGNED NOT NULL,
  business_role_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_approval_rule_levels_rule_level (rule_id, level),
  KEY idx_approval_rule_levels_role (business_role_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE risk_approvals ADD COLUMN business_role_id INT UNSIGNED NULL DEFAULT NULL AFTER rule_id;

-- Legacy columns removed by upgrade_from_20260714001 (see 026_approval_rule_legacy_column_cleanup.sql)
