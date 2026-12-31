--
-- Rollback for migration 137.
--
-- WARNING: only run after application code no longer depends on the unique
-- audit key or the atomic job claim. Take an approved backup first.
--
-- PROCESSING jobs must be returned to a retryable state before the enum is
-- narrowed, otherwise their status would be truncated.

ALTER TABLE risk_deletion_jobs DROP INDEX idx_risk_deletion_claim;
ALTER TABLE risk_deletion_jobs DROP COLUMN claimed_by;
ALTER TABLE risk_deletion_jobs DROP COLUMN claimed_at;

UPDATE risk_deletion_jobs SET status = 'PENDING' WHERE status = 'PROCESSING';

ALTER TABLE risk_deletion_jobs
    MODIFY COLUMN status ENUM(
        'PENDING',
        'DELETED',
        'DELETED_AUDIT_PENDING',
        'DELETED_CLEANUP_PENDING',
        'COMPLETED',
        'FAILED_ROLLED_BACK',
        'REJECTED_SCOPE',
        'BLOCKED_DEPENDENCIES'
    ) NOT NULL DEFAULT 'PENDING';

ALTER TABLE audit_log DROP INDEX uk_audit_operation_risk;
