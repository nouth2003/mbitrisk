-- Duplicate Risk traceability.
-- Adds duplicated_from_risk_id + duplicated_at to risks so a duplicated risk
-- can be traced back to its source risk. The source risk is never modified.
--
-- Applied via upgrade_from_20260789001() or manually on MySQL 8+.

ALTER TABLE `risks`
  ADD COLUMN IF NOT EXISTS `duplicated_from_risk_id` INT(11) NULL DEFAULT NULL
    COMMENT 'Source risk (risks.id) this risk was duplicated from. NULL = not a duplicate',
  ADD COLUMN IF NOT EXISTS `duplicated_at` DATETIME NULL DEFAULT NULL
    COMMENT 'When this risk was created via Duplicate Risk';

ALTER TABLE `risks`
  ADD INDEX IF NOT EXISTS `idx_risks_duplicated_from` (`duplicated_from_risk_id`);