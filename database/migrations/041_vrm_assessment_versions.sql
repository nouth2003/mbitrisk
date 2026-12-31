-- VRM assessment versioning (reviewer edit snapshots / approved immutability / reopen)
-- Applied via includes/upgrade.php (upgrade_from_20260764001 → 20260765-001)
--
-- Rules:
--   - Reviewer edits create a new version snapshot
--   - Approved / Signed versions are immutable
--   - Re-open creates a new version and returns assessment to Draft
--   - Signed documents store the assessment_version they bind to

ALTER TABLE vendor_risk_assessments
    ADD COLUMN current_version_no INT UNSIGNED NOT NULL DEFAULT 1 AFTER status;

CREATE TABLE IF NOT EXISTS vrm_assessment_versions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id INT NOT NULL,
    version_no INT UNSIGNED NOT NULL,
    reason ENUM(
        'INITIAL',
        'REVIEWER_EDIT',
        'REVIEW_COMPLETED',
        'APPROVED',
        'REOPEN',
        'SIGNED'
    ) NOT NULL,
    status_at_snapshot VARCHAR(32) NOT NULL,
    is_immutable TINYINT(1) NOT NULL DEFAULT 0,
    snapshot_json LONGTEXT NOT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_vrm_assessment_versions_assessment_version (assessment_id, version_no),
    KEY idx_vrm_assessment_versions_assessment_id (assessment_id),
    KEY idx_vrm_assessment_versions_reason (reason)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE vrm_signed_documents
    ADD COLUMN assessment_version_id INT UNSIGNED NULL DEFAULT NULL AFTER assessment_id,
    ADD COLUMN assessment_version_no INT UNSIGNED NULL DEFAULT NULL AFTER assessment_version_id;
