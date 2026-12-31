-- =============================================================================
-- Migration 144 Rollback — Control Family Management (R7-W9)
-- Authorized Scope: Dev/Test Only (mbrisk_test123)
-- Safely drops only additive R7-W9 tables & feature flag. Zero impact on existing data.
-- =============================================================================

DROP TABLE IF EXISTS `cm_control_family_map`;
DROP TABLE IF EXISTS `cm_control_families`;
DELETE FROM `settings` WHERE `name` = 'gov_control_family_ui_enabled';
