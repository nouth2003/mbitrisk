-- 126: Project / Application Security Foundation (Phase 1)
--
-- Introduces:
--   * projects.center_id / projects.team_id         — organizational scope
--   * projects.lifecycle_stage                      — canonical security lifecycle
--   * project_security_assessments                  — project-bound assessment entity
--   * project.* + project.assessment.* permissions  — unified RBAC keys
--   * "Project Security" permission group
--   * project_scope_backfill_report_126             — deterministic backfill audit table
--
-- Idempotent. ALTERs are guarded in scripts/apply_migration_126.php; this file
-- is safe to execute repeatedly (CREATE TABLE IF NOT EXISTS / WHERE NOT EXISTS).

-- ---------------------------------------------------------------------------
-- 1. Organizational scope + lifecycle on projects (columns + indexes).
--    The ALTER statements themselves are guarded in the apply script.
-- ---------------------------------------------------------------------------

-- ---------------------------------------------------------------------------
-- 2. Project Security Assessment entity.
--    project_id is a hard FK to projects.value so an assessment can never
--    silently point to a nonexistent project (Phase 1 data-integrity rule).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `project_security_assessments` (
    `id`             INT(11)      NOT NULL AUTO_INCREMENT,
    `project_id`     INT(11)      NOT NULL,
    `assessment_type` VARCHAR(50) NOT NULL DEFAULT 'security',
    `status`         ENUM('not_started','in_assessment','in_review','approved','rejected','closed') NOT NULL DEFAULT 'not_started',
    `version`        INT(11)      NOT NULL DEFAULT 1,
    `assessor_id`    INT(11)      DEFAULT NULL,
    `reviewer_id`    INT(11)      DEFAULT NULL,
    `started_at`     DATETIME     DEFAULT NULL,
    `completed_at`   DATETIME     DEFAULT NULL,
    `approved_at`    DATETIME     DEFAULT NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_psa_project_id` (`project_id`),
    KEY `idx_psa_status` (`status`),
    CONSTRAINT `fk_psa_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`value`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 3. Backfill audit report table (deterministic scope resolution evidence).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `project_scope_backfill_report_126` (
    `project_id`         INT(11)      NOT NULL,
    `old_state`          TEXT         NULL,
    `resolved_team_id`   INT(11)      NULL,
    `resolved_center_id` INT(11)      NULL,
    `resolution_method`  VARCHAR(40)  NOT NULL,
    `note`               TEXT         NULL,
    PRIMARY KEY (`project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 4. Unified RBAC permission keys (category RISK, "Project Security" group).
-- ---------------------------------------------------------------------------
INSERT INTO permissions (`key`, category, name, description, `order`)
SELECT v.`key`, v.category, v.name, v.description, v.`order`
FROM (
    SELECT 'project.view' AS `key`, 'RISK' AS category,
           'Project View' AS name,
           'View projects and applications' AS description, 3010 AS `order`
    UNION ALL SELECT 'project.create', 'RISK', 'Project Create',
           'Create projects and applications', 3011
    UNION ALL SELECT 'project.update', 'RISK', 'Project Update',
           'Update project and application details', 3012
    UNION ALL SELECT 'project.delete', 'RISK', 'Project Delete',
           'Delete projects and applications', 3013
    UNION ALL SELECT 'project.assessment.view', 'RISK', 'Project Security Assessment View',
           'View project security assessments', 3014
    UNION ALL SELECT 'project.assessment.create', 'RISK', 'Project Security Assessment Create',
           'Create project security assessments', 3015
    UNION ALL SELECT 'project.assessment.update', 'RISK', 'Project Security Assessment Update',
           'Update project security assessments', 3016
    UNION ALL SELECT 'project.assessment.submit', 'RISK', 'Project Security Assessment Submit',
           'Submit/complete project security assessments', 3017
) AS v
WHERE NOT EXISTS (SELECT 1 FROM permissions p WHERE p.`key` = v.`key`);

-- ---------------------------------------------------------------------------
-- 5. "Project Security" permission group + membership.
-- ---------------------------------------------------------------------------
INSERT INTO permission_groups (name, description, `order`)
SELECT 'Project Security', 'Permissions for project and application security management', 7
WHERE NOT EXISTS (SELECT 1 FROM permission_groups WHERE name = 'Project Security');

INSERT INTO permission_to_permission_group (permission_id, permission_group_id)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE g.name = 'Project Security'
  AND p.`key` LIKE 'project.%'
  AND NOT EXISTS (
      SELECT 1 FROM permission_to_permission_group x
      WHERE x.permission_id = p.id AND x.permission_group_id = g.id
  );

-- ---------------------------------------------------------------------------
-- 6. Role grants (minimal, explicit).
--    GLOBAL_ADMIN is covered by the system-admin short-circuit; grants here are
--    for the business roles the security workflow relies on.
-- ---------------------------------------------------------------------------
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN (
    'project.view','project.create','project.update','project.delete',
    'project.assessment.view','project.assessment.create','project.assessment.update','project.assessment.submit'
)
WHERE UPPER(r.slug) = 'RISK_MANAGER'
  AND NOT EXISTS (
      SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN ('project.view','project.assessment.view')
WHERE UPPER(r.slug) = 'AUDITOR'
  AND NOT EXISTS (
      SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );

-- ---------------------------------------------------------------------------
-- 7. Verification.
-- ---------------------------------------------------------------------------
SELECT '126 OK' AS status,
       (SELECT COUNT(*) FROM permissions WHERE `key` LIKE 'project.%') AS project_permissions,
       (SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'project_security_assessments') AS assessment_table;