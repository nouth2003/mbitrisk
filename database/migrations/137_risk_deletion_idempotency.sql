-- Migration 137: DB-enforced Risk deletion audit idempotency + atomic job claim.
--
-- Additive only. No business, audit, or job rows are deleted or rewritten.
--
-- Preflight: the apply script refuses to add uk_audit_operation_risk when
-- duplicate (operation_id, risk_id) audit rows already exist. Resolve those
-- manually (with an approved backup) before applying.

-- One Audit Trail event per Risk per deletion operation, enforced by the DB.
ALTER TABLE audit_log
    ADD UNIQUE KEY uk_audit_operation_risk (operation_id, risk_id);

-- A retryable job can be claimed atomically. PROCESSING prevents two admins
-- from running audit/cleanup for the same job at the same time.
ALTER TABLE risk_deletion_jobs
    MODIFY COLUMN status ENUM(
        'PENDING',
        'PROCESSING',
        'DELETED',
        'DELETED_AUDIT_PENDING',
        'DELETED_CLEANUP_PENDING',
        'COMPLETED',
        'FAILED_ROLLED_BACK',
        'REJECTED_SCOPE',
        'BLOCKED_DEPENDENCIES'
    ) NOT NULL DEFAULT 'PENDING';

ALTER TABLE risk_deletion_jobs
    ADD COLUMN claimed_at DATETIME NULL AFTER last_error,
    ADD COLUMN claimed_by VARCHAR(64) NULL AFTER claimed_at,
    ADD KEY idx_risk_deletion_claim (status, claimed_at);
