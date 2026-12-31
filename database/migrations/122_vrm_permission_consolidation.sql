-- 122: VRM permission consolidation
--
-- Removes duplicate / legacy / alias VRM permission keys while keeping exactly
-- one canonical permission per capability. The canonical keys are the ones the
-- VRM implementation actually checks (vrm/includes/vrm_rbac.php VRM_PERM_*,
-- vrm_ui_access.php thirdparty read capabilities, tprm_access module gate).
--
-- Removed (aliases with no active authorization path; they only duplicated the
-- canonical keys in role_permissions and in the Business Role Management UI):
--   vrm_assessment_*               (11 keys -> vrm.assessment.*)
--   third_party_risk.*             (6 keys  -> vrm.assessment.* ; delete -> edit)
--   thirdparty.audit_log           (1 key   -> thirdparty.audit.view)
--   tprm_audit_log_view            (1 key   -> thirdparty.audit.view)
--
-- Every role that held a removed key already holds its canonical target, so this
-- migration preserves existing role capabilities exactly. Backward compatibility
-- for any legacy rbac_can() call is provided by RBAC_UNIFIED_PERMISSION_ALIASES
-- in includes/rbac_unified.php (the explicit compatibility mapping).
--
-- Idempotent: safe to run twice.

SET @migration_id := '122_vrm_permission_consolidation';
SET @ts := NOW();

-- ---------------------------------------------------------------------------
-- 1. Backup affected rows (restore point).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `permissions_backup_122` LIKE `permissions`;
INSERT IGNORE INTO `permissions_backup_122`
SELECT p.* FROM permissions p WHERE p.`key` IN (
    'vrm_assessment_view','vrm_assessment_create','vrm_assessment_edit',
    'vrm_assessment_submit','vrm_assessment_approve_level1','vrm_assessment_approve_level2',
    'vrm_assessment_reject','vrm_assessment_assign_team_leader','vrm_assessment_assign_reviewer',
    'vrm_assessment_review','vrm_assessment_submit_review',
    'third_party_risk.view','third_party_risk.create','third_party_risk.update',
    'third_party_risk.delete','third_party_risk.approve.l1','third_party_risk.approve.l2',
    'thirdparty.audit_log','tprm_audit_log_view'
);

CREATE TABLE IF NOT EXISTS `role_permissions_backup_122` (
    `role_id` INT NOT NULL,
    `permission_id` INT NOT NULL,
    PRIMARY KEY (`role_id`, `permission_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO `role_permissions_backup_122` (role_id, permission_id)
SELECT rp.role_id, rp.permission_id
FROM role_permissions rp
INNER JOIN permissions p ON p.id = rp.permission_id
WHERE p.`key` IN (
    'vrm_assessment_view','vrm_assessment_create','vrm_assessment_edit',
    'vrm_assessment_submit','vrm_assessment_approve_level1','vrm_assessment_approve_level2',
    'vrm_assessment_reject','vrm_assessment_assign_team_leader','vrm_assessment_assign_reviewer',
    'vrm_assessment_review','vrm_assessment_submit_review',
    'third_party_risk.view','third_party_risk.create','third_party_risk.update',
    'third_party_risk.delete','third_party_risk.approve.l1','third_party_risk.approve.l2',
    'thirdparty.audit_log','tprm_audit_log_view'
);

-- ---------------------------------------------------------------------------
-- 2. Transfer role assignments to the canonical key (idempotent; already present).
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT rp.role_id, c.id
FROM permissions l
INNER JOIN role_permissions rp ON rp.permission_id = l.id
INNER JOIN (
    SELECT 'vrm_assessment_view' AS legacy_key, 'vrm.assessment.view' AS canonical_key
    UNION ALL SELECT 'vrm_assessment_create', 'vrm.assessment.create'
    UNION ALL SELECT 'vrm_assessment_edit', 'vrm.assessment.edit'
    UNION ALL SELECT 'vrm_assessment_submit', 'vrm.assessment.submit'
    UNION ALL SELECT 'vrm_assessment_approve_level1', 'vrm.assessment.approve_l1'
    UNION ALL SELECT 'vrm_assessment_approve_level2', 'vrm.assessment.approve_l2'
    UNION ALL SELECT 'vrm_assessment_reject', 'vrm.assessment.reject'
    UNION ALL SELECT 'vrm_assessment_assign_team_leader', 'vrm.assessment.assign_team_leader'
    UNION ALL SELECT 'vrm_assessment_assign_reviewer', 'vrm.assessment.assign_reviewer'
    UNION ALL SELECT 'vrm_assessment_review', 'vrm.assessment.review'
    UNION ALL SELECT 'vrm_assessment_submit_review', 'vrm.assessment.submit_review'
    UNION ALL SELECT 'third_party_risk.view', 'vrm.assessment.view'
    UNION ALL SELECT 'third_party_risk.create', 'vrm.assessment.create'
    UNION ALL SELECT 'third_party_risk.update', 'vrm.assessment.edit'
    UNION ALL SELECT 'third_party_risk.delete', 'vrm.assessment.edit'
    UNION ALL SELECT 'third_party_risk.approve.l1', 'vrm.assessment.approve_l1'
    UNION ALL SELECT 'third_party_risk.approve.l2', 'vrm.assessment.approve_l2'
    UNION ALL SELECT 'thirdparty.audit_log', 'thirdparty.audit.view'
    UNION ALL SELECT 'tprm_audit_log_view', 'thirdparty.audit.view'
) map ON map.legacy_key = l.`key`
INNER JOIN permissions c ON c.`key` = map.canonical_key;

-- ---------------------------------------------------------------------------
-- 3. Remove UI group links for the removed keys.
-- ---------------------------------------------------------------------------
DELETE p2g FROM permission_to_permission_group p2g
INNER JOIN permissions p ON p.id = p2g.permission_id
WHERE p.`key` IN (
    'vrm_assessment_view','vrm_assessment_create','vrm_assessment_edit',
    'vrm_assessment_submit','vrm_assessment_approve_level1','vrm_assessment_approve_level2',
    'vrm_assessment_reject','vrm_assessment_assign_team_leader','vrm_assessment_assign_reviewer',
    'vrm_assessment_review','vrm_assessment_submit_review',
    'third_party_risk.view','third_party_risk.create','third_party_risk.update',
    'third_party_risk.delete','third_party_risk.approve.l1','third_party_risk.approve.l2',
    'thirdparty.audit_log','tprm_audit_log_view'
);

-- ---------------------------------------------------------------------------
-- 4. Delete legacy permission rows.
--    role_permissions rows are removed by FK ON DELETE CASCADE.
-- ---------------------------------------------------------------------------
DELETE FROM permissions WHERE `key` IN (
    'vrm_assessment_view','vrm_assessment_create','vrm_assessment_edit',
    'vrm_assessment_submit','vrm_assessment_approve_level1','vrm_assessment_approve_level2',
    'vrm_assessment_reject','vrm_assessment_assign_team_leader','vrm_assessment_assign_reviewer',
    'vrm_assessment_review','vrm_assessment_submit_review',
    'third_party_risk.view','third_party_risk.create','third_party_risk.update',
    'third_party_risk.delete','third_party_risk.approve.l1','third_party_risk.approve.l2',
    'thirdparty.audit_log','tprm_audit_log_view'
);

-- ---------------------------------------------------------------------------
-- 5. Verification.
-- ---------------------------------------------------------------------------
SELECT '122 OK: VRM permissions consolidated' AS status,
       (SELECT COUNT(*) FROM permissions WHERE `key` IN (
            'vrm.assessment.view','vrm.assessment.create','vrm.assessment.edit',
            'vrm.assessment.submit','vrm.assessment.approve_l1','vrm.assessment.approve_l2',
            'vrm.assessment.reject','vrm.assessment.assign_team_leader',
            'vrm.assessment.assign_reviewer','vrm.assessment.review',
            'vrm.assessment.submit_review','vrm.template.admin','vrm.vendor.catalog_edit',
            'thirdparty.template.view','thirdparty.templateset.view',
            'thirdparty.report.view','thirdparty.audit.view','tprm_access'
       )) AS canonical_vrm_perms,
       (SELECT COUNT(*) FROM permissions WHERE `key` IN (
            'vrm_assessment_view','vrm_assessment_create','vrm_assessment_edit',
            'vrm_assessment_submit','vrm_assessment_approve_level1','vrm_assessment_approve_level2',
            'vrm_assessment_reject','vrm_assessment_assign_team_leader','vrm_assessment_assign_reviewer',
            'vrm_assessment_review','vrm_assessment_submit_review',
            'third_party_risk.view','third_party_risk.create','third_party_risk.update',
            'third_party_risk.delete','third_party_risk.approve.l1','third_party_risk.approve.l2',
            'thirdparty.audit_log','tprm_audit_log_view'
       )) AS remaining_legacy_perms;

-- Rollback (manual):
--   DELETE FROM permissions WHERE `key` IN (<legacy list>);  -- no-op if already gone
--   INSERT IGNORE INTO permissions SELECT * FROM permissions_backup_122;
--   INSERT IGNORE INTO role_permissions SELECT * FROM role_permissions_backup_122;
--   (re-link permission_to_permission_group if desired)