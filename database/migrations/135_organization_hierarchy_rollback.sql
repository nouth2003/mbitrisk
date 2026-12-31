--
-- Rollback for migration 135.
--
-- WARNING: dropping these columns removes the explicit hierarchy mapping.
-- Take a backup of `centers` before running this script.
--
-- The pre-migration backup is database/backup_centers_before_135.sql.

ALTER TABLE centers DROP FOREIGN KEY fk_centers_parent;
ALTER TABLE centers DROP INDEX idx_centers_parent;
ALTER TABLE centers DROP COLUMN parent_center_id;
ALTER TABLE centers DROP COLUMN unit_type;
