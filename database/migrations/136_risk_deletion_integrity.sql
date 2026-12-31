-- Migration 136: durable Risk deletion jobs and filter indexes.
--
-- Additive only. No business records are deleted or reassigned.

CREATE TABLE IF NOT EXISTS risk_deletion_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    operation_id VARCHAR(64) NOT NULL,
    risk_ids LONGTEXT NOT NULL,
    actor_user_id INT NOT NULL,
    status ENUM(
        'PENDING',
        'DELETED',
        'DELETED_AUDIT_PENDING',
        'DELETED_CLEANUP_PENDING',
        'COMPLETED',
        'FAILED_ROLLED_BACK',
        'REJECTED_SCOPE',
        'BLOCKED_DEPENDENCIES'
    ) NOT NULL DEFAULT 'PENDING',
    audit_status ENUM('PENDING','DONE','FAILED') NOT NULL DEFAULT 'PENDING',
    cleanup_status ENUM('PENDING','DONE','FAILED') NOT NULL DEFAULT 'PENDING',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uk_risk_deletion_operation (operation_id),
    KEY idx_risk_deletion_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Idempotency key for the Audit Trail event. Nullable for all historical rows.
ALTER TABLE audit_log
    ADD COLUMN operation_id VARCHAR(64) NULL AFTER log_type;

CREATE INDEX idx_audit_log_operation_id ON audit_log (operation_id);

-- Filter + stable order support: team/center predicate and id DESC pagination.
CREATE INDEX idx_risks_team_id_id ON risks (team_id, id);
CREATE INDEX idx_risks_center_id_id ON risks (center_id, id);
