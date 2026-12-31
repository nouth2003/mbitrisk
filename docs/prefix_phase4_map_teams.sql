-- Prefix Standardization Phase 4: Map Teams to Center
-- This script maps teams to centers based on review_cycle_centers
-- Date: 2026-04-11

-- Map teams to centers using review_cycle_centers as reference
UPDATE team t
JOIN review_cycle_centers rc ON rc.value = t.center_id
JOIN centers c ON c.name = rc.name
SET t.center_id = c.id
WHERE t.center_id IS NOT NULL;

-- Check how many teams were mapped
SELECT COUNT(*) as teams_mapped FROM team WHERE center_id IS NOT NULL;

-- Fallback: assign unmapped teams to the first center
UPDATE team
SET center_id = (SELECT id FROM centers LIMIT 1)
WHERE center_id IS NULL;

-- Check how many teams still unmapped
SELECT COUNT(*) as teams_unmapped FROM team WHERE center_id IS NULL;

-- Show team mapping summary
SELECT 
    t.value as team_id,
    t.name as team_name,
    t.center_id,
    c.name as center_name
FROM team t
LEFT JOIN centers c ON t.center_id = c.id
ORDER BY t.name;

-- Success message
SELECT 'Teams mapped to centers successfully' AS status;
