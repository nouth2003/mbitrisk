-- Prefix Standardization Phase 0: Backup Tables (MANDATORY)
-- This script creates backup copies of team and risks tables
-- Date: 2026-04-11

-- Create backup of team table
CREATE TABLE IF NOT EXISTS backup_team AS SELECT * FROM team;

-- Create backup of risks table
CREATE TABLE IF NOT EXISTS backup_risks AS SELECT * FROM risks;

-- Verify backups were created
SELECT 'backup_team' as table_name, COUNT(*) as row_count FROM backup_team
UNION ALL
SELECT 'backup_risks', COUNT(*) FROM backup_risks;

-- Success message
SELECT 'Backup completed successfully' AS status;
