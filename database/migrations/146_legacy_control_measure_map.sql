-- =============================================================================
-- Migration 146 — Legacy Security Control <-> Control Measure M:N Mapping
-- Initiative: MBIT-GOV-CM-UI-REALIGNMENT-R1
-- Authorized Scope: Test Environment ONLY (mbrisk_test123)
-- Additive & idempotent. Zero modifications to framework_controls,
-- ce_control_library, cm_control_measure_map, cm_measure_catalog, or CE/OCE.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `cm_legacy_control_measure_map` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `framework_control_id` INT(11) NOT NULL COMMENT 'FK to framework_controls.id (Legacy Security Control)',
    `measure_id` INT(10) UNSIGNED NOT NULL COMMENT 'FK to cm_measure_catalog.id (Approved Control Measure)',
    `source_type` ENUM('LEGACY_CONTROL') NOT NULL DEFAULT 'LEGACY_CONTROL' COMMENT 'Explicit target discriminator',
    `membership_status` ENUM('ACTIVE','REMOVED') NOT NULL DEFAULT 'ACTIVE',
    `active_pair_key` VARCHAR(64) AS (
        CASE WHEN `membership_status` = 'ACTIVE'
             THEN CONCAT(`framework_control_id`, ':', `measure_id`)
             ELSE NULL
        END
    ) STORED,
    `display_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `criticality` ENUM('normal','high','critical') NOT NULL DEFAULT 'normal',
    `is_mandatory` TINYINT(1) NOT NULL DEFAULT 1,
    `notes` TEXT NULL DEFAULT NULL,
    `added_by` INT UNSIGNED NOT NULL,
    `added_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `removed_by` INT UNSIGNED NULL DEFAULT NULL,
    `removed_at` DATETIME NULL DEFAULT NULL,
    `removal_reason` TEXT NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lcm_active_pair` (`active_pair_key`),
    KEY `idx_lcm_fc_status` (`framework_control_id`, `membership_status`),
    KEY `idx_lcm_measure_status` (`measure_id`, `membership_status`),
    CONSTRAINT `fk_lcm_framework_control`
        FOREIGN KEY (`framework_control_id`) REFERENCES `framework_controls` (`id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `fk_lcm_measure`
        FOREIGN KEY (`measure_id`) REFERENCES `cm_measure_catalog` (`id`)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
