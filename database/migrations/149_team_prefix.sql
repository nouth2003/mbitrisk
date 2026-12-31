-- Migration 149: Team Prefix for Control Management (Phase 1)
--
-- Additive only. Does NOT modify existing Team IDs, Team Names, Center Prefixes,
-- Risk Codes, User-to-Team memberships, Role Scopes, or Control records.
-- Existing Teams retain prefix = NULL until Owner-approved controlled backfill.

ALTER TABLE team
    ADD COLUMN IF NOT EXISTS prefix VARCHAR(20) DEFAULT NULL
        COMMENT 'Immutable Team Prefix for Control Management (A-Z, 0-9, max 10 chars in UI/API)'
        AFTER name;

ALTER TABLE team
    ADD UNIQUE KEY IF NOT EXISTS uk_team_prefix (prefix);

-- Permanent registry of all issued Team Prefixes to prevent reuse after Team deletion.
CREATE TABLE IF NOT EXISTS team_prefix_registry (
    prefix VARCHAR(20) NOT NULL,
    team_id INT(11) NOT NULL,
    assigned_by INT(11) NOT NULL DEFAULT 0,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (prefix),
    KEY idx_tpr_team_id (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
