-- Migration script to sync center directors from centers.director_user_id to rbac_assignments
-- This ensures that directors assigned in centers.php are reflected in the RBAC assignments system

-- Start transaction
START TRANSACTION;

-- Insert CENTER_DIRECTOR assignments for existing center directors
-- Only insert if the assignment doesn't already exist
INSERT INTO rbac_assignments (user_id, role, scope_type, center_id, team_id, created_by, created_at, updated_at)
SELECT 
    c.director_user_id,
    'CENTER_DIRECTOR' as role,
    'CENTER' as scope_type,
    c.id as center_id,
    NULL as team_id,
    NULL as created_by,
    CURRENT_TIMESTAMP as created_at,
    CURRENT_TIMESTAMP as updated_at
FROM centers c
WHERE c.director_user_id IS NOT NULL
AND c.director_user_id > 0
AND NOT EXISTS (
    SELECT 1 FROM rbac_assignments a
    WHERE a.user_id = c.director_user_id
    AND a.role = 'CENTER_DIRECTOR'
    AND a.scope_type = 'CENTER'
    AND a.center_id = c.id
);

-- Verify migration
SELECT 
    'Migration Summary' as summary,
    (SELECT COUNT(*) FROM centers WHERE director_user_id IS NOT NULL) as centers_with_directors,
    (SELECT COUNT(*) FROM rbac_assignments WHERE role = 'CENTER_DIRECTOR' AND scope_type = 'CENTER') as director_assignments;

-- Commit transaction
COMMIT;
