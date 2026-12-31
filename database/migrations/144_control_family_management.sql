-- =============================================================================
-- Migration 144 — Control Family Management & Enterprise Control Membership (R7-W9)
-- Authorized Scope: Dev/Test Only (mbrisk_test123)
-- Additive & idempotent. Zero modifications to existing tables or CE/OCE engine.
-- =============================================================================

-- 1. Authoritative Control Family Registry
CREATE TABLE IF NOT EXISTS `cm_control_families` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_code` VARCHAR(64) NOT NULL,
    `family_name` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `lifecycle_status` ENUM('active','inactive','archived') NOT NULL DEFAULT 'active',
    `owner_team_id` INT UNSIGNED NULL,
    `owner_user_id` INT UNSIGNED NULL,
    `display_order` INT NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NULL,
    `updated_by` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    `row_version` INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cm_cf_code` (`family_code`),
    KEY `idx_cm_cf_status` (`lifecycle_status`, `display_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Authoritative M:N Enterprise Control <-> Control Family Membership
-- Uses STORED generated active_pair_key (matching cm_legacy_enterprise_map)
-- to guarantee zero duplicate ACTIVE memberships even under concurrent import,
-- while retaining full REMOVED historical audit rows.
CREATE TABLE IF NOT EXISTS `cm_control_family_map` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `enterprise_control_id` INT(11) NOT NULL COMMENT 'FK to ce_control_library.id (exact signed INT(11))',
    `membership_status` ENUM('ACTIVE','REMOVED') NOT NULL DEFAULT 'ACTIVE',
    `active_pair_key` VARCHAR(64) AS (
        CASE WHEN `membership_status` = 'ACTIVE'
             THEN CONCAT(`family_id`, ':', `enterprise_control_id`)
             ELSE NULL
        END
    ) STORED,
    `added_by` INT UNSIGNED NOT NULL,
    `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `removed_by` INT UNSIGNED NULL DEFAULT NULL,
    `removed_at` DATETIME NULL DEFAULT NULL,
    `removal_reason` TEXT NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cfm_active_pair` (`active_pair_key`),
    KEY `idx_cfm_family_status` (`family_id`, `membership_status`),
    KEY `idx_cfm_control_status` (`enterprise_control_id`, `membership_status`),
    CONSTRAINT `fk_cfm_family`
        FOREIGN KEY (`family_id`) REFERENCES `cm_control_families` (`id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `fk_cfm_control`
        FOREIGN KEY (`enterprise_control_id`) REFERENCES `ce_control_library` (`id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Additive Feature Flag for <1s UI Rollback
INSERT IGNORE INTO `settings` (`name`, `value`) VALUES
    ('gov_control_family_ui_enabled', '1');
