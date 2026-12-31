-- Migration: 20261222_opt01_fctm_control_id_index.sql
-- Purpose: OPT-01 — Add composite index (control_id, control_type_id) on framework_control_type_mappings
--          to eliminate full-table-scan Block Nested Loop joins in Governance Legacy Control queries.
-- Rollback: ALTER TABLE `framework_control_type_mappings` DROP INDEX `idx_fctm_control_type`;

SET @idx_exists := (
    SELECT COUNT(1)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'framework_control_type_mappings'
      AND INDEX_NAME = 'idx_fctm_control_type'
);

SET @ddl := IF(
    @idx_exists = 0,
    'ALTER TABLE `framework_control_type_mappings` ADD INDEX `idx_fctm_control_type` (`control_id`, `control_type_id`)',
    'SELECT 1 AS idx_fctm_control_type_already_exists'
);

PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
