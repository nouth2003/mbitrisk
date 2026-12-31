-- Dynamic Approval Rule Engine
-- Applied idempotently via includes/upgrade.php (upgrade_from_20260712001).

CREATE TABLE IF NOT EXISTS approval_rules (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(255) NOT NULL,
  min_risk_score DECIMAL(10,2) NULL DEFAULT NULL,
  max_risk_score DECIMAL(10,2) NULL DEFAULT NULL,
  risk_category INT UNSIGNED NULL DEFAULT NULL,
  team_id INT UNSIGNED NULL DEFAULT NULL,
  asset_id INT UNSIGNED NULL DEFAULT NULL,
  required_levels TINYINT UNSIGNED NOT NULL DEFAULT 1,
  approver_level_1_role VARCHAR(100) NOT NULL,
  approver_level_2_role VARCHAR(100) NULL DEFAULT NULL,
  approver_level_3_role VARCHAR(100) NULL DEFAULT NULL,
  priority INT NOT NULL DEFAULT 0,
  condition_json TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_approval_rules_active_priority (is_active, priority),
  KEY idx_approval_rules_team (team_id),
  KEY idx_approval_rules_category (risk_category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS risk_approvals (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  risk_id INT UNSIGNED NOT NULL,
  rule_id INT UNSIGNED NULL DEFAULT NULL,
  approver_id INT UNSIGNED NOT NULL,
  level TINYINT UNSIGNED NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'waiting',
  acted_at DATETIME NULL DEFAULT NULL,
  comments TEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_risk_approvals_risk_level (risk_id, level, status),
  KEY idx_risk_approvals_approver (approver_id, status),
  UNIQUE KEY uq_risk_approvals_risk_level_approver (risk_id, level, approver_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS approval_rule_logs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  risk_id INT UNSIGNED NOT NULL,
  rule_id INT UNSIGNED NULL DEFAULT NULL,
  matched_conditions TEXT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_approval_rule_logs_risk (risk_id),
  KEY idx_approval_rule_logs_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
