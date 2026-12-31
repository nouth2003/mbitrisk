-- PHASE 1: Create rbac_assignments table
-- This table replaces rbac_user_scope to support multiple assignments per user

CREATE TABLE IF NOT EXISTS `rbac_assignments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `role` VARCHAR(50) NOT NULL COMMENT 'Role: CENTER_DIRECTOR, DEPARTMENT_HEAD, COORDINATOR, GLOBAL_ADMIN, etc.',
  `scope_type` VARCHAR(20) NOT NULL COMMENT 'Scope: GLOBAL, CENTER, TEAM',
  `center_id` INT NULL COMMENT 'Required for CENTER_DIRECTOR and CENTER scope',
  `team_id` INT NULL COMMENT 'Required for DEPARTMENT_HEAD and TEAM scope',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_by` INT NULL COMMENT 'User ID who created this assignment',
  UNIQUE KEY `unique_user_role_scope` (`user_id`, `role`, `scope_type`, `center_id`, `team_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_center_id` (`center_id`),
  KEY `idx_team_id` (`team_id`),
  KEY `idx_role` (`role`),
  CONSTRAINT `fk_assignments_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`value`) ON DELETE CASCADE,
  CONSTRAINT `fk_assignments_center` FOREIGN KEY (`center_id`) REFERENCES `centers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_assignments_team` FOREIGN KEY (`team_id`) REFERENCES `team` (`value`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add comment to table
ALTER TABLE `rbac_assignments` COMMENT = 'User role and scope assignments - supports multiple assignments per user';
