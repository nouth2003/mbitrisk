-- Rollback for Migration 149: Team Prefix for Control Management (Phase 1)
--
-- WARNING: Dropping team_prefix_registry and team.prefix removes Team Prefix data.
-- Export team (value, name, prefix) and team_prefix_registry first if retention is required.

DROP TABLE IF EXISTS team_prefix_registry;

ALTER TABLE team
    DROP INDEX IF EXISTS uk_team_prefix,
    DROP COLUMN IF EXISTS prefix;
