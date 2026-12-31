-- Migration 009: Risk scale 1–25 (remove legacy 1–10 normalization)
-- Run against SimpleRisk / mbrisk database AFTER deploying code changes.
-- BACKUP YOUR DATABASE BEFORE RUNNING.

START TRANSACTION;

-- ---------------------------------------------------------------------------
-- 1. Risk level thresholds (1–25 scale)
--    LOW: 1–5 | MEDIUM: 6–10 | HIGH: ≥12 | VERY HIGH: ≥20
-- ---------------------------------------------------------------------------
UPDATE `risk_levels` SET `value` = 1  WHERE `name` = 'Low';
UPDATE `risk_levels` SET `value` = 6  WHERE `name` = 'Medium';
UPDATE `risk_levels` SET `value` = 12 WHERE `name` = 'High';
UPDATE `risk_levels` SET `value` = 20 WHERE `name` = 'Very High';

-- ---------------------------------------------------------------------------
-- 2. Recalculate classic inherent scores from L × I (no normalization)
-- ---------------------------------------------------------------------------
UPDATE `risk_scoring`
SET `calculated_risk` = ROUND(`CLASSIC_likelihood` * `CLASSIC_impact`, 2)
WHERE `scoring_method` = 1
  AND `CLASSIC_likelihood` > 0
  AND `CLASSIC_impact` > 0;

-- ---------------------------------------------------------------------------
-- 3. Convert stored scores that still look like legacy 1–10 normalized values
--    Heuristic: classic scoring, score ≤ 10, L×I would exceed stored value
-- ---------------------------------------------------------------------------
UPDATE `risk_scoring` rs
SET rs.`calculated_risk` = ROUND(rs.`calculated_risk` * 2.5, 2)
WHERE rs.`scoring_method` = 1
  AND rs.`calculated_risk` > 0
  AND rs.`calculated_risk` <= 10
  AND (rs.`CLASSIC_likelihood` * rs.`CLASSIC_impact`) > rs.`calculated_risk` + 0.01;

-- Current / target CE columns (raw L×I when present)
UPDATE `risk_scoring`
SET `current_risk` = ROUND(`current_likelihood` * `current_impact`, 2)
WHERE `current_likelihood` > 0 AND `current_impact` > 0
  AND (`current_risk` IS NULL OR `current_risk` <= 10);

UPDATE `risk_scoring`
SET `target_risk` = ROUND(`target_likelihood` * `target_impact`, 2)
WHERE `target_likelihood` > 0 AND `target_impact` > 0
  AND (`target_risk` IS NULL OR `target_risk` <= 10);

-- Legacy column name if still present
UPDATE `risk_scoring`
SET `residual_risk_new` = ROUND(`target_likelihood` * `target_impact`, 2)
WHERE `target_likelihood` > 0 AND `target_impact` > 0
  AND `residual_risk_new` IS NOT NULL
  AND `residual_risk_new` <= 10;

-- ---------------------------------------------------------------------------
-- 4. Rescore custom risk model lookup table (was capped at 10)
-- ---------------------------------------------------------------------------
UPDATE `custom_risk_model_values`
SET `value` = ROUND(`value` * 2.5, 2)
WHERE `value` > 0 AND `value` <= 10;

-- ---------------------------------------------------------------------------
-- 5. Rescore history tables (optional but keeps charts consistent)
-- ---------------------------------------------------------------------------
UPDATE `risk_scoring_history` h
INNER JOIN `risk_scoring` rs ON rs.id = h.risk_id
SET h.`calculated_risk` = ROUND(h.`calculated_risk` * 2.5, 2)
WHERE rs.`scoring_method` = 1
  AND h.`calculated_risk` > 0
  AND h.`calculated_risk` <= 10
  AND (rs.`CLASSIC_likelihood` * rs.`CLASSIC_impact`) > h.`calculated_risk` + 0.01;

-- ---------------------------------------------------------------------------
-- 6. Mark migration complete (read by legacy-score safeguard)
-- ---------------------------------------------------------------------------
INSERT INTO `settings` (`name`, `value`)
VALUES ('risk_scale_migrated', '1')
ON DUPLICATE KEY UPDATE `value` = '1';

UPDATE `settings`
SET `value` = ROUND(CAST(`value` AS DECIMAL(10,2)) * 2.5, 2)
WHERE `name` = 'default_risk_score'
  AND CAST(`value` AS DECIMAL(10,2)) > 0
  AND CAST(`value` AS DECIMAL(10,2)) <= 10;

COMMIT;

-- ---------------------------------------------------------------------------
-- ROLLBACK (manual — run only if you need to revert threshold + score rescale)
-- ---------------------------------------------------------------------------
-- START TRANSACTION;
-- UPDATE `risk_levels` SET `value` = 2  WHERE `name` = 'Low';
-- UPDATE `risk_levels` SET `value` = 4  WHERE `name` = 'Medium';
-- UPDATE `risk_levels` SET `value` = 6  WHERE `name` = 'High';
-- UPDATE `risk_levels` SET `value` = 9  WHERE `name` = 'Very High';
-- UPDATE `risk_scoring` SET `calculated_risk` = ROUND(`calculated_risk` / 2.5, 2)
--   WHERE `scoring_method` = 1 AND `calculated_risk` > 10;
-- UPDATE `settings` SET `value` = '0' WHERE `name` = 'risk_scale_migrated';
-- COMMIT;
