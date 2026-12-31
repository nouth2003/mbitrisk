-- 114: RBAC role template normalization (Phase 11.2)
-- Backs up affected role_permissions, then resets to canonical templates.
-- Does NOT modify users, role_scopes, or permissions catalog.
-- Rollback: restore from role_permissions_backup_114

SET @migration_id := '114_rbac_role_template_normalization';
SET @ts := NOW();

-- ---------------------------------------------------------------------------
-- Backup table
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `role_permissions_backup_114` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `migration_id` VARCHAR(64) NOT NULL DEFAULT '114',
    `role_id` INT NOT NULL,
    `role_slug` VARCHAR(64) NOT NULL,
    `permission_id` INT NOT NULL,
    `permission_key` VARCHAR(191) NOT NULL,
    `backed_up_at` DATETIME NOT NULL,
    INDEX (`role_id`),
    INDEX (`role_slug`),
    INDEX (`backed_up_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- Resolve role ids (case-insensitive slug match)
-- ---------------------------------------------------------------------------
SELECT `id` INTO @rid_mgr FROM `roles` WHERE UPPER(`slug`) = 'RISK_MANAGER' LIMIT 1;
SELECT `id` INTO @rid_tl FROM `roles` WHERE UPPER(`slug`) = 'TEAM_LEAD' LIMIT 1;
SELECT `id` INTO @rid_cd FROM `roles` WHERE UPPER(`slug`) = 'CENTER_DIRECTOR' LIMIT 1;
SELECT `id` INTO @rid_rt FROM `roles` WHERE UPPER(`slug`) = 'RISK_TEAM' LIMIT 1;
SELECT `id` INTO @rid_rev1 FROM `roles` WHERE UPPER(`slug`) = 'RISK_REVIEWER_L1' LIMIT 1;
SELECT `id` INTO @rid_rev2 FROM `roles` WHERE UPPER(`slug`) = 'RISK_APPROVER_L2' LIMIT 1;

-- Fail fast if any target role missing
SELECT
    CASE
        WHEN @rid_mgr IS NULL THEN 'FAIL: RISK_MANAGER role missing'
        WHEN @rid_tl IS NULL THEN 'FAIL: TEAM_LEAD role missing'
        WHEN @rid_cd IS NULL THEN 'FAIL: CENTER_DIRECTOR role missing'
        WHEN @rid_rt IS NULL THEN 'FAIL: RISK_TEAM role missing'
        WHEN @rid_rev1 IS NULL THEN 'FAIL: RISK_REVIEWER_L1 role missing'
        WHEN @rid_rev2 IS NULL THEN 'FAIL: RISK_APPROVER_L2 role missing'
        ELSE '114 pre-check OK'
    END AS pre_check;

-- ---------------------------------------------------------------------------
-- Backup current assignments for target roles
-- ---------------------------------------------------------------------------
INSERT INTO `role_permissions_backup_114`
    (`migration_id`, `role_id`, `role_slug`, `permission_id`, `permission_key`, `backed_up_at`)
SELECT @migration_id, r.`id`, UPPER(r.`slug`), rp.`permission_id`, p.`key`, @ts
FROM `role_permissions` rp
INNER JOIN `roles` r ON r.`id` = rp.`role_id`
INNER JOIN `permissions` p ON p.`id` = rp.`permission_id`
WHERE rp.`role_id` IN (@rid_mgr, @rid_tl, @rid_cd, @rid_rt, @rid_rev1, @rid_rev2);

-- ---------------------------------------------------------------------------
-- Remove existing role_permissions for targets
-- ---------------------------------------------------------------------------
DELETE FROM `role_permissions`
WHERE `role_id` IN (@rid_mgr, @rid_tl, @rid_cd, @rid_rt, @rid_rev1, @rid_rev2);

-- ---------------------------------------------------------------------------
-- RISK_MANAGER
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT @rid_mgr, p.`id` FROM `permissions` p WHERE @rid_mgr IS NOT NULL AND p.`key` IN (
    'view_all_risks','view_risk','risk.view','risk.list','risk.dashboard','riskmanagement',
    'modify_risks','risk.edit','edit_risk','submit_risks','risk.create','risk.assign',
    'review_risk','review_risks','risk.review','approve_level1','risk.approve.level1',
    'risk.approve','approve_risk','risk_reporting','reporting.view','comment_risk_management',
    'plan_mitigations','close_risks','risk_execution_limited'
);

-- ---------------------------------------------------------------------------
-- TEAM_LEAD
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT @rid_tl, p.`id` FROM `permissions` p WHERE @rid_tl IS NOT NULL AND p.`key` IN (
    'view_risk','risk.view','risk.list','riskmanagement','modify_risks','risk.edit','edit_risk',
    'risk.assign','assign_user','review_risk','review_risks','risk.review',
    'approve_level1','risk.approve.level1','approve_risk','comment_risk_management',
    'submit_risks','risk.create','plan_mitigations','risk_execution_limited'
);

-- ---------------------------------------------------------------------------
-- CENTER_DIRECTOR
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT @rid_cd, p.`id` FROM `permissions` p WHERE @rid_cd IS NOT NULL AND p.`key` IN (
    'view_all_risks','view_risk','risk.view','risk.list','risk.dashboard','riskmanagement',
    'modify_risks','risk.edit','edit_risk','review_risk','review_risks','risk.review',
    'approve_level2','risk.approve.level2','risk.approve','approve_risk',
    'reporting.view','risk_reporting','comment_risk_management','submit_risks',
    'plan_mitigations','close_risks','risk_execution_limited'
);

-- ---------------------------------------------------------------------------
-- RISK_TEAM
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT @rid_rt, p.`id` FROM `permissions` p WHERE @rid_rt IS NOT NULL AND p.`key` IN (
    'view_all_risks','view_risk','risk.view','risk.list','riskmanagement',
    'modify_risks','risk.edit','edit_risk','submit_risks','risk.create','risk.assign',
    'review_risk','review_risks','risk.review','approve_level1','risk.approve.level1',
    'risk.approve','approve_risk','risk_reporting','reporting.view','comment_risk_management',
    'plan_mitigations','close_risks','risk_execution_limited'
);

-- ---------------------------------------------------------------------------
-- RISK_REVIEWER_L1 (REVIEWER alias + L1 approve)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT @rid_rev1, p.`id` FROM `permissions` p WHERE @rid_rev1 IS NOT NULL AND p.`key` IN (
    'view_all_risks','view_risk','risk.view','risk.list','riskmanagement',
    'comment_risk_management','review_risk','review_risks','risk.review',
    'approve_level1','risk.approve.level1'
);

-- ---------------------------------------------------------------------------
-- RISK_APPROVER_L2 (REVIEWER alias + L2 approve)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT @rid_rev2, p.`id` FROM `permissions` p WHERE @rid_rev2 IS NOT NULL AND p.`key` IN (
    'view_all_risks','view_risk','risk.view','risk.list','riskmanagement',
    'comment_risk_management','review_risk','review_risks','risk.review',
    'approve_level2','risk.approve.level2'
);

-- ---------------------------------------------------------------------------
-- Verification
-- ---------------------------------------------------------------------------
SELECT '114 OK: role templates normalized' AS status,
       (SELECT COUNT(*) FROM role_permissions_backup_114 WHERE backed_up_at = @ts) AS backed_up_rows,
       (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = @rid_mgr) AS risk_manager_perms,
       (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = @rid_tl) AS team_lead_perms,
       (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = @rid_cd) AS center_director_perms,
       (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = @rid_rt) AS risk_team_perms,
       (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = @rid_rev1) AS reviewer_l1_perms,
       (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = @rid_rev2) AS approver_l2_perms;

-- Rollback (manual):
-- DELETE rp FROM role_permissions rp INNER JOIN roles r ON r.id = rp.role_id
--   WHERE UPPER(r.slug) IN ('RISK_MANAGER','TEAM_LEAD','CENTER_DIRECTOR','RISK_TEAM','RISK_REVIEWER_L1','RISK_APPROVER_L2');
-- INSERT IGNORE INTO role_permissions (role_id, permission_id)
--   SELECT role_id, permission_id FROM role_permissions_backup_114 WHERE backed_up_at = @ts;
