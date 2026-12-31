-- Rollback for migration 141 (additive review-cycle retention objects).
-- WARNING: dropping archive tables discards any archive rows created after
-- implementation. Export/verify archive contents before running in any shared DB.

DROP TABLE IF EXISTS `review_cycle_risk_approval_archive`;
DROP TABLE IF EXISTS `risk_review_cycle_log_archive`;
DROP TABLE IF EXISTS `risk_review_cycle_archive`;
DROP TABLE IF EXISTS `review_cycle_archive_operation`;

ALTER TABLE `risk_review_cycle_logs`
    DROP INDEX `idx_rrcl_operation_id`,
    DROP COLUMN `operation_id`,
    DROP COLUMN `previous_status`,
    DROP COLUMN `new_status`;

ALTER TABLE `risk_review_snapshot_archive`
    DROP INDEX `idx_rrsa_operation_id`;
