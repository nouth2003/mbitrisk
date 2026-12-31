-- V2 risk scoring: risk-level direct exposure (impact axis only)
-- Applied by upgrade_from_20260736001() in includes/upgrade.php

ALTER TABLE `risk_scoring`
  ADD COLUMN `de_current` DECIMAL(5,4) NOT NULL DEFAULT 0.0000
    COMMENT 'V2 direct exposure current leg impact only (0-1)'
    AFTER `CLASSIC_impact`,
  ADD COLUMN `de_target` DECIMAL(5,4) NOT NULL DEFAULT 0.0000
    COMMENT 'V2 direct exposure target leg impact only (0-1)'
    AFTER `de_current`;

INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_v2_enabled', '0');
INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_v2_default_new', '0');
INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_v2_pilot_risk_ids', '');
INSERT IGNORE INTO `settings` (`name`, `value`) VALUES ('risk_scoring_explain_enabled', '1');
