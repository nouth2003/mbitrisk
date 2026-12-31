-- 124: Group active Category-A permissions for Business Role Management visibility
--
-- Makes exactly 10 active permissions visible/selectable in
-- admin/business_role_management.php by associating them with the appropriate
-- EXISTING permission group (permission_to_permission_group).
--
-- Scope is strictly BRM visibility. It does NOT:
--   * modify permission keys/IDs/semantics
--   * modify role_permissions, role_scopes, user roles/scopes
--   * modify aliases, permission_to_user, or SoD rules
--   * change any RBAC authorization logic
--   * group Category-B / legacy / alias permissions
--
-- Mapping (group resolved by stable name; permission resolved by key):
--   ai_classification.view|create|edit|assess|admin  -> Artificial Intelligence
--   risk.view, delete_risk                           -> Risk Management
--   review_cycle_view                                -> Governance
--   admin.roles                                      -> System Administration
--   admin_manage                                     -> Risk Management
--      (reporting-administration permission; consistent with reporting_admin_access
--       already grouped under Risk Management)
--
-- Idempotent: INSERT IGNORE on the (permission_id, permission_group_id) PK.
-- Safe to run more than once. Transaction-safe.

-- ---------------------------------------------------------------------------
-- 1. Artificial Intelligence (ai_classification.*)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `permission_to_permission_group` (`permission_id`, `permission_group_id`)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE p.`key` IN (
    'ai_classification.view',
    'ai_classification.create',
    'ai_classification.edit',
    'ai_classification.assess',
    'ai_classification.admin'
)
  AND g.name = 'Artificial Intelligence';

-- ---------------------------------------------------------------------------
-- 2. Risk Management (risk.view, delete_risk)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `permission_to_permission_group` (`permission_id`, `permission_group_id`)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE p.`key` IN ('risk.view', 'delete_risk')
  AND g.name = 'Risk Management';

-- ---------------------------------------------------------------------------
-- 3. Governance (review_cycle_view)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `permission_to_permission_group` (`permission_id`, `permission_group_id`)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE p.`key` = 'review_cycle_view'
  AND g.name = 'Governance';

-- ---------------------------------------------------------------------------
-- 4. System Administration (admin.roles)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `permission_to_permission_group` (`permission_id`, `permission_group_id`)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE p.`key` = 'admin.roles'
  AND g.name = 'System Administration';

-- ---------------------------------------------------------------------------
-- 5. Risk Management (admin_manage — reporting administration)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `permission_to_permission_group` (`permission_id`, `permission_group_id`)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE p.`key` = 'admin_manage'
  AND g.name = 'Risk Management';

-- ---------------------------------------------------------------------------
-- 6. Verification
-- ---------------------------------------------------------------------------
SELECT '124 OK: 10 Category-A permissions grouped for BRM' AS status,
       (SELECT COUNT(*) FROM permission_to_permission_group) AS p2group_total,
       (SELECT COUNT(*) FROM permissions p WHERE p.`key` IN (
            'ai_classification.view','ai_classification.create','ai_classification.edit',
            'ai_classification.assess','ai_classification.admin','risk.view','delete_risk',
            'review_cycle_view','admin.roles','admin_manage'
       ) AND EXISTS (
            SELECT 1 FROM permission_to_permission_group pg WHERE pg.permission_id = p.id
       )) AS grouped_targets,
       (SELECT COUNT(*) FROM permissions p WHERE NOT EXISTS (
            SELECT 1 FROM permission_to_permission_group pg WHERE pg.permission_id = p.id
       )) AS ungrouped_remaining;

-- Rollback (manual):
--   DELETE FROM permission_to_permission_group WHERE permission_id IN (
--     SELECT id FROM permissions WHERE `key` IN (
--       'ai_classification.view','ai_classification.create','ai_classification.edit',
--       'ai_classification.assess','ai_classification.admin','risk.view','delete_risk',
--       'review_cycle_view','admin.roles','admin_manage'));