-- V2 SSOT score cache: version tag + input fingerprint on risk_scoring
-- Applied by upgrade_from_20260737001() in includes/upgrade.php (20260737-001 → 20260738-001)

ALTER TABLE `risk_scoring`
    ADD COLUMN `risk_score_version_tag` VARCHAR(16) NULL DEFAULT NULL
        COMMENT 'Engine tag when scores were last persisted (e.g. v2)'
        AFTER `target_impact`,
    ADD COLUMN `risk_input_hash` CHAR(64) NULL DEFAULT NULL
        COMMENT 'SHA-256 fingerprint of scoring inputs at last persist'
        AFTER `risk_score_version_tag`;
