-- 132: Security Gate (Phase 7)
--
-- Introduces:
--   * security_gate_policies       — configurable gate definition (criteria set)
--   * security_gate_criteria       — per-criterion configuration (required, applies_to, thresholds)
--   * security_gates               — one gate instance per project (decision state machine + fingerprint)
--   * security_gate_evaluations    — explainable evaluation history (latest authoritative)
--   * security_gate_conditions     — conditional-pass conditions (auditable, owned, dated)
--   * project.security_gate.*      — permissions (Project Security group)
--
-- The Gate is a consumer/orchestrator of canonical evidence (Assessment, Risk, CE,
-- Compliance, Finding, Reconciliation, Exception). It NEVER writes risk_scoring,
-- risk_control_effectiveness, project_findings, framework_control_test_results, or
-- finding_risk_reconciliations, and NEVER computes CE.
--
-- Idempotent. Additive; does not modify existing Risk/CE/Compliance/Finding tables.

-- ---------------------------------------------------------------------------
-- 1. Gate policies (configuration).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_gate_policies` (
    `id`          INT(11)     NOT NULL AUTO_INCREMENT,
    `code`        VARCHAR(50) NOT NULL,
    `name`        VARCHAR(100) NOT NULL,
    `description` TEXT        NULL,
    `version`     INT(11)     NOT NULL DEFAULT 1,
    `active`      TINYINT(1)  NOT NULL DEFAULT 1,
    `created_by`  INT(11)     DEFAULT NULL,
    `created_at`  TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sgp_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 2. Gate criteria (per-policy configuration).
--    applies_to: 'all' or comma-separated security classification tiers
--                (low,medium,high,critical) the criterion applies to.
--    config:     JSON threshold configuration (e.g. min counts, level thresholds).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_gate_criteria` (
    `id`            INT(11)     NOT NULL AUTO_INCREMENT,
    `policy_id`     INT(11)     NOT NULL,
    `criterion_key` VARCHAR(50) NOT NULL,
    `label`         VARCHAR(100) NOT NULL,
    `required`      TINYINT(1)  NOT NULL DEFAULT 1,
    `applies_to`    VARCHAR(100) NOT NULL DEFAULT 'all',
    `config`        TEXT        NULL,
    `sort_order`    INT(11)     NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sgc_policy_key` (`policy_id`, `criterion_key`),
    CONSTRAINT `fk_sgc_policy` FOREIGN KEY (`policy_id`) REFERENCES `security_gate_policies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 3. Gate instances (one per project).
--    state:  not_ready -> ready_for_review -> in_review
--            -> passed | passed_with_conditions | blocked
--            terminal -> not_ready (authorized reopen).
--    evaluation_fingerprint: fingerprint of the evidence the current state is based on.
--    stale:  set when a later evaluation no longer matches a terminal decision's fingerprint.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_gates` (
    `id`                    INT(11)    NOT NULL AUTO_INCREMENT,
    `project_id`            INT(11)    NOT NULL,
    `policy_id`             INT(11)    NOT NULL,
    `state`                 ENUM('not_ready','ready_for_review','in_review','passed','passed_with_conditions','blocked') NOT NULL DEFAULT 'not_ready',
    `reviewer_id`           INT(11)    DEFAULT NULL,
    `decision`              ENUM('passed','passed_with_conditions','blocked','override') DEFAULT NULL,
    `rationale`             TEXT       NULL,
    `requested_by`          INT(11)    DEFAULT NULL,
    `requested_at`          DATETIME   DEFAULT NULL,
    `reviewed_at`           DATETIME   DEFAULT NULL,
    `evaluation_fingerprint` VARCHAR(64) DEFAULT NULL,
    `stale`                 TINYINT(1) NOT NULL DEFAULT 0,
    `created_by`            INT(11)    DEFAULT NULL,
    `created_at`            TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`            TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sg_project` (`project_id`),
    KEY `idx_sg_state` (`state`),
    KEY `idx_sg_policy` (`policy_id`),
    KEY `idx_sg_reviewer` (`reviewer_id`),
    CONSTRAINT `fk_sg_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`value`) ON DELETE CASCADE,
    CONSTRAINT `fk_sg_policy` FOREIGN KEY (`policy_id`) REFERENCES `security_gate_policies` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 4. Gate evaluations (explainable history; the latest row is authoritative for
--    the CURRENT evaluation. Each row stores the full per-criterion result set).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_gate_evaluations` (
    `id`            INT(11)      NOT NULL AUTO_INCREMENT,
    `gate_id`       INT(11)      NOT NULL,
    `fingerprint`   VARCHAR(64)  NOT NULL,
    `overall`       ENUM('pass','fail') NOT NULL,
    `criteria_json` MEDIUMTEXT   NULL,
    `evaluated_by`  INT(11)      DEFAULT NULL,
    `evaluated_at`  DATETIME     NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_sge_gate` (`gate_id`),
    KEY `idx_sge_fingerprint` (`fingerprint`),
    CONSTRAINT `fk_sge_gate` FOREIGN KEY (`gate_id`) REFERENCES `security_gates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 5. Conditional-pass conditions (owned, dated, tracked — never untracked notes).
--    reference_type/reference_id may point at canonical objects (finding, risk)
--    without duplicating them.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_gate_conditions` (
    `id`             INT(11)      NOT NULL AUTO_INCREMENT,
    `gate_id`        INT(11)      NOT NULL,
    `title`          VARCHAR(255) NOT NULL,
    `reference_type` VARCHAR(50)  DEFAULT NULL,
    `reference_id`   INT(11)      DEFAULT NULL,
    `owner_id`       INT(11)      DEFAULT NULL,
    `due_date`       DATE         DEFAULT NULL,
    `status`         ENUM('open','satisfied','expired') NOT NULL DEFAULT 'open',
    `created_by`     INT(11)      DEFAULT NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_sgcond_gate` (`gate_id`),
    CONSTRAINT `fk_sgcond_gate` FOREIGN KEY (`gate_id`) REFERENCES `security_gates` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 6. Seed default policy + criteria.
-- ---------------------------------------------------------------------------
INSERT INTO security_gate_policies (code, name, description, version, active)
SELECT 'DEFAULT', 'Default Security Gate Policy',
       'Classification-aware security gate criteria (assessment, risks, risk level threshold, controls, CE, compliance, findings, reconciliation, exceptions).',
       1, 1
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM security_gate_policies WHERE code = 'DEFAULT');

INSERT INTO security_gate_criteria (policy_id, criterion_key, label, required, applies_to, config, sort_order)
SELECT p.id, v.criterion_key, v.label, v.required, v.applies_to, v.config, v.sort_order
FROM security_gate_policies p
CROSS JOIN (
    SELECT 'assessment_approved' AS criterion_key, 'Security assessment approved' AS label, 1 AS required, 'all' AS applies_to,
           '{"min_approved":1}' AS config, 10 AS sort_order
    UNION ALL SELECT 'risks_generated', 'Required risks generated', 1, 'all', '{"min_risks":1}', 20
    UNION ALL SELECT 'risk_level_within_threshold', 'Risk level within configured threshold', 1, 'all',
           '{"threshold":{"low":"medium","medium":"medium","high":"high","critical":"very_high"}}', 30
    UNION ALL SELECT 'controls_assigned', 'Required controls assigned', 1, 'high,critical', '{}', 40
    UNION ALL SELECT 'ce_current', 'Current operating CE present (canonical)', 1, 'all', '{}', 50
    UNION ALL SELECT 'compliance_finalized', 'Required compliance tests finalized', 1, 'high,critical', '{}', 60
    UNION ALL SELECT 'findings_resolved', 'No open blocking findings', 1, 'all', '{"block_severities":["critical","high"]}', 70
    UNION ALL SELECT 'reconciliations_complete', 'Reconciliations complete', 1, 'all', '{}', 80
    UNION ALL SELECT 'exceptions_valid', 'Referenced exceptions valid', 1, 'all', '{}', 90
) AS v
WHERE p.code = 'DEFAULT'
  AND NOT EXISTS (SELECT 1 FROM security_gate_criteria c WHERE c.policy_id = p.id AND c.criterion_key = v.criterion_key);

-- ---------------------------------------------------------------------------
-- 7. Permissions (Project Security group).
-- ---------------------------------------------------------------------------
INSERT INTO permissions (`key`, category, name, description, `order`)
SELECT v.`key`, v.category, v.name, v.description, v.`order`
FROM (
    SELECT 'project.security_gate.view' AS `key`, 'RISK' AS category,
           'Security Gate View' AS name, 'View security gates and evaluations' AS description, 3060 AS `order`
    UNION ALL SELECT 'project.security_gate.evaluate', 'RISK', 'Security Gate Evaluate',
           'Compute and persist gate evaluations', 3061
    UNION ALL SELECT 'project.security_gate.review', 'RISK', 'Security Gate Review',
           'Create gates, request review, start review, reopen', 3062
    UNION ALL SELECT 'project.security_gate.approve', 'RISK', 'Security Gate Approve',
           'Approve, conditionally pass, or block a security gate', 3063
    UNION ALL SELECT 'project.security_gate.override', 'RISK', 'Security Gate Override',
           'Authorized gate override (explicit, reason-required, audited)', 3064
) AS v
WHERE NOT EXISTS (SELECT 1 FROM permissions p WHERE p.`key` = v.`key`);

INSERT INTO permission_to_permission_group (permission_id, permission_group_id)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE g.name = 'Project Security'
  AND p.`key` IN ('project.security_gate.view','project.security_gate.evaluate','project.security_gate.review','project.security_gate.approve','project.security_gate.override')
  AND NOT EXISTS (
      SELECT 1 FROM permission_to_permission_group x
      WHERE x.permission_id = p.id AND x.permission_group_id = g.id
  );

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN ('project.security_gate.view','project.security_gate.evaluate','project.security_gate.review','project.security_gate.approve','project.security_gate.override')
WHERE UPPER(r.slug) = 'RISK_MANAGER'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN ('project.security_gate.view','project.security_gate.evaluate')
WHERE UPPER(r.slug) = 'AUDITOR'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);

-- ---------------------------------------------------------------------------
-- 8. Verification.
-- ---------------------------------------------------------------------------
SELECT '132 OK' AS status,
       (SELECT COUNT(*) FROM permissions WHERE `key` LIKE 'project.security_gate.%') AS gate_permissions,
       (SELECT COUNT(*) FROM security_gate_policies WHERE code = 'DEFAULT') AS default_policies,
       (SELECT COUNT(*) FROM security_gate_criteria) AS criteria_rows,
       (SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name IN ('security_gates','security_gate_evaluations','security_gate_conditions')) AS gate_tables;