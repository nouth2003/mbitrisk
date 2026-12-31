-- Migration 147: MBIT Control Management Architecture Correction (MBIT-CM-IMPLEMENTATION-R1)
-- Strictly additive, reversible, zero mutation of framework_controls, cm_legacy_control_registry,
-- cm_audit_log, risks, or CE/OCE tables. MariaDB 10.11 compatible.

-- M1: Explicit entity discriminator on ce_control_library (DEC-ARCH-01)
ALTER TABLE `ce_control_library`
  ADD COLUMN IF NOT EXISTS `control_entity_type` ENUM('ENTERPRISE_CONTROL','SECURITY_CONTROL')
    NOT NULL DEFAULT 'ENTERPRISE_CONTROL' AFTER `control_type`,
  ADD INDEX IF NOT EXISTS `idx_ce_lib_entity_status` (`control_entity_type`, `status`, `approval_status`);

-- Deterministic classification: SC-* -> SECURITY_CONTROL; ISO27001-* remain ENTERPRISE_CONTROL
UPDATE `ce_control_library`
SET `control_entity_type` = 'SECURITY_CONTROL'
WHERE `control_id` LIKE 'SC-%'
  AND `control_entity_type` <> 'SECURITY_CONTROL';

-- M2: Source origin discriminator on cm_measure_catalog (DEC-ARCH-02 Option B)
ALTER TABLE `cm_measure_catalog`
  ADD COLUMN IF NOT EXISTS `source_origin` ENUM('CATALOG','LEGACY_CONTROL')
    NOT NULL DEFAULT 'CATALOG' AFTER `measure_name`,
  ADD INDEX IF NOT EXISTS `idx_cm_mc_origin_status` (`source_origin`, `lifecycle_status`);

-- M3: 1:1 Provenance bridge linking cm_measure_catalog <-> framework_controls <-> cm_legacy_control_registry
CREATE TABLE IF NOT EXISTS `cm_measure_source_map` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `measure_id` INT(10) UNSIGNED NOT NULL COMMENT '1:1 FK to cm_measure_catalog.id',
  `source_framework_control_id` INT(11) NOT NULL COMMENT '1:1 FK to canonical framework_controls.id (exact signed INT(11))',
  `source_legacy_registry_id` BIGINT(20) UNSIGNED NOT NULL COMMENT '1:1 FK to cm_legacy_control_registry.id',
  `source_control_number` VARCHAR(100) DEFAULT NULL COMMENT 'Original framework_controls.control_number at bind time',
  `duplicate_group_key` CHAR(64) DEFAULT NULL COMMENT 'Copied from cm_legacy_control_registry.duplicate_group_key for alias/dedup traceability',
  `source_snapshot_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`source_snapshot_json`)),
  `sync_mode` ENUM('LIVE_OVERLAY','SNAPSHOT') NOT NULL DEFAULT 'LIVE_OVERLAY',
  `bound_by` INT(10) UNSIGNED NOT NULL,
  `bound_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_msm_measure` (`measure_id`),
  UNIQUE KEY `uq_msm_fc` (`source_framework_control_id`),
  UNIQUE KEY `uq_msm_lcr` (`source_legacy_registry_id`),
  KEY `idx_msm_source_code` (`source_control_number`),
  KEY `idx_msm_dup_group` (`duplicate_group_key`),
  CONSTRAINT `fk_msm_measure` FOREIGN KEY (`measure_id`) REFERENCES `cm_measure_catalog` (`id`),
  CONSTRAINT `fk_msm_fc` FOREIGN KEY (`source_framework_control_id`) REFERENCES `framework_controls` (`id`),
  CONSTRAINT `fk_msm_lcr` FOREIGN KEY (`source_legacy_registry_id`) REFERENCES `cm_legacy_control_registry` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- M4: Association lifecycle hardening on cm_control_measure_map (R4 Remove/Re-Import)
ALTER TABLE `cm_control_measure_map`
  ADD COLUMN IF NOT EXISTS `membership_status` ENUM('ACTIVE','REMOVED') NOT NULL DEFAULT 'ACTIVE' AFTER `version`,
  ADD COLUMN IF NOT EXISTS `active_pair_key` VARCHAR(64) GENERATED ALWAYS AS (
    CASE WHEN `membership_status` = 'ACTIVE'
         THEN CONCAT(`library_control_id`, ':', `measure_id`)
         ELSE NULL END
  ) STORED AFTER `membership_status`,
  ADD COLUMN IF NOT EXISTS `removed_by` INT(10) UNSIGNED DEFAULT NULL AFTER `created_by`,
  ADD COLUMN IF NOT EXISTS `removed_at` DATETIME DEFAULT NULL AFTER `removed_by`,
  ADD COLUMN IF NOT EXISTS `removal_reason` TEXT DEFAULT NULL AFTER `removed_at`;

-- Backfill pre-migration expired rows before adding unique active-pair index
UPDATE `cm_control_measure_map`
SET `membership_status` = 'REMOVED',
    `removed_at` = COALESCE(`updated_at`, NOW()),
    `removal_reason` = COALESCE(`removal_reason`, 'Backfilled from pre-migration expired effective_to')
WHERE `effective_to` IS NOT NULL
  AND `effective_to` < CURDATE()
  AND `membership_status` = 'ACTIVE';

ALTER TABLE `cm_control_measure_map`
  ADD UNIQUE INDEX IF NOT EXISTS `uq_cmm_active_pair` (`active_pair_key`),
  ADD INDEX IF NOT EXISTS `idx_cmm_ctrl_status` (`library_control_id`, `membership_status`),
  ADD INDEX IF NOT EXISTS `idx_cmm_measure_status` (`measure_id`, `membership_status`);
