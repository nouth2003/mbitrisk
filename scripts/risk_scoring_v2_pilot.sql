-- V2 pilot migration helpers (run manually; review cohort before applying)
-- Replace display IDs / internal IDs with your pilot set.

-- Stage 1: register pilot display IDs (works even when global flag is off)
INSERT INTO settings (name, value)
VALUES ('risk_scoring_v2_pilot_risk_ids', '1042,1087,1103')
ON DUPLICATE KEY UPDATE value = VALUES(value);

-- Stage 2: mark pilot risks as v2 (internal id via risk_parse_input_id(display_id))
UPDATE risks
SET risk_calculation_version = 'v2'
WHERE id IN (42, 87, 103);

-- Stage 3 (optional): enable global v2 for new risks only
-- UPDATE settings SET value = '1' WHERE name = 'risk_scoring_v2_enabled';
-- UPDATE settings SET value = '1' WHERE name = 'risk_scoring_v2_default_new';

-- Rollback pilot
-- UPDATE settings SET value = '' WHERE name = 'risk_scoring_v2_pilot_risk_ids';
-- UPDATE risks SET risk_calculation_version = 'v1' WHERE id IN (42, 87, 103);
