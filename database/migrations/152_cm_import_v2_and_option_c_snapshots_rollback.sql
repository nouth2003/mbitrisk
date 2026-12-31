-- Rollback for Migration 152: Control Management Import V2 & Option C Encrypted Deletion Snapshots
-- Safe ONLY before any Option C deletion commits (post-commit recovery requires Model B or Model C).

DROP TABLE IF EXISTS cm_import_batch_items;
DROP TABLE IF EXISTS cm_import_batches;
DROP TABLE IF EXISTS cm_external_source_map;
DROP TABLE IF EXISTS cm_deletion_snapshots;
