-- RBAC Phase 2: Create RBAC Tables (Non-Destructive)
-- This script creates new tables for RBAC without modifying existing data
-- Date: 2026-04-10

-- 1. Create rbac_roles table
CREATE TABLE IF NOT EXISTS rbac_roles (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) UNIQUE NOT NULL,
    description TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Create rbac_user_roles table
CREATE TABLE IF NOT EXISTS rbac_user_roles (
    user_id INT NOT NULL,
    role_id INT NOT NULL,
    assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    assigned_by INT,
    PRIMARY KEY (user_id, role_id),
    FOREIGN KEY (user_id) REFERENCES user(value) ON DELETE CASCADE,
    FOREIGN KEY (role_id) REFERENCES rbac_roles(id) ON DELETE CASCADE,
    FOREIGN KEY (assigned_by) REFERENCES user(value) ON DELETE SET NULL,
    INDEX idx_user_id (user_id),
    INDEX idx_role_id (role_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Create rbac_user_scope table
CREATE TABLE IF NOT EXISTS rbac_user_scope (
    user_id INT PRIMARY KEY,
    scope_type ENUM('GLOBAL', 'CENTER', 'TEAM') NOT NULL,
    center_id INT NULL,
    team_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES user(value) ON DELETE CASCADE,
    FOREIGN KEY (center_id) REFERENCES review_cycle_centers(value) ON DELETE SET NULL,
    FOREIGN KEY (team_id) REFERENCES team(value) ON DELETE SET NULL,
    INDEX idx_scope_type (scope_type),
    INDEX idx_center_id (center_id),
    INDEX idx_team_id (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Success message
SELECT 'RBAC tables created successfully' AS status;
