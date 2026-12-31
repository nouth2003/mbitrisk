-- Prefix Standardization Phase 9: Generate Risk Codes
-- This script generates risk codes in PREFIX-ID format
-- Date: 2026-04-11

-- Generate risk codes using center prefix
UPDATE risks r
JOIN centers c ON r.center_id = c.id
SET r.risk_code = CONCAT(c.prefix, '-', r.id)
WHERE r.risk_code IS NULL;

-- Check how many risk codes were generated
SELECT COUNT(*) as risks_with_code FROM risks WHERE risk_code IS NOT NULL;

-- Check how many risks still have NULL risk_code
SELECT COUNT(*) as risks_without_code FROM risks WHERE risk_code IS NULL;

-- Show sample generated risk codes
SELECT id, risk_code, center_id, subject 
FROM risks 
WHERE risk_code IS NOT NULL
LIMIT 10;

-- Show risk code distribution by center
SELECT 
    c.prefix,
    c.name as center_name,
    COUNT(*) as risk_count
FROM risks r
JOIN centers c ON r.center_id = c.id
WHERE r.risk_code IS NOT NULL
GROUP BY c.id, c.prefix, c.name
ORDER BY c.prefix;

-- Success message
SELECT 'Risk codes generated successfully' AS status;
