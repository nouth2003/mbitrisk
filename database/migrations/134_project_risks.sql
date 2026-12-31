-- 134: Project ↔ Risk relationship (P6 — Complete CE/Risk Integration for Project Management)
--
-- Introduces:
--   * project_risks — the explicit Project ↔ Risk junction (link/unlink management).
--
-- Architectural rules honored:
--   * Single source of truth remains `risks` + the canonical Risk/CE/Control engine.
--     project_risks stores ONLY the relationship (project_id, risk_id, type) — never
--     duplicated risk data, scores, CE, controls, or treatments.
--   * No second Risk/CE/Control/Treatment engine.
--   * Unlinking deletes only project_risks; the risk stays in Risk Management.
--   * risk_id has NO FK (legacy risk-table convention; index only) — matches the
--     finding_risk_reconciliations convention (Phase 6). project_id FK -> projects CASCADE.
--   * Backfill seeds the junction from the existing canonical `risks.project_id` pointer
--     (created by Phase 3 assessment risk generation). Additive and non-destructive.
--
-- Idempotent. Does not modify existing risks/scores/CE.

CREATE TABLE IF NOT EXISTS `project_risks` (
    `id`                INT(11)     NOT NULL AUTO_INCREMENT,
    `project_id`        INT(11)     NOT NULL,
    `risk_id`           INT(11)     NOT NULL,
    `relationship_type` ENUM('project_specific','linked','inherited') NOT NULL DEFAULT 'project_specific',
    `is_primary`        TINYINT(1)  NOT NULL DEFAULT 0,
    `created_by`        INT(11)     DEFAULT NULL,
    `created_at`        TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_project_risk` (`project_id`, `risk_id`),
    KEY `idx_pr_risk` (`risk_id`),
    CONSTRAINT `fk_pr_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`value`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Backfill existing canonical links (risks.project_id set by Phase 3 generation).
INSERT INTO project_risks (project_id, risk_id, relationship_type, is_primary, created_by)
SELECT r.project_id, r.id, 'project_specific', 0, r.submitted_by
FROM risks r
WHERE r.project_id > 0
ON DUPLICATE KEY UPDATE risk_id = risk_id;

-- Verification.
SELECT '134 OK' AS status,
       (SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'project_risks') AS project_risks_table,
       (SELECT COUNT(*) FROM project_risks) AS backfilled_links;