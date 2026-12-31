-- P5 Risk Intelligence Module schema + ISO 27001:2022 seed (subset)
-- Run via upgrade.php or: mysql ... < ce_p5_risk_intelligence.sql

CREATE TABLE IF NOT EXISTS ce_control_library (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    control_id VARCHAR(32) NOT NULL,
    name VARCHAR(255) NOT NULL,
    domain VARCHAR(8) NOT NULL DEFAULT 'A.8',
    type ENUM('preventive','detective','corrective') NOT NULL DEFAULT 'preventive',
    affects_L TINYINT(1) NOT NULL DEFAULT 1,
    affects_I TINYINT(1) NOT NULL DEFAULT 1,
    base_CE_L DECIMAL(8,4) NOT NULL DEFAULT 0,
    base_CE_I DECIMAL(8,4) NOT NULL DEFAULT 0,
    categories JSON NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_ce_lib_control_id (control_id),
    KEY idx_ce_lib_domain (domain),
    KEY idx_ce_lib_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ce_risk_controls (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    risk_id INT NOT NULL,
    control_id VARCHAR(32) NOT NULL,
    phase ENUM('current','target') NOT NULL DEFAULT 'current',
    effectiveness_L DECIMAL(8,4) NOT NULL DEFAULT 0,
    effectiveness_I DECIMAL(8,4) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_ce_risk_ctrl (risk_id, control_id, phase),
    KEY idx_ce_risk_ctrl_risk (risk_id),
    KEY idx_ce_risk_ctrl_phase (phase)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ce_control_learning (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    control_id VARCHAR(32) NOT NULL,
    risk_id INT NOT NULL,
    before_score DECIMAL(8,4) NOT NULL DEFAULT 0,
    after_score DECIMAL(8,4) NOT NULL DEFAULT 0,
    delta_score DECIMAL(8,4) NOT NULL DEFAULT 0,
    CE_L DECIMAL(8,4) NOT NULL DEFAULT 0,
    CE_I DECIMAL(8,4) NOT NULL DEFAULT 0,
    recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ce_learn_ctrl (control_id),
    KEY idx_ce_learn_risk (risk_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS ce_control_overrides (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    control_id VARCHAR(32) NOT NULL,
    context VARCHAR(64) NOT NULL DEFAULT 'default',
    CE_L DECIMAL(8,4) NOT NULL DEFAULT 0,
    CE_I DECIMAL(8,4) NOT NULL DEFAULT 0,
    UNIQUE KEY uk_ce_override (control_id, context)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
