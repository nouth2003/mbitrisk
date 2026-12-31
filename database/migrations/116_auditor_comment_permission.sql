-- 116: AUDITOR comment capability alignment (policy: risk.comment = ALLOW)
-- Adds comment_risk_management to AUDITOR role only. Does not grant riskmanagement or modify_risks.

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` = 'comment_risk_management'
WHERE UPPER(r.slug) = 'AUDITOR'
  AND NOT EXISTS (
      SELECT 1
      FROM role_permissions rp
      WHERE rp.role_id = r.id
        AND rp.permission_id = p.id
  );
