-- Normalized approval steps: vrm_approval_history is the source of truth (alias: approval_steps).
-- Legacy columns approved_by_risk_coord / approved_by_team_lead remain for UI backward compatibility only.

CREATE OR REPLACE VIEW vrm_approval_steps AS
SELECT
    id,
    assessment_id,
    approval_level AS level,
    role_required,
    approver_id,
    decision,
    comment,
    decided_at,
    created_at
FROM vrm_approval_history;
