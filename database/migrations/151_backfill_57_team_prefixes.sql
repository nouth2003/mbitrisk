-- Migration 151: Controlled Backfill of 57 Owner-Approved Team Prefixes
--
-- Approved by: bacpn5 — CTO (2026-12-25)
-- Keyed strictly by immutable team.value PK.
-- Zero modifications to team.value, team.name, team.center_id, centers.prefix,
-- risks.risk_code, user_to_team, role_scopes, or Control records.

START TRANSACTION;

SET @op_id := REPLACE(UUID(), '-', '');

UPDATE team SET prefix = 'GROUPIT'    WHERE value = 1  AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'ITRISK'     WHERE value = 2  AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'INVEST'     WHERE value = 3  AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BACUST'     WHERE value = 4  AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BADIG'      WHERE value = 5  AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BACR'       WHERE value = 6  AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BATFS'      WHERE value = 7  AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'DIGTEST'    WHERE value = 8  AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'CORETEST'   WHERE value = 9  AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'INTTEST'    WHERE value = 10 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BABIZ'      WHERE value = 11 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'ITQAS'      WHERE value = 12 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BACORP'     WHERE value = 13 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BATREAS'    WHERE value = 14 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'TESTPLAT'   WHERE value = 15 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'PMO'        WHERE value = 16 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'COREBANK'   WHERE value = 17 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'INTSOL'     WHERE value = 18 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'AUTOTECH'   WHERE value = 19 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'INTEG'      WHERE value = 20 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'APPARC'     WHERE value = 21 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'DIGTECH'    WHERE value = 22 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'RETAILTECH' WHERE value = 23 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BPMAUTO'    WHERE value = 24 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'CUSTTECH'   WHERE value = 25 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'VATECH'     WHERE value = 26 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'CVTECH'     WHERE value = 27 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'LANGTECH'   WHERE value = 28 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'AIRND'      WHERE value = 29 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'ITSUPPORT'  WHERE value = 30 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'ITCENT'     WHERE value = 31 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'ITSOUTH'    WHERE value = 32 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'ITOPS'      WHERE value = 33 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'APP'        WHERE value = 34 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'DBA'        WHERE value = 35 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'IMPCTRL'    WHERE value = 36 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'NETWORK'    WHERE value = 37 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'SERVER'     WHERE value = 38 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'DCINFRA'    WHERE value = 39 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'CLOUD'      WHERE value = 40 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'SOC'        WHERE value = 41 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'SECOPS'     WHERE value = 42 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'SECGOV'     WHERE value = 43 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'CNTTRISK'   WHERE value = 51 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'DATAARC'    WHERE value = 53 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'DATAGOV'    WHERE value = 54 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'DATASTR'    WHERE value = 55 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'RETAILAN'   WHERE value = 56 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'CORPAN'     WHERE value = 57 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'MGMTAN'     WHERE value = 58 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BIZMODEL'   WHERE value = 59 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'MODELTECH'  WHERE value = 60 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BIGDATA'    WHERE value = 61 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'DATATEST'   WHERE value = 62 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'BIZDATA'    WHERE value = 63 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'PLATDATA'   WHERE value = 64 AND (prefix IS NULL OR prefix = '');
UPDATE team SET prefix = 'PAYMENT'    WHERE value = 65 AND (prefix IS NULL OR prefix = '');

-- Register all 57 issued Team Prefixes in permanent no-reuse registry
INSERT IGNORE INTO team_prefix_registry (prefix, team_id, assigned_by)
SELECT prefix, value, 1
FROM team
WHERE prefix IS NOT NULL AND prefix <> '';

-- Record auditable UPDATE events in team_audit_log
INSERT INTO team_audit_log
    (team_id, actor_user_id, action, before_json, after_json, details, operation_id)
SELECT
    t.value,
    1,
    'UPDATE',
    JSON_OBJECT('team', JSON_OBJECT('value', t.value, 'name', t.name, 'prefix', NULL, 'center_id', t.center_id)),
    JSON_OBJECT('team', JSON_OBJECT('value', t.value, 'name', t.name, 'prefix', t.prefix, 'center_id', t.center_id)),
    CONCAT('Controlled Team Prefix backfill (', t.prefix, ') approved by bacpn5 — CTO (Migration 151)'),
    @op_id
FROM team t
WHERE t.value IN (
    1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,
    31,32,33,34,35,36,37,38,39,40,41,42,43,51,53,54,55,56,57,58,59,60,61,62,63,64,65
)
  AND t.prefix IS NOT NULL;

COMMIT;
