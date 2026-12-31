-- Canonical approval_status: DRAFT | PENDING_APPROVAL | APPROVED | REJECTED
-- Applied via includes/upgrade.php (upgrade_from_20260723001 → 20260724-001)

UPDATE `risks` SET `approval_status` = 'DRAFT'
 WHERE LOWER(TRIM(`approval_status`)) IN ('draft', '') OR `approval_status` IS NULL;

UPDATE `risks` SET `approval_status` = 'PENDING_APPROVAL'
 WHERE UPPER(TRIM(`approval_status`)) IN ('PENDING', 'PENDING_APPROVAL', 'ESCALATED', 'WAITING');

UPDATE `risks` SET `approval_status` = 'APPROVED'
 WHERE LOWER(TRIM(`approval_status`)) IN ('approved', 'done');

UPDATE `risks` SET `approval_status` = 'REJECTED'
 WHERE LOWER(TRIM(`approval_status`)) IN ('rejected', 'denied');

ALTER TABLE `risks`
    MODIFY COLUMN `approval_status`
        ENUM('DRAFT','PENDING_APPROVAL','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING_APPROVAL';

UPDATE `risks` SET `approval_level` = 1
 WHERE `approval_status` = 'PENDING_APPROVAL' AND (`approval_level` IS NULL OR `approval_level` < 1);
