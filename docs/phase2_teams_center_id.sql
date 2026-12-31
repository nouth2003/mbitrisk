-- Phase 2: TEAM - Ensure teams have center_id, backfill missing values
-- Date: 2026-04-21

-- Step 1: Add center_id column to team table
ALTER TABLE team ADD COLUMN center_id INT NULL COMMENT 'Foreign key to centers table' AFTER team_leader_user_id;

-- Step 2: Add foreign key constraint
ALTER TABLE team ADD CONSTRAINT fk_team_center FOREIGN KEY (center_id) REFERENCES centers(id) ON DELETE SET NULL;

-- Step 3: Add index for center_id
ALTER TABLE team ADD INDEX idx_center_id (center_id);

-- Step 4: Backfill center_id for existing teams
-- This is a placeholder - actual backfill logic depends on business rules
-- Example: Assign teams to centers based on team name or user assignments
-- UPDATE team t JOIN user u ON t.team_leader_user_id = u.value SET t.center_id = (SELECT id FROM centers LIMIT 1);

-- Verification queries
SELECT 'Phase 2 Verification' as status;
SELECT COUNT(*) as teams_count FROM team;
SELECT COUNT(*) as teams_with_center FROM team WHERE center_id IS NOT NULL;
SHOW COLUMNS FROM team LIKE 'center_id';
