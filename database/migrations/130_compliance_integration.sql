-- 130: Compliance Integration — Assignments (Phase 5)
--
-- Introduces:
--   * compliance_assignments       — first-class Project/Assessment/test assignment
--   * framework_control_test_audits.assignment_id (nullable, legacy-safe)
--   * UNIQUE(test_audit_id) on framework_control_test_results (single authoritative result)
--   * compliance.view/assign/execute/review/finalize permissions + "Compliance" group
--
-- Idempotent. ALTERs/constraints guarded in scripts/apply_migration_130.php.

-- ---------------------------------------------------------------------------
-- 1. Compliance Assignment (Project + Assessment + Test Definition + Assignee + Reviewer).
--    project_id is a hard FK (ON DELETE CASCADE). assessment_id FK (SET NULL on
--    assessment deletion). test_id has NO FK (legacy no-FK convention; deleting a
--    reusable definition must remain possible). user ids have no FK (legacy).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `compliance_assignments` (
    `id`           INT(11)     NOT NULL AUTO_INCREMENT,
    `project_id`   INT(11)     NOT NULL,
    `assessment_id` INT(11)    DEFAULT NULL,
    `test_id`      INT(11)     NOT NULL,
    `assignee_id`  INT(11)     NOT NULL,
    `reviewer_id`  INT(11)     NOT NULL,
    `status`       ENUM('assigned','in_progress','submitted','under_review','finalized') NOT NULL DEFAULT 'assigned',
    `assigned_at`  DATETIME    DEFAULT NULL,
    `started_at`   DATETIME    DEFAULT NULL,
    `submitted_at` DATETIME    DEFAULT NULL,
    `reviewed_at`  DATETIME    DEFAULT NULL,
    `finalized_at` DATETIME    DEFAULT NULL,
    `created_by`   INT(11)     DEFAULT NULL,
    `created_at`   TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ca_project` (`project_id`),
    KEY `idx_ca_assessment` (`assessment_id`),
    KEY `idx_ca_test` (`test_id`),
    KEY `idx_ca_assignee` (`assignee_id`),
    KEY `idx_ca_reviewer` (`reviewer_id`),
    KEY `idx_ca_status` (`status`),
    CONSTRAINT `fk_ca_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`value`) ON DELETE CASCADE,
    CONSTRAINT `fk_ca_assessment` FOREIGN KEY (`assessment_id`) REFERENCES `project_security_assessments` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 2. Permissions (Compliance group).
-- ---------------------------------------------------------------------------
INSERT INTO permissions (`key`, category, name, description, `order`)
SELECT v.`key`, v.category, v.name, v.description, v.`order`
FROM (
    SELECT 'compliance.view' AS `key`, 'RISK' AS category,
           'Compliance View' AS name, 'View compliance assignments/executions/results' AS description, 3040 AS `order`
    UNION ALL SELECT 'compliance.assign', 'RISK', 'Compliance Assign',
           'Create and manage compliance assignments', 3041
    UNION ALL SELECT 'compliance.execute', 'RISK', 'Compliance Execute',
           'Execute assigned compliance tests and submit results', 3042
    UNION ALL SELECT 'compliance.review', 'RISK', 'Compliance Review',
           'Review submitted compliance executions', 3043
    UNION ALL SELECT 'compliance.finalize', 'RISK', 'Compliance Finalize',
           'Finalize reviewed compliance results', 3044
) AS v
WHERE NOT EXISTS (SELECT 1 FROM permissions p WHERE p.`key` = v.`key`);

INSERT INTO permission_to_permission_group (permission_id, permission_group_id)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE g.name = 'Compliance'
  AND p.`key` IN ('compliance.view','compliance.assign','compliance.execute','compliance.review','compliance.finalize')
  AND NOT EXISTS (
      SELECT 1 FROM permission_to_permission_group x
      WHERE x.permission_id = p.id AND x.permission_group_id = g.id
  );

-- Role grants (minimal, explicit; GLOBAL_ADMIN covered by system-admin short-circuit).
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN ('compliance.view','compliance.assign','compliance.execute','compliance.review','compliance.finalize')
WHERE UPPER(r.slug) = 'RISK_MANAGER'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` = 'compliance.view'
WHERE UPPER(r.slug) = 'AUDITOR'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN ('compliance.view','compliance.execute')
WHERE UPPER(r.slug) = 'TEAM_LEAD'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);

-- ---------------------------------------------------------------------------
-- 3. Verification.
-- ---------------------------------------------------------------------------
SELECT '130 OK' AS status,
       (SELECT COUNT(*) FROM permissions WHERE `key` LIKE 'compliance.%') AS compliance_permissions,
       (SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'compliance_assignments') AS assignment_table;