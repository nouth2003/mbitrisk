-- CE control-level only: remove aggregate rows (control_id IS NULL) and enforce NOT NULL.
-- Run once after deploying ce_risk_scoring_ui refactor.

DELETE FROM risk_control_effectiveness
WHERE control_id IS NULL OR control_id <= 0;

-- MySQL: modify column to NOT NULL (skip if already NOT NULL)
ALTER TABLE risk_control_effectiveness
  MODIFY control_id INT NOT NULL;
