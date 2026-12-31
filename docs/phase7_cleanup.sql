-- Phase 7: Cleanup - Remove Manager Columns
-- This script removes the manager column from user and risks tables
-- as part of the cleanup after implementing RBAC scope-based access control

-- ============================================
-- WARNING: This migration should be run AFTER
-- all application code changes are complete
-- ============================================

-- Backup recommendation before running this migration:
-- mysqldump -u root -p mbriskdata > backup_before_phase7_cleanup.sql

-- ============================================
-- Step 1: Remove manager column from user table
-- ============================================
ALTER TABLE `user` DROP COLUMN `manager`;

-- ============================================
-- Step 2: Remove manager column from risks table
-- ============================================
-- Note: The risks table may not have a manager column directly,
-- but if it exists, remove it
ALTER TABLE `risks` DROP COLUMN IF EXISTS `manager`;

-- ============================================
-- Step 3: Verify columns are removed
-- ============================================
-- Check user table structure
DESCRIBE `user`;

-- Check risks table structure
DESCRIBE `risks`;

-- ============================================
-- Optional: Clean up risk_prefixes table
-- ============================================
-- If the old risk_prefixes table is no longer needed,
-- you can drop it (optional, kept for reference)
-- DROP TABLE IF EXISTS `risk_prefixes`;
