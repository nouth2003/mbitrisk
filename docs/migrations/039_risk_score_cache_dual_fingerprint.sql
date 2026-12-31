-- V2 SSOT score cache: dual fingerprint (input + output)
-- Applied by upgrade_from_20260738001() in includes/upgrade.php (20260738-001 → 20260739-001)

ALTER TABLE `risk_scoring`
    ADD COLUMN `risk_output_hash` CHAR(64) NULL DEFAULT NULL
        COMMENT 'SHA-256 fingerprint of score outputs at last persist'
        AFTER `risk_input_hash`;

