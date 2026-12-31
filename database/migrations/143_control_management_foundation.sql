-- =============================================================================
-- Migration 143 — Control Management Foundation (M1–M4 Additive Schema + RBAC)
-- Authorized Scope: Gate E — Dev/Test Only (mbrisk_test123)
-- Additive & idempotent. Zero deletes of legacy/orphan data. Zero CE engine edits.
-- =============================================================================

-- 1. Controlled Additive Extension on ce_control_library (preserves existing rows)
ALTER TABLE ce_control_library
    ADD COLUMN IF NOT EXISTS control_objective TEXT NULL AFTER description,
    ADD COLUMN IF NOT EXISTS owner_user_id INT UNSIGNED NULL AFTER is_custom,
    ADD COLUMN IF NOT EXISTS version INT UNSIGNED NOT NULL DEFAULT 1 AFTER owner_user_id,
    ADD COLUMN IF NOT EXISTS effective_from DATE NULL AFTER version,
    ADD COLUMN IF NOT EXISTS approval_status ENUM('draft','review','approved','deprecated') NOT NULL DEFAULT 'approved' AFTER effective_from,
    ADD COLUMN IF NOT EXISTS created_by INT UNSIGNED NULL AFTER approval_status,
    ADD COLUMN IF NOT EXISTS approved_by INT UNSIGNED NULL AFTER created_by,
    ADD COLUMN IF NOT EXISTS approved_at DATETIME NULL AFTER approved_by,
    ADD COLUMN IF NOT EXISTS row_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER approved_at;

-- 2. Controlled Additive Traceability Columns on risk_control_effectiveness (nullable, no FK)
ALTER TABLE risk_control_effectiveness
    ADD COLUMN IF NOT EXISTS cm_risk_control_assessment_id INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS sync_hash CHAR(64) NULL;

CREATE INDEX IF NOT EXISTS idx_rce_cm_rca ON risk_control_effectiveness (cm_risk_control_assessment_id);

-- 3. cm_measure_catalog
CREATE TABLE IF NOT EXISTS cm_measure_catalog (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    measure_code VARCHAR(64) NOT NULL,
    measure_name VARCHAR(255) NOT NULL,
    description TEXT NULL,
    measure_type ENUM('preventive','detective','corrective','directive') NOT NULL DEFAULT 'preventive',
    implementation_requirement TEXT NULL,
    expected_outcome TEXT NULL,
    evidence_requirement TEXT NULL,
    assessment_criteria TEXT NULL,
    default_criticality ENUM('normal','high','critical') NOT NULL DEFAULT 'normal',
    applicable_scope_json JSON NULL,
    assessment_template_json JSON NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    effective_from DATE NULL,
    lifecycle_status ENUM('draft','review','approved','deprecated') NOT NULL DEFAULT 'draft',
    created_by INT UNSIGNED NULL,
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cm_mc_code (measure_code),
    KEY idx_cm_mc_status (lifecycle_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. cm_control_measure_map (M:N with Weight_L / Weight_I & Versioning)
CREATE TABLE IF NOT EXISTS cm_control_measure_map (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    library_control_id INT NOT NULL,
    measure_id INT UNSIGNED NOT NULL,
    is_mandatory TINYINT(1) NOT NULL DEFAULT 0,
    criticality ENUM('normal','high','critical') NOT NULL DEFAULT 'normal',
    weight_l DECIMAL(6,4) NOT NULL DEFAULT 1.0000,
    weight_i DECIMAL(6,4) NOT NULL DEFAULT 1.0000,
    gate_cap_override_l DECIMAL(5,4) NULL,
    gate_cap_override_i DECIMAL(5,4) NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    effective_from DATE NOT NULL,
    effective_to DATE NULL,
    created_by INT UNSIGNED NULL,
    approved_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cm_cmm (library_control_id, measure_id, version),
    KEY idx_cm_cmm_measure (measure_id),
    KEY idx_cm_cmm_eff (library_control_id, effective_from, effective_to),
    CONSTRAINT fk_cm_cmm_control FOREIGN KEY (library_control_id) REFERENCES ce_control_library (id) ON DELETE RESTRICT,
    CONSTRAINT fk_cm_cmm_measure FOREIGN KEY (measure_id) REFERENCES cm_measure_catalog (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. cm_gate_policy_rules (Config-driven Critical Measure Gate & Exception Caps)
CREATE TABLE IF NOT EXISTS cm_gate_policy_rules (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    policy_version VARCHAR(32) NOT NULL,
    criticality ENUM('normal','high','critical') NOT NULL,
    assessment_state ENUM('NOT_IMPLEMENTED','FAILED','NOT_ASSESSED','APPROVED_EXCEPTION') NOT NULL,
    cap_l DECIMAL(5,4) NULL,
    cap_i DECIMAL(5,4) NULL,
    effective_from DATE NOT NULL,
    effective_to DATE NULL,
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cm_gpr (policy_version, criticality, assessment_state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. cm_control_implementations (Scoped + framework_control_id bridge)
CREATE TABLE IF NOT EXISTS cm_control_implementations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    library_control_id INT NOT NULL,
    library_version INT UNSIGNED NOT NULL DEFAULT 1,
    scope_type ENUM('ORGANIZATION','CENTER','TEAM','SYSTEM','APPLICATION') NOT NULL,
    scope_id INT UNSIGNED NOT NULL,
    primary_team_id INT UNSIGNED NOT NULL,
    framework_control_id INT NULL,
    status ENUM('planned','active','suspended','retired') NOT NULL DEFAULT 'active',
    assessment_cycle ENUM('monthly','quarterly','semi_annual','annual') NOT NULL DEFAULT 'quarterly',
    next_review_date DATE NULL,
    created_by INT UNSIGNED NULL,
    updated_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cm_impl_scope (library_control_id, scope_type, scope_id),
    KEY idx_cm_impl_team (primary_team_id),
    KEY idx_cm_impl_fw (framework_control_id),
    CONSTRAINT fk_cm_impl_control FOREIGN KEY (library_control_id) REFERENCES ce_control_library (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. cm_implementation_teams (Normalized Primary & Supporting Teams)
CREATE TABLE IF NOT EXISTS cm_implementation_teams (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    implementation_id INT UNSIGNED NOT NULL,
    team_id INT UNSIGNED NOT NULL,
    assignment_type ENUM('PRIMARY','SUPPORTING') NOT NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cm_it (implementation_id, team_id),
    KEY idx_cm_it_team (team_id, assignment_type),
    CONSTRAINT fk_cm_it_impl FOREIGN KEY (implementation_id) REFERENCES cm_control_implementations (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. cm_implementation_measures (Option C Team Inheritance + Status Separation)
CREATE TABLE IF NOT EXISTS cm_implementation_measures (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    implementation_id INT UNSIGNED NOT NULL,
    measure_id INT UNSIGNED NOT NULL,
    applicability ENUM('applicable','not_applicable') NOT NULL DEFAULT 'applicable',
    not_applicable_reason TEXT NULL,
    is_mandatory TINYINT(1) NOT NULL DEFAULT 0,
    owner_team_id INT UNSIGNED NOT NULL,
    primary_team_mode ENUM('INHERITED','OVERRIDDEN') NOT NULL DEFAULT 'INHERITED',
    implementation_status ENUM('NOT_IMPLEMENTED','IN_PROGRESS','IMPLEMENTED','NOT_APPLICABLE') NOT NULL DEFAULT 'NOT_IMPLEMENTED',
    planned_date DATE NULL,
    actual_date DATE NULL,
    next_review_date DATE NULL,
    exception_id INT UNSIGNED NULL,
    exception_expires_at DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cm_im (implementation_id, measure_id),
    KEY idx_cm_im_team (owner_team_id),
    KEY idx_cm_im_mode (implementation_id, primary_team_mode),
    CONSTRAINT fk_cm_im_impl FOREIGN KEY (implementation_id) REFERENCES cm_control_implementations (id) ON DELETE CASCADE,
    CONSTRAINT fk_cm_im_measure FOREIGN KEY (measure_id) REFERENCES cm_measure_catalog (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. cm_measure_assessments (Append-only after approved)
CREATE TABLE IF NOT EXISTS cm_measure_assessments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    implementation_measure_id INT UNSIGNED NOT NULL,
    assessment_period VARCHAR(32) NOT NULL,
    de_percent DECIMAL(5,4) NULL,
    oce_l DECIMAL(5,4) NULL,
    oce_i DECIMAL(5,4) NULL,
    assessment_state ENUM('NOT_ASSESSED','NOT_IMPLEMENTED','FAILED','NOT_APPLICABLE','APPROVED_EXCEPTION','VALIDATED') NOT NULL DEFAULT 'NOT_ASSESSED',
    validation_status ENUM('PENDING','VALIDATED','FAILED') NOT NULL DEFAULT 'PENDING',
    findings TEXT NULL,
    evidence_summary TEXT NULL,
    workflow_status ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft',
    assessor_id INT UNSIGNED NOT NULL,
    approver_id INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    methodology_version VARCHAR(32) NOT NULL DEFAULT 'oce_v1',
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_cm_ma_period (implementation_measure_id, assessment_period, workflow_status),
    CONSTRAINT fk_cm_ma_im FOREIGN KEY (implementation_measure_id) REFERENCES cm_implementation_measures (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. cm_evidence_attachments
CREATE TABLE IF NOT EXISTS cm_evidence_attachments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    entity_type ENUM('MEASURE_ASSESSMENT','RISK_CONTROL_ASSESSMENT','EXCEPTION') NOT NULL,
    entity_id INT UNSIGNED NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    storage_path VARCHAR(512) NOT NULL,
    mime_type VARCHAR(128) NOT NULL,
    file_size_bytes BIGINT UNSIGNED NOT NULL,
    sha256_checksum CHAR(64) NOT NULL,
    validation_state ENUM('UNVERIFIED','VERIFIED','REJECTED') NOT NULL DEFAULT 'UNVERIFIED',
    uploaded_by INT UNSIGNED NOT NULL,
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    is_archived TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_cm_ev_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. cm_control_assessments (Control-Level OCE Snapshot)
CREATE TABLE IF NOT EXISTS cm_control_assessments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    implementation_id INT UNSIGNED NOT NULL,
    assessment_period VARCHAR(32) NOT NULL,
    weighted_oce_l DECIMAL(5,4) NOT NULL,
    weighted_oce_i DECIMAL(5,4) NOT NULL,
    gate_l DECIMAL(5,4) NULL,
    gate_i DECIMAL(5,4) NULL,
    gate_triggered_measure_ids_json JSON NULL,
    weights_snapshot_json JSON NOT NULL,
    final_oce_l DECIMAL(5,4) NOT NULL,
    final_oce_i DECIMAL(5,4) NOT NULL,
    incomplete_flag TINYINT(1) NOT NULL DEFAULT 0,
    workflow_status ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft',
    formula_version VARCHAR(32) NOT NULL DEFAULT 'oce_weighted_gate_v1',
    valid_until DATE NULL,
    submitted_by INT UNSIGNED NULL,
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_cm_ca_impl_period (implementation_id, assessment_period, workflow_status),
    CONSTRAINT fk_cm_ca_impl FOREIGN KEY (implementation_id) REFERENCES cm_control_implementations (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. cm_risk_control_mappings
CREATE TABLE IF NOT EXISTS cm_risk_control_mappings (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    risk_id INT NOT NULL,
    library_control_id INT NOT NULL,
    implementation_id INT UNSIGNED NOT NULL,
    stage ENUM('current','target') NOT NULL DEFAULT 'current',
    applicability ENUM('applicable','not_applicable') NOT NULL DEFAULT 'applicable',
    coverage_l DECIMAL(5,4) NOT NULL DEFAULT 1.0000,
    coverage_i DECIMAL(5,4) NOT NULL DEFAULT 1.0000,
    justification TEXT NULL,
    workflow_status ENUM('draft','submitted','approved','rejected','retired') NOT NULL DEFAULT 'draft',
    created_by INT UNSIGNED NULL,
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cm_rcm (risk_id, implementation_id, stage),
    KEY idx_cm_rcm_risk (risk_id, stage),
    CONSTRAINT fk_cm_rcm_control FOREIGN KEY (library_control_id) REFERENCES ce_control_library (id) ON DELETE RESTRICT,
    CONSTRAINT fk_cm_rcm_impl FOREIGN KEY (implementation_id) REFERENCES cm_control_implementations (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. cm_risk_control_assessments (Risk-Level Applied OCE + CE Sync Traceability)
CREATE TABLE IF NOT EXISTS cm_risk_control_assessments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    risk_control_mapping_id INT UNSIGNED NOT NULL,
    control_assessment_id INT UNSIGNED NOT NULL,
    impl_oce_l DECIMAL(5,4) NOT NULL,
    impl_oce_i DECIMAL(5,4) NOT NULL,
    coverage_l DECIMAL(5,4) NOT NULL,
    coverage_i DECIMAL(5,4) NOT NULL,
    applied_oce_l DECIMAL(5,4) NOT NULL,
    applied_oce_i DECIMAL(5,4) NOT NULL,
    workflow_status ENUM('draft','submitted','approved','rejected','superseded') NOT NULL DEFAULT 'draft',
    methodology_version VARCHAR(32) NOT NULL DEFAULT 'oce_risk_v1',
    sync_hash CHAR(64) NULL,
    synced_rce_id INT NULL,
    synced_at DATETIME NULL,
    submitted_by INT UNSIGNED NULL,
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    row_version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_cm_rca_map (risk_control_mapping_id, workflow_status),
    CONSTRAINT fk_cm_rca_map FOREIGN KEY (risk_control_mapping_id) REFERENCES cm_risk_control_mappings (id) ON DELETE RESTRICT,
    CONSTRAINT fk_cm_rca_ca FOREIGN KEY (control_assessment_id) REFERENCES cm_control_assessments (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. cm_audit_log (Immutable Audit Trail with BEFORE UPDATE/DELETE deny triggers)
CREATE TABLE IF NOT EXISTS cm_audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    operation_id CHAR(36) NOT NULL,
    object_type VARCHAR(64) NOT NULL,
    object_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(64) NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    scope_type VARCHAR(32) NULL,
    scope_id INT UNSIGNED NULL,
    before_json JSON NULL,
    after_json JSON NULL,
    ip_address VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_cm_al_obj (object_type, object_id),
    KEY idx_cm_al_actor (actor_user_id, created_at),
    KEY idx_cm_al_op (operation_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS trg_cm_audit_log_no_update;
DROP TRIGGER IF EXISTS trg_cm_audit_log_no_delete;
DELIMITER $$
CREATE TRIGGER trg_cm_audit_log_no_update
BEFORE UPDATE ON cm_audit_log
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cm_audit_log is immutable: UPDATE denied';
END$$
CREATE TRIGGER trg_cm_audit_log_no_delete
BEFORE DELETE ON cm_audit_log
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cm_audit_log is immutable: DELETE denied';
END$$
DELIMITER ;

-- 15. Seed Approved Gate Policy Rules (BLK-03A Option 4: 0.10 / 0.30; BLK-03B Option A: 0.30)
INSERT IGNORE INTO cm_gate_policy_rules
    (policy_version, criticality, assessment_state, cap_l, cap_i, effective_from, approved_at)
VALUES
    ('gate_policy_v1', 'critical', 'NOT_IMPLEMENTED',    0.1000, 0.1000, '2026-12-17', NOW()),
    ('gate_policy_v1', 'critical', 'FAILED',             0.1000, 0.1000, '2026-12-17', NOW()),
    ('gate_policy_v1', 'critical', 'NOT_ASSESSED',       0.3000, 0.3000, '2026-12-17', NOW()),
    ('gate_policy_v1', 'critical', 'APPROVED_EXCEPTION', 0.3000, 0.3000, '2026-12-17', NOW());

-- 16. Seed 10 Unified RBAC cm.* Permissions (CC-05 Option A — ZERO permission_to_user)
INSERT IGNORE INTO permissions (`key`, category, name, description, `order`) VALUES
    ('cm.catalog.view',          'GOVERNANCE', 'CM Catalog View',          'View Control & Measure Catalog', 901),
    ('cm.catalog.manage',        'GOVERNANCE', 'CM Catalog Manage',        'Create/Edit Control & Measure Catalog drafts and weights', 902),
    ('cm.catalog.approve',       'GOVERNANCE', 'CM Catalog Approve',       'Approve Control & Measure Catalog changes (SoD)', 903),
    ('cm.implementation.manage', 'GOVERNANCE', 'CM Implementation Manage', 'Manage Control Implementations & Option C Teams', 904),
    ('cm.assessment.submit',     'GOVERNANCE', 'CM Assessment Submit',     'Submit Measure Assessments & Evidence (Maker)', 905),
    ('cm.assessment.approve',    'GOVERNANCE', 'CM Assessment Approve',    'Approve Measure & Control OCE Assessments (Checker)', 906),
    ('cm.risk_mapping.manage',   'GOVERNANCE', 'CM Risk Mapping Manage',   'Manage Risk-Control Mappings & Coverage proposals', 907),
    ('cm.risk_mapping.approve',  'GOVERNANCE', 'CM Risk Mapping Approve',  'Approve Risk-Control Mappings & CE Sync', 908),
    ('cm.evidence.view',         'GOVERNANCE', 'CM Evidence View',         'View and download scoped Assessment Evidence', 909),
    ('cm.reports.cross_center',  'GOVERNANCE', 'CM Cross-Center Reports',  'View cross-center Control Management & Audit reports', 910);

-- Map cm.* to roles via role_permissions (AUDITOR strictly read-only)
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.catalog.manage','cm.catalog.approve','cm.implementation.manage',
    'cm.assessment.submit','cm.assessment.approve','cm.risk_mapping.manage',
    'cm.risk_mapping.approve','cm.evidence.view','cm.reports.cross_center'
) WHERE r.slug = 'GLOBAL_ADMIN';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.catalog.manage','cm.implementation.manage',
    'cm.assessment.approve','cm.risk_mapping.manage','cm.risk_mapping.approve',
    'cm.evidence.view','cm.reports.cross_center'
) WHERE r.slug = 'RISK_MANAGER';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.catalog.approve','cm.assessment.approve',
    'cm.evidence.view','cm.reports.cross_center'
) WHERE r.slug = 'CENTER_DIRECTOR';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.evidence.view','cm.reports.cross_center'
) WHERE r.slug = 'AUDITOR';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.implementation.manage','cm.assessment.submit',
    'cm.risk_mapping.manage','cm.evidence.view'
) WHERE r.slug = 'TEAM_LEAD';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.implementation.manage','cm.assessment.submit','cm.evidence.view'
) WHERE r.slug = 'ASSET_OWNER';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.assessment.submit','cm.risk_mapping.manage','cm.evidence.view'
) WHERE r.slug = 'RISK_OWNER';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.assessment.submit','cm.evidence.view'
) WHERE r.slug = 'RISK_TEAM';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.assessment.approve','cm.risk_mapping.approve','cm.evidence.view'
) WHERE r.slug = 'risk_approver_l2';

INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.`key` IN (
    'cm.catalog.view','cm.evidence.view'
) WHERE r.slug IN ('USER','risk_reviewer_l1');
