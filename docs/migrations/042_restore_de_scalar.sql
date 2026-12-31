-- P3.3 — Restore scalar Design Effectiveness (DE) as primary field.
-- Safe backfill: only populate ce_design_percent when empty; preserve de_l / de_i.

-- Optional per-instance column (no-op if already present).
-- ALTER TABLE risk_control_effectiveness
--   ADD COLUMN design_effectiveness DECIMAL(5,4) NULL;

-- Backfill is executed in PHP (ce_de_migrate_backfill_scalar_from_split) during upgrade
-- to respect fraction/percent normalization and never overwrite existing scalar DE.
