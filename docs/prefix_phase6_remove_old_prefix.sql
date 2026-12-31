-- Prefix Standardization Phase 6: Remove Old Prefix Logic
-- This script clears old risk_code values to prepare for new prefix-based generation
-- Date: 2026-04-11

-- Clear old risk_code values
UPDATE risks
SET risk_code = NULL;

-- Verify risk_code is cleared
SELECT COUNT(*) as risks_with_null_risk_code FROM risks WHERE risk_code IS NULL;

-- Show sample risks to verify
SELECT id, risk_code, center_id FROM risks LIMIT 5;

-- Success message
SELECT 'Old prefix logic removed successfully' AS status;
