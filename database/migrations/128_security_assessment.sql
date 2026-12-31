-- 128: Security Assessment — templates, profiles, risk generation (Phase 3)
--
-- Introduces:
--   * project_security_profiles           — control-applicability profiles (configurable)
--   * project_security_profile_links      — a project's profiles (may be multiple)
--   * project_assessment_templates        — assessment templates
--   * project_assessment_template_items   — risk/requirement items (mapped to Governance
--                                            controls via framework_control_mappings reuse)
--   * project_assessment_to_risks         — generated risks per assessment/template-item
--   * project_security_assessments.template_id
--
-- ALTER is guarded in scripts/apply_migration_128.php. Safe to re-run.

-- ---------------------------------------------------------------------------
-- 1. Control-applicability profiles (configurable).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `project_security_profiles` (
    `id`          INT(11)     NOT NULL AUTO_INCREMENT,
    `code`        VARCHAR(40) NOT NULL,
    `name`        VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `enabled`     TINYINT(1)  NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_project_profile_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT INTO `project_security_profiles` (`code`, `name`, `description`)
SELECT v.`code`, v.`name`, v.`description`
FROM (
    SELECT 'WEB-INTERNET' AS `code`, 'Web / Internet' AS `name`, 'Internet-facing web application' AS `description`
    UNION ALL SELECT 'MOBILE', 'Mobile', 'Mobile application'
    UNION ALL SELECT 'API', 'API', 'Application programming interface / service'
    UNION ALL SELECT 'DATA-SENSITIVE', 'Data-Sensitive', 'Processes sensitive/restricted data'
    UNION ALL SELECT 'AI', 'AI', 'Uses AI/ML capabilities'
    UNION ALL SELECT 'THIRD-PARTY', 'Third-Party', 'Third-party or outsourced involvement'
) AS v
WHERE NOT EXISTS (SELECT 1 FROM `project_security_profiles` p WHERE p.`code` = v.`code`);

CREATE TABLE IF NOT EXISTS `project_security_profile_links` (
    `project_id`   INT(11) NOT NULL,
    `profile_code` VARCHAR(40) NOT NULL,
    PRIMARY KEY (`project_id`, `profile_code`),
    KEY `idx_project_profile_code` (`profile_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 2. Assessment templates.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `project_assessment_templates` (
    `id`          INT(11)      NOT NULL AUTO_INCREMENT,
    `code`        VARCHAR(60)  NOT NULL,
    `name`        VARCHAR(200) NOT NULL,
    `description` TEXT         NULL,
    `enabled`     TINYINT(1)   NOT NULL DEFAULT 1,
    `version`     INT(11)      NOT NULL DEFAULT 1,
    `created_by`  INT(11)      DEFAULT NULL,
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_assessment_template_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `project_assessment_template_items` (
    `id`               INT(11)      NOT NULL AUTO_INCREMENT,
    `template_id`      INT(11)      NOT NULL,
    `item_type`        ENUM('risk','requirement') NOT NULL DEFAULT 'requirement',
    `title`            VARCHAR(255) NOT NULL,
    `description`      TEXT         NULL,
    `profile`          VARCHAR(50)  NOT NULL DEFAULT 'ALL',
    `framework_id`     INT(11)      DEFAULT NULL,
    `control_reference` VARCHAR(200) DEFAULT NULL,
    `default_likelihood` INT(11)    DEFAULT NULL,
    `default_impact`   INT(11)      DEFAULT NULL,
    `severity`         VARCHAR(20)  DEFAULT NULL,
    `sort_order`       INT(11)      NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_template_items_template` (`template_id`),
    KEY `idx_template_items_profile` (`profile`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Seed a baseline web-application assessment template (sensible defaults;
-- organizations extend their own templates).
INSERT INTO `project_assessment_templates` (`code`, `name`, `description`, `enabled`, `version`)
SELECT 'WEB_BASELINE', 'Web Application Security Baseline',
       'Baseline security risk and requirement set for web/API/mobile application projects.',
       1, 1
WHERE NOT EXISTS (SELECT 1 FROM `project_assessment_templates` WHERE `code` = 'WEB_BASELINE');

INSERT INTO `project_assessment_template_items`
    (`template_id`, `item_type`, `title`, `description`, `profile`, `framework_id`, `control_reference`, `default_likelihood`, `default_impact`, `severity`, `sort_order`)
SELECT t.`id`, v.`item_type`, v.`title`, v.`description`, v.`profile`, v.`framework_id`, v.`control_reference`, v.`default_likelihood`, v.`default_impact`, v.`severity`, v.`sort_order`
FROM `project_assessment_templates` t
CROSS JOIN (
    SELECT 'risk' AS `item_type`, 'Broken access control / authorization' AS `title`,
           'Validate that authorization checks enforce least privilege and are not bypassable.' AS `description`,
           'WEB-INTERNET' AS `profile`, 10 AS `framework_id`, '4.2' AS `control_reference`, 6 AS `default_likelihood`, 7 AS `default_impact`, 'high' AS `severity`, 1 AS `sort_order`
    UNION ALL SELECT 'risk', 'Injection vulnerabilities (SQL/NoSQL/command)',
           'Validate input handling and parameterized queries across all entry points.',
           'WEB-INTERNET', 10, '4.2', 5, 7, 'high', 2
    UNION ALL SELECT 'risk', 'Insecure API endpoints / excessive data exposure',
           'Review API authentication, authorization, rate limiting and response payloads.',
           'API', 10, '4.2', 5, 6, 'high', 3
    UNION ALL SELECT 'risk', 'Sensitive data leakage at rest or in transit',
           'Confirm encryption of sensitive data at rest and in transit per data classification.',
           'DATA-SENSITIVE', 10, NULL, 6, 8, 'critical', 4
    UNION ALL SELECT 'requirement', 'Implement structured logging and monitoring',
           'Ensure application logging, alerting and monitoring are in place before go-live.',
           'ALL', NULL, NULL, 4, 4, 'medium', 5
    UNION ALL SELECT 'requirement', 'Privileged access management and segregation of duties',
           'Restrict privileged access; enforce separation of duties.',
           'ALL', 10, '4.2', 5, 5, 'high', 6
    UNION ALL SELECT 'risk', 'Supply chain / third-party dependency risk',
           'Assess third-party dependencies and supply-chain exposure.',
           'THIRD-PARTY', NULL, NULL, 5, 6, 'high', 7
    UNION ALL SELECT 'risk', 'AI/ML model risk (poisoning, prompt injection, bias)',
           'Evaluate AI/ML specific risks including data poisoning and prompt injection.',
           'AI', NULL, NULL, 5, 7, 'high', 8
    UNION ALL SELECT 'requirement', 'Mobile app data-at-rest encryption and tamper resistance',
           'Validate mobile platform data protection and tamper-resistance controls.',
           'MOBILE', NULL, NULL, 5, 6, 'high', 9
    UNION ALL SELECT 'requirement', 'Security testing (SAST/DAST/pen test) before release',
           'Require security testing evidence prior to go-live.',
           'ALL', NULL, NULL, 4, 5, 'medium', 10
) AS v
WHERE t.`code` = 'WEB_BASELINE'
  AND NOT EXISTS (
      SELECT 1 FROM `project_assessment_template_items` i
      WHERE i.`template_id` = t.`id` AND i.`title` = v.`title`
  );

-- ---------------------------------------------------------------------------
-- 3. Generated-risks traceability.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `project_assessment_to_risks` (
    `assessment_id`    INT(11) NOT NULL,
    `risk_id`          INT(11) NOT NULL,
    `template_item_id` INT(11) NOT NULL,
    `generated_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`assessment_id`, `template_item_id`),
    KEY `idx_patr_risk` (`risk_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 4. Assessment template association (ALTER guarded in the apply script).
-- ---------------------------------------------------------------------------

-- ---------------------------------------------------------------------------
-- 5. Verification.
-- ---------------------------------------------------------------------------
SELECT '128 OK' AS status,
       (SELECT COUNT(*) FROM `project_security_profiles`) AS profiles,
       (SELECT COUNT(*) FROM `project_assessment_templates`) AS templates,
       (SELECT COUNT(*) FROM `project_assessment_template_items`) AS items;