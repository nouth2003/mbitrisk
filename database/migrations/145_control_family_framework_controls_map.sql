-- =============================================================================
-- Migration 145 — Control Family <-> Control Measures (framework_controls) M:N Map
-- Additive & idempotent. Preserves cm_control_families & existing data.
-- Links Control Families directly to existing Control Measures (framework_controls)
-- without duplicating or deleting source controls.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `cm_control_family_framework_map` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `framework_control_id` INT(11) NOT NULL COMMENT 'FK to framework_controls.id (exact signed INT(11))',
    `membership_status` ENUM('ACTIVE','REMOVED') NOT NULL DEFAULT 'ACTIVE',
    `active_pair_key` VARCHAR(64) AS (
        CASE WHEN `membership_status` = 'ACTIVE'
             THEN CONCAT(`family_id`, ':', `framework_control_id`)
             ELSE NULL
        END
    ) STORED,
    `added_by` INT UNSIGNED NOT NULL,
    `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `removed_by` INT UNSIGNED NULL DEFAULT NULL,
    `removed_at` DATETIME NULL DEFAULT NULL,
    `removal_reason` TEXT NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cffm_active_pair` (`active_pair_key`),
    KEY `idx_cffm_family_status` (`family_id`, `membership_status`),
    KEY `idx_cffm_fc_status` (`framework_control_id`, `membership_status`),
    CONSTRAINT `fk_cffm_family`
        FOREIGN KEY (`family_id`) REFERENCES `cm_control_families` (`id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `fk_cffm_framework_control`
        FOREIGN KEY (`framework_control_id`) REFERENCES `framework_controls` (`id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
