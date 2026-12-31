-- Prefix Standardization Phase 5: Map Risks to Center
-- This script maps risks to centers based on their team assignments
-- Date: 2026-04-11

-- Map risks to centers using team assignments
UPDATE risks r
JOIN team t ON r.team_id = t.value
SET r.center_id = t.center_id
WHERE r.center_id IS NULL OR r.center_id = 0;

-- Check how many risks were mapped
SELECT COUNT(*) as risks_mapped FROM risks WHERE center_id IS NOT NULL AND center_id != 0;

-- Check how many risks still unmapped
SELECT COUNT(*) as risks_unmapped FROM risks WHERE center_id IS NULL OR center_id = 0;

-- Show risk mapping summary
SELECT 
    COUNT(*) as total_risks,
    SUM(CASE WHEN center_id IS NOT NULL AND center_id != 0 THEN 1 ELSE 0 END) as with_center,
    SUM(CASE WHEN center_id IS NULL OR center_id = 0 THEN 1 ELSE 0 END) as without_center
FROM risks;

-- Success message
SELECT 'Risks mapped to centers successfully' AS status;
