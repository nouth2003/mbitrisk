-- Migration 138: Team CRUD audit trail (V-09).
--
-- Additive only. No Team, membership, role-scope, Risk, or RBAC data is
-- changed. Historical Team events are not fabricated or backfilled.

CREATE TABLE IF NOT EXISTS team_audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    team_id INT NOT NULL,
    actor_user_id INT NOT NULL DEFAULT 0,
    action ENUM(
        'CREATE',
        'UPDATE',
        'MOVE',
        'DELETE',
        'CENTER_CHANGE',
        'LEADER_CHANGE',
        'RESTORE'
    ) NOT NULL,
    before_json LONGTEXT NULL,
    after_json LONGTEXT NULL,
    details LONGTEXT NULL,
    ip_address VARCHAR(45) NULL,
    user_agent TEXT NULL,
    operation_id VARCHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_team_audit_team (team_id, created_at),
    KEY idx_team_audit_actor (actor_user_id, created_at),
    KEY idx_team_audit_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
