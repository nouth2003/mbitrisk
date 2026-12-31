-- P6.8 Target CE proposal workflow (applied via upgrade_from_20260707001 → 20260708-001)
-- Target/planned CE per-control changes require ce_proposals approval before apply.

CREATE TABLE IF NOT EXISTS `ce_proposals` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `risk_id` INT(11) NOT NULL,
    `control_id` INT(11) NOT NULL,
    `field_name` ENUM('ce_likelihood','ce_impact') NOT NULL,
    `old_value` INT(11) NOT NULL DEFAULT 0,
    `new_value` INT(11) NOT NULL DEFAULT 0,
    `lifecycle_stage` ENUM('target') NOT NULL DEFAULT 'target',
    `reason` TEXT NOT NULL,
    `evidence` TEXT NULL DEFAULT NULL,
    `created_by` INT(11) NOT NULL DEFAULT 0,
    `approved_by` INT(11) NULL DEFAULT NULL,
    `status` ENUM('draft','submitted','approved','rejected') NOT NULL DEFAULT 'draft',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `approved_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_risk_id` (`risk_id`),
    KEY `idx_status` (`status`),
    KEY `idx_created_by` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('ce_target_ce_proposal_workflow_enabled', '1');
