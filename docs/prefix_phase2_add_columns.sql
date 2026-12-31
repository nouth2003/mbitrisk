-- Prefix Standardization Phase 2: Add Columns (SAFE)
-- This script adds center_id and risk_code columns to existing tables if they don't exist
-- Date: 2026-04-11

-- Add center_id to team table (if not exists)
SET @col_exists = 0;
SELECT COUNT(*) INTO @col_exists 
FROM INFORMATION_SCHEMA.COLUMNS 
WHERE TABLE_SCHEMA = 'mbriskdata' AND TABLE_NAME = 'team' AND COLUMN_NAME = 'center_id';

SET @sql = IF(@col_exists = 0, 
    'ALTER TABLE team ADD COLUMN center_id INT NULL',
    'SELECT ''center_id already exists in team table'' AS message');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Add center_id to risks table (if not exists)
SET @col_exists = 0;
SELECT COUNT(*) INTO @col_exists 
FROM INFORMATION_SCHEMA.COLUMNS 
WHERE TABLE_SCHEMA = 'mbriskdata' AND TABLE_NAME = 'risks' AND COLUMN_NAME = 'center_id';

SET @sql = IF(@col_exists = 0, 
    'ALTER TABLE risks ADD COLUMN center_id INT NULL',
    'SELECT ''center_id already exists in risks table'' AS message');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Add risk_code to risks table (if not exists)
SET @col_exists = 0;
SELECT COUNT(*) INTO @col_exists 
FROM INFORMATION_SCHEMA.COLUMNS 
WHERE TABLE_SCHEMA = 'mbriskdata' AND TABLE_NAME = 'risks' AND COLUMN_NAME = 'risk_code';

SET @sql = IF(@col_exists = 0, 
    'ALTER TABLE risks ADD COLUMN risk_code VARCHAR(50) NULL',
    'SELECT ''risk_code already exists in risks table'' AS message');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Verify columns exist
SELECT 'team' as table_name, COLUMN_NAME, DATA_TYPE 
FROM INFORMATION_SCHEMA.COLUMNS 
WHERE TABLE_SCHEMA = 'mbriskdata' AND TABLE_NAME = 'team' AND COLUMN_NAME = 'center_id'
UNION ALL
SELECT 'risks', COLUMN_NAME, DATA_TYPE 
FROM INFORMATION_SCHEMA.COLUMNS 
WHERE TABLE_SCHEMA = 'mbriskdata' AND TABLE_NAME = 'risks' AND COLUMN_NAME IN ('center_id', 'risk_code');

-- Success message
SELECT 'Columns verified successfully' AS status;
