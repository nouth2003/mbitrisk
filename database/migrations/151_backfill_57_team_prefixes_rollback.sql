-- Rollback for Migration 151: Revert 57-Team Prefix Backfill
--
-- Only safe before any {TEAM_PREFIX}-SC-NNN Security Controls have been created.

START TRANSACTION;

DELETE FROM team_prefix_registry
WHERE team_id IN (
    1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,
    31,32,33,34,35,36,37,38,39,40,41,42,43,51,53,54,55,56,57,58,59,60,61,62,63,64,65
);

UPDATE team
SET prefix = NULL
WHERE value IN (
    1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,
    31,32,33,34,35,36,37,38,39,40,41,42,43,51,53,54,55,56,57,58,59,60,61,62,63,64,65
);

COMMIT;
