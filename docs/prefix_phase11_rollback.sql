-- Prefix Standardization Phase 11: Rollback Script
-- This script restores the original state from backups
-- WARNING: This will delete the new centers table and restore original data
-- Date: 2026-04-11

-- DROP the new centers table
DROP TABLE IF EXISTS centers;

-- Restore original team table from backup
DROP TABLE IF EXISTS team;
RENAME TABLE backup_team TO team;

-- Restore original risks table from backup
DROP TABLE IF EXISTS risks;
RENAME TABLE backup_risks TO risks;

-- Verify restoration
SELECT 'team' as table_name, COUNT(*) as row_count FROM team
UNION ALL
SELECT 'risks', COUNT(*) FROM risks;

-- Success message
SELECT 'Rollback completed successfully' AS status;
