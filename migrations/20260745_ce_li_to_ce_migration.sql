-- 20260745-001 — L/I → CE migration flag (Option A pseudo control)
-- Run data migration via: php scripts/run_li_to_ce_migration.php

ALTER TABLE `risk_scoring`
    ADD COLUMN IF NOT EXISTS `ce_migrated` TINYINT(1) NOT NULL DEFAULT 0;

INSERT INTO `settings` (`name`, `value`)
VALUES ('ce_li_to_ce_migration_complete', '0')
ON DUPLICATE KEY UPDATE `name` = `name`;
