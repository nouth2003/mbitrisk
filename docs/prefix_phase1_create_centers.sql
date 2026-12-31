-- Prefix Standardization Phase 1: Create Centers Table
-- This script creates the new centers table
-- Date: 2026-04-11

CREATE TABLE IF NOT EXISTS centers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255),
    prefix VARCHAR(20) UNIQUE NULL,
    director_user_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Verify table was created
SELECT 'centers' as table_name, COUNT(*) as row_count FROM centers;

-- Success message
SELECT 'Centers table created successfully' AS status;
