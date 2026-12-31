-- LEG-P2-02: Persist Governance CM Unified UI & Legacy Read-Only feature flags
-- Resolves IA-F-005 (gov_cm_unified_ui_enabled persisted) and enables <1s rollback via gov_legacy_readonly_enabled.

INSERT IGNORE INTO `settings` (`name`, `value`) VALUES
  ('gov_cm_unified_ui_enabled', '1'),
  ('gov_legacy_readonly_enabled', '1');
