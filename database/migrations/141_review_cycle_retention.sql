-- Migration 141: Review Cycle archival/retention (G4-R Package 1)
-- Additive only. No existing snapshot, cycle, log, or approval row is modified.
-- No foreign-key/cascade behavior is changed in this migration.

CREATE TABLE IF NOT EXISTS `review_cycle_archive_operation` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `operation_id` VARCHAR(64) NOT NULL,
    `cycle_id` INT(11) NOT NULL,
    `action` VARCHAR(32) NOT NULL,
    `actor_user_id` INT(11) NOT NULL DEFAULT 0,
    `reason` VARCHAR(128) NOT NULL DEFAULT '',
    `source_status` VARCHAR(32) NULL,
    `snapshot_count` INT(11) NOT NULL DEFAULT 0,
    `log_count` INT(11) NOT NULL DEFAULT 0,
    `approval_count` INT(11) NOT NULL DEFAULT 0,
    `status` ENUM('in_progress','verified','completed','failed') NOT NULL DEFAULT 'in_progress',
    `error_text` TEXT NULL,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_rcop_operation` (`operation_id`),
    KEY `idx_rcop_cycle` (`cycle_id`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `risk_review_cycle_archive` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `original_cycle_id` INT(11) NOT NULL,
    `cycle_name` VARCHAR(255) NULL,
    `year` YEAR(4) NOT NULL,
    `center_id` INT(11) NOT NULL,
    `center_name` VARCHAR(255) NOT NULL,
    `frameworks` LONGTEXT NULL,
    `status` ENUM('Draft','Submitted','Level1 Reviewing','Waiting Level2','Approved','Rejected') NOT NULL,
    `current_approval_level` INT(11) NULL,
    `created_by_user_id` INT(11) NOT NULL,
    `created_by_username` VARCHAR(100) NOT NULL,
    `created_by_role` VARCHAR(100) NULL,
    `created_at` DATETIME NOT NULL,
    `approved_by_user_id` INT(11) NULL,
    `approved_by_username` VARCHAR(100) NULL,
    `approved_by_role` VARCHAR(100) NULL,
    `approved_at` DATETIME NULL,
    `submitted_at` DATETIME NULL,
    `submitted_by` INT(11) NULL,
    `approval_comment` TEXT NULL,
    `operation_id` VARCHAR(64) NOT NULL,
    `archived_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `archived_by` INT(11) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_rrca_original_cycle` (`original_cycle_id`),
    KEY `idx_rrca_operation` (`operation_id`),
    KEY `idx_rrca_cycle_date` (`original_cycle_id`, `archived_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `risk_review_cycle_log_archive` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `original_log_id` INT(11) NOT NULL,
    `review_cycle_id` INT(11) NOT NULL,
    `action` VARCHAR(100) NOT NULL,
    `description` TEXT NULL,
    `user_id` INT(11) NOT NULL,
    `username` VARCHAR(100) NOT NULL,
    `role` VARCHAR(100) NULL,
    `ip_address` VARCHAR(45) NULL,
    `user_agent` TEXT NULL,
    `previous_status` VARCHAR(32) NULL,
    `new_status` VARCHAR(32) NULL,
    `original_operation_id` VARCHAR(64) NULL,
    `source_created_at` DATETIME NOT NULL,
    `operation_id` VARCHAR(64) NOT NULL,
    `archived_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `archived_by` INT(11) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_rrcla_original_log` (`original_log_id`),
    KEY `idx_rrcla_cycle_date` (`review_cycle_id`, `archived_at`),
    KEY `idx_rrcla_operation` (`operation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `review_cycle_risk_approval_archive` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `original_approval_id` INT(11) NOT NULL,
    `review_cycle_id` INT(11) NOT NULL,
    `risk_id` INT(11) NOT NULL,
    `approval_level` INT(11) NOT NULL,
    `reviewer_id` INT(11) NOT NULL,
    `status` ENUM('Pending','Approved','Rejected') NOT NULL,
    `comment` TEXT NULL,
    `reviewed_at` DATETIME NULL,
    `source_created_at` DATETIME NOT NULL,
    `created_by` INT(11) NOT NULL,
    `operation_id` VARCHAR(64) NOT NULL,
    `archived_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `archived_by` INT(11) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_rcraa_original_approval` (`original_approval_id`),
    KEY `idx_rcraa_cycle_date` (`review_cycle_id`, `archived_at`),
    KEY `idx_rcraa_risk_date` (`risk_id`, `archived_at`),
    KEY `idx_rcraa_operation` (`operation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `risk_review_cycle_logs`
    ADD COLUMN `operation_id` VARCHAR(64) NULL AFTER `user_agent`,
    ADD COLUMN `previous_status` VARCHAR(32) NULL AFTER `operation_id`,
    ADD COLUMN `new_status` VARCHAR(32) NULL AFTER `previous_status`,
    ADD KEY `idx_rrcl_operation_id` (`operation_id`);

ALTER TABLE `risk_review_snapshot_archive`
    ADD KEY `idx_rrsa_operation_id` (`operation_id`);
