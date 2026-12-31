-- 125: Remove legacy delete-review-cycle permission family (Phase 3 — Legacy Cleanup)
--
-- Full-catalog audit classified `review_cycle_delete` as LEGACY (Category C) and
-- `review_cycle.delete` as an ALIAS source pointing to it (Category E). Neither has
-- any authorization usage:
--   * No authorization gate uses either key. The delete-review-cycles page
--     (governance/delete_all_review_cycles.php) is gated by require_admin, not by
--     a permission.
--   * No code calls rbac_can('review_cycle.delete').
--   * Both are held only by GLOBAL_ADMIN (is_system_admin=1 → short-circuited),
--     so removal does not change any effective permission set.
--   * Neither is grouped, neither is in SoD rules.
--
-- Because the alias target (review_cycle_delete) is removed, the alias source
-- (review_cycle.delete) is also removed and the RBAC_UNIFIED_PERMISSION_ALIASES
-- entry is deleted so every remaining alias target exists in the catalog.
-- config.php CENTER_DIRECTOR allowlist references to both keys are removed in the
-- same change.
--
-- Idempotent: safe to run twice.

-- ---------------------------------------------------------------------------
-- 1. Backup the affected rows (restore point).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `permissions_backup_125` LIKE `permissions`;
INSERT IGNORE INTO `permissions_backup_125`
SELECT p.* FROM permissions p WHERE p.`key` IN ('review_cycle_delete', 'review_cycle.delete');

CREATE TABLE IF NOT EXISTS `role_permissions_backup_125` (
    `role_id` INT NOT NULL,
    `permission_id` INT NOT NULL,
    PRIMARY KEY (`role_id`, `permission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO `role_permissions_backup_125` (role_id, permission_id)
SELECT rp.role_id, rp.permission_id
FROM role_permissions rp
INNER JOIN permissions p ON p.id = rp.permission_id
WHERE p.`key` IN ('review_cycle_delete', 'review_cycle.delete');

-- ---------------------------------------------------------------------------
-- 2. Remove the obsolete permission rows.
--    role_permissions rows are removed by FK ON DELETE CASCADE.
-- ---------------------------------------------------------------------------
DELETE FROM permissions WHERE `key` IN ('review_cycle_delete', 'review_cycle.delete');

-- ---------------------------------------------------------------------------
-- 3. Verification.
-- ---------------------------------------------------------------------------
SELECT '125 OK: delete-review-cycle permission family removed' AS status,
       (SELECT COUNT(*) FROM permissions) AS total_permissions,
       (SELECT COUNT(*) FROM permissions WHERE `key` IN ('review_cycle_delete', 'review_cycle.delete')) AS remaining_legacy;

-- Rollback (manual):
--   INSERT IGNORE INTO permissions SELECT * FROM permissions_backup_125;
--   INSERT IGNORE INTO role_permissions SELECT * FROM role_permissions_backup_125;
--   (restore the removed RBAC_UNIFIED_PERMISSION_ALIASES entry and config.php allowlist lines)