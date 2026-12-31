-- RBAC Menu System Tables
-- These tables support the new role-based access control menu system

-- 1. rbac_roles table - Define available roles
CREATE TABLE IF NOT EXISTS rbac_roles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) UNIQUE NOT NULL,
    description TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2. rbac_user_roles table - Map users to roles
CREATE TABLE IF NOT EXISTS rbac_user_roles (
    user_id INT NOT NULL,
    role_id INT NOT NULL,
    assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    assigned_by INT,
    PRIMARY KEY (user_id, role_id),
    FOREIGN KEY (user_id) REFERENCES user(value) ON DELETE CASCADE,
    FOREIGN KEY (role_id) REFERENCES rbac_roles(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 3. rbac_user_scope table - Define user scope (GLOBAL/CENTER/TEAM)
CREATE TABLE IF NOT EXISTS rbac_user_scope (
    user_id INT PRIMARY KEY,
    scope_type ENUM('GLOBAL', 'CENTER', 'TEAM') NOT NULL,
    center_id INT NULL,
    team_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES user(value) ON DELETE CASCADE,
    FOREIGN KEY (center_id) REFERENCES review_cycle_centers(value) ON DELETE SET NULL,
    FOREIGN KEY (team_id) REFERENCES teams(value) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 4. rbac_menu_access_log table - Log menu access for audit trail
CREATE TABLE IF NOT EXISTS rbac_menu_access_log (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    role VARCHAR(50) NOT NULL,
    scope TEXT,
    menu_keys TEXT,
    access_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_id (user_id),
    INDEX idx_access_time (access_time),
    FOREIGN KEY (user_id) REFERENCES user(value) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Seed the roles
INSERT INTO rbac_roles (name, description) VALUES
('ADMIN', 'System administrator with full access to all resources'),
('RISK_MANAGER', 'Risk management oversight with global access to risks'),
('CENTER_DIRECTOR', 'Center-level oversight with access to center-specific resources'),
('DEPARTMENT_HEAD', 'Team-level oversight with access to team-specific resources and Level 1 approval'),
('RISK_COORDINATOR', 'Risk submission and editing with access to team-specific resources, no approval rights')
ON DUPLICATE KEY UPDATE description=VALUES(description);
