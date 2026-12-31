-- RBAC Phase 3: Seed Roles
-- This script inserts the 5 target roles into rbac_roles table
-- Date: 2026-04-10

-- Insert roles
INSERT INTO rbac_roles (name, description) VALUES
('ADMIN', 'System administrator with full access to all resources'),
('RISK_MANAGER', 'Risk management oversight with full view and edit access to risks'),
('CENTER_DIRECTOR', 'Center-level oversight with access to risks in assigned center'),
('DEPARTMENT_HEAD', 'Team-level oversight (Team Leader) with access to risks in assigned team and Level 1 approval'),
('RISK_COORDINATOR', 'Risk submission and editing with access to risks in assigned team, no approval rights')
ON DUPLICATE KEY UPDATE description = VALUES(description);

-- Verify roles were inserted
SELECT * FROM rbac_roles ORDER BY id;

-- Success message
SELECT 'RBAC roles seeded successfully' AS status;
