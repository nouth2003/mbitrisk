-- Phase 8: VALIDATION - Validate data integrity after unification
-- Date: 2026-04-21

-- This script validates the data integrity after all phases are complete

SELECT '=== Phase 8 Validation ===' as validation_section;

-- Validation 1: Check if centers table exists and has data
SELECT '1. Centers table existence and data' as check_name,
       COUNT(*) as centers_count
FROM centers;

-- Validation 2: Check if all centers have prefix (optional - some may be NULL)
SELECT '2. Centers with prefix' as check_name,
       COUNT(*) as centers_with_prefix,
       COUNT(*) - COUNT(prefix) as centers_without_prefix
FROM centers;

-- Validation 3: Check if team table has center_id column
SELECT '3. Team table has center_id column' as check_name,
       COUNT(*) as teams_count,
       COUNT(center_id) as teams_with_center_id,
       COUNT(*) - COUNT(center_id) as teams_without_center_id
FROM team;

-- Validation 4: Check if all teams have center_id assigned (should be 0)
SELECT '4. Teams without center_id (should be 0)' as check_name,
       COUNT(*) as teams_missing_center_id
FROM team
WHERE center_id IS NULL;

-- Validation 5: Check if risks table has center_id and team_id columns
SELECT '5. Risks table has center_id and team_id columns' as check_name,
       COUNT(*) as risks_count,
       COUNT(center_id) as risks_with_center_id,
       COUNT(team_id) as risks_with_team_id,
       COUNT(*) - COUNT(center_id) as risks_without_center_id,
       COUNT(*) - COUNT(team_id) as risks_without_team_id
FROM risks;

-- Validation 6: Check if all risks have team_id assigned (should be 0)
SELECT '6. Risks without team_id (should be 0)' as check_name,
       COUNT(*) as risks_missing_team_id
FROM risks
WHERE team_id IS NULL;

-- Validation 7: Check if all risks have center_id assigned (should be 0)
SELECT '7. Risks without center_id (should be 0)' as check_name,
       COUNT(*) as risks_missing_center_id
FROM risks
WHERE center_id IS NULL;

-- Validation 8: Check if center_id matches team.center_id (should be 0)
SELECT '8. Risks with mismatched center_id (should be 0)' as check_name,
       COUNT(*) as risks_with_mismatched_center_id
FROM risks r
JOIN team t ON r.team_id = t.value
WHERE r.center_id != t.center_id;

-- Validation 9: Show details of risks with mismatched center_id (if any)
SELECT '9. Details of risks with mismatched center_id' as check_name,
       r.id as risk_id,
       r.subject,
       r.team_id,
       r.center_id as risk_center_id,
       t.center_id as team_center_id
FROM risks r
JOIN team t ON r.team_id = t.value
WHERE r.center_id != t.center_id
LIMIT 10;

-- Validation 10: Check if risk_code follows expected pattern (prefix-number)
SELECT '10. Risks with invalid risk_code format' as check_name,
       COUNT(*) as risks_with_invalid_risk_code
FROM risks r
JOIN centers c ON r.center_id = c.id
WHERE r.risk_code NOT LIKE CONCAT(c.prefix, '-%')
OR r.risk_code IS NULL;

-- Validation 11: Check if risk_code matches expected pattern (center.prefix + '-' + risk.id)
SELECT '11. Risks with mismatched risk_code (should be 0)' as check_name,
       COUNT(*) as risks_with_mismatched_risk_code
FROM risks r
JOIN centers c ON r.center_id = c.id
WHERE r.risk_code != CONCAT(c.prefix, '-', r.id);

-- Validation 12: Show details of risks with mismatched risk_code (if any)
SELECT '12. Details of risks with mismatched risk_code' as check_name,
       r.id as risk_id,
       r.risk_code as actual_risk_code,
       CONCAT(c.prefix, '-', r.id) as expected_risk_code,
       c.prefix as center_prefix
FROM risks r
JOIN centers c ON r.center_id = c.id
WHERE r.risk_code != CONCAT(c.prefix, '-', r.id)
LIMIT 10;

-- Validation 13: Check if review_cycles table has center_id column
SELECT '13. Review cycles table has center_id column' as check_name,
       COUNT(*) as review_cycles_count,
       COUNT(center_id) as cycles_with_center_id,
       COUNT(*) - COUNT(center_id) as cycles_without_center_id
FROM risk_review_cycles;

-- Validation 14: Check if all review cycles have center_id assigned (should be 0)
SELECT '14. Review cycles without center_id (should be 0)' as check_name,
       COUNT(*) as cycles_missing_center_id
FROM risk_review_cycles
WHERE center_id IS NULL;

-- Validation 15: Check if rbac_user_scope table exists
SELECT '15. RBAC user scope table existence' as check_name,
       COUNT(*) as user_scope_count
FROM rbac_user_scope;

-- Validation 16: Check if all users with scope have valid scope_type
SELECT '16. Users with invalid scope_type (should be 0)' as check_name,
       COUNT(*) as users_with_invalid_scope
FROM rbac_user_scope
WHERE scope_type NOT IN ('GLOBAL', 'CENTER', 'TEAM');

-- Validation 17: Check if CENTER scope has center_id
SELECT '17. CENTER scope without center_id (should be 0)' as check_name,
       COUNT(*) as center_scope_missing_center_id
FROM rbac_user_scope
WHERE scope_type = 'CENTER' AND center_id IS NULL;

-- Validation 18: Check if TEAM scope has team_id
SELECT '18. TEAM scope without team_id (should be 0)' as check_name,
       COUNT(*) as team_scope_missing_team_id
FROM rbac_user_scope
WHERE scope_type = 'TEAM' AND team_id IS NULL;

-- Validation 19: Check if GLOBAL scope has no center_id or team_id
SELECT '19. GLOBAL scope with center_id or team_id (should be 0)' as check_name,
       COUNT(*) as global_scope_with_ids
FROM rbac_user_scope
WHERE scope_type = 'GLOBAL' AND (center_id IS NOT NULL OR team_id IS NOT NULL);

-- Validation 20: Check if team.center_id matches centers.id for all teams
SELECT '20. Teams with invalid center_id (should be 0)' as check_name,
       COUNT(*) as teams_with_invalid_center_id
FROM team t
LEFT JOIN centers c ON t.center_id = c.id
WHERE t.center_id IS NOT NULL AND c.id IS NULL;

-- Summary
SELECT '=== Validation Summary ===' as validation_section;
SELECT 'Total validations performed' as summary, 20 as count;
SELECT 'Please review the results above. All counts marked as "should be 0" should return 0.' as note;
