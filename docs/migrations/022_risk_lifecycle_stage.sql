-- Risk lifecycle_stage column (business-level lifecycle derived from technical status).
-- Applied idempotently via includes/upgrade.php (upgrade_from_20260710001).

ALTER TABLE risks ADD COLUMN lifecycle_stage VARCHAR(50);

UPDATE risks SET lifecycle_stage =
  CASE
    WHEN status IN ('New','Imported') THEN 'draft'
    WHEN status = 'Untreated' THEN 'submitted'
    WHEN status = 'Mgmt Reviewed' THEN 'approved'
    WHEN status = 'Mitigation Planned' THEN 'active'
    WHEN status = 'Treated' THEN 'treated'
    WHEN status = 'Closed' THEN 'closed'
    WHEN status = 'Reopened' THEN 'reopened'
    ELSE 'draft'
  END;
