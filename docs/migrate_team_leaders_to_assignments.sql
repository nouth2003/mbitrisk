-- Migration script to move team leaders from team.team_leader_user_id to rbac_assignments
-- This ensures that team leaders are reflected in the RBAC assignments system

-- Start transaction
START TRANSACTION;

-- Insert DEPARTMENT_HEAD assignments for existing team leaders
-- Only insert if the assignment doesn't already exist
INSERT INTO rbac_assignments (user_id, role, scope_type, center_id, team_id, created_by, created_at, updated_at)
SELECT 
    t.team_leader_user_id,
    'DEPARTMENT_HEAD' as role,
    'TEAM' as scope_type,
    t.center_id,
    t.value as team_id,
    NULL as created_by,
    CURRENT_TIMESTAMP as created_at,
    CURRENT_TIMESTAMP as updated_at
FROM team t
WHERE t.team_leader_user_id IS NOT NULL
AND t.team_leader_user_id > 0
AND NOT EXISTS (
    SELECT 1 FROM rbac_assignments a
    WHERE a.user_id = t.team_leader_user_id
    AND a.role = 'DEPARTMENT_HEAD'
    AND a.scope_type = 'TEAM'
    AND a.team_id = t.value
);

-- Verify migration
SELECT 
    'Migration Summary' as summary,
    (SELECT COUNT(*) FROM team WHERE team_leader_user_id IS NOT NULL) as teams_with_leaders,
    (SELECT COUNT(*) FROM rbac_assignments WHERE role = 'DEPARTMENT_HEAD' AND scope_type = 'TEAM') as dept_head_assignments;

-- Commit transaction
COMMIT;
