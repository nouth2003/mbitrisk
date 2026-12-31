-- Phase 1+ hardening: score cache, calculation version, L/I audit trail
-- Applied by upgrade_from_20260733001() in includes/upgrade.php (20260733-001 → 20260734-001)

ALTER TABLE `risks`
    ADD COLUMN `current_risk_cached` DOUBLE NULL DEFAULT NULL,
    ADD COLUMN `target_risk_cached` DOUBLE NULL DEFAULT NULL,
    ADD COLUMN `score_last_calculated_at` DATETIME NULL DEFAULT NULL,
    ADD COLUMN `risk_calculation_version` VARCHAR(10) NOT NULL DEFAULT 'v1';

CREATE TABLE `risk_li_audit_log` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `risk_id` INT NOT NULL,
    `old_likelihood` DOUBLE NULL DEFAULT NULL,
    `new_likelihood` DOUBLE NULL DEFAULT NULL,
    `old_impact` DOUBLE NULL DEFAULT NULL,
    `new_impact` DOUBLE NULL DEFAULT NULL,
    `changed_by` INT NULL DEFAULT NULL,
    `changed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_risk_li_audit_risk_id` (`risk_id`),
    KEY `idx_risk_li_audit_changed_at` (`changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
