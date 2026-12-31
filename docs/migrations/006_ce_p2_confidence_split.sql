-- P2: CE confidence factor (aggregation multiplier; stored values unchanged)
ALTER TABLE `risk_control_effectiveness`
  ADD COLUMN `ce_confidence` DECIMAL(3,2) NOT NULL DEFAULT 1.00 AFTER `inferred_from_maturity`;
