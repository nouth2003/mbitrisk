-- Split CE columns on risk_control_effectiveness (Option 2 canonical storage).
-- Scalar ce_operating_percent / ce_target_percent remain for backward compatibility.

ALTER TABLE `risk_control_effectiveness`
  ADD COLUMN IF NOT EXISTS `ce_likelihood` DECIMAL(5,4) NULL DEFAULT NULL AFTER `effectiveness_impact`,
  ADD COLUMN IF NOT EXISTS `ce_impact` DECIMAL(5,4) NULL DEFAULT NULL AFTER `ce_likelihood`;

-- Backfill from per-dimension effectiveness columns.
UPDATE `risk_control_effectiveness`
SET
  `ce_likelihood` = `effectiveness_likelihood`,
  `ce_impact` = `effectiveness_impact`
WHERE `ce_likelihood` IS NULL OR `ce_impact` IS NULL;

-- Legacy scalar-only rows: operating percent → both dimensions.
UPDATE `risk_control_effectiveness`
SET
  `ce_likelihood` = `ce_operating_percent`,
  `ce_impact` = `ce_operating_percent`,
  `effectiveness_likelihood` = CASE
    WHEN `effectiveness_likelihood` IS NULL OR `effectiveness_likelihood` <= 0 THEN `ce_operating_percent`
    ELSE `effectiveness_likelihood`
  END,
  `effectiveness_impact` = CASE
    WHEN `effectiveness_impact` IS NULL OR `effectiveness_impact` <= 0 THEN `ce_operating_percent`
    ELSE `effectiveness_impact`
  END
WHERE `status` = 'current'
  AND `ce_operating_percent` IS NOT NULL
  AND `ce_operating_percent` > 0
  AND (
    `ce_likelihood` IS NULL OR `ce_impact` IS NULL
    OR `effectiveness_likelihood` <= 0 OR `effectiveness_impact` <= 0
  );

UPDATE `risk_control_effectiveness`
SET
  `ce_likelihood` = `ce_target_percent`,
  `ce_impact` = `ce_target_percent`,
  `effectiveness_likelihood` = CASE
    WHEN `effectiveness_likelihood` IS NULL OR `effectiveness_likelihood` <= 0 THEN `ce_target_percent`
    ELSE `effectiveness_likelihood`
  END,
  `effectiveness_impact` = CASE
    WHEN `effectiveness_impact` IS NULL OR `effectiveness_impact` <= 0 THEN `ce_target_percent`
    ELSE `effectiveness_impact`
  END
WHERE `status` = 'planned'
  AND `ce_target_percent` IS NOT NULL
  AND `ce_target_percent` > 0
  AND (
    `ce_likelihood` IS NULL OR `ce_impact` IS NULL
    OR `effectiveness_likelihood` <= 0 OR `effectiveness_impact` <= 0
  );
