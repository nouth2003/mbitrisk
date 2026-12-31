-- =============================================================================
-- Migration 142 — Project Management MVP (isolated module)
--
-- Additive, idempotent. Creates only MVP-prefixed tables. No existing table,
-- record, or schema is altered. No foreign keys reference shared core tables
-- (projects/risks/team/centers); shared references are validated in the MVP
-- service layer to keep the module independently removable and free of
-- cross-module delete side-effects.
-- =============================================================================

CREATE TABLE IF NOT EXISTS mvp_project_risk_controls (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id INT UNSIGNED NOT NULL,
    risk_id INT UNSIGNED NOT NULL,
    control_source ENUM('LIBRARY','PROJECT_LOCAL') NOT NULL,
    library_control_id VARCHAR(64) NULL,
    control_code VARCHAR(64) NOT NULL,
    control_name VARCHAR(255) NOT NULL,
    control_description TEXT NULL,
    framework VARCHAR(128) NULL,
    snapshot_json TEXT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_mvp_prc (project_id, risk_id, control_code),
    KEY idx_mvp_prc_project (project_id),
    KEY idx_mvp_prc_risk (risk_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mvp_project_control_teams (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_risk_control_id INT UNSIGNED NOT NULL,
    team_id INT UNSIGNED NOT NULL,
    assignment_type ENUM('PRIMARY','SUPPORTING') NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_mvp_pct_team (project_risk_control_id, team_id),
    KEY idx_mvp_pct_control (project_risk_control_id),
    CONSTRAINT fk_mvp_pct_control FOREIGN KEY (project_risk_control_id)
        REFERENCES mvp_project_risk_controls (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mvp_project_control_measures (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_risk_control_id INT UNSIGNED NOT NULL,
    measure_name VARCHAR(255) NOT NULL,
    measure_description TEXT NULL,
    primary_team_mode ENUM('INHERITED','OVERRIDDEN') NOT NULL DEFAULT 'INHERITED',
    status VARCHAR(32) NOT NULL DEFAULT 'draft',
    sort_order INT NOT NULL DEFAULT 0,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mvp_pcm_control (project_risk_control_id),
    CONSTRAINT fk_mvp_pcm_control FOREIGN KEY (project_risk_control_id)
        REFERENCES mvp_project_risk_controls (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mvp_project_measure_teams (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_control_measure_id INT UNSIGNED NOT NULL,
    team_id INT UNSIGNED NOT NULL,
    assignment_type ENUM('PRIMARY','SUPPORTING') NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_mvp_pmt_team (project_control_measure_id, team_id),
    KEY idx_mvp_pmt_measure (project_control_measure_id),
    CONSTRAINT fk_mvp_pmt_measure FOREIGN KEY (project_control_measure_id)
        REFERENCES mvp_project_control_measures (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mvp_project_control_audit (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id INT UNSIGNED NULL,
    risk_id INT UNSIGNED NULL,
    object_type VARCHAR(32) NOT NULL,
    object_id INT UNSIGNED NULL,
    action VARCHAR(64) NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    before_state TEXT NULL,
    after_state TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mvp_audit_project (project_id),
    KEY idx_mvp_audit_object (object_type, object_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
