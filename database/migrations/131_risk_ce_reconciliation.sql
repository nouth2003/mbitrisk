-- 131: Risk/CE Reconciliation (Phase 6)
--
-- Introduces:
--   * finding_risk_reconciliations   — the sanctioned Compliance/Finding → Risk
--     relationship + review workflow (state machine: reconciliation_required →
--     in_review → accepted_no_change | risk_change_required → applied)
--   * project.reconciliation.view/review/apply permissions (Project Security group)
--
-- Idempotent. Additive; does not modify existing Risk/CE/Compliance/Finding tables.

-- ---------------------------------------------------------------------------
-- 1. Reconciliation entity.
--    finding_id FK -> project_findings (canonical Finding; CASCADE).
--    risk_id has NO FK (legacy risk-table convention; index only).
--    UNIQUE(finding_id, risk_id) prevents duplicate concurrent reconciliations.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `finding_risk_reconciliations` (
    `id`           INT(11)     NOT NULL AUTO_INCREMENT,
    `finding_id`   INT(11)     NOT NULL,
    `risk_id`      INT(11)     NOT NULL,
    `state`        ENUM('reconciliation_required','in_review','accepted_no_change','risk_change_required','applied') NOT NULL DEFAULT 'reconciliation_required',
    `reviewer_id`  INT(11)     DEFAULT NULL,
    `decision`     ENUM('accepted_no_change','risk_change_required') DEFAULT NULL,
    `rationale`    TEXT         NULL,
    `created_by`   INT(11)     DEFAULT NULL,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `reviewed_at`  DATETIME     DEFAULT NULL,
    `applied_at`   DATETIME     DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rec_finding_risk` (`finding_id`, `risk_id`),
    KEY `idx_rec_risk` (`risk_id`),
    KEY `idx_rec_state` (`state`),
    KEY `idx_rec_reviewer` (`reviewer_id`),
    CONSTRAINT `fk_rec_finding` FOREIGN KEY (`finding_id`) REFERENCES `project_findings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 2. Permissions (Project Security group).
-- ---------------------------------------------------------------------------
INSERT INTO permissions (`key`, category, name, description, `order`)
SELECT v.`key`, v.category, v.name, v.description, v.`order`
FROM (
    SELECT 'project.reconciliation.view' AS `key`, 'RISK' AS category,
           'Reconciliation View' AS name, 'View risk/CE reconciliations' AS description, 3050 AS `order`
    UNION ALL SELECT 'project.reconciliation.review', 'RISK', 'Reconciliation Review',
           'Review reconciliations and record decisions', 3051
    UNION ALL SELECT 'project.reconciliation.apply', 'RISK', 'Reconciliation Apply',
           'Apply approved risk changes via the canonical risk engine', 3052
) AS v
WHERE NOT EXISTS (SELECT 1 FROM permissions p WHERE p.`key` = v.`key`);

INSERT INTO permission_to_permission_group (permission_id, permission_group_id)
SELECT p.id, g.id
FROM permissions p
CROSS JOIN permission_groups g
WHERE g.name = 'Project Security'
  AND p.`key` IN ('project.reconciliation.view','project.reconciliation.review','project.reconciliation.apply')
  AND NOT EXISTS (
      SELECT 1 FROM permission_to_permission_group x
      WHERE x.permission_id = p.id AND x.permission_group_id = g.id
  );

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` IN ('project.reconciliation.view','project.reconciliation.review','project.reconciliation.apply')
WHERE UPPER(r.slug) = 'RISK_MANAGER'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM roles r
INNER JOIN permissions p ON p.`key` = 'project.reconciliation.view'
WHERE UPPER(r.slug) = 'AUDITOR'
  AND NOT EXISTS (SELECT 1 FROM role_permissions rp WHERE rp.role_id = r.id AND rp.permission_id = p.id);

-- ---------------------------------------------------------------------------
-- 3. Verification.
-- ---------------------------------------------------------------------------
SELECT '131 OK' AS status,
       (SELECT COUNT(*) FROM permissions WHERE `key` LIKE 'project.reconciliation.%') AS reconciliation_permissions,
       (SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'finding_risk_reconciliations') AS reconciliation_table;