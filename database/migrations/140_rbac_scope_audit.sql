-- Migration 140: structured RBAC scope change audit.
--
-- Additive only. No role_scopes, user, role, Team, Center, or Risk row is
-- changed. The table has no FK to role_scopes so REVOKE events survive.

CREATE TABLE IF NOT EXISTS rbac_scope_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assignment_id INT NULL,
    target_user_id INT NOT NULL,
    actor_user_id INT NOT NULL DEFAULT 0,
    action ENUM('GRANT','UPDATE','REVOKE') NOT NULL,
    role_id INT NULL,
    role_slug VARCHAR(100) NULL,
    scope_type ENUM('GLOBAL','CENTER','TEAM') NULL,
    center_id INT NULL,
    team_id INT NULL,
    before_json LONGTEXT NULL,
    after_json LONGTEXT NULL,
    ip_address VARCHAR(45) NULL,
    user_agent TEXT NULL,
    operation_id VARCHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_rbac_audit_target (target_user_id, created_at),
    KEY idx_rbac_audit_actor (actor_user_id, created_at),
    KEY idx_rbac_audit_assignment (assignment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
