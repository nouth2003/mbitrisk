-- Multi-Team Fix Phase 6: Migrate Old Data
-- This script migrates multi-team risks to use primary team and relation table
-- Date: 2026-04-11

-- First, backup current risk_to_team data
CREATE TABLE IF NOT EXISTS backup_risk_to_team AS SELECT * FROM risk_to_team;

-- Show current state before migration
SELECT 'BEFORE MIGRATION' as phase, risk_id, COUNT(*) as team_count 
FROM risk_to_team 
GROUP BY risk_id 
HAVING COUNT(*) > 1;

-- For each risk with multiple teams:
-- 1. Keep the first team as primary (already in risks.team_id)
-- 2. Move additional teams to risk_team_relations

-- Insert additional teams into risk_team_relations
INSERT INTO risk_team_relations (risk_id, team_id, relation_type)
SELECT rt.risk_id, rt.team_id, 'RELATED'
FROM risk_to_team rt
WHERE rt.team_id != (SELECT team_id FROM risks r WHERE r.id = rt.risk_id);

-- Show what was migrated
SELECT 'MIGRATED TO RELATIONS' as phase, rtr.risk_id, rtr.team_id, t.name as team_name
FROM risk_team_relations rtr
JOIN team t ON rtr.team_id = t.value
ORDER BY rtr.risk_id, rtr.team_id;

-- Verify migration
SELECT 'AFTER MIGRATION' as phase, risk_id, COUNT(*) as team_count 
FROM risk_to_team 
GROUP BY risk_id 
HAVING COUNT(*) > 1;

-- Show current risk_team_relations count
SELECT 'RELATION TABLE COUNT' as phase, COUNT(*) as count FROM risk_team_relations;

-- Success message
SELECT 'Data migration completed successfully' AS status;
