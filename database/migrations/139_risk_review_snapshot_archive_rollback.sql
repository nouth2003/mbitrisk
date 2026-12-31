--
-- Rollback for migration 139.
--
-- WARNING: export risk_review_snapshot_archive before dropping it if the
-- historical review evidence must be retained. The trigger must be dropped
-- before the archive table.

DROP TRIGGER IF EXISTS trg_risks_archive_review_snapshots;
DROP TABLE IF EXISTS risk_review_snapshot_archive;
