-- approval_status ENUM (PENDING | APPROVED | REJECTED)
-- Applied via includes/upgrade.php (upgrade_from_20260716001 → 20260717-001)

UPDATE `risks` SET `approval_status` = 'PENDING' WHERE `approval_status` IS NULL OR TRIM(`approval_status`) = '';
UPDATE `risks` SET `approval_status` = 'PENDING' WHERE LOWER(TRIM(`approval_status`)) IN ('draft', 'pending');
UPDATE `risks` SET `approval_status` = 'APPROVED' WHERE LOWER(TRIM(`approval_status`)) = 'approved';
UPDATE `risks` SET `approval_status` = 'REJECTED' WHERE LOWER(TRIM(`approval_status`)) = 'rejected';

ALTER TABLE `risks`
    MODIFY COLUMN `approval_status`
        ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING';

UPDATE `risks` SET `approval_level` = 1
WHERE `approval_status` = 'PENDING' AND (`approval_level` IS NULL OR `approval_level` < 1);

UPDATE `risks`
SET `status` = 'new'
WHERE `approval_status` = 'PENDING'
  AND LOWER(TRIM(`status`)) IN ('new', 'untreated', 'imported');
