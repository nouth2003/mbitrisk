-- Migration 152: Control Management Import V2 & Option C Encrypted Deletion Snapshots
-- Plan Baseline: CM-IMPORT-V2-IMPLEMENTATION-PLAN-03 Revision 03 (Doc 02)
-- Decisions: DEC-IMP-02, DEC-IMP-05 (Option C), DEC-IMP-07, AUTH-03, OPEN-SEC-01 (Option A)
-- Safety: Strictly additive (4 new tables); ZERO ALTER TABLE on core catalog/Risk/Team tables;
--         ZERO plaintext snapshot_json column; ZERO false-positive algorithm defaults.

CREATE TABLE IF NOT EXISTS cm_external_source_map (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    source_system VARCHAR(64) NOT NULL,
    source_entity_type ENUM('CONTROL_FAMILY','SECURITY_CONTROL','CONTROL_MEASURE') NOT NULL,
    external_source_id VARCHAR(128) NOT NULL COMMENT 'External ID (NOT Business Code, NOT internal PK)',
    internal_entity_type ENUM('CONTROL_FAMILY','SECURITY_CONTROL','CONTROL_MEASURE') NOT NULL,
    internal_entity_id INT(11) NOT NULL,
    source_content_hash CHAR(64) NOT NULL COMMENT 'SHA-256 of RFC 8785 canonical source fields (AUTH-03)',
    source_version_label VARCHAR(64) DEFAULT NULL,
    import_batch_id BIGINT UNSIGNED DEFAULT NULL,
    mapping_status ENUM('ACTIVE','SUPERSEDED','REVOKED') NOT NULL DEFAULT 'ACTIVE',
    active_source_key VARCHAR(255) GENERATED ALWAYS AS (
        CASE WHEN mapping_status = 'ACTIVE'
             THEN CONCAT(source_system, ':', source_entity_type, ':', external_source_id)
             ELSE NULL END
    ) STORED,
    created_by INT(10) UNSIGNED NOT NULL DEFAULT 0,
    updated_by INT(10) UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cesm_active_source (active_source_key),
    KEY idx_cesm_internal (internal_entity_type, internal_entity_id, mapping_status),
    KEY idx_cesm_batch (import_batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cm_import_batches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    operation_id CHAR(36) NOT NULL,
    import_mode ENUM('CF_ONLY','SC_ONLY','CM_NEW_ONLY','LEGACY_BIND','FULL_HIERARCHY') NOT NULL,
    source_system VARCHAR(64) NOT NULL DEFAULT 'EXCEL_V2',
    file_name VARCHAR(255) DEFAULT NULL,
    file_size_bytes INT UNSIGNED DEFAULT NULL,
    file_sha256 CHAR(64) DEFAULT NULL,
    preview_token CHAR(64) DEFAULT NULL,
    parent_batch_id BIGINT UNSIGNED DEFAULT NULL,
    status ENUM('PREVIEWED','AWAITING_CONFLICT_RESOLUTION','RUNNING','COMPLETED','FAILED','ROLLED_BACK','CANCELLED') NOT NULL DEFAULT 'PREVIEWED',
    total_items INT UNSIGNED NOT NULL DEFAULT 0,
    created_count INT UNSIGNED NOT NULL DEFAULT 0,
    reused_count INT UNSIGNED NOT NULL DEFAULT 0,
    associated_count INT UNSIGNED NOT NULL DEFAULT 0,
    conflict_count INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_count INT UNSIGNED NOT NULL DEFAULT 0,
    failed_count INT UNSIGNED NOT NULL DEFAULT 0,
    error_summary TEXT DEFAULT NULL,
    initiated_by INT(10) UNSIGNED NOT NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cib_operation (operation_id),
    KEY idx_cib_status_started (status, started_at),
    KEY idx_cib_actor (initiated_by, started_at),
    KEY idx_cib_file_hash (file_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cm_import_batch_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    batch_id BIGINT UNSIGNED NOT NULL,
    sheet_name VARCHAR(64) DEFAULT NULL,
    `row_number` INT UNSIGNED NOT NULL DEFAULT 0,
    entity_type ENUM('CONTROL_FAMILY','SECURITY_CONTROL','CONTROL_MEASURE','ASSOCIATION') NOT NULL,
    external_source_id VARCHAR(128) DEFAULT NULL,
    operation_type ENUM('CREATE_NEW','BIND_EXISTING','ASSOCIATE','REUSE_EXISTING','CONFLICT','SKIP','ERROR') NOT NULL,
    item_status ENUM('PENDING','AWAITING_RESOLUTION','SUCCEEDED','SKIPPED','FAILED') NOT NULL DEFAULT 'PENDING',
    internal_entity_id INT(11) DEFAULT NULL,
    expected_catalog_row_version INT UNSIGNED DEFAULT NULL,
    assigned_business_code VARCHAR(64) DEFAULT NULL,
    conflict_resolution ENUM('KEEP_EXISTING','ACCEPT_SOURCE_CHANGES','SKIP_ITEM','CANCEL_BATCH') DEFAULT NULL,
    resolved_by INT(10) UNSIGNED DEFAULT NULL,
    resolved_at DATETIME DEFAULT NULL,
    resolution_reason VARCHAR(500) DEFAULT NULL,
    error_code VARCHAR(64) DEFAULT NULL,
    error_message TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_cibi_batch_row (batch_id, `row_number`),
    KEY idx_cibi_status (batch_id, item_status),
    KEY idx_cibi_ext (entity_type, external_source_id),
    CONSTRAINT fk_cibi_batch FOREIGN KEY (batch_id) REFERENCES cm_import_batches (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cm_deletion_snapshots (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    operation_id CHAR(36) NOT NULL,
    idempotency_key VARCHAR(128) NOT NULL COMMENT 'Unique per approved deletion scope; blocks duplicate retries',
    snapshot_schema VARCHAR(64) NOT NULL DEFAULT 'cm-import-v2-legacy-removal/v1',
    operation_type VARCHAR(64) NOT NULL DEFAULT 'LEGACY_MEASURE_HARD_DELETE',
    authorization_ref VARCHAR(64) NOT NULL,
    record_count INT UNSIGNED NOT NULL,
    snapshot_hash CHAR(64) DEFAULT NULL COMMENT 'Plaintext canonical pre-hash JSON SHA-256; NULL while PENDING, populated ONLY upon verified encryption',
    ciphertext_sha256 CHAR(64) DEFAULT NULL COMMENT 'Encrypted envelope artifact SHA-256; NULL while PENDING, populated ONLY upon verified encryption',
    external_artifact_path VARCHAR(500) DEFAULT NULL COMMENT 'Path to versioned AES-256-GCM encrypted envelope outside webroot & DB',
    encryption_status ENUM('PENDING','ENCRYPTED_VERIFIED','FAILED') NOT NULL DEFAULT 'PENDING' COMMENT 'Explicit encryption verification lifecycle; never inferred from algorithm default',
    artifact_encryption_alg VARCHAR(32) DEFAULT NULL COMMENT 'Populated ONLY upon verified encryption completion (AES-256-GCM); NULL while PENDING',
    encryption_format_version VARCHAR(16) DEFAULT NULL COMMENT 'Envelope format version (e.g. v1); NULL while PENDING, populated ONLY upon verified encryption',
    artifact_key_id VARCHAR(128) DEFAULT NULL COMMENT 'Immutable KEK identifier used for original DEK wrap; NULL while PENDING',
    execution_status ENUM(
        'PREPARING',
        'SNAPSHOT_VERIFIED',
        'DELETE_COMMITTED',
        'VERIFIED',
        'ABORTED',
        'RECOVERY_REQUIRED',
        'RECOVERED'
    ) NOT NULL DEFAULT 'PREPARING',
    last_error TEXT DEFAULT NULL,
    initiated_by INT(10) UNSIGNED NOT NULL,
    verified_by INT(10) UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    completed_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cds_operation (operation_id),
    UNIQUE KEY uq_cds_idempotency (idempotency_key),
    UNIQUE KEY uq_cds_hash (snapshot_hash),
    UNIQUE KEY uq_cds_ciphertext_hash (ciphertext_sha256),
    KEY idx_cds_status (execution_status, encryption_status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
