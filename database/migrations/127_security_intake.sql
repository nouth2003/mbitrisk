-- 127: Security Intake (Phase 2)
--
-- Extends projects with security-intake registration fields and adds a
-- configurable, deterministic Security Risk Classification engine:
--   * security_classification_factors  — factor/value/points rules
--   * security_classification_tiers    — points -> tier mapping
--   * projects.* intake columns + persisted classification result
--
-- ALTERs are guarded in scripts/apply_migration_127.php. This file is safe to
-- execute repeatedly (CREATE TABLE IF NOT EXISTS / INSERT ... WHERE NOT EXISTS).

-- ---------------------------------------------------------------------------
-- 1. projects intake columns (ALTERs guarded in the apply script).
-- ---------------------------------------------------------------------------

-- ---------------------------------------------------------------------------
-- 2. Classification rule configuration (configurable, not hardcoded).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `security_classification_factors` (
    `id`           INT(11)      NOT NULL AUTO_INCREMENT,
    `factor`       VARCHAR(40)  NOT NULL,
    `factor_value` VARCHAR(40)  NOT NULL,
    `points`       INT(11)      NOT NULL DEFAULT 0,
    `enabled`      TINYINT(1)   NOT NULL DEFAULT 1,
    `note`         VARCHAR(255) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_classification_factor_value` (`factor`, `factor_value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `security_classification_tiers` (
    `id`        INT(11)     NOT NULL AUTO_INCREMENT,
    `tier_code` VARCHAR(20) NOT NULL,
    `min_points` INT(11)    NOT NULL DEFAULT 0,
    `max_points` INT(11)    NOT NULL DEFAULT 0,
    `label`     VARCHAR(50) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_classification_tier_code` (`tier_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 3. Default deterministic classification rules (sensible defaults; overridable).
--    Factors are the project intake profile keys; factor_value must match the
--    normalized intake enum values exactly.
-- ---------------------------------------------------------------------------
INSERT INTO `security_classification_factors` (`factor`, `factor_value`, `points`, `note`)
SELECT v.`factor`, v.`factor_value`, v.`points`, v.`note`
FROM (
    SELECT 'internet_exposure' AS `factor`, 'none' AS `factor_value`, 0 AS `points`, 'No internet exposure' AS `note`
    UNION ALL SELECT 'internet_exposure', 'internal', 2, 'Internal network exposure'
    UNION ALL SELECT 'internet_exposure', 'public', 5, 'Public internet exposure'
    UNION ALL SELECT 'data_classification', 'Public', 0, 'Public data'
    UNION ALL SELECT 'data_classification', 'Internal', 1, 'Internal data'
    UNION ALL SELECT 'data_classification', 'Confidential', 3, 'Confidential data'
    UNION ALL SELECT 'data_classification', 'Restricted', 5, 'Restricted data'
    UNION ALL SELECT 'criticality', 'low', 0, 'Low business criticality'
    UNION ALL SELECT 'criticality', 'medium', 2, 'Medium business criticality'
    UNION ALL SELECT 'criticality', 'high', 4, 'High business criticality'
    UNION ALL SELECT 'criticality', 'critical', 6, 'Critical business criticality'
    UNION ALL SELECT 'third_party', 'none', 0, 'No third-party involvement'
    UNION ALL SELECT 'third_party', 'involved', 1, 'Third-party involvement'
    UNION ALL SELECT 'third_party', 'outsourced', 3, 'Fully outsourced'
    UNION ALL SELECT 'cloud', 'none', 0, 'No cloud'
    UNION ALL SELECT 'cloud', 'saas', 1, 'SaaS'
    UNION ALL SELECT 'cloud', 'paas', 2, 'PaaS'
    UNION ALL SELECT 'cloud', 'iaas', 3, 'IaaS'
    UNION ALL SELECT 'ai_used', 'none', 0, 'No AI'
    UNION ALL SELECT 'ai_used', 'assisted', 2, 'AI-assisted'
    UNION ALL SELECT 'ai_used', 'core', 5, 'AI core to solution'
    UNION ALL SELECT 'privileged_access', 'none', 0, 'No privileged access'
    UNION ALL SELECT 'privileged_access', 'limited', 2, 'Limited privileged access'
    UNION ALL SELECT 'privileged_access', 'broad', 5, 'Broad privileged access'
) AS v
WHERE NOT EXISTS (
    SELECT 1 FROM `security_classification_factors` f
    WHERE f.`factor` = v.`factor` AND f.`factor_value` = v.`factor_value`
);

-- ---------------------------------------------------------------------------
-- 4. Default tier mapping (points -> tier). Overridable.
-- ---------------------------------------------------------------------------
INSERT INTO `security_classification_tiers` (`tier_code`, `min_points`, `max_points`, `label`)
SELECT v.`tier_code`, v.`min_points`, v.`max_points`, v.`label`
FROM (
    SELECT 'low' AS `tier_code`, 0 AS `min_points`, 4 AS `max_points`, 'Low' AS `label`
    UNION ALL SELECT 'medium', 5, 9, 'Medium'
    UNION ALL SELECT 'high', 10, 16, 'High'
    UNION ALL SELECT 'critical', 17, 1000, 'Critical'
) AS v
WHERE NOT EXISTS (SELECT 1 FROM `security_classification_tiers` t WHERE t.`tier_code` = v.`tier_code`);

-- ---------------------------------------------------------------------------
-- 5. Verification.
-- ---------------------------------------------------------------------------
SELECT '127 OK' AS status,
       (SELECT COUNT(*) FROM `security_classification_factors`) AS factors,
       (SELECT COUNT(*) FROM `security_classification_tiers`) AS tiers;