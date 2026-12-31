<?php

/**
 * Phase 3 — optional framework_controls columns for optimization.
 *
 * Run: docker exec mbrisk-db mariadb -u... < migrations/ce_optimizer_schema.sql
 * Or call ce_optimizer_ensure_schema() on first API hit (auto-migrate).
 */

ALTER TABLE framework_controls
    ADD COLUMN IF NOT EXISTS cost_estimate DECIMAL(12,2) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS implementation_time_days INT DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS control_category VARCHAR(64) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS dependency_group VARCHAR(64) DEFAULT NULL;
