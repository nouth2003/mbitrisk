--
-- Rollback for migration 138.
--
-- WARNING: this drops the Team CRUD audit trail. Export the table first if
-- the audit records must be retained for compliance or incident review.

DROP TABLE IF EXISTS team_audit_log;
