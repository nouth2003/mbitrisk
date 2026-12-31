-- Allow implementation actions that apply planned CE without catalog maturity headroom
ALTER TABLE `control_actions`
  MODIFY COLUMN `action_type` ENUM('upgrade','new_control','apply_planned_ce') NOT NULL DEFAULT 'upgrade';
