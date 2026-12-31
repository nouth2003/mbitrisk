-- Multi-Team Fix Phase 7: Validation
-- This script validates that team_id, center_id, and prefix are properly set
-- Date: 2026-04-11

-- Check for risks without team_id
SELECT 'RISKS WITHOUT TEAM_ID' as check_type,
       COUNT(*) as count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM risks 
WHERE team_id IS NULL OR team_id = 0;

-- Show risks without team_id (if any)
SELECT id, subject, team_id, center_id 
FROM risks 
WHERE team_id IS NULL OR team_id = 0
LIMIT 10;

-- Check for risks without center_id
SELECT 'RISKS WITHOUT CENTER_ID' as check_type,
       COUNT(*) as count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM risks 
WHERE center_id IS NULL OR center_id = 0;

-- Show risks without center_id (if any)
SELECT id, subject, team_id, center_id 
FROM risks 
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

-- Check for centers without prefix
SELECT 'CENTERS WITHOUT PREFIX' as check_type,
       COUNT(*) as count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM centers 
WHERE prefix IS NULL OR prefix = '';

-- Show centers without prefix (if any)
SELECT id, name, prefix 
FROM centers 
WHERE prefix IS NULL OR prefix = '';

-- Verify prefix format (should be PREFIX-ID)
SELECT 'RISK CODE FORMAT CHECK' as check_type,
       COUNT(*) as count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM risks 
WHERE risk_code IS NOT NULL 
  AND risk_code NOT REGEXP '^[A-Z0-9]+-[0-9]+$';

-- Show risk codes with invalid format (if any)
SELECT id, risk_code, center_id 
FROM risks 
WHERE risk_code IS NOT NULL 
  AND risk_code NOT REGEXP '^[A-Z0-9]+-[0-9]+$'
LIMIT 10;

-- Verify that risk_code prefix matches center prefix
SELECT 'PREFIX MISMATCH CHECK' as check_type,
       COUNT(*) as count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM risks r
JOIN centers c ON r.center_id = c.id
WHERE r.risk_code IS NOT NULL 
  AND SUBSTRING_INDEX(r.risk_code, '-', 1) != c.prefix;

-- Show risks with prefix mismatch (if any)
SELECT r.id, r.risk_code, c.prefix as center_prefix, c.name as center_name
FROM risks r
JOIN centers c ON r.center_id = c.id
WHERE r.risk_code IS NOT NULL 
  AND SUBSTRING_INDEX(r.risk_code, '-', 1) != c.prefix
LIMIT 10;

-- Summary statistics
SELECT 'SUMMARY' as check_type, 'Total Risks' as metric, COUNT(*) as value FROM risks
UNION ALL
SELECT 'SUMMARY', 'Risks with Team ID', COUNT(*) FROM risks WHERE team_id IS NOT NULL
UNION ALL
SELECT 'SUMMARY', 'Risks with Center ID', COUNT(*) FROM risks WHERE center_id IS NOT NULL
UNION ALL
SELECT 'SUMMARY', 'Risks with Risk Code', COUNT(*) FROM risks WHERE risk_code IS NOT NULL
UNION ALL
SELECT 'SUMMARY', 'Centers with Prefix', COUNT(*) FROM centers WHERE prefix IS NOT NULL
UNION ALL
SELECT 'SUMMARY', 'Risk Team Relations', COUNT(*) FROM risk_team_relations;

-- Success message
SELECT 'Validation completed successfully' AS status;
