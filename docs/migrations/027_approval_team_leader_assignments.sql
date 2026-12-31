-- Per-team business role assignments (leader vs member).
-- Catalog roles remain in user_business_roles (value, name).
-- Applied via includes/upgrade.php (upgrade_from_20260715001 → 20260716-001).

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
