-- CE maturity autofill: track CE provenance on risk_control_effectiveness
ALTER TABLE `risk_control_effectiveness`
  ADD COLUMN `ce_source` ENUM('manual','maturity','inferred') NOT NULL DEFAULT 'manual' AFTER `status`,
  ADD COLUMN `inferred_from_maturity` TINYINT(1) NOT NULL DEFAULT 0 AFTER `ce_source`;
