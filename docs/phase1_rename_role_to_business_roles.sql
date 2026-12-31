-- PHASE 1: Rename role table to business_roles
-- This migration renames the legacy role table to business_roles
-- Business roles will be used for risk ownership and business logic
-- RBAC roles will be managed separately in rbac_assignments table

-- Rename the role table to business_roles
RENAME TABLE role TO business_roles;

-- Update any foreign key references if needed
-- Note: The user.role_id column references this table, but foreign key constraints
-- may need to be dropped and recreated depending on the database configuration

-- Verify the rename
SELECT 'Table renamed successfully' AS status;
