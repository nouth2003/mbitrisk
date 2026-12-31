-- Drop legacy approver_level_* string columns from approval_rules
-- Applied via includes/upgrade.php (upgrade_from_20260714001)
-- Required when 20260714-001 migration skipped column drop (field_exists_in_table rowCount bug)

-- Verify before drop (optional):
-- SHOW COLUMNS FROM approval_rules LIKE 'approver_level_%';

ALTER TABLE approval_rules DROP COLUMN approver_level_1_role;
ALTER TABLE approval_rules DROP COLUMN approver_level_2_role;
ALTER TABLE approval_rules DROP COLUMN approver_level_3_role;
