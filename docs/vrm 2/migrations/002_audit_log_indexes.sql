-- Performance indexes for audit_logs (idempotent-friendly for manual runs)
ALTER TABLE audit_logs ADD INDEX idx_audit_entity_id (entity_id);
ALTER TABLE audit_logs ADD INDEX idx_audit_created_at (created_at);
ALTER TABLE audit_logs ADD INDEX idx_audit_user_id (user_id);
ALTER TABLE audit_logs ADD INDEX idx_audit_entity_type_id (entity_type, entity_id);
