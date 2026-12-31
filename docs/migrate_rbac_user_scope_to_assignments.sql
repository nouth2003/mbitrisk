-- PHASE 1: Migration data from rbac_user_scope to rbac_assignments
-- This script migrates existing user scope data to the new rbac_assignments table

-- Start transaction
START TRANSACTION;

-- Migrate data from rbac_user_scope to rbac_assignments
-- Mapping logic:
-- scope_type 'GLOBAL' -> role 'GLOBAL_ADMIN', scope_type 'GLOBAL'
-- scope_type 'CENTER' -> role 'CENTER_DIRECTOR', scope_type 'CENTER'
-- scope_type 'TEAM' -> role 'DEPARTMENT_HEAD', scope_type 'TEAM'

INSERT INTO `rbac_assignments` (`user_id`, `role`, `scope_type`, `center_id`, `team_id`, `created_by`)
SELECT 
    s.user_id,
    CASE 
        WHEN s.scope_type = 'GLOBAL' THEN 'GLOBAL_ADMIN'
        WHEN s.scope_type = 'CENTER' THEN 'CENTER_DIRECTOR'
        WHEN s.scope_type = 'TEAM' THEN 'DEPARTMENT_HEAD'
        ELSE 'COORDINATOR'
    END as role,
    s.scope_type,
    s.center_id,
    s.team_id,
    NULL as created_by
FROM `rbac_user_scope` s
WHERE NOT EXISTS (
    SELECT 1 FROM `rbac_assignments` a 
    WHERE a.user_id = s.user_id 
    AND a.scope_type = s.scope_type 
    AND a.center_id = s.center_id 
    AND a.team_id = s.team_id
);

-- Verify migration
SELECT 
    'Migration Summary' as summary,
    (SELECT COUNT(*) FROM rbac_user_scope) as old_table_count,
    (SELECT COUNT(*) FROM rbac_assignments) as new_table_count;

-- If migration is successful, you can drop the old table
-- Uncomment the following lines after verification:
-- DROP TABLE IF EXISTS `rbac_user_scope`;

-- Commit transaction
COMMIT;
