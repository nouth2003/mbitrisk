-- VRM assessment controlled status lifecycle (assignment + approval)
-- Applied via includes/upgrade.php (upgrade_from_20260763001 → 20260764-001)
--
-- Flow:
--   Draft → Assigned → Under_Review → Review_Completed → Pending_Approval → Approved → Signed
-- Legacy 'Submitted' retained as pending-approval synonym (do not break approval).

ALTER TABLE vendor_risk_assessments
    MODIFY COLUMN status ENUM(
        'Draft',
        'Assigned',
        'Under_Review',
        'Review_Completed',
        'Pending_Approval',
        'Submitted',
        'Approved',
        'Rejected',
        'Signed'
    ) DEFAULT 'Draft';
