-- Multi-Team Fix Phase 2: Create Optional Relation Table
-- This script creates the risk_team_relations table for additional/related teams
-- Date: 2026-04-11

-- Create risk_team_relations table
CREATE TABLE IF NOT EXISTS risk_team_relations (
    risk_id INT NOT NULL,
    team_id INT NOT NULL,
    relation_type ENUM('RELATED', 'CONTRIBUTING', 'AFFECTED') DEFAULT 'RELATED',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (risk_id, team_id),
    FOREIGN KEY (risk_id) REFERENCES risks(id) ON DELETE CASCADE,
    FOREIGN KEY (team_id) REFERENCES team(value) ON DELETE CASCADE,
    INDEX idx_risk_id (risk_id),
    INDEX idx_team_id (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verify table was created
SELECT 'risk_team_relations' as table_name, COUNT(*) as row_count FROM risk_team_relations;

-- Success message
SELECT 'Relation table created successfully' AS status;
