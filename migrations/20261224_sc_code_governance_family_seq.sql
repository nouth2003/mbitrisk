-- ============================================================================
-- Migration: 20261224_sc_code_governance_family_seq.sql
-- Purpose: Add transaction-safe CONTROL_FAMILY sequence (ENT-CF-XXX, GDR-02/09)
-- ============================================================================

ALTER TABLE cm_code_sequences
  MODIFY COLUMN entity_type ENUM('SECURITY_CONTROL','MEASURE','CONTROL_FAMILY') NOT NULL;

START TRANSACTION;
INSERT INTO cm_code_sequences (sequence_key, entity_type, prefix, pad_length, last_value, is_active)
VALUES ('CONTROL_FAMILY', 'CONTROL_FAMILY', 'ENT-CF', 3, 0, 1)
ON DUPLICATE KEY UPDATE updated_at = updated_at;
COMMIT;
