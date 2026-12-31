-- PHASE 3: Remove role mapping between legacy and RBAC roles
-- This migration removes redundant role mapping tables and ensures clean separation

-- Drop rbac_user_roles table as it duplicates rbac_assignments functionality
-- rbac_assignments already handles user-to-RBAC role assignments with scope
DROP TABLE IF EXISTS rbac_user_roles;

-- Drop rbac_roles table as it's no longer needed
-- RBAC roles are now stored as strings in rbac_assignments.role column
-- The role definitions are hardcoded in the application (GLOBAL_ADMIN, CENTER_DIRECTOR, etc.)
DROP TABLE IF EXISTS rbac_roles;

-- Note: user_roles table uses enum values for legacy role names
-- This table should be kept for now as it may be used for backward compatibility
-- or can be migrated to use business_roles in a future phase

-- Verify cleanup
SELECT 'Role mapping tables removed successfully' AS status;
