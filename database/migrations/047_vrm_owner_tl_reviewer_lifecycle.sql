-- VRM Owner → Team Leader → Reviewer → Team Leader final approval lifecycle
-- Applied via includes/upgrade.php (upgrade_from_20260772001 → 20260773-001)
--
-- Phase 11.1 adds explicit workflow states while retaining legacy values:
--   Draft, Assigned, Under_Review, Review_Completed, Pending_Approval,
--   Submitted, Approved, Rejected, Signed
--
-- New:
--   ASSIGNED_TO_TEAM_LEADER
--   IN_REVIEW
--   PENDING_TEAM_LEADER_APPROVAL
--   FINAL_APPROVED
--
-- Existing assessment rows are NOT rewritten — only ENUM membership expands.

ALTER TABLE vendor_risk_assessments
    MODIFY COLUMN status ENUM(
        'Draft',
        'Assigned',
        'ASSIGNED_TO_TEAM_LEADER',
        'Under_Review',
        'IN_REVIEW',
        'Review_Completed',
        'Pending_Approval',
        'PENDING_TEAM_LEADER_APPROVAL',
        'Submitted',
        'Approved',
        'FINAL_APPROVED',
        'Rejected',
        'Signed'
    ) DEFAULT 'Draft';
