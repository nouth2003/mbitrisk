-- 129: Phase 1-3 Hardening + Phase 4 Findings & Remediation
--
-- HARDENING
--   * projects.classification_calculated / classification_override_reason /
--     classification_config_fingerprint   (Phase 2 auditability; calculated vs override)
--   * security_classification_tiers CHECK (min_points <= max_points)
--   * project_assessment_to_risks.control_resolution / control_id
--     (Phase 3 control-resolution explicitness)
--
-- FINDINGS & REMEDIATION (Phase 4)
--   * project_findings
--   * project_finding_remediations
--   * project_finding_retests
--   * project.finding.* RBAC permissions + "Project Security" group + role grants
--
-- Idempotent. ALTERs guarded in scripts/apply_migration_129.php; safe to re-run.

-- ---------------------------------------------------------------------------
-- 1. Phase 2 hardening: classification auditability (calculated vs override).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `project_findings` (
    `id`                 INT(11)      NOT NULL AUTO_INCREMENT,
    `project_id`         INT(11)      NOT NULL,
    `assessment_id`      INT(11)      DEFAULT NULL,
    `assessment_item_id` INT(11)      DEFAULT NULL,
    `risk_id`            INT(11)      DEFAULT NULL,
    `control_id`         INT(11)      DEFAULT NULL,
    `exception_id`       INT(11)      DEFAULT NULL,
    `source_type`        ENUM('assessment','security_test','compliance','security_review','manual_review') NOT NULL DEFAULT 'manual_review',
    `source_id`          INT(11)      DEFAULT NULL,
    `title`              VARCHAR(255) NOT NULL,
    `description`        TEXT         NULL,
    `severity`           ENUM('informational','low','medium','high','critical') NOT NULL DEFAULT 'medium',
    `status`             ENUM('open','assigned','in_remediation','ready_for_retest','retest_failed','retest_passed','pending_review','closed','reopened') NOT NULL DEFAULT 'open',
    `owner_id`           INT(11)      DEFAULT NULL,
    `due_date`           DATE         DEFAULT NULL,
    `created_by`         INT(11)      DEFAULT NULL,
    `created_at`         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `closed_at`          DATETIME     DEFAULT NULL,
    `closed_by`          INT(11)      DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_findings_project` (`project_id`),
    KEY `idx_findings_status` (`status`),
    KEY `idx_findings_severity` (`severity`),
    KEY `idx_findings_owner` (`owner_id`),
    KEY `idx_findings_due` (`due_date`),
    KEY `idx_findings_risk` (`risk_id`),
    KEY `idx_findings_control` (`control_id`),
    CONSTRAINT `fk_finding_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`value`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `project_finding_remediations` (
    `id`           INT(11)      NOT NULL AUTO_INCREMENT,
    `finding_id`   INT(11)      NOT NULL,
    `description`  TEXT         NULL,
    `owner_id`     INT(11)      DEFAULT NULL,
    `due_date`     DATE         DEFAULT NULL,
    `status`       ENUM('open','in_progress','completed') NOT NULL DEFAULT 'open',
    `completed_at` DATETIME     DEFAULT NULL,
    `completed_by` INT(11)      DEFAULT NULL,
    `evidence_ref` VARCHAR(255) DEFAULT NULL,
    `sort_order`   INT(11)      NOT NULL DEFAULT 0,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_finding_rem_finding` (`finding_id`),
    UNIQUE KEY `uq_finding_rem` (`finding_id`, `description`),
    CONSTRAINT `fk_finding_rem_finding` FOREIGN KEY (`finding_id`) REFERENCES `project_findings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `project_finding_retests` (
    `id`           INT(11)      NOT NULL AUTO_INCREMENT,
    `finding_id`   INT(11)      NOT NULL,
    `result`       ENUM('pass','fail') NOT NULL,
    `comment`      TEXT         NULL,
    `reviewer_id`  INT(11)      DEFAULT NULL,
    `retested_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_finding_retest_finding` (`finding_id`),
    CONSTRAINT `fk_finding_retest_finding` FOREIGN KEY (`finding_id`) REFERENCES `project_findings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 2. Phase 4 RBAC permissions + group + role grants.
-- ---------------------------------------------------------------------------
INSERT INTO permissions (`key`, category, name, description, `order`)
SELECT v.`key`, v.category, v.name, v.description, v.`order`
FROM (
    SELECT 'project.finding.view' AS `key`, 'RISK' AS category,
           'Project Finding View' AS name, 'View project security findings' AS description, 3020 AS `order`
    UNION ALL SELECT 'project.finding.create', 'RISK', 'Project Finding Create',
           'Create project security findings', 3021
    UNION ALL SELECT 'project.finding.update', 'RISK', 'Project Finding Update',
           'Update project findings and remediation', 3022
    UNION ALL SELECT 'project.finding.assign', 'RISK', 'Project Finding Assign',
           'Assign project findings and remediation owners', 3023
    UNION ALL SELECT 'project.finding.retest', 'RISK', 'Project Finding Retest',
           'Record finding retest results', 3024
    UNION ALL SELECT 'project.finding.close', 'RISK', 'Project Finding Close',
           'Review, close and reopen project findings', 3025
) AS v
WHERE NOT EXISTS (SELECT 1 FROM permissions p WHERE p.`key` = v.`key`);

INSERT INTO permission_to_permission_group (permission_id, permission_group_id)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE g.name = 'Project Security'
  AND p.`key` LIKE 'project.finding.%'
  AND NOT EXISTS (
      SELECT 1 FROM permission_to_permission_group x
      WHERE x.permission_id = p.id AND x.permission_group_id = g.id
  );

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` LIKE 'project.finding.%'
WHERE UPPER(r.slug) = 'RISK_MANAGER'
  AND NOT EXISTS (
      SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` = 'project.finding.view'
WHERE UPPER(r.slug) = 'AUDITOR'
  AND NOT EXISTS (
      SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );

-- ---------------------------------------------------------------------------
-- 3. Verification.
-- ---------------------------------------------------------------------------
SELECT '129 OK' AS status,
       (SELECT COUNT(*) FROM permissions WHERE `key` LIKE 'project.finding.%') AS finding_permissions,
       (SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name IN ('project_findings','project_finding_remediations','project_finding_retests')) AS finding_tables;