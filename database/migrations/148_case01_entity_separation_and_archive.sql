-- Migration 148: CASE-01 Enterprise Control & Security Control Entity Separation
-- Authorized Decisions: DEC-CM01-01, DEC-CM01-02, DEC-CM01-03 (Option C), DEC-CM01-04, DEC-CM01-05
-- Strictly additive, reversible, zero hard deletes, zero modification to Risk or CE/OCE data.

-- 1. Option C (DEC-CM01-03): Explicit historical boundary on ce_control_library
ALTER TABLE `ce_control_library`
  ADD COLUMN IF NOT EXISTS `is_historical` TINYINT(1) NOT NULL DEFAULT 0 AFTER `control_entity_type`,
  ADD COLUMN IF NOT EXISTS `historical_reason` VARCHAR(255) DEFAULT NULL AFTER `is_historical`,
  ADD INDEX IF NOT EXISTS `idx_ce_lib_entity_hist` (`control_entity_type`, `is_historical`, `status`, `approval_status`);

-- Mark the 3 old Security Controls (#101 SC-000001, #102 SC-000002, #103 SC-000003) as historical (Option C).
-- Preserves original IDs, codes, status, approval_status, provenance, audit history, and 35 Measure associations.
UPDATE `ce_control_library`
SET `is_historical` = 1,
    `historical_reason` = 'DEC-CM01-03 Option C: Retained as historical Security Control record'
WHERE `id` IN (101, 102, 103)
  AND `control_entity_type` = 'SECURITY_CONTROL'
  AND `is_historical` = 0;

-- 2. DEC-CM01-02: Reversible archive snapshot table for Enterprise Control memberships in cm_control_family_map
CREATE TABLE IF NOT EXISTS `cm_control_family_enterprise_archive` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `source_map_id` BIGINT(20) UNSIGNED NOT NULL COMMENT 'FK to cm_control_family_map.id',
  `family_id` INT(10) UNSIGNED NOT NULL,
  `enterprise_control_id` INT(11) NOT NULL,
  `previous_membership_status` ENUM('ACTIVE','REMOVED') NOT NULL DEFAULT 'ACTIVE',
  `original_added_by` INT(10) UNSIGNED NOT NULL,
  `original_added_at` DATETIME NOT NULL,
  `archive_batch_id` VARCHAR(64) NOT NULL DEFAULT 'CASE-01-DEC-CM01-02',
  `archive_reason` TEXT NOT NULL,
  `archived_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  `restored_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cfea_source_map` (`source_map_id`),
  KEY `idx_cfea_family` (`family_id`),
  KEY `idx_cfea_control` (`enterprise_control_id`),
  CONSTRAINT `fk_cfea_map` FOREIGN KEY (`source_map_id`) REFERENCES `cm_control_family_map` (`id`),
  CONSTRAINT `fk_cfea_family` FOREIGN KEY (`family_id`) REFERENCES `cm_control_families` (`id`),
  CONSTRAINT `fk_cfea_control` FOREIGN KEY (`enterprise_control_id`) REFERENCES `ce_control_library` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Snapshot all currently ACTIVE ENTERPRISE_CONTROL memberships in cm_control_family_map (38 rows in prod)
INSERT IGNORE INTO `cm_control_family_enterprise_archive`
  (`source_map_id`, `family_id`, `enterprise_control_id`, `previous_membership_status`,
   `original_added_by`, `original_added_at`, `archive_batch_id`, `archive_reason`)
SELECT
  cfm.id, cfm.family_id, cfm.enterprise_control_id, cfm.membership_status,
  cfm.added_by, cfm.added_at, 'CASE-01-DEC-CM01-02',
  'DEC-CM01-02: Archived Enterprise Control Family membership (CASE-01)'
FROM `cm_control_family_map` cfm
INNER JOIN `ce_control_library` cl ON cl.id = cfm.enterprise_control_id
WHERE cl.control_entity_type = 'ENTERPRISE_CONTROL'
  AND cfm.membership_status = 'ACTIVE';

-- Soft-archive snapshotted Enterprise Control memberships (zero physical deletion)
UPDATE `cm_control_family_map` cfm
INNER JOIN `cm_control_family_enterprise_archive` arc ON arc.source_map_id = cfm.id
SET cfm.membership_status = 'REMOVED',
    cfm.removed_at = COALESCE(cfm.removed_at, arc.archived_at),
    cfm.removal_reason = COALESCE(cfm.removal_reason, arc.archive_reason)
WHERE cfm.membership_status = 'ACTIVE'
  AND arc.restored_at IS NULL;

-- 3. DEC-CM01-05: Minimal many-to-many schema boundary (Enterprise Control <-> Security Control)
-- Schema boundary ONLY; full mapping workflow & UI belong to CASE 04.
CREATE TABLE IF NOT EXISTS `cm_enterprise_security_control_map` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `enterprise_control_id` INT(11) NOT NULL COMMENT 'FK to ce_control_library.id (ENTERPRISE_CONTROL)',
  `security_control_id` INT(11) NOT NULL COMMENT 'FK to ce_control_library.id (SECURITY_CONTROL)',
  `mapping_status` ENUM('ACTIVE','REMOVED') NOT NULL DEFAULT 'ACTIVE',
  `active_pair_key` VARCHAR(64) GENERATED ALWAYS AS (
    CASE WHEN `mapping_status` = 'ACTIVE'
         THEN CONCAT(`enterprise_control_id`, ':', `security_control_id`)
         ELSE NULL END
  ) STORED,
  `created_by` INT(10) UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  `removed_by` INT(10) UNSIGNED DEFAULT NULL,
  `removed_at` DATETIME DEFAULT NULL,
  `removal_reason` TEXT DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_escm_active_pair` (`active_pair_key`),
  KEY `idx_escm_ent_status` (`enterprise_control_id`, `mapping_status`),
  KEY `idx_escm_sec_status` (`security_control_id`, `mapping_status`),
  CONSTRAINT `fk_escm_enterprise` FOREIGN KEY (`enterprise_control_id`) REFERENCES `ce_control_library` (`id`),
  CONSTRAINT `fk_escm_security` FOREIGN KEY (`security_control_id`) REFERENCES `ce_control_library` (`id`),
  CONSTRAINT `chk_escm_distinct` CHECK (`enterprise_control_id` <> `security_control_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
