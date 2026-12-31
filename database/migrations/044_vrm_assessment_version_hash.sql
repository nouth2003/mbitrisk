-- VRM assessment version integrity (SHA-256 of snapshot_json)
-- Applied via includes/upgrade.php (upgrade_from_20260767001 → 20260768-001)
--
-- hash_value is the source of truth for tamper detection on read.
-- Existing rows are backfilled with SHA2(snapshot_json, 256).
-- Versions must not be updated after insert (append-only).

ALTER TABLE vrm_assessment_versions
    ADD COLUMN hash_value CHAR(64) NULL DEFAULT NULL AFTER snapshot_json;

UPDATE vrm_assessment_versions
SET hash_value = SHA2(snapshot_json, 256)
WHERE hash_value IS NULL OR hash_value = '';
