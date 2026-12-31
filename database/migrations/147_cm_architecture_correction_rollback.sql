-- Rollback for Migration 147: MBIT Control Management Architecture Correction
-- Strictly additive rollback: preserves framework_controls, cm_legacy_control_registry,
-- cm_measure_catalog, cm_control_measure_map, cm_audit_log, risks, and CE/OCE data.

DROP TABLE IF EXISTS `cm_measure_source_map`;

ALTER TABLE `cm_control_measure_map`
  DROP INDEX IF EXISTS `uq_cmm_active_pair`,
  DROP INDEX IF EXISTS `idx_cmm_ctrl_status`,
  DROP INDEX IF EXISTS `idx_cmm_measure_status`,
  DROP COLUMN IF EXISTS `removal_reason`,
  DROP COLUMN IF EXISTS `removed_at`,
  DROP COLUMN IF EXISTS `removed_by`,
  DROP COLUMN IF EXISTS `active_pair_key`,
  DROP COLUMN IF EXISTS `membership_status`;

ALTER TABLE `cm_measure_catalog`
  DROP INDEX IF EXISTS `idx_cm_mc_origin_status`,
  DROP COLUMN IF EXISTS `source_origin`;

ALTER TABLE `ce_control_library`
  DROP INDEX IF EXISTS `idx_ce_lib_entity_status`,
  DROP COLUMN IF EXISTS `control_entity_type`;
