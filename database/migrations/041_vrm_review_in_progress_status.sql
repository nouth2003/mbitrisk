-- VRM Phase 11 workflow: add REVIEW_IN_PROGRESS assessment status
-- Applied via includes/upgrade.php (upgrade_from_20260787001 → 20260788-001)
--
-- Canonical Phase 11 flow:
--   Draft → ASSIGNED_TO_TEAM_LEADER → IN_REVIEW → REVIEW_IN_PROGRESS
--     → PENDING_TEAM_LEADER_APPROVAL → FINAL_APPROVED → (reopen) REVIEW_IN_PROGRESS

ALTER TABLE vendor_risk_assessments
    MODIFY COLUMN status ENUM(
        'Draft',
        'Assigned',
        'ASSIGNED_TO_TEAM_LEADER',
        'Under_Review',
        'IN_REVIEW',
        'REVIEW_IN_PROGRESS',
        'Review_Completed',
        'Pending_Approval',
        'PENDING_TEAM_LEADER_APPROVAL',
        'Submitted',
        'Approved',
        'FINAL_APPROVED',
        'Rejected',
        'Signed'
    ) DEFAULT 'Draft';
