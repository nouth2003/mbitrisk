-- VRM: RBAC permissions (via app upgrade), audit_logs, approval matrix, approval history
-- Run via Admin upgrade or manually after backup.

-- ---------------------------------------------------------------------------
-- Audit log (ISO 27001 trail)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `action_type` VARCHAR(64) NOT NULL,
  `entity_type` VARCHAR(64) NOT NULL COMMENT 'vrm_assessment, vendor_risk_item, vrm_approval, etc.',
  `entity_id` INT NOT NULL DEFAULT 0,
  `old_value` JSON NULL,
  `new_value` JSON NULL,
  `ip_address` VARCHAR(45) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_entity` (`entity_type`, `entity_id`),
  KEY `idx_audit_user` (`user_id`),
  KEY `idx_audit_action` (`action_type`),
  KEY `idx_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Dynamic approval matrix (module = vrm)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `approval_matrix` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `module` VARCHAR(32) NOT NULL DEFAULT 'vrm',
  `team_id` INT NULL COMMENT 'team.value / risks.team_id scope',
  `risk_level` VARCHAR(16) NOT NULL DEFAULT 'any' COMMENT 'low, medium, high, critical, any',
  `level` TINYINT UNSIGNED NOT NULL COMMENT '1, 2, 3...',
  `role_required` VARCHAR(64) NOT NULL COMMENT 'COORDINATOR, DEPARTMENT_HEAD, CENTER_DIRECTOR, ...',
  `user_id` INT NULL COMMENT 'optional approver override',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_matrix_lookup` (`module`, `team_id`, `risk_level`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- Per-assessment approval history (dynamic levels)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `vrm_approval_history` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `assessment_id` INT NOT NULL,
  `approval_level` TINYINT UNSIGNED NOT NULL,
  `role_required` VARCHAR(64) NULL,
  `approver_id` INT NOT NULL,
  `decision` VARCHAR(16) NOT NULL COMMENT 'approved, rejected, pending',
  `comment` TEXT NULL,
  `decided_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_vrm_approval_assessment` (`assessment_id`, `approval_level`),
  CONSTRAINT `fk_vrm_approval_assessment` FOREIGN KEY (`assessment_id`)
    REFERENCES `vendor_risk_assessments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Default matrix: L1 COORDINATOR, L2 DEPARTMENT_HEAD (team-scoped; risk_level = any)
-- Adjust team_id per deployment or leave NULL for global defaults.
INSERT INTO `approval_matrix` (`module`, `team_id`, `risk_level`, `level`, `role_required`, `is_active`)
SELECT 'vrm', NULL, 'any', 1, 'COORDINATOR', 1
WHERE NOT EXISTS (
  SELECT 1 FROM `approval_matrix` WHERE `module` = 'vrm' AND `level` = 1 AND `team_id` IS NULL AND `risk_level` = 'any'
);

INSERT INTO `approval_matrix` (`module`, `team_id`, `risk_level`, `level`, `role_required`, `is_active`)
SELECT 'vrm', NULL, 'any', 2, 'DEPARTMENT_HEAD', 1
WHERE NOT EXISTS (
  SELECT 1 FROM `approval_matrix` WHERE `module` = 'vrm' AND `level` = 2 AND `team_id` IS NULL AND `risk_level` = 'any'
);

INSERT INTO `approval_matrix` (`module`, `team_id`, `risk_level`, `level`, `role_required`, `is_active`)
SELECT 'vrm', NULL, 'high', 3, 'CENTER_DIRECTOR', 1
WHERE NOT EXISTS (
  SELECT 1 FROM `approval_matrix` WHERE `module` = 'vrm' AND `level` = 3 AND `team_id` IS NULL AND `risk_level` = 'high'
);
