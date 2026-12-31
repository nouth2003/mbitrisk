-- Migration 135: explicit Division (BLOCK) -> Center hierarchy.
--
-- Schema only. Environment-specific organizational mapping is applied by
-- scripts/apply_migration_135.php from a reviewed mapping manifest.
--
-- This file intentionally contains no local/production Center IDs.

ALTER TABLE centers
    ADD COLUMN unit_type ENUM('BLOCK','CENTER') NOT NULL DEFAULT 'CENTER' AFTER name,
    ADD COLUMN parent_center_id INT NULL AFTER unit_type,
    ADD INDEX idx_centers_parent (parent_center_id);
