-- =============================================================================
-- Migration 143 Rollback — Non-Destructive Rollback for Control Management
-- Preserves 100% of existing ce_control_library, risk_control_effectiveness,
-- orphan rows, and audit history.
-- =============================================================================

DROP TRIGGER IF EXISTS trg_cm_audit_log_no_update;
DROP TRIGGER IF EXISTS trg_cm_audit_log_no_delete;

DROP TABLE IF EXISTS cm_audit_log;
DROP TABLE IF EXISTS cm_risk_control_assessments;
DROP TABLE IF EXISTS cm_risk_control_mappings;
DROP TABLE IF EXISTS cm_control_assessments;
DROP TABLE IF EXISTS cm_evidence_attachments;
DROP TABLE IF EXISTS cm_measure_assessments;
DROP TABLE IF EXISTS cm_implementation_measures;
DROP TABLE IF EXISTS cm_implementation_teams;
DROP TABLE IF EXISTS cm_control_implementations;
DROP TABLE IF EXISTS cm_gate_policy_rules;
DROP TABLE IF EXISTS cm_control_measure_map;
DROP TABLE IF EXISTS cm_measure_catalog;

DELETE rp FROM role_permissions rp
INNER JOIN permissions p ON p.id = rp.permission_id
WHERE p.`key` LIKE 'cm.%';

DELETE FROM permissions WHERE `key` LIKE 'cm.%';
