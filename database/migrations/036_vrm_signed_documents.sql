-- VRM signed document mapping (links external signed reports to approved assessments)
-- Applied via includes/upgrade.php (upgrade_from_20260734001 → 20260735-001)

CREATE TABLE IF NOT EXISTS vrm_signed_documents (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id INT UNSIGNED NOT NULL,
    document_id VARCHAR(255) NOT NULL,
    signed_at DATETIME NOT NULL,
    verification_url TEXT NOT NULL,
    signed_by INT UNSIGNED NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_vrm_signed_documents_document_id (document_id),
    UNIQUE KEY uk_vrm_signed_documents_assessment_id (assessment_id),
    KEY idx_vrm_signed_documents_assessment_id (assessment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
