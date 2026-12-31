-- 117: Third-party Risk Management — restricted read capabilities (RISK_TEAM only)
-- Capabilities: template view, template set view, report view, audit view

INSERT INTO permissions (`key`, category, name, description, `order`)
SELECT v.`key`, v.category, v.name, v.description, v.`order`
FROM (
    SELECT 'thirdparty.template.view' AS `key`, 'RISK' AS category,
           'Third-party Risk Templates View' AS name,
           'View third-party risk template catalog' AS description, 920 AS `order`
    UNION ALL SELECT 'thirdparty.templateset.view', 'RISK',
           'Third-party Template Sets View',
           'View third-party risk template sets', 921
    UNION ALL SELECT 'thirdparty.report.view', 'RISK',
           'Third-party Risk Report View',
           'View third-party risk management reports', 922
    UNION ALL SELECT 'thirdparty.audit.view', 'RISK',
           'Third-party Audit Log View',
           'View third-party risk management audit log', 923
) AS v
WHERE NOT EXISTS (SELECT 1 FROM permissions p WHERE p.`key` = v.`key`);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN (
    'thirdparty.template.view',
    'thirdparty.templateset.view',
    'thirdparty.report.view',
    'thirdparty.audit.view'
)
WHERE UPPER(r.slug) = 'RISK_TEAM'
  AND NOT EXISTS (
      SELECT 1
      FROM role_permissions rp
      WHERE rp.role_id = r.id
        AND rp.permission_id = p.id
  );
