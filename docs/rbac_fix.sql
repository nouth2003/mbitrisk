-- RBAC normalization fixes (idempotent where possible)
-- Run against mbriskdata after backup.
-- Date: 2026-05-25

-- ---------------------------------------------------------------------------
-- 1) Business role map: new bac (value 27) -> NEW_BAC slug
-- ---------------------------------------------------------------------------
INSERT INTO rbac_business_role_map (business_role_value, primary_role_slug, notes)
SELECT 27, 'NEW_BAC', 'mapped by rbac_fix.sql'
WHERE EXISTS (SELECT 1 FROM user_business_roles WHERE value = 27)
  AND NOT EXISTS (SELECT 1 FROM rbac_business_role_map WHERE business_role_value = 27);

-- ---------------------------------------------------------------------------
-- 2) Seed NEW_BAC role_permissions from USER template (role slug USER, legacy 25)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT dest.id, rp.permission_id
FROM roles dest
INNER JOIN roles src ON src.slug = 'USER'
INNER JOIN role_permissions rp ON rp.role_id = src.id
WHERE dest.slug = 'NEW_BAC'
  AND NOT EXISTS (
    SELECT 1 FROM role_permissions x WHERE x.role_id = dest.id
  );

-- ---------------------------------------------------------------------------
-- 3) Map view_all_risk alias grants to view_all_risks where missing
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT rp.role_id, p_canon.id
FROM role_permissions rp
INNER JOIN permissions p_alias ON p_alias.id = rp.permission_id AND p_alias.`key` = 'view_all_risk'
INNER JOIN permissions p_canon ON p_canon.`key` = 'view_all_risks'
WHERE NOT EXISTS (
    SELECT 1 FROM role_permissions rp2
    WHERE rp2.role_id = rp.role_id AND rp2.permission_id = p_canon.id
);

-- ---------------------------------------------------------------------------
-- 4) Provision GLOBAL role_scopes for enabled users with role_id but no scopes
--    Uses rbac_business_role_map + roles.legacy_business_role_value
-- ---------------------------------------------------------------------------
INSERT INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_by)
SELECT u.value, r.id, 'GLOBAL', NULL, NULL, COALESCE((SELECT MIN(value) FROM user WHERE admin = '1'), 1)
FROM user u
INNER JOIN roles r ON (
    r.legacy_business_role_value = u.role_id
    OR r.slug = (
        SELECT m.primary_role_slug FROM rbac_business_role_map m
        WHERE m.business_role_value = u.role_id LIMIT 1
    )
)
LEFT JOIN role_scopes rs ON rs.user_id = u.value
WHERE u.enabled = 1
  AND u.role_id > 0
  AND rs.id IS NULL
  AND r.slug IS NOT NULL
  AND r.slug <> '';

-- GLOBAL_ADMIN users (business role 1)
INSERT IGNORE INTO role_scopes (user_id, role_id, scope_type, center_id, team_id, created_by)
SELECT u.value, r.id, 'GLOBAL', NULL, NULL, u.value
FROM user u
INNER JOIN roles r ON r.slug = 'GLOBAL_ADMIN'
LEFT JOIN role_scopes rs ON rs.user_id = u.value AND rs.role_id = r.id
WHERE u.enabled = 1
  AND (u.role_id = 1 OR u.admin = '1')
  AND rs.id IS NULL;

-- ---------------------------------------------------------------------------
-- 5) Optional: remove orphan alias permission after roles use view_all_risks
-- Uncomment only after verifying no role_permissions reference id 170
-- DELETE rp FROM role_permissions rp INNER JOIN permissions p ON p.id = rp.permission_id WHERE p.`key` = 'view_all_risk';
-- DELETE FROM permissions WHERE `key` = 'view_all_risk' AND id = 170;
