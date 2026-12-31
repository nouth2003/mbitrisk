-- Vendor Risk Management: human-readable risk_code per assessment item
-- Format: VRM-{YEAR}-{ASSESSMENT_ID}-{SEQ} e.g. VRM-2026-025-003
-- Canonical copy: migrations/add_vendor_risk_items_risk_code.sql

USE `mbriskdata`;

ALTER TABLE `vendor_risk_items`
  ADD COLUMN `seq_no` int(11) UNSIGNED DEFAULT NULL COMMENT 'Sequence within assessment (1..n)' AFTER `assessment_id`,
  ADD COLUMN `risk_code` varchar(50) DEFAULT NULL COMMENT 'Business Risk ID e.g. VRM-2026-025-003' AFTER `seq_no`,
  ADD UNIQUE KEY `uq_vendor_risk_items_risk_code` (`risk_code`),
  ADD KEY `idx_vri_assessment_seq` (`assessment_id`, `seq_no`);
