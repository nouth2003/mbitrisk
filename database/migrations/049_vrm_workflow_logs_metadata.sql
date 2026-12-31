-- Phase 13 — workflow log metadata + composite index for timeline queries
-- Safe additive change; does not alter workflow transitions.

ALTER TABLE vrm_workflow_logs
    ADD COLUMN metadata JSON NULL DEFAULT NULL AFTER user_id;

ALTER TABLE vrm_workflow_logs
    ADD INDEX idx_vrm_wf_logs_assessment_created (assessment_id, created_at);
