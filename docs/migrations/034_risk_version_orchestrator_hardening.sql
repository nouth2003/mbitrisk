-- Versioned scoring orchestrator hardening (20260731-001 → 20260733-001).
-- Applied idempotently via includes/upgrade.php:
--   upgrade_from_20260730001()  → scoring_hash
--   upgrade_from_20260731001()  → risk_request_log, risk_strict_mode
--   upgrade_from_20260732001()  → idempotency state, scoring_engine_version, auto-heal policy

-- 20260731-001: determinism hash on versions
ALTER TABLE risk_versions ADD COLUMN scoring_hash CHAR(64) NULL DEFAULT NULL AFTER residual_impact;

-- 20260732-001: request-level idempotency log
CREATE TABLE IF NOT EXISTS risk_request_log (
    request_id VARCHAR(64) NOT NULL,
    risk_id INT(11) NOT NULL,
    action_type VARCHAR(64) NOT NULL,
    result_json MEDIUMTEXT NULL,
    processed_at DATETIME NOT NULL,
    PRIMARY KEY (request_id, risk_id, action_type),
    KEY idx_risk_request_log_risk (risk_id),
    KEY idx_risk_request_log_processed (processed_at)
);

INSERT IGNORE INTO settings (name, value) VALUES ('risk_strict_mode', '0');

-- 20260733-001: execution state + replay stability + auto-heal
ALTER TABLE risk_request_log
    ADD COLUMN status VARCHAR(16) NOT NULL DEFAULT 'COMPLETED' AFTER action_type,
    ADD COLUMN result_hash CHAR(64) NULL DEFAULT NULL AFTER result_json,
    ADD COLUMN updated_at DATETIME NULL DEFAULT NULL AFTER processed_at;

ALTER TABLE risk_versions
    ADD COLUMN scoring_engine_version VARCHAR(32) NULL DEFAULT NULL AFTER scoring_hash;

INSERT IGNORE INTO settings (name, value) VALUES ('risk_auto_heal_policy', '{"drift":"alert","mismatch":"repair","ce_dirty":"rescore","ambiguity":"fail"}');
INSERT IGNORE INTO settings (name, value) VALUES ('risk_alert_webhook_url', '');
