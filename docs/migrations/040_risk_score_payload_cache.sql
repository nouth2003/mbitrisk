-- V2 SSOT score cache: full payload JSON cache for true cache hit
-- Applied by upgrade_from_20260739001() in includes/upgrade.php (20260739-001 → 20260740-001)

ALTER TABLE `risk_scoring`
    ADD COLUMN `risk_score_payload` LONGTEXT NULL DEFAULT NULL
        COMMENT 'JSON-encoded V2 SSOT payload (cache hit path)'
        AFTER `risk_output_hash`;

