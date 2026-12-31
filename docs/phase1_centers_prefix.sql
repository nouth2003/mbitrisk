-- Phase 1: CENTER - Add prefix to centers, ensure uniqueness, remove prefix from risks
-- Date: 2026-04-21

-- Step 1: Create centers table with prefix column
CREATE TABLE IF NOT EXISTS centers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    prefix VARCHAR(20) UNIQUE NULL COMMENT 'Unique prefix for generating risk codes',
    director_user_id INT NULL COMMENT 'User ID of the Center Director',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Step 2: Migrate data from review_cycle_centers to centers
INSERT INTO centers (id, name, director_user_id)
SELECT value, name, center_director_user_id
FROM review_cycle_centers
ON DUPLICATE KEY UPDATE name=VALUES(name), director_user_id=VALUES(director_user_id);

-- Step 3: Add prefix to centers (manual entry needed - placeholder)
-- This should be done manually based on business requirements
-- Example: UPDATE centers SET prefix='SEC' WHERE name='Security Center';

-- Step 4: Remove prefix_id from risks table
ALTER TABLE risks DROP COLUMN prefix_id;

-- Step 5: Remove risk_prefixes table
DROP TABLE IF EXISTS risk_prefixes;

-- Verification queries
SELECT 'Phase 1 Verification' as status;
SELECT COUNT(*) as centers_count FROM centers;
SELECT COUNT(*) as centers_with_prefix FROM centers WHERE prefix IS NOT NULL;
SELECT COUNT(*) as risks_count FROM risks;
SHOW COLUMNS FROM risks LIKE 'prefix_id';
