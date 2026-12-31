-- Control Lifecycle Implementation Pack
-- Maps spec "controls" → framework_controls (definition layer)
-- Maps spec "risk_control_effectiveness" → existing application layer (extended)

ALTER TABLE `framework_controls`
  ADD COLUMN IF NOT EXISTS `lifecycle_status` ENUM('draft','active','deprecated') NOT NULL DEFAULT 'active',
  ADD COLUMN IF NOT EXISTS `governance_ready` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `completeness_score` INT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `definition_source` ENUM('manual','quick_create','imported') NOT NULL DEFAULT 'manual',
  ADD COLUMN IF NOT EXISTS `evidence_required` TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE `risk_control_effectiveness`
  ADD COLUMN IF NOT EXISTS `last_assessed_by` INT NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `last_assessed_at` DATETIME NULL DEFAULT NULL;

-- Note: MySQL < 8 may not support IF NOT EXISTS on ADD COLUMN; use upgrade_from_20260742001() in includes/upgrade.php.
