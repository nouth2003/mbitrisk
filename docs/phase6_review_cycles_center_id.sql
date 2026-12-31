-- Phase 6: REVIEW CYCLE - Add center_id, implement team-based and center-based approval
-- Date: 2026-04-21

-- Step 1: Add center_id column to risk_review_cycles table
ALTER TABLE risk_review_cycles ADD COLUMN center_id INT NULL COMMENT 'Foreign key to centers table' AFTER review_cycle_centers_id;

-- Step 2: Add foreign key constraint
ALTER TABLE risk_review_cycles ADD CONSTRAINT fk_cycle_center FOREIGN KEY (center_id) REFERENCES centers(id) ON DELETE SET NULL;

-- Step 3: Add index for center_id
ALTER TABLE risk_review_cycles ADD INDEX idx_center_id (center_id);

-- Step 4: Backfill center_id for existing review cycles
-- Derive center_id from review_cycle_centers_id
UPDATE risk_review_cycles rrc
JOIN review_cycle_centers rcc ON rrc.review_cycle_centers_id = rcc.value
JOIN centers c ON c.id = rcc.value
SET rrc.center_id = c.id
WHERE rrc.center_id IS NULL;

-- Step 5: Add trigger to auto-derive center_id from team on insert/update
-- This ensures center_id is always derived from the associated team
DELIMITER //
CREATE TRIGGER tr_risk_review_cycles_derive_center_id
BEFORE INSERT ON risk_review_cycles
FOR EACH ROW
BEGIN
    IF NEW.center_id IS NULL AND NEW.review_cycle_centers_id IS NOT NULL THEN
        SET NEW.center_id = (SELECT id FROM centers WHERE id = NEW.review_cycle_centers_id);
    END IF;
END//
DELIMITER ;

DELIMITER //
CREATE TRIGGER tr_risk_review_cycles_derive_center_id_update
BEFORE UPDATE ON risk_review_cycles
FOR EACH ROW
BEGIN
    IF NEW.center_id IS NULL AND NEW.review_cycle_centers_id IS NOT NULL THEN
        SET NEW.center_id = (SELECT id FROM centers WHERE id = NEW.review_cycle_centers_id);
    END IF;
END//
DELIMITER ;

-- Verification queries
SELECT 'Phase 6 Verification' as status;
SELECT COUNT(*) as review_cycles_count FROM risk_review_cycles;
SELECT COUNT(*) as cycles_with_center FROM risk_review_cycles WHERE center_id IS NOT NULL;
SHOW COLUMNS FROM risk_review_cycles LIKE 'center_id';
