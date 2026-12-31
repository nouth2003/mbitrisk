-- Target treatment strategy + audit log (20260725-001)
-- Run via admin upgrade or manually on environments without auto-upgrade.

ALTER TABLE `mitigations`
    ADD COLUMN IF NOT EXISTS `treatment_strategy` ENUM('mitigate','avoid','transfer','accept') NOT NULL DEFAULT 'mitigate'
        AFTER `planning_strategy`,
    ADD COLUMN IF NOT EXISTS `treatment_justification` TEXT NULL AFTER `treatment_strategy`,
    ADD COLUMN IF NOT EXISTS `treatment_owner` INT NULL AFTER `treatment_justification`,
    ADD COLUMN IF NOT EXISTS `treatment_due_date` DATE NULL AFTER `treatment_owner`,
    ADD COLUMN IF NOT EXISTS `treatment_transfer_party` VARCHAR(255) NULL AFTER `treatment_due_date`;

CREATE TABLE IF NOT EXISTS `target_risk_audit_log` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `risk_id` INT NOT NULL,
    `field_changed` VARCHAR(50) NOT NULL,
    `old_value` VARCHAR(50) NULL,
    `new_value` VARCHAR(50) NULL,
    `reason` TEXT NULL,
    `evidence` TEXT NULL,
    `changed_by` INT NULL,
    `changed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_target_risk_audit_risk_id` (`risk_id`),
    KEY `idx_target_risk_audit_changed_at` (`changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
