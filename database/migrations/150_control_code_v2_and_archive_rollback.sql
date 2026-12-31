-- Rollback for Migration 150: Control Code V2 & Controlled Archival
--
-- NOTE: For full point-in-time restoration of pre-150 state, restore the pre-150 backup snapshot.
-- This script reverses schema additions and re-activates legacy sequence rows.

UPDATE cm_code_sequences
SET is_active = 1
WHERE sequence_key IN ('CONTROL_FAMILY', 'MEASURE', 'SECURITY_CONTROL');

DELETE FROM cm_code_sequences
WHERE sequence_key IN ('CONTROL_FAMILY_V2', 'MEASURE_V2')
   OR sequence_key LIKE 'SC_TEAM:%';

DROP TABLE IF EXISTS cm_issued_code_registry;

ALTER TABLE framework_controls
    DROP INDEX IF EXISTS idx_fc_control_number;

ALTER TABLE team
    DROP COLUMN IF EXISTS status;
