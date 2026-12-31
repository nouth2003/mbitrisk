-- Prefix Standardization Phase 3: Create Centers from Old Data
-- This script populates the centers table from review_cycle_centers
-- Date: 2026-04-11

-- Insert centers from review_cycle_centers
INSERT INTO centers (name, director_user_id)
SELECT DISTINCT name, center_director_user_id
FROM review_cycle_centers
WHERE name IS NOT NULL AND name != ''
ON DUPLICATE KEY UPDATE 
    director_user_id = VALUES(director_user_id);

-- Verify centers were created
SELECT * FROM centers;

-- Success message
SELECT 'Centers created from review_cycle_centers successfully' AS status;
