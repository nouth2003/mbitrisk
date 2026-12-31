-- 123: Remove confirmed-dead and legacy-alias-only permissions
--
-- Full-catalog audit (Business Role Management) found these 15 permissions have
-- NO reference in any active authorization code path, configuration (allowlist /
-- baseline / protected), permission alias map target, or test:
--
--   ai.classification.create / finalize / review / view   (dotted AI namespace)
--   ai.rule.manage / view                                  (dotted AI namespace)
--   ai.system.create / edit / view                         (dotted AI namespace)
--   governance.edit / manage / review_cycles               (dotted governance)
--   risk.export / risk.import                              (export/import keys)
--   view_all_risk                                          (legacy alias of view_all_risks)
--
-- The AI Classification module uses ai_classification.* (underscore) keys, not
-- the ai.* dotted namespace. No code, config, alias target, or test references
-- these keys, so removing them is capability-neutral.
--
-- view_all_risk is an explicit legacy alias (RBAC_UNIFIED_PERMISSION_ALIASES:
-- view_all_risk -> view_all_risks). It is held only by GLOBAL_ADMIN, which also
-- holds the canonical view_all_risks; rbac_can('view_all_risk') continues to
-- resolve via the alias map after removal.
--
-- Idempotent: safe to run twice.

-- ---------------------------------------------------------------------------
-- 1. Backup affected rows (restore point).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `permissions_backup_123` LIKE `permissions`;
INSERT IGNORE INTO `permissions_backup_123`
SELECT p.* FROM permissions p WHERE p.`key` IN (
    'ai.classification.create','ai.classification.finalize','ai.classification.review',
    'ai.classification.view','ai.rule.manage','ai.rule.view',
    'ai.system.create','ai.system.edit','ai.system.view',
    'governance.edit','governance.manage','governance.review_cycles',
    'risk.export','risk.import','view_all_risk'
);

CREATE TABLE IF NOT EXISTS `role_permissions_backup_123` (
    `role_id` INT NOT NULL,
    `permission_id` INT NOT NULL,
    PRIMARY KEY (`role_id`, `permission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO `role_permissions_backup_123` (role_id, permission_id)
SELECT rp.role_id, rp.permission_id
FROM role_permissions rp
INNER JOIN permissions p ON p.id = rp.permission_id
WHERE p.`key` IN (
    'ai.classification.create','ai.classification.finalize','ai.classification.review',
    'ai.classification.view','ai.rule.manage','ai.rule.view',
    'ai.system.create','ai.system.edit','ai.system.view',
    'governance.edit','governance.manage','governance.review_cycles',
    'risk.export','risk.import','view_all_risk'
);

-- ---------------------------------------------------------------------------
-- 2. Delete the permission rows. role_permissions rows are removed by FK
--    ON DELETE CASCADE. No group links, SoD rows, or code references exist.
-- ---------------------------------------------------------------------------
DELETE FROM permissions WHERE `key` IN (
    'ai.classification.create','ai.classification.finalize','ai.classification.review',
    'ai.classification.view','ai.rule.manage','ai.rule.view',
    'ai.system.create','ai.system.edit','ai.system.view',
    'governance.edit','governance.manage','governance.review_cycles',
    'risk.export','risk.import','view_all_risk'
);

-- ---------------------------------------------------------------------------
-- 3. Verification.
-- ---------------------------------------------------------------------------
SELECT '123 OK: dead/legacy permissions removed' AS status,
       (SELECT COUNT(*) FROM permissions) AS total_permissions,
       (SELECT COUNT(*) FROM permissions WHERE `key` IN (
            'ai.classification.create','ai.classification.finalize','ai.classification.review',
            'ai.classification.view','ai.rule.manage','ai.rule.view',
            'ai.system.create','ai.system.edit','ai.system.view',
            'governance.edit','governance.manage','governance.review_cycles',
            'risk.export','risk.import','view_all_risk'
       )) AS remaining_removed_keys;

-- Rollback (manual):
--   INSERT IGNORE INTO permissions SELECT * FROM permissions_backup_123;
--   INSERT IGNORE INTO role_permissions SELECT * FROM role_permissions_backup_123;