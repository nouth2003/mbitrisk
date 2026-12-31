-- ============================================================================
-- Migration: 20261224_sc_code_governance_ownership.sql
-- Workstream: MBIT Security Control Code Governance (R1-H Stage 1)
-- Approved Decisions: DEC-02A (Option D Hybrid), DEC-02B (Option D), GDR-03..10
-- Target Engine: MariaDB 10.11.16 (Additive-Only; Zero Existing Table Changes)
-- ============================================================================

-- MIG-CCG-01: Transaction-Safe Global Code Sequence Table (GDR-09)
CREATE TABLE IF NOT EXISTS cm_code_sequences (
  sequence_key VARCHAR(64) NOT NULL,
  entity_type ENUM('SECURITY_CONTROL','MEASURE') NOT NULL,
  prefix VARCHAR(32) NOT NULL,
  pad_length TINYINT UNSIGNED NOT NULL DEFAULT 6,
  last_value BIGINT UNSIGNED NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (sequence_key),
  UNIQUE KEY uq_cm_seq_type_prefix (entity_type, prefix)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

START TRANSACTION;
INSERT INTO cm_code_sequences (sequence_key, entity_type, prefix, pad_length, last_value, is_active)
VALUES ('SECURITY_CONTROL', 'SECURITY_CONTROL', 'SC', 6, 3, 1),
       ('MEASURE', 'MEASURE', 'MSR', 6, 35, 1)
ON DUPLICATE KEY UPDATE updated_at = updated_at;
COMMIT;

-- MIG-CCG-02: Security Control Team Ownership Table (DEC-02A Option D)
-- Enforces at DB level:
--   1. At most one ACTIVE PRIMARY Team Owner per Security Control (uq_cto_active_primary)
--   2. No duplicate ACTIVE Team assignment per Security Control (uq_cto_active_pair)
--   3. Full soft-ended historical retention (status = 'ENDED', never hard-deleted)
CREATE TABLE IF NOT EXISTS cm_control_team_owners (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  library_control_id INT(11) NOT NULL COMMENT 'FK -> ce_control_library.id (signed INT(11))',
  team_id INT(11) NOT NULL COMMENT 'FK -> team.value (signed INT(11))',
  ownership_type ENUM('PRIMARY','SUPPORTING') NOT NULL,
  status ENUM('ACTIVE','ENDED') NOT NULL DEFAULT 'ACTIVE',
  effective_from DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  effective_to DATETIME DEFAULT NULL,
  created_by INT(10) unsigned NOT NULL,
  ended_by INT(10) unsigned DEFAULT NULL,
  assignment_reason TEXT DEFAULT NULL,
  audit_operation_id CHAR(36) DEFAULT NULL COMMENT 'Correlates to cm_audit_log.operation_id',
  active_primary_key INT(11) GENERATED ALWAYS AS (
    CASE WHEN status = 'ACTIVE' AND ownership_type = 'PRIMARY'
         THEN library_control_id ELSE NULL END
  ) STORED,
  active_pair_key VARCHAR(64) GENERATED ALWAYS AS (
    CASE WHEN status = 'ACTIVE'
         THEN CONCAT(library_control_id, ':', team_id) ELSE NULL END
  ) STORED,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cto_active_primary (active_primary_key),
  UNIQUE KEY uq_cto_active_pair (active_pair_key),
  KEY idx_cto_control_status (library_control_id, status, ownership_type),
  KEY idx_cto_team_status (team_id, status),
  KEY idx_cto_audit_op (audit_operation_id),
  CONSTRAINT fk_cto_control FOREIGN KEY (library_control_id) REFERENCES ce_control_library(id),
  CONSTRAINT fk_cto_team FOREIGN KEY (team_id) REFERENCES team(value),
  CONSTRAINT chk_cto_dates CHECK (effective_to IS NULL OR effective_to >= effective_from),
  CONSTRAINT chk_cto_ended_state CHECK (
    (status = 'ACTIVE' AND effective_to IS NULL AND ended_by IS NULL)
    OR (status = 'ENDED' AND effective_to IS NOT NULL AND ended_by IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
