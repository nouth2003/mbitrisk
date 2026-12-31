-- Phase 3: RISK - Add center_id and team_id, remove prefix column, update risk_code logic
-- Date: 2026-04-21

-- Step 1: Add center_id column to risks table
ALTER TABLE risks ADD COLUMN center_id INT NULL COMMENT 'Foreign key to centers table' AFTER manager;

-- Step 2: Add team_id column to risks table
ALTER TABLE risks ADD COLUMN team_id INT NULL COMMENT 'Foreign key to team table' AFTER center_id;

-- Step 3: Add foreign key constraints
ALTER TABLE risks ADD CONSTRAINT fk_risk_center FOREIGN KEY (center_id) REFERENCES centers(id) ON DELETE SET NULL;
ALTER TABLE risks ADD CONSTRAINT fk_risk_team FOREIGN KEY (team_id) REFERENCES team(value) ON DELETE SET NULL;

-- Step 4: Add indexes for center_id and team_id
ALTER TABLE risks ADD INDEX idx_center_id (center_id);
ALTER TABLE risks ADD INDEX idx_team_id (team_id);

-- Step 5: Backfill center_id and team_id for existing risks
-- This is a placeholder - actual backfill logic depends on business rules
-- Example: Use owner's team assignment to determine team_id and center_id
-- UPDATE risks r JOIN user u ON r.owner = u.value SET r.team_id = u.team, r.center_id = (SELECT center_id FROM team WHERE value = u.team);

-- Step 6: Update risk_code logic - risk_code = center.prefix + '-' + risk.id
-- This requires a trigger or application-level logic
-- For now, update existing risk_codes based on center prefix
-- UPDATE risks r JOIN centers c ON r.center_id = c.id SET r.risk_code = CONCAT(c.prefix, '-', r.id) WHERE c.prefix IS NOT NULL;

-- Step 7: Remove prefix column from risks table (if it exists)
-- Note: prefix_id was already removed in Phase 1, but check for any remaining prefix-related columns
-- ALTER TABLE risks DROP COLUMN IF EXISTS prefix;

-- Verification queries
SELECT 'Phase 3 Verification' as status;
SELECT COUNT(*) as risks_count FROM risks;
SELECT COUNT(*) as risks_with_center FROM risks WHERE center_id IS NOT NULL;
SELECT COUNT(*) as risks_with_team FROM risks WHERE team_id IS NOT NULL;
SELECT COUNT(*) as risks_with_risk_code FROM risks WHERE risk_code IS NOT NULL;
SHOW COLUMNS FROM risks LIKE 'center_id';
SHOW COLUMNS FROM risks LIKE 'team_id';
