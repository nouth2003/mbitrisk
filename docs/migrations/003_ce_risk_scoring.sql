-- Control Effectiveness risk scoring migration
-- Run via admin upgrade or manually against mbriskdata

CREATE TABLE IF NOT EXISTS `risk_control_effectiveness` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `risk_id` INT NOT NULL COMMENT 'FK risks.id (internal)',
  `control_id` INT NULL COMMENT 'FK framework_controls.id',
  `effectiveness_likelihood` DECIMAL(5,4) NOT NULL DEFAULT 0.0000 COMMENT '0-1',
  `effectiveness_impact` DECIMAL(5,4) NOT NULL DEFAULT 0.0000 COMMENT '0-1',
  `status` ENUM('current','planned') NOT NULL DEFAULT 'current',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rce_risk_status` (`risk_id`, `status`),
  UNIQUE KEY `uq_rce_risk_control_status` (`risk_id`, `control_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Rename target score column (idempotent: skip if target_risk already exists)
-- ALTER TABLE `risk_scoring` CHANGE `residual_risk_new` `target_risk` DOUBLE NOT NULL DEFAULT 0;

ALTER TABLE `risk_scoring`
  ADD COLUMN IF NOT EXISTS `manual_override_current` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `manual_override_target` TINYINT(1) NOT NULL DEFAULT 0;

-- Remove legacy percentage fields from mitigations (MySQL 8.0.12+ IF NOT EXISTS on DROP is unsupported; upgrade script checks first)
-- ALTER TABLE `mitigations` DROP COLUMN `mitigation_percent`;
-- ALTER TABLE `mitigations` DROP COLUMN `planned_mitigation_percent`;

INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_engine', 'control_effectiveness');
