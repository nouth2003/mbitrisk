-- Reports performance: denormalized risk score columns + chart cache
-- Applied by upgrade_from_20260788001() in includes/upgrade.php (20260788-001 → 20260789-001)
-- Manual apply: php scripts/apply_migration_043_reports_precomputed.php
--
-- These columns are a READ CACHE for reporting/list UIs.
-- Authoritative SSOT remains get_risk_scores() → risk_scoring (+ CE pipeline).
-- Reports READ path uses these columns (no runtime get_risk_scores per row).
-- SSOT at read time only when ?debug_recompute=1 (validation).
-- Existing current_risk_cached / target_risk_cached / score_last_calculated_at are kept
-- and stay in sync for backward compatibility.
--
-- See: docs/risk-management/REPORTS_PERFORMANCE_PRECOMPUTED_SCORES.md
--
-- Upgrade PHP checks field_exists_in_table / SHOW INDEX before applying each statement.

ALTER TABLE `risks`
    ADD COLUMN `risk_score_current` DOUBLE NULL DEFAULT NULL
        COMMENT 'Cached current (residual-with-controls) score from SSOT',
    ADD COLUMN `risk_score_residual` DOUBLE NULL DEFAULT NULL
        COMMENT 'Cached residual score (CE current leg; mirrors risk_score_current)',
    ADD COLUMN `risk_score_target` DOUBLE NULL DEFAULT NULL
        COMMENT 'Cached target score from SSOT',
    ADD COLUMN `ce_total_l` DOUBLE NULL DEFAULT NULL
        COMMENT 'Cached CE_total_L (current axis, 0..1)',
    ADD COLUMN `ce_total_i` DOUBLE NULL DEFAULT NULL
        COMMENT 'Cached CE_total_I (current axis, 0..1)',
    ADD COLUMN `last_calculated_at` DATETIME NULL DEFAULT NULL
        COMMENT 'When risk_score_* / ce_total_* were last written';

-- Backfill from existing Phase-1 cache columns when present (run after columns exist)
-- UPDATE risks SET ... is applied by the upgrade function after column creation.

CREATE TABLE IF NOT EXISTS `risk_report_cache` (
    `cache_key` VARCHAR(50) NOT NULL,
    `data_json` MEDIUMTEXT NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`cache_key`),
    KEY `idx_risk_report_cache_updated_at` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Indexes for reports list / distribution queries
-- Note: SimpleRisk stores category FK as risks.category (not category_id).
CREATE INDEX `idx_risk_score_current` ON `risks` (`risk_score_current`);
CREATE INDEX `idx_risk_status` ON `risks` (`status`);
CREATE INDEX `idx_risk_category` ON `risks` (`category`);
CREATE INDEX `idx_risk_last_calculated_at` ON `risks` (`last_calculated_at`);
