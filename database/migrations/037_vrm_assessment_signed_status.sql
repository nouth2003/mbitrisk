-- Add Signed to vendor_risk_assessments.status ENUM (required for signed document linking)
-- Applied via includes/upgrade.php (upgrade_from_20260735001 → 20260736-001)

ALTER TABLE vendor_risk_assessments
    MODIFY COLUMN status ENUM('Draft','Submitted','Approved','Rejected','Signed')
    DEFAULT 'Draft';
