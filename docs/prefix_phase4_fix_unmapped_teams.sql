-- Fix: Map unmapped teams to first center
-- This script assigns teams without center_id to the first available center
-- Date: 2026-04-11

-- Assign unmapped teams to the first center (CIO - center_id = 1)
UPDATE team
SET center_id = 1
WHERE center_id IS NULL OR center_id = 0;

-- Verify the update
SELECT COUNT(*) as teams_updated FROM team WHERE center_id = 1;

-- Check remaining unmapped teams
SELECT COUNT(*) as teams_still_unmapped FROM team WHERE center_id IS NULL OR center_id = 0;

-- Show team distribution by center
SELECT 
    c.name as center_name,
    COUNT(*) as team_count
FROM team t
LEFT JOIN centers c ON t.center_id = c.id
GROUP BY t.center_id, c.name
ORDER BY c.name;

-- Success message
SELECT 'Unmapped teams assigned to default center successfully' AS status;
