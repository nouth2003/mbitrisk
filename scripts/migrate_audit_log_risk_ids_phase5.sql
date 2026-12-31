-- Phase 5 / 5.1: audit_log risk_id integrity and optional one-time cleanup.
--
-- 1) Preview legacy-encoded rows (risk_id = internal + 1000, no canonical risks.id):
SELECT al.risk_id, COUNT(*) AS row_count,
       (al.risk_id - 1000) AS inferred_internal_id
FROM audit_log al
LEFT JOIN risks r_canon ON r_canon.id = al.risk_id
INNER JOIN risks r_legacy ON r_legacy.id = al.risk_id - 1000
WHERE al.risk_id >= 1000
  AND r_canon.id IS NULL
GROUP BY al.risk_id
ORDER BY row_count DESC;

-- 2) High risk_id values that ARE canonical (real risks.id >= 1000) — expected after Phase 5:
SELECT al.risk_id, COUNT(*) AS row_count
FROM audit_log al
INNER JOIN risks r ON r.id = al.risk_id
WHERE al.risk_id >= 1000
GROUP BY al.risk_id
ORDER BY row_count DESC
LIMIT 20;

-- 3) Optional one-time cleanup (ONLY legacy-encoded rows; backup first):
-- UPDATE audit_log al
-- INNER JOIN risks r ON r.id = al.risk_id - 1000
-- LEFT JOIN risks r_canon ON r_canon.id = al.risk_id
-- SET al.risk_id = r.id
-- WHERE al.risk_id >= 1000
--   AND r_canon.id IS NULL;

-- 4) Orphan cleanup (risk_id with no matching risk at all):
-- UPDATE audit_log
-- SET risk_id = risk_id - 1000
-- WHERE risk_id >= 1000
--   AND risk_id NOT IN (SELECT id FROM risks)
--   AND (risk_id - 1000) IN (SELECT id FROM risks);
