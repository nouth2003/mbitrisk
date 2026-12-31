-- Unique identity for idempotent risk import (UPSERT by external_id).
-- Apply after cleaning existing duplicates:
--   php scripts/cleanup_duplicate_imported_risks.php --dry-run
--   php scripts/cleanup_duplicate_imported_risks.php --apply
--
-- Then:
--   mysql ... < scripts/migrations/add_risks_external_id_unique.sql

-- Ensure column exists (no-op if already present on most installs).
-- ALTER TABLE risks ADD COLUMN external_id VARCHAR(255) NULL;

-- Remove empty-string external_ids so UNIQUE allows multiple NULLs / empty not stored.
UPDATE risks SET external_id = NULL WHERE external_id IS NOT NULL AND TRIM(external_id) = '';

-- Enforce uniqueness (MySQL allows multiple NULLs).
ALTER TABLE risks
  ADD UNIQUE INDEX uq_risks_external_id (external_id);
