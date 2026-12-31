-- 133: Post-Production Security Monitoring & Reassessment (Phase 8)
--
-- Introduces:
--   * security_monitoring_policies        — configurable monitoring policy (review intervals)
--   * security_monitoring_triggers        — material-change policy (trigger -> reassessment/gate)
--   * security_monitoring                 — one per project (monitoring status + posture fingerprint)
--   * security_posture_snapshots          — immutable posture snapshots (references/aggregates/fingerprints)
--   * security_reassessment_requests      — reassessment lifecycle (required -> ... -> completed/cancelled)
--   * security_reassessment_triggers      — trigger detection log (idempotent per fingerprint)
--   * project.monitoring.*                — permissions (Project Security group)
--
-- Architectural rules honored:
--   * Phase 8 NEVER writes risk_scoring, risk_control_effectiveness,
--     framework_control_test_results, project_findings, finding_risk_reconciliations,
--     or security_gate decisions; it reads canonical state and invokes canonical
--     services (e.g. security_gate_reopen for gate re-entry) only.
--   * Posture snapshots store references, aggregates, and fingerprints — never
--     duplicate mutable domain records.
--   * No parallel Risk/CE/Compliance/Finding/Reconciliation/Gate domain.
--
-- Idempotent. Additive; does not modify existing Risk/CE/Compliance/Finding/Gate tables.

-- ---------------------------------------------------------------------------
-- 1. Monitoring policies (configuration).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_monitoring_policies` (
    `id`          INT(11)      NOT NULL AUTO_INCREMENT,
    `code`        VARCHAR(50)  NOT NULL,
    `name`        VARCHAR(100) NOT NULL,
    `description` TEXT         NULL,
    `version`     INT(11)      NOT NULL DEFAULT 1,
    `active`      TINYINT(1)   NOT NULL DEFAULT 1,
    `config`      TEXT         NULL COMMENT 'JSON: review_interval_days per classification',
    `created_by`  INT(11)      DEFAULT NULL,
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_smp_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 2. Material-change triggers (configuration).
--    trigger_type is one of the canonical Phase 8 candidate signals. Every
--    trigger is configurable: enabled / requires_reassessment / requires_gate.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_monitoring_triggers` (
    `id`                    INT(11)     NOT NULL AUTO_INCREMENT,
    `policy_id`             INT(11)     NOT NULL,
    `trigger_type`          VARCHAR(50) NOT NULL,
    `source_domain`         VARCHAR(50) NOT NULL DEFAULT '',
    `source_event`          VARCHAR(100) NOT NULL DEFAULT '',
    `severity`              ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
    `enabled`               TINYINT(1)  NOT NULL DEFAULT 1,
    `requires_reassessment` TINYINT(1)  NOT NULL DEFAULT 1,
    `requires_gate`         TINYINT(1)  NOT NULL DEFAULT 0,
    `configuration`         TEXT        NULL,
    `sort_order`            INT(11)     NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_smt_policy_type` (`policy_id`, `trigger_type`),
    CONSTRAINT `fk_smt_policy` FOREIGN KEY (`policy_id`) REFERENCES `security_monitoring_policies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 3. Monitoring instances (one per project).
--    status: active -> review_due / reassessment_required / under_review / suspended.
--    posture_fingerprint: last captured deterministic posture fingerprint.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_monitoring` (
    `id`                 INT(11)     NOT NULL AUTO_INCREMENT,
    `project_id`         INT(11)     NOT NULL,
    `policy_id`          INT(11)     NOT NULL,
    `status`             ENUM('active','review_due','reassessment_required','under_review','suspended') NOT NULL DEFAULT 'active',
    `posture_fingerprint` VARCHAR(64) DEFAULT NULL,
    `last_reviewed_at`   DATETIME    DEFAULT NULL,
    `next_review_due`    DATE        DEFAULT NULL,
    `created_by`         INT(11)     DEFAULT NULL,
    `created_at`         TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`         TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_smon_project` (`project_id`),
    KEY `idx_smon_status` (`status`),
    KEY `idx_smon_due` (`next_review_due`),
    CONSTRAINT `fk_smon_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`value`) ON DELETE CASCADE,
    CONSTRAINT `fk_smon_policy` FOREIGN KEY (`policy_id`) REFERENCES `security_monitoring_policies` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 4. Immutable posture snapshots (references/aggregates/fingerprints only).
--    The latest row is the authoritative posture; history is preserved.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_posture_snapshots` (
    `id`                  INT(11)      NOT NULL AUTO_INCREMENT,
    `monitoring_id`       INT(11)      NOT NULL,
    `fingerprint`         VARCHAR(64)  NOT NULL,
    `classification`      VARCHAR(20)  DEFAULT NULL,
    `profiles`            VARCHAR(255) DEFAULT NULL,
    `exposure_summary`    VARCHAR(255) DEFAULT NULL,
    `risk_summary`        TEXT         NULL,
    `findings_summary`    TEXT         NULL,
    `compliance_summary`  TEXT         NULL,
    `reconciliation_summary` TEXT      NULL,
    `exceptions_summary`  TEXT         NULL,
    `gate_summary`        TEXT         NULL,
    `captured_by`         INT(11)      DEFAULT NULL,
    `captured_at`         DATETIME     NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_sps_monitoring` (`monitoring_id`),
    KEY `idx_sps_fingerprint` (`fingerprint`),
    CONSTRAINT `fk_sps_monitoring` FOREIGN KEY (`monitoring_id`) REFERENCES `security_monitoring` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 5. Reassessment requests (lifecycle).
--    One active request per monitoring (required/assigned/in_progress enforced
--    server-side). History preserved (completed/cancelled never overwritten).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_reassessment_requests` (
    `id`                 INT(11)     NOT NULL AUTO_INCREMENT,
    `monitoring_id`      INT(11)     NOT NULL,
    `project_id`         INT(11)     NOT NULL,
    `type`               ENUM('periodic_review','triggered_reassessment') NOT NULL DEFAULT 'triggered_reassessment',
    `status`             ENUM('required','assigned','in_progress','submitted','under_review','completed','cancelled') NOT NULL DEFAULT 'required',
    `trigger_type`       VARCHAR(50) DEFAULT NULL,
    `trigger_source`     VARCHAR(50) DEFAULT NULL,
    `trigger_source_id`  INT(11)     DEFAULT NULL,
    `trigger_fingerprint` VARCHAR(64) DEFAULT NULL,
    `reason`             TEXT        NULL,
    `detected_by`        INT(11)     DEFAULT NULL,
    `detected_at`        DATETIME    DEFAULT NULL,
    `assigned_to`        INT(11)     DEFAULT NULL,
    `reviewer_id`        INT(11)     DEFAULT NULL,
    `evidence_snapshot_id` INT(11)    DEFAULT NULL,
    `due_at`             DATE        DEFAULT NULL,
    `completed_at`       DATETIME    DEFAULT NULL,
    `completed_by`       INT(11)     DEFAULT NULL,
    `created_at`         TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`         TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_srr_monitoring` (`monitoring_id`),
    KEY `idx_srr_project` (`project_id`),
    KEY `idx_srr_status` (`status`),
    KEY `idx_srr_due` (`due_at`),
    CONSTRAINT `fk_srr_monitoring` FOREIGN KEY (`monitoring_id`) REFERENCES `security_monitoring` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 6. Trigger detection log (idempotent per material fingerprint).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_reassessment_triggers` (
    `id`                     INT(11)     NOT NULL AUTO_INCREMENT,
    `monitoring_id`          INT(11)     NOT NULL,
    `trigger_type`           VARCHAR(50) NOT NULL,
    `trigger_source`         VARCHAR(50) NOT NULL DEFAULT '',
    `trigger_source_id`      INT(11)     DEFAULT NULL,
    `trigger_fingerprint`    VARCHAR(64) NOT NULL,
    `severity`               VARCHAR(20) DEFAULT NULL,
    `reason`                 TEXT        NULL,
    `requires_reassessment`  TINYINT(1)  NOT NULL DEFAULT 1,
    `requires_gate`          TINYINT(1)  NOT NULL DEFAULT 0,
    `reassessment_request_id` INT(11)    DEFAULT NULL,
    `detected_by`            INT(11)     DEFAULT NULL,
    `detected_at`            DATETIME    NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_srt_dedup` (`monitoring_id`, `trigger_type`, `trigger_source`, `trigger_source_id`, `trigger_fingerprint`),
    CONSTRAINT `fk_srt_monitoring` FOREIGN KEY (`monitoring_id`) REFERENCES `security_monitoring` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_srt_request` FOREIGN KEY (`reassessment_request_id`) REFERENCES `security_reassessment_requests` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 7. Seed default policy + triggers.
--    Defaults are CONFIGURABLE, not hard-coded policy. Review intervals are a
--    documented default; requires_gate aligns with Phase 7's default gate policy
--    (high/critical signals require re-approval).
-- ---------------------------------------------------------------------------
INSERT INTO security_monitoring_policies (code, name, description, version, active, config)
SELECT 'DEFAULT', 'Default Security Monitoring Policy',
       'Post-production security monitoring: periodic review intervals + material-change triggers (configurable).',
       1, 1,
       '{"review_interval_days":{"low":365,"medium":180,"high":90,"critical":60}}'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM security_monitoring_policies WHERE code = 'DEFAULT');

INSERT INTO security_monitoring_triggers (policy_id, trigger_type, source_domain, source_event, severity, enabled, requires_reassessment, requires_gate, configuration, sort_order)
SELECT p.id, v.trigger_type, v.source_domain, v.source_event, v.severity, v.enabled, v.requires_reassessment, v.requires_gate, v.configuration, v.sort_order
FROM security_monitoring_policies p
CROSS JOIN (
    SELECT 'classification_change' AS trigger_type, 'project' AS source_domain, 'classification' AS source_event, 'high' AS severity, 1 AS enabled, 1 AS requires_reassessment, 1 AS requires_gate, '{}' AS configuration, 10 AS sort_order
    UNION ALL SELECT 'profile_change', 'project', 'security_profile', 'medium', 1, 1, 0, '{}', 20
    UNION ALL SELECT 'exposure_change', 'project', 'security_exposure', 'medium', 1, 1, 0, '{}', 30
    UNION ALL SELECT 'new_critical_finding', 'finding', 'critical_finding', 'critical', 1, 1, 1, '{}', 40
    UNION ALL SELECT 'risk_change', 'risk', 'material_risk_change', 'high', 1, 1, 1, '{}', 50
    UNION ALL SELECT 'compliance_failure', 'compliance', 'finalized_fail', 'high', 1, 1, 1, '{}', 60
    UNION ALL SELECT 'reconciliation_change', 'reconciliation', 'non_terminal', 'medium', 1, 1, 0, '{}', 70
    UNION ALL SELECT 'exception_expiry', 'exception', 'expiry', 'medium', 1, 1, 0, '{}', 80
    UNION ALL SELECT 'gate_stale', 'security_gate', 'stale', 'high', 1, 1, 1, '{}', 90
    UNION ALL SELECT 'security_incident', 'incident', 'manual_detection', 'critical', 1, 1, 1, '{}', 100
) AS v
WHERE p.code = 'DEFAULT'
  AND NOT EXISTS (SELECT 1 FROM security_monitoring_triggers t WHERE t.policy_id = p.id AND t.trigger_type = v.trigger_type);

-- ---------------------------------------------------------------------------
-- 8. Permissions (Project Security group).
-- ---------------------------------------------------------------------------
INSERT INTO permissions (`key`, category, name, description, `order`)
SELECT v.`key`, v.category, v.name, v.description, v.`order`
FROM (
    SELECT 'project.monitoring.view' AS `key`, 'RISK' AS category,
           'Security Monitoring View' AS name, 'View project security monitoring and reassessments' AS description, 3065 AS `order`
    UNION ALL SELECT 'project.monitoring.manage', 'RISK', 'Security Monitoring Manage',
           'Activate/suspend monitoring and manage monitoring state', 3066
    UNION ALL SELECT 'project.monitoring.reassess', 'RISK', 'Security Monitoring Reassess',
           'Create, assign, start and submit reassessments', 3067
    UNION ALL SELECT 'project.monitoring.review', 'RISK', 'Security Monitoring Review',
           'Review and complete reassessments; request gate re-evaluation', 3068
    UNION ALL SELECT 'project.monitoring.configure', 'RISK', 'Security Monitoring Configure',
           'Configure monitoring policies and material-change triggers', 3069
) AS v
WHERE NOT EXISTS (SELECT 1 FROM permissions p WHERE p.`key` = v.`key`);

INSERT INTO permission_to_permission_group (permission_id, permission_group_id)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE g.name = 'Project Security'
  AND p.`key` IN ('project.monitoring.view','project.monitoring.manage','project.monitoring.reassess','project.monitoring.review','project.monitoring.configure')
  AND NOT EXISTS (
      SELECT 1 FROM permission_to_permission_group x
      WHERE x.permission_id = p.id AND x.permission_group_id = g.id
  );

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN ('project.monitoring.view','project.monitoring.manage','project.monitoring.reassess','project.monitoring.review','project.monitoring.configure')
WHERE UPPER(r.slug) = 'RISK_MANAGER'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` = 'project.monitoring.view'
WHERE UPPER(r.slug) = 'AUDITOR'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);

-- ---------------------------------------------------------------------------
-- 9. Verification.
-- ---------------------------------------------------------------------------
SELECT '133 OK' AS status,
       (SELECT COUNT(*) FROM permissions WHERE `key` LIKE 'project.monitoring.%') AS monitoring_permissions,
       (SELECT COUNT(*) FROM security_monitoring_policies WHERE code = 'DEFAULT') AS default_policies,
       (SELECT COUNT(*) FROM security_monitoring_triggers) AS trigger_rows,
       (SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name IN ('security_monitoring','security_posture_snapshots','security_reassessment_requests','security_reassessment_triggers')) AS monitoring_tables;