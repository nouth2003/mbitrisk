-- Control implementation workflow (GRC actions; maturity applied on completion only)
CREATE TABLE IF NOT EXISTS `control_actions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `control_id` INT UNSIGNED NULL DEFAULT NULL,
  `risk_id` INT UNSIGNED NOT NULL COMMENT 'Internal risk_scoring.id',
  `action_type` ENUM('upgrade','new_control') NOT NULL DEFAULT 'upgrade',
  `current_maturity` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `target_maturity` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('planned','in_progress','implemented','verified') NOT NULL DEFAULT 'planned',
  `owner_user_id` INT UNSIGNED NULL DEFAULT NULL,
  `due_date` DATE NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_control_actions_risk` (`risk_id`),
  KEY `idx_control_actions_control` (`control_id`),
  KEY `idx_control_actions_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
