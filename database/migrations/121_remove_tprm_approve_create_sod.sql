-- 121: Remove the TPRM "approve vs create" SoD rule.
--
-- A single role may legitimately hold both third_party_risk.create and
-- third_party_risk.approve.l1 (full TPRM lifecycle), so drop this pair from the
-- permission-level SoD matrix.

DELETE s FROM rbac_permission_sod s
INNER JOIN permissions p1 ON p1.id = s.permission_id_1
INNER JOIN permissions p2 ON p2.id = s.permission_id_2
WHERE (p1.`key` = 'third_party_risk.create' AND p2.`key` = 'third_party_risk.approve.l1')
   OR (p1.`key` = 'third_party_risk.approve.l1' AND p2.`key` = 'third_party_risk.create');