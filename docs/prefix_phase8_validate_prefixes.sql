-- Prefix Standardization Phase 8: Validate Prefixes
-- This script validates that all prefixes are set and unique
-- Date: 2026-04-11

-- Check for NULL prefixes
SELECT 'NULL PREFIX CHECK' as check_type, 
       COUNT(*) as count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM centers 
WHERE prefix IS NULL;

-- Show centers with NULL prefixes (if any)
SELECT id, name, prefix, director_user_id 
FROM centers 
WHERE prefix IS NULL;

-- Check for duplicate prefixes
SELECT 'DUPLICATE PREFIX CHECK' as check_type,
       COUNT(*) as duplicate_count,
       CASE WHEN COUNT(*) = 0 THEN 'PASS' ELSE 'FAIL' END as result
FROM (
    SELECT prefix, COUNT(*) as cnt
    FROM centers
    WHERE prefix IS NOT NULL
    GROUP BY prefix
    HAVING cnt > 1
) duplicates;

-- Show duplicate prefixes (if any)
SELECT prefix, COUNT(*) as count
FROM centers
WHERE prefix IS NOT NULL
GROUP BY prefix
HAVING COUNT(*) > 1;

-- Show all current prefixes for verification
SELECT 'CURRENT PREFIXES' as check_type, id, name, prefix, director_user_id
FROM centers
ORDER BY prefix;

-- Success message if all validations pass
SELECT 'Prefix validation completed' AS status;
