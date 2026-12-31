-- Prefix Standardization Phase 10: Final Validation
-- This script performs final validation checks
-- Date: 2026-04-11

-- Check for risks without center_id
SELECT 'RISKS WITHOUT CENTER' as check_type,
       COUNT(*) as count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM risks 
WHERE center_id IS NULL OR center_id = 0;

-- Show risks without center (if any)
SELECT id, subject, center_id, team_id 
FROM risks 
WHERE center_id IS NULL OR center_id = 0
LIMIT 10;

-- Check for teams without center_id
SELECT 'TEAMS WITHOUT CENTER' as check_type,
       COUNT(*) as count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM team 
WHERE center_id IS NULL OR center_id = 0;

-- Show teams without center (if any)
SELECT value, name, center_id 
FROM team 
WHERE center_id IS NULL OR center_id = 0
LIMIT 10;

-- Check for risks without risk_code
SELECT 'RISKS WITHOUT RISK_CODE' as check_type,
       COUNT(*) as count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM risks 
WHERE risk_code IS NULL OR risk_code = '';

-- Show risks without risk_code (if any)
SELECT id, subject, risk_code, center_id 
FROM risks 
WHERE risk_code IS NULL OR risk_code = ''
LIMIT 10;

-- Summary statistics
SELECT 'SUMMARY' as check_type, 'Total Centers' as metric, COUNT(*) as value FROM centers
UNION ALL
SELECT 'SUMMARY', 'Centers with Prefix', COUNT(*) FROM centers WHERE prefix IS NOT NULL
UNION ALL
SELECT 'SUMMARY', 'Total Teams', COUNT(*) FROM team
UNION ALL
SELECT 'SUMMARY', 'Teams with Center', COUNT(*) FROM team WHERE center_id IS NOT NULL
UNION ALL
SELECT 'SUMMARY', 'Total Risks', COUNT(*) FROM risks
UNION ALL
SELECT 'SUMMARY', 'Risks with Center', COUNT(*) FROM risks WHERE center_id IS NOT NULL
UNION ALL
SELECT 'SUMMARY', 'Risks with Risk Code', COUNT(*) FROM risks WHERE risk_code IS NOT NULL;

-- Success message
SELECT 'Final validation completed' AS status;
