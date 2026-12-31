-- Migration 150: Control Code V2 (CF-001, {TEAM_PREFIX}-SC-001, CM-0001) & Controlled Archival (DEC-CODE-05 Option 2)
--
-- ZERO DELETE/TRUNCATE/DROP statements.
-- Preserves 100% of:
--   - 44 ENTERPRISE_CONTROL rows (ISO27001-*)
--   - All cm_control_implementations & cm_risk_control_mappings
--   - All 1,815 active non-bridge Legacy Controls (framework_controls, cm_legacy_control_registry, cm_measure_source_map)
--   - All cm_measure_catalog rows (CATALOG & LEGACY_CONTROL)
--   - All cm_audit_log rows & Risk Management tables

-- 1. Add Team lifecycle status (DEC-CODE-07)
ALTER TABLE team
    ADD COLUMN IF NOT EXISTS status ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE'
        COMMENT 'Team operational status; INACTIVE teams cannot create new Security Controls'
        AFTER prefix;

-- 2. Permanent issued-code ledger to guarantee zero code reuse across entities (DEC-CODE-06)
CREATE TABLE IF NOT EXISTS cm_issued_code_registry (
    code VARCHAR(64) NOT NULL,
    entity_type ENUM('CONTROL_FAMILY','SECURITY_CONTROL','MEASURE') NOT NULL,
    entity_id INT(11) DEFAULT NULL,
    team_id INT(11) DEFAULT NULL,
    issued_by INT(10) unsigned NOT NULL DEFAULT 0,
    issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (code),
    KEY idx_cicr_entity (entity_type, entity_id),
    KEY idx_cicr_team (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Index framework_controls.control_number for fast CM-0001 Legacy collision checks (DEC-CODE-04)
ALTER TABLE framework_controls
    ADD INDEX IF NOT EXISTS idx_fc_control_number (control_number);

-- 4. Seed V2 global sequences and deactivate legacy sequences (preserving historical rows)
INSERT IGNORE INTO cm_code_sequences (sequence_key, entity_type, prefix, pad_length, last_value, is_active)
VALUES
    ('CONTROL_FAMILY_V2', 'CONTROL_FAMILY', 'CF', 3, 0, 1),
    ('MEASURE_V2', 'MEASURE', 'CM', 4, 0, 1);

UPDATE cm_code_sequences
SET is_active = 0
WHERE sequence_key IN ('CONTROL_FAMILY', 'MEASURE', 'SECURITY_CONTROL');

-- 5. Seed permanent registry with existing codes so historical codes can never be reused
INSERT IGNORE INTO cm_issued_code_registry (code, entity_type, entity_id, team_id, issued_by)
SELECT family_code, 'CONTROL_FAMILY', id, owner_team_id, COALESCE(created_by, 1)
FROM cm_control_families;

INSERT IGNORE INTO cm_issued_code_registry (code, entity_type, entity_id, team_id, issued_by)
SELECT control_id, 'SECURITY_CONTROL', id, NULL, COALESCE(created_by, 1)
FROM ce_control_library
WHERE control_entity_type = 'SECURITY_CONTROL';

INSERT IGNORE INTO cm_issued_code_registry (code, entity_type, entity_id, team_id, issued_by)
SELECT measure_code, 'MEASURE', id, NULL, COALESCE(created_by, 1)
FROM cm_measure_catalog;

-- 6. Controlled Archival of legacy ENT-CF-* Families and SC-* Security Controls (DEC-CODE-05 Option 2)
--    Strictly excludes ENTERPRISE_CONTROL rows (ISO27001-*), Legacy Controls, and Measures.
START TRANSACTION;

UPDATE cm_control_families
SET lifecycle_status = 'archived',
    updated_at = NOW()
WHERE family_code LIKE 'ENT-CF-%'
  AND lifecycle_status <> 'archived';

UPDATE ce_control_library
SET status = 'inactive',
    approval_status = 'deprecated',
    is_historical = 1,
    historical_reason = 'Archived under DEC-CODE-05 Controlled Archival & Rebuild',
    updated_at = NOW()
WHERE control_entity_type = 'SECURITY_CONTROL'
  AND control_id LIKE 'SC-%'
  AND (is_historical = 0 OR status <> 'inactive' OR approval_status <> 'deprecated');

UPDATE cm_control_family_map cfm
INNER JOIN cm_control_families cf ON cf.id = cfm.family_id
SET cfm.membership_status = 'REMOVED',
    cfm.removed_at = NOW(),
    cfm.removal_reason = 'Archived under DEC-CODE-05 Controlled Archival & Rebuild'
WHERE cf.family_code LIKE 'ENT-CF-%'
  AND cfm.membership_status = 'ACTIVE';

UPDATE cm_control_measure_map cmm
INNER JOIN ce_control_library cl ON cl.id = cmm.library_control_id
SET cmm.membership_status = 'REMOVED',
    cmm.effective_to = CURDATE(),
    cmm.removed_at = NOW(),
    cmm.removal_reason = 'Archived under DEC-CODE-05 Controlled Archival & Rebuild'
WHERE cl.control_entity_type = 'SECURITY_CONTROL'
  AND cl.control_id LIKE 'SC-%'
  AND cmm.membership_status = 'ACTIVE';

UPDATE cm_control_team_owners cto
INNER JOIN ce_control_library cl ON cl.id = cto.library_control_id
SET cto.status = 'ENDED',
    cto.effective_to = NOW(),
    cto.ended_by = 1
WHERE cl.control_entity_type = 'SECURITY_CONTROL'
  AND cl.control_id LIKE 'SC-%'
  AND cto.status = 'ACTIVE';

INSERT INTO cm_audit_log
    (operation_id, object_type, object_id, action, actor_user_id, after_json)
VALUES
    (UUID(), 'CONTROL_CODE_V2', 150, 'DEC_CODE_05_ARCHIVE', 1,
     '{"migration":150,"cf_format":"CF-001","sc_format":"{TEAM_PREFIX}-SC-001","cm_format":"CM-0001","strategy":"Option 2 Controlled Archival"}');

COMMIT;
