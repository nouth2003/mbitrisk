-- 120: Make VRM / Third-Party permissions assignable via "User Responsibilities".
--
-- The permissions widget (get_grouped_permissions) only shows permissions that are
-- linked to a permission group. Most VRM / third-party / TPRM permissions had no
-- group, so they could not be granted when creating/editing a business role.

-- Create a dedicated permission group for VRM / third-party risk.
INSERT INTO permission_groups (name, description, `order`)
SELECT 'VRM / Third-Party',
       'Permissions for vendor risk management (assessments, templates, catalog, reports, audit)',
       6
WHERE NOT EXISTS (SELECT 1 FROM permission_groups WHERE name = 'VRM / Third-Party');

-- Link every VRM / third-party / TPRM permission to the new group.
INSERT INTO permission_to_permission_group (permission_id, permission_group_id)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE g.name = 'VRM / Third-Party'
  AND (p.`key` LIKE 'vrm.%' OR p.`key` LIKE 'vrm_%' OR p.`key` LIKE 'third%' OR p.`key` LIKE 'tprm%')
  AND NOT EXISTS (
      SELECT 1 FROM permission_to_permission_group x
      WHERE x.permission_id = p.id AND x.permission_group_id = g.id
  );

-- Keep VRM permissions in a single group: remove the legacy "Assessments" membership
-- (the plain "assessments" menu permission stays in "Assessments").
DELETE x FROM permission_to_permission_group x
JOIN permissions p ON p.id = x.permission_id
JOIN permission_groups g ON g.id = x.permission_group_id
WHERE g.name = 'Assessments'
  AND (p.`key` LIKE 'vrm.%' OR p.`key` LIKE 'vrm_%' OR p.`key` LIKE 'third%' OR p.`key` LIKE 'tprm%');