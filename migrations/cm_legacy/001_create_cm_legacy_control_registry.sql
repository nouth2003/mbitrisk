-- LEG-P2-01: Additive Legacy Control Registry (Option C)
-- Non-destructive overlay on framework_controls.id (exact signed INT(11)).
-- Excludes cm_bridge rows (CHECK is_cm_bridge = 0).

CREATE TABLE IF NOT EXISTS `cm_legacy_control_registry` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `framework_control_id` INT(11) NOT NULL COMMENT 'FK to framework_controls.id (exact signed INT(11))',
  `source_type` ENUM('IMPORTED','SYNTHETIC','MANUAL','OTHER') NOT NULL DEFAULT 'OTHER',
  `source_reference` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Parsed origin reference (e.g. Risk #2013 or external ref)',
  `source_batch_id` VARCHAR(64) NULL DEFAULT NULL COMMENT 'Import batch identifier if known',
  `source_file_name` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Original import filename if known',
  `source_created_by` INT(11) NULL DEFAULT NULL COMMENT 'Original creator user ID if verifiable',
  `source_created_at` DATETIME NULL DEFAULT NULL COMMENT 'Copied from framework_controls.submission_date',
  `classification` ENUM('BUSINESS','PLACEHOLDER','TECHNICAL','UNKNOWN') NOT NULL DEFAULT 'UNKNOWN',
  `lifecycle_status` ENUM('ACTIVE','ARCHIVED','REVIEW_REQUIRED','RETIRED') NOT NULL DEFAULT 'REVIEW_REQUIRED',
  `governance_status` ENUM('NOT_READY','REVIEWED','APPROVED') NOT NULL DEFAULT 'NOT_READY',
  `mapping_eligible` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 only for substantive BUSINESS controls; 0 for PLACEHOLDER/TECHNICAL',
  `scope_type` ENUM('GLOBAL','CENTER','TEAM','UNASSIGNED') NOT NULL DEFAULT 'UNASSIGNED',
  `scope_id` INT(11) NULL DEFAULT NULL COMMENT 'center_id when CENTER, team_id when TEAM, NULL when GLOBAL/UNASSIGNED',
  `scope_resolution_method` ENUM('VERIFIED_RISK','VERIFIED_OWNER','GOVERNANCE_ASSIGNED','UNRESOLVED') NOT NULL DEFAULT 'UNRESOLVED',
  `duplicate_group_key` CHAR(64) NULL DEFAULT NULL COMMENT 'SHA-256 of normalized short_name for duplicate clustering',
  `is_cm_bridge` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Must always be 0; cm_bridge rows excluded from registry',
  `provenance_json` LONGTEXT NULL DEFAULT NULL COMMENT 'Immutable JSON snapshot of original flags',
  `row_version` INT(10) UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Optimistic concurrency lock',
  `created_by` INT(10) UNSIGNED NULL DEFAULT NULL,
  `updated_by` INT(10) UNSIGNED NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_lcr_framework_control` (`framework_control_id`),
  KEY `idx_lcr_classification_lifecycle` (`classification`, `lifecycle_status`),
  KEY `idx_lcr_source_type` (`source_type`),
  KEY `idx_lcr_scope` (`scope_type`, `scope_id`),
  KEY `idx_lcr_dup_group` (`duplicate_group_key`),
  KEY `idx_lcr_mapping_eligible` (`mapping_eligible`, `governance_status`),
  CONSTRAINT `fk_lcr_framework_control`
    FOREIGN KEY (`framework_control_id`) REFERENCES `framework_controls` (`id`)
    ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_lcr_not_bridge` CHECK (`is_cm_bridge` = 0),
  CONSTRAINT `chk_lcr_scope_consistency` CHECK (
    (`scope_type` IN ('GLOBAL','UNASSIGNED') AND `scope_id` IS NULL)
    OR (`scope_type` IN ('CENTER','TEAM') AND `scope_id` IS NOT NULL AND `scope_id` > 0)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
