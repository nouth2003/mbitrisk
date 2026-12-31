-- VRM RBAC-only cutover — run against production/staging DB before VRM_COMPAT_MODE=false
-- Requires: user, permission_to_user, permissions, rbac_assignments tables

-- 1) Enabled users with VRM session permissions but NO rbac_assignments
SELECT u.value AS user_id, u.name, u.user AS username,
       GROUP_CONCAT(DISTINCT p.key ORDER BY p.key) AS vrm_permissions
FROM user u
INNER JOIN permission_to_user ptu ON ptu.user_id = u.value
INNER JOIN permissions p ON p.id = ptu.permission_id
    AND p.key IN (
        'vrm_assessment_view', 'vrm_assessment_create', 'vrm_assessment_edit',
        'vrm_assessment_submit', 'vrm_assessment_approve_level1',
        'vrm_assessment_approve_level2', 'vrm_assessment_reject'
    )
LEFT JOIN rbac_assignments ra ON ra.user_id = u.value
WHERE u.enabled = 1
  AND ra.id IS NULL
GROUP BY u.value, u.name, u.user
ORDER BY u.value;

-- 2) Count (must be 0 before cutover)
SELECT COUNT(DISTINCT u.value) AS legacy_vrm_users_without_rbac
FROM user u
INNER JOIN permission_to_user ptu ON ptu.user_id = u.value
INNER JOIN permissions p ON p.id = ptu.permission_id
    AND p.key LIKE 'vrm_assessment_%'
LEFT JOIN rbac_assignments ra ON ra.user_id = u.value
WHERE u.enabled = 1 AND ra.id IS NULL;

-- 3) Active users with zero rbac_assignments (informational)
SELECT u.value AS user_id, u.name
FROM user u
LEFT JOIN rbac_assignments ra ON ra.user_id = u.value
WHERE u.enabled = 1 AND ra.id IS NULL
ORDER BY u.value
LIMIT 500;

-- 4) RBAC assignment coverage for users who touched VRM assessments
SELECT DISTINCT a.requested_by AS user_id, u.name,
       (SELECT COUNT(*) FROM rbac_assignments ra WHERE ra.user_id = a.requested_by) AS rbac_rows
FROM vendor_risk_assessments a
INNER JOIN user u ON u.value = a.requested_by
WHERE u.enabled = 1
HAVING rbac_rows = 0;
