-- LEG-P2-01: Additive M:N Legacy-Enterprise Control Mapping (Option C)
-- Supports 1:1, N:1 consolidation, 1:M decomposition, Maker-Checker SoD, and monotonic versioning.

CREATE TABLE IF NOT EXISTS `cm_legacy_enterprise_map` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `legacy_registry_id` BIGINT(20) UNSIGNED NOT NULL,
  `enterprise_control_id` INT(11) NOT NULL COMMENT 'FK to ce_control_library.id (exact signed INT(11))',
  `enterprise_control_version` INT(10) UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Snapshot of ce_control_library.version at proposal time',
  `mapping_type` ENUM('EQUIVALENT','PARTIAL','RELATED','REPLACED_BY') NOT NULL DEFAULT 'EQUIVALENT',
  `mapping_status` ENUM('PROPOSED','APPROVED','REJECTED','REVOKED') NOT NULL DEFAULT 'PROPOSED',
  `mapping_confidence` DECIMAL(5,4) NULL DEFAULT NULL COMMENT 'Optional 0.0000..1.0000 semantic confidence',
  `mapping_reason` TEXT NOT NULL COMMENT 'Mandatory business rationale',
  `maker_user_id` INT(10) UNSIGNED NOT NULL,
  `checker_user_id` INT(10) UNSIGNED NULL DEFAULT NULL,
  `approved_at` DATETIME NULL DEFAULT NULL,
  `revoked_by` INT(10) UNSIGNED NULL DEFAULT NULL,
  `revoked_at` DATETIME NULL DEFAULT NULL,
  `revocation_reason` TEXT NULL DEFAULT NULL,
  `effective_from` DATE NULL DEFAULT NULL,
  `effective_to` DATE NULL DEFAULT NULL,
  `version` INT(10) UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Monotonic mapping version per pair',
  `row_version` INT(10) UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Optimistic concurrency lock',
  `active_pair_key` VARCHAR(64) AS (
    CASE WHEN `mapping_status` IN ('PROPOSED','APPROVED')
         THEN CONCAT(`legacy_registry_id`, ':', `enterprise_control_id`)
         ELSE NULL
    END
  ) STORED,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_lem_active_pair` (`active_pair_key`),
  KEY `idx_lem_legacy_status` (`legacy_registry_id`, `mapping_status`),
  KEY `idx_lem_enterprise_status` (`enterprise_control_id`, `mapping_status`),
  KEY `idx_lem_maker` (`maker_user_id`),
  KEY `idx_lem_checker` (`checker_user_id`),
  CONSTRAINT `fk_lem_legacy_registry`
    FOREIGN KEY (`legacy_registry_id`) REFERENCES `cm_legacy_control_registry` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_lem_enterprise_control`
    FOREIGN KEY (`enterprise_control_id`) REFERENCES `ce_control_library` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_lem_sod` CHECK (`checker_user_id` IS NULL OR `checker_user_id` <> `maker_user_id`),
  CONSTRAINT `chk_lem_effective_dates` CHECK (`effective_to` IS NULL OR `effective_from` IS NULL OR `effective_to` >= `effective_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
