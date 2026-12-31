-- RISK_TEAM leader-only approver resolution (strict).
-- Applied via includes/upgrade.php (upgrade_from_20260718001 → 20260719-001)
--
-- NOTE: user_business_roles is the role CATALOG (value, name) — not per-user assignments.
-- Per-team leader/member positions live in user_business_role_team_assignments:
--   user_id, business_role_id, team_id, position ('leader' | 'member')

CREATE TABLE IF NOT EXISTS user_business_role_team_assignments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    business_role_id INT UNSIGNED NOT NULL,
    team_id INT UNSIGNED NOT NULL,
    position VARCHAR(20) NOT NULL DEFAULT 'member',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ubr_team_user_role (user_id, business_role_id, team_id),
    KEY idx_ubr_team_role_position (business_role_id, team_id, position),
    KEY idx_ubr_team_team (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sample: assign user 9 as RISK_TEAM leader for team 52
-- INSERT INTO user_business_role_team_assignments (user_id, business_role_id, team_id, position, created_at)
-- SELECT 9, ubr.value, 52, 'leader', NOW() FROM user_business_roles ubr WHERE ubr.name = 'RISK_TEAM' LIMIT 1;

-- Leaders for a team (used by resolve_approvers_by_business_role when role_resolution.RISK_TEAM = leader_only)
-- SELECT ubra.user_id
-- FROM user_business_role_team_assignments ubra
-- WHERE ubra.business_role_id = :role_id
--   AND ubra.team_id = :team_id
--   AND ubra.position = 'leader';
