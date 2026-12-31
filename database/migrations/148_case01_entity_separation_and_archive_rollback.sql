-- Rollback for Migration 148: CASE-01 Entity Separation & Enterprise Family Membership Archive
-- Restores exact pre-archive ACTIVE status of archived cm_control_family_map rows before dropping additive schema.

-- 1. Restore archived Enterprise Control memberships to their exact prior ACTIVE state
UPDATE `cm_control_family_map` cfm
INNER JOIN `cm_control_family_enterprise_archive` arc ON arc.source_map_id = cfm.id
SET cfm.membership_status = arc.previous_membership_status,
    cfm.removed_at = NULL,
    cfm.removal_reason = NULL
WHERE arc.restored_at IS NULL
  AND arc.previous_membership_status = 'ACTIVE'
  AND cfm.membership_status = 'REMOVED';

-- 2. Drop additive CASE-01 tables
DROP TABLE IF EXISTS `cm_enterprise_security_control_map`;
DROP TABLE IF EXISTS `cm_control_family_enterprise_archive`;

-- 3. Drop additive Option C columns on ce_control_library
ALTER TABLE `ce_control_library`
  DROP INDEX IF EXISTS `idx_ce_lib_entity_hist`,
  DROP COLUMN IF EXISTS `historical_reason`,
  DROP COLUMN IF EXISTS `is_historical`;
