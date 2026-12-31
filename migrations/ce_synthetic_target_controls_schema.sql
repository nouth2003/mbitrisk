-- Phase 5/6 — Synthetic target control metadata (one planned control per risk for CE_target integrity).
-- Applied via ce_control_helper_schema_ensure() or manually on MySQL 8+.

ALTER TABLE `framework_controls`
  ADD COLUMN IF NOT EXISTS `control_origin` VARCHAR(32) NULL DEFAULT NULL
    COMMENT 'e.g. synthetic_target, manual, imported',
  ADD COLUMN IF NOT EXISTS `migration_source` VARCHAR(64) NULL DEFAULT NULL
    COMMENT 'Migration provenance e.g. phase5_ce_migration';

ALTER TABLE `risk_control_effectiveness`
  ADD COLUMN IF NOT EXISTS `control_origin` VARCHAR(32) NULL DEFAULT NULL
    COMMENT 'Mirrors framework_controls.control_origin for fast risk scans';

CREATE TABLE IF NOT EXISTS `risk_synthetic_target_map` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `risk_id` INT NOT NULL COMMENT 'FK risks.id (internal)',
  `control_id` INT NOT NULL COMMENT 'FK framework_controls.id',
  `ce_target_l` DECIMAL(8,6) NULL DEFAULT NULL COMMENT 'Stored CE_target L at migration (audit)',
  `ce_target_i` DECIMAL(8,6) NULL DEFAULT NULL COMMENT 'Stored CE_target I at migration (audit)',
  `ce_applied_l` DECIMAL(8,6) NULL DEFAULT NULL COMMENT 'Planned OCE L written to RCE',
  `ce_applied_i` DECIMAL(8,6) NULL DEFAULT NULL COMMENT 'Planned OCE I written to RCE',
  `migration_source` VARCHAR(64) NOT NULL DEFAULT 'phase5_ce_migration',
  `created_by` INT NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_risk_synthetic_target` (`risk_id`),
  KEY `idx_synthetic_control_id` (`control_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
