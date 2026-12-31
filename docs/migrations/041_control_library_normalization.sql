-- P3 Control Library Normalization (soft-compat)
-- Physical SSOT remains framework_controls (definition/DE) + risk_control_effectiveness (instance/OCE).
-- Semantic views + conflict/id-map tables support enterprise analytics and migration tooling.
-- DOES NOT move data or change scoring math; risk scores stay unchanged.

CREATE TABLE IF NOT EXISTS `control_definition_id_map` (
  `old_control_id` INT NOT NULL COMMENT 'Legacy framework_controls.id',
  `control_definition_id` INT NOT NULL COMMENT 'Canonical definition id (same as framework_controls.id in soft-compat)',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`old_control_id`),
  KEY `idx_cdim_definition` (`control_definition_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `control_definition_de_conflicts` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `control_definition_id` INT NOT NULL,
  `existing_de` DECIMAL(8,4) NOT NULL,
  `incoming_de` DECIMAL(8,4) NOT NULL,
  `message` VARCHAR(512) NOT NULL DEFAULT '',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cddc_definition` (`control_definition_id`),
  KEY `idx_cddc_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Identity seed: each live control maps to itself (preserves IDs).
INSERT IGNORE INTO `control_definition_id_map` (`old_control_id`, `control_definition_id`)
SELECT `id`, `id` FROM `framework_controls` WHERE `deleted` = 0;

-- Semantic views (MySQL: CREATE OR REPLACE VIEW)
CREATE OR REPLACE VIEW `control_definitions` AS
SELECT
  fc.`id` AS `id`,
  fc.`short_name` AS `name`,
  fc.`description` AS `description`,
  fc.`control_owner` AS `owner`,
  fc.`ce_design_percent` AS `design_effectiveness`,
  fc.`submission_date` AS `created_at`,
  fc.`id` AS `framework_control_id`
FROM `framework_controls` fc
WHERE fc.`deleted` = 0;

CREATE OR REPLACE VIEW `risk_control_instances` AS
SELECT
  rce.`id` AS `id`,
  rce.`risk_id` AS `risk_id`,
  rce.`control_id` AS `control_definition_id`,
  rce.`status` AS `status`,
  rce.`effectiveness_likelihood` AS `effectiveness_likelihood`,
  rce.`effectiveness_impact` AS `effectiveness_impact`,
  rce.`created_at` AS `created_at`,
  rce.`updated_at` AS `updated_at`
FROM `risk_control_effectiveness` rce
WHERE rce.`control_id` IS NOT NULL AND rce.`control_id` > 0;
