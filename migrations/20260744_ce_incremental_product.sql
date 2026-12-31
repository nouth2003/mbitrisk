-- 20260744-001 — O(1) CE product aggregation on risk_scoring
-- Run via admin/upgrade.php or scripts/run_db_upgrade_cli.php

ALTER TABLE `risk_scoring`
    ADD COLUMN IF NOT EXISTS `product_l` DOUBLE NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS `product_i` DOUBLE NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS `control_count` INT NOT NULL DEFAULT 0;

INSERT INTO `settings` (`name`, `value`)
VALUES ('ce_incremental_product_enabled', '1')
ON DUPLICATE KEY UPDATE `value` = '1';
