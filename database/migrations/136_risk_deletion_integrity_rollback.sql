--
-- Rollback for migration 136.
--
-- WARNING: rollback only after application code no longer depends on
-- risk_deletion_jobs / audit_log.operation_id, and after an approved backup.
--
-- Dropping audit_log.operation_id removes the idempotency key for deletion
-- audit events. Preserve/export the job table before running this script.

ALTER TABLE risks DROP INDEX idx_risks_center_id_id;
ALTER TABLE risks DROP INDEX idx_risks_team_id_id;

ALTER TABLE audit_log DROP INDEX idx_audit_log_operation_id;
ALTER TABLE audit_log DROP COLUMN operation_id;

DROP TABLE IF EXISTS risk_deletion_jobs;
